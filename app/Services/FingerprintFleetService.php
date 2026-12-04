<?php

namespace App\Services;

use App\Jobs\ProcessFingerprintFleetItem;
use App\Models\Device;
use App\Models\User;
use App\Support\FingerprintDevice;
use App\Support\FingerprintManagement;
use App\Support\FingerprintQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

final class FingerprintFleetService
{
    public const OPERATIONS = [
        'reboot' => 'Reboot All',
        'clock' => 'Sync Time All',
        'information' => 'Refresh Device Info All',
        'users' => 'Sync Users All',
        'attendance' => 'Pull Attendance All',
        'drift' => 'Check Time Drift All',
        'connection' => 'Check Connection All',
    ];
    public const ACTIVE = ['queued', 'running', 'waiting', 'syncing'];
    public const RETRYABLE = ['failed', 'timeout'];

    public static function defaults(): array
    {
        $schedules = [];
        foreach (self::OPERATIONS as $operation => $label) {
            $schedules[$operation] = [
                'enabled' => false, 'frequency' => in_array($operation, ['connection', 'drift']) ? 'interval' : 'daily',
                'time' => match ($operation) {'reboot' => '03:00', 'clock' => '04:00', 'attendance' => '22:00', 'users' => '23:00', default => '01:00'},
                'interval' => $operation === 'connection' ? 15 : 60,
                'days' => [1, 2, 3, 4, 5, 6, 7], 'exclude' => [],
            ];
        }
        return ['enabled' => false, 'post_reboot' => true, 'initial_delay' => 30,
            'probe_interval' => 15, 'max_wait' => 300, 'tolerance' => 3, 'notify' => true, 'schedules' => $schedules];
    }

    public static function settings(): array
    {
        $defaults = self::defaults();
        if (! Schema::hasTable('fingerprint_settings')) {
            return $defaults;
        }
        $raw = DB::table('fingerprint_settings')->where('id', 1)->value('configuration');
        return self::normalize(is_string($raw) ? (json_decode($raw, true) ?: []) : []);
    }

    public static function normalize(array $input): array
    {
        $result = self::defaults();
        foreach (['enabled', 'post_reboot', 'notify'] as $key) {
            $result[$key] = (bool) ($input[$key] ?? $result[$key]);
        }
        foreach (['initial_delay' => [10, 120], 'probe_interval' => [10, 120], 'max_wait' => [60, 900], 'tolerance' => [1, 30]] as $key => [$min, $max]) {
            $result[$key] = max($min, min($max, (int) ($input[$key] ?? $result[$key])));
        }
        $result['max_wait'] = max($result['max_wait'], $result['initial_delay'] + $result['probe_interval']);
        foreach ($result['schedules'] as $operation => &$schedule) {
            $incoming = $input['schedules'][$operation] ?? [];
            $schedule['enabled'] = (bool) ($incoming['enabled'] ?? false);
            $frequency = $incoming['frequency'] ?? $schedule['frequency'];
            $schedule['frequency'] = in_array($frequency, ['daily', 'interval', 'weekly'], true) ? $frequency : 'daily';
            // Reboots are never scheduled at short intervals.
            if ($operation === 'reboot' && $schedule['frequency'] === 'interval') {
                $schedule['frequency'] = 'daily';
            }
            $time = $incoming['time'] ?? $schedule['time'];
            $schedule['time'] = is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) ? $time : $schedule['time'];
            $schedule['interval'] = max(15, min(1440, (int) ($incoming['interval'] ?? $schedule['interval'])));
            $schedule['days'] = array_values(array_intersect([1,2,3,4,5,6,7], array_map('intval', (array) ($incoming['days'] ?? $schedule['days']))));
            $schedule['exclude'] = array_values(array_unique(array_filter(array_map('intval', (array) ($incoming['exclude'] ?? [])), fn ($id) => $id > 0)));
        }
        unset($schedule);
        return $result;
    }

    public static function isAdmin(?User $user): bool
    {
        return $user !== null && $user->is_active !== false && $user->hasRole('super_admin');
    }

    public static function devices()
    {
        return Device::query()->whereHas('type', fn ($q) => $q->whereRaw('LOWER(nama) LIKE ?', ['%finger%']));
    }

    public static function saveSettings(User $actor, array $data): void
    {
        abort_unless(self::isAdmin($actor), 403);
        $data = self::normalize($data);
        DB::table('fingerprint_settings')->upsert([[
            'id' => 1, 'configuration' => json_encode($data, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]], ['id'], ['configuration', 'updated_at']);
        app(ActivityLogger::class)->log('fingerprint.settings_updated', null, [], $data, 'Konfigurasi otomasi fingerprint diperbarui.', $actor->id);
    }

    public static function allowed(Device $device, ?User $user, string $operation, string $source): bool
    {
        if (! FingerprintDevice::isSupported($device) || ! isset(self::OPERATIONS[$operation])) {
            return false;
        }
        if (in_array($source, ['scheduled', 'legacy'], true)) {
            return $user === null;
        }
        if (! $user || $user->is_active === false) {
            return false;
        }
        if ($source !== 'individual' && ! self::isAdmin($user)) {
            return false;
        }
        if (! FingerprintDevice::canRestart($device, $user)) {
            return false;
        }
        return match ($operation) {
            'clock' => FingerprintManagement::canSetClock($device, $user),
            'users', 'attendance' => FingerprintManagement::canViewSensitive($user),
            default => true,
        };
    }

    /** The automated sources are called only by the server-side scheduler. */
    public function start(string $operation, ?User $actor, string $source = 'manual', ?array $ids = null, ?bool $postReboot = null, ?string $scheduleKey = null): array
    {
        if (! isset(self::OPERATIONS[$operation]) || ! in_array($source, ['manual', 'individual', 'retry', 'scheduled', 'legacy'], true)) {
            throw new RuntimeException('Operasi fingerprint tidak dikenal.');
        }
        if (in_array($source, ['scheduled', 'legacy'], true)) {
            abort_unless($actor === null && $scheduleKey !== null, 403);
        } elseif ($source === 'individual') {
            abort_unless($actor !== null && count($ids ?? []) === 1, 403);
        } else {
            abort_unless(self::isAdmin($actor), 403);
        }
        if (config('queue.connections.'.FingerprintQueue::CONNECTION.'.driver') !== 'database') {
            throw new RuntimeException('Operasi massal memerlukan queue database fingerprint existing.');
        }
        $config = self::settings();
        if ($postReboot !== null) {
            $config['post_reboot'] = $postReboot;
        }
        $lock = Cache::lock('fingerprint-fleet-dispatch', 120);
        if (! $lock->get()) {
            throw new RuntimeException('Permintaan fingerprint lain sedang diproses.');
        }
        try {
            if ($scheduleKey && DB::table('fingerprint_fleet_runs')->where('schedule_key', $scheduleKey)->exists()) {
                return ['id' => null, 'queued' => 0, 'skipped' => 0];
            }
            $query = self::devices()->with(['type', 'ip', 'managementInterface.ipAddress']);
            if ($ids !== null) {
                $query->whereIn('id', $ids);
            }
            $devices = $query->orderBy('id')->get();
            if ($devices->isEmpty()) {
                throw new RuntimeException('Tidak ada perangkat fingerprint yang sesuai.');
            }
            $busy = DB::table('fingerprint_fleet_items')->whereIn('device_id', $devices->modelKeys())
                ->whereIn('status', self::ACTIVE)->pluck('device_id')->map(fn ($id) => (int) $id)->all();
            if ($source === 'individual') {
                abort_unless(self::allowed($devices->first(), $actor, $operation, $source), 403);
                if ($operation === 'reboot' && $config['post_reboot']) {
                    abort_unless(FingerprintManagement::canSetClock($devices->first(), $actor), 403);
                }
            }
            return DB::transaction(function () use ($operation, $actor, $source, $scheduleKey, $config, $devices, $busy): array {
                $runId = DB::table('fingerprint_fleet_runs')->insertGetId([
                    'requested_by' => $actor?->id, 'source' => $source, 'operation' => $operation,
                    'schedule_key' => $scheduleKey, 'configuration' => json_encode($config, JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $queued = $skipped = 0;
                foreach ($devices as $device) {
                    $reason = null;
                    if (! self::allowed($device, $actor, $operation, $source)) {
                        $reason = 'Hak akses tidak berlaku.';
                    } elseif (! FingerprintBulkRebootService::isEligible($device)) {
                        $reason = 'Management IPv4 tidak valid.';
                    } elseif (in_array((int) $device->id, $busy, true)) {
                        $reason = 'Operasi lain masih aktif pada perangkat.';
                    }
                    $itemId = DB::table('fingerprint_fleet_items')->insertGetId([
                        'run_id' => $runId, 'device_id' => $device->id, 'device_name' => $device->nama,
                        'status' => $reason ? 'skipped' : 'queued', 'message' => $reason,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    if ($reason) {
                        $skipped++;
                        continue;
                    }
                    // Both job records and the manifest use the same database connection.
                    // Dispatch only after the manifest is committed.
                    ProcessFingerprintFleetItem::dispatch($itemId)->delay(now()->addSeconds($queued * 2))->afterCommit();
                    $queued++;
                }
                app(ActivityLogger::class)->log('fingerprint.fleet_requested', null, [], [
                    'run_id' => $runId, 'operation' => $operation, 'source' => $source,
                    'queued' => $queued, 'skipped' => $skipped,
                ], 'Operasi fingerprint dijadwalkan.', $actor?->id);
                return ['id' => $runId, 'queued' => $queued, 'skipped' => $skipped];
            });
        } finally {
            $lock->release();
        }
    }

    public static function due(array $schedule, \Carbon\CarbonInterface $now): bool
    {
        if (! $schedule['enabled'] || ! in_array($now->dayOfWeekIso, $schedule['days'], true)) {
            return false;
        }
        if ($schedule['frequency'] === 'interval') {
            return (($now->hour * 60 + $now->minute) % $schedule['interval']) === 0;
        }
        return $now->format('H:i') === $schedule['time'];
    }

    public function tick(): void
    {
        if (! Schema::hasTable('fingerprint_fleet_runs')) {
            return;
        }
        $config = self::settings();
        $now = now('Asia/Jakarta');
        // Reconcile lost workers/dispatches without ever replaying an uncertain reboot.
        DB::table('fingerprint_fleet_items')->whereIn('status', ['running', 'syncing'])
            ->where('updated_at', '<', now()->subMinutes(5))
            ->update(['status' => 'uncertain', 'message' => 'Worker berhenti; verifikasi mesin sebelum retry.', 'updated_at' => now()]);
        DB::table('fingerprint_fleet_items')->where('status', 'waiting')->where('deadline_at', '<', now())
            ->update(['status' => 'timeout', 'message' => 'Batas tunggu post-reboot terlampaui.', 'updated_at' => now()]);
        // Keep the original opt-in reboot at 03:00 unless replaced by an enabled custom reboot schedule.
        $customReboot = $config['enabled'] && $config['schedules']['reboot']['enabled'];
        if (! $customReboot && $now->format('H:i') === '03:00') {
            $this->schedule('reboot', 'legacy', $now, $config['schedules']['reboot']['exclude']);
        }
        if (! $config['enabled']) {
            return;
        }
        foreach ($config['schedules'] as $operation => $schedule) {
            if (self::due($schedule, $now)) {
                $this->schedule($operation, 'scheduled', $now, $schedule['exclude']);
            }
        }
    }

    private function schedule(string $operation, string $source, \Carbon\CarbonInterface $now, array $exclude): void
    {
        $query = self::devices()->whereNotIn('id', $exclude);
        if ($operation === 'reboot') {
            $query->where('auto_reboot_enabled', true);
        }
        $ids = $query->pluck('id')->all();
        if (! $ids) {
            return;
        }
        try {
            $this->start($operation, null, $source, $ids, null, $operation.':'.$now->format('YmdHi'));
        } catch (Throwable $e) {
            Log::error('Penjadwalan fingerprint gagal.', ['operation' => $operation, 'error' => $e->getMessage()]);
        }
    }

    public function retry(int $runId, User $actor): array
    {
        abort_unless(self::isAdmin($actor), 403);
        $run = DB::table('fingerprint_fleet_runs')->find($runId);
        abort_unless($run, 404);
        // A failed reboot may have reached hardware even if the acknowledgement was lost.
        abort_if($run->operation === 'reboot', 422, 'Verifikasi perangkat; reboot tidak diulang dari riwayat.');
        $ids = DB::table('fingerprint_fleet_items')->where('run_id', $runId)->whereIn('status', self::RETRYABLE)
            ->whereNotNull('device_id')->pluck('device_id')->all();
        if (! $ids) {
            throw new RuntimeException('Tidak ada perangkat gagal yang dapat diulang.');
        }
        return $this->start($run->operation, $actor, 'retry', $ids);
    }
}
