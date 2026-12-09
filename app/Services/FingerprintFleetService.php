<?php

namespace App\Services;

use App\Jobs\ProcessFingerprintFleetItem;
use App\Models\Device;
use App\Models\User;
use App\Support\FingerprintDevice;
use App\Support\FingerprintManagement;
use App\Support\FingerprintQueue;
use Illuminate\Support\Facades\Bus;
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
                'enabled' => false, 'frequency' => in_array($operation, ['connection', 'drift', 'clock']) ? 'interval' : 'daily',
                'time' => match ($operation) {'reboot' => config('cmdb.fingerprint.legacy_reboot_time'), 'clock' => '04:00', 'attendance' => '22:00', 'users' => '23:00', default => '01:00'},
                'interval' => in_array($operation, ['connection', 'clock'], true) ? 15 : 60,
                'days' => [1, 2, 3, 4, 5, 6, 7], 'exclude' => [],
            ];
        }
        return ['enabled' => false, 'post_reboot' => false, 'clock_on_reconnect' => true, 'initial_delay' => 30,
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
        foreach (['enabled', 'post_reboot', 'clock_on_reconnect', 'notify'] as $key) {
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
            $schedule['frequency'] = in_array($frequency, ['daily', 'interval'], true) ? $frequency : 'daily';
            // Reboots are never scheduled at short intervals.
            if ($operation === 'reboot' && $schedule['frequency'] === 'interval') {
                $schedule['frequency'] = 'daily';
            }
            $time = $incoming['time'] ?? $schedule['time'];
            $schedule['time'] = is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) ? $time : $schedule['time'];
            $interval = (int) ($incoming['interval'] ?? $schedule['interval']);
            $schedule['interval'] = in_array($interval, [15, 30, 60, 120, 240, 360, 720, 1440], true) ? $interval : $schedule['interval'];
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
        return Device::query()->whereHas('type', fn ($q) => FingerprintDevice::filterTypes($q));
    }

    /** Resolve addresses using the same preference as the actual UDP driver. */
    public static function targetAddresses(): array
    {
        $targets = [];
        self::devices()->with(['type', 'ip', 'managementInterface.ipAddress'])
            ->chunkById(150, function ($devices) use (&$targets): void {
                foreach ($devices as $device) {
                    if (FingerprintBulkRebootService::isEligible($device)) {
                        $targets[(int) $device->id] = FingerprintDevice::address($device);
                    }
                }
            });
        return $targets;
    }

    public static function targetStillMatches(Device $device, ?string $expected, int $port = 4370, ?string $revision = null): bool
    {
        if ($expected === null || ! FingerprintBulkRebootService::isEligible($device)
            || FingerprintDevice::address($device) !== $expected
            || FingerprintDevice::port($device) !== $port
            || FingerprintDevice::revision($device) !== $revision) {
            return false;
        }
        // One routable UDP endpoint must not represent multiple fingerprint records.
        $targets = self::targetAddresses();
        return ($targets[(int) $device->id] ?? null) === $expected
            && count(array_keys($targets, $expected, true)) === 1;
    }

    public static function saveSettings(User $actor, array $data): void
    {
        abort_unless(self::isAdmin($actor), 403);
        $data = self::normalize($data);
        DB::transaction(function () use ($data, $actor): void {
            DB::table('fingerprint_settings')->upsert([[
                'id' => 1, 'configuration' => json_encode($data, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]], ['id'], ['configuration', 'updated_at']);
            app(ActivityLogger::class)->log('fingerprint.settings_updated', null, [], $data, 'Konfigurasi otomasi fingerprint diperbarui.', $actor->id);
        });
    }

    public static function allowed(Device $device, ?User $user, string $operation, string $source): bool
    {
        if (! FingerprintDevice::isSupported($device) || ! isset(self::OPERATIONS[$operation])) {
            return false;
        }
        if (in_array($source, ['scheduled', 'legacy'], true)) {
            return $user === null && ($operation !== 'reboot' || $device->auto_reboot_enabled);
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
        self::assertQueueDatabase();
        $config = self::settings();
        if ($postReboot !== null) {
            $config['post_reboot'] = $postReboot;
        } elseif (in_array($source, ['scheduled', 'legacy'], true)) {
            $config['post_reboot'] = $config['enabled'] && $config['post_reboot'];
        }
        $lock = Cache::lock('fingerprint-fleet-dispatch', 120);
        if (! $lock->get()) {
            throw new RuntimeException('Permintaan fingerprint lain sedang diproses.');
        }
        try {
            if ($scheduleKey && DB::table('fingerprint_fleet_runs')->where('schedule_key', $scheduleKey)->exists()) {
                return ['id' => null, 'queued' => 0, 'skipped' => 0];
            }
            $query = self::devices()->with(['type', 'ip', 'managementInterface.ipAddress', 'fingerprintConnectionProfile']);
            if ($ids !== null) {
                $query->whereIn('id', $ids);
            }
            $devices = $query->orderBy('id')->get();
            if ($devices->isEmpty()) {
                throw new RuntimeException('Tidak ada perangkat fingerprint yang sesuai.');
            }
            $targets = self::targetAddresses();
            $addressCounts = array_count_values($targets);
            $selectedAddresses = array_values(array_intersect_key($targets, array_flip($devices->modelKeys())));
            $busy = DB::table('fingerprint_fleet_items')
                ->where(fn ($q) => $q->whereIn('device_id', $devices->modelKeys())->orWhereIn('target_ip', $selectedAddresses))
                ->whereIn('status', self::ACTIVE)->get(['device_id', 'target_ip']);
            // Keep a per-device cooldown for all reboot paths, including commands
            // with uncertain acknowledgement; a duplicate request is never a retry.
            $recentReboots = DB::table('fingerprint_fleet_items as i')
                ->join('fingerprint_fleet_runs as r', 'r.id', '=', 'i.run_id')
                ->where(fn ($q) => $q->whereIn('i.device_id', $devices->modelKeys())->orWhereIn('i.target_ip', $selectedAddresses))
                ->where('r.operation', 'reboot')
                ->whereIn('i.status', ['sent', 'success', 'uncertain', 'failed', 'timeout'])
                ->where('i.updated_at', '>=', now()->subMinutes(10))
                ->get(['i.device_id', 'i.target_ip']);
            if ($source === 'individual') {
                abort_unless(self::allowed($devices->first(), $actor, $operation, $source), 403);
                if ($operation === 'reboot' && $config['post_reboot']) {
                    abort_unless(FingerprintManagement::canSetClock($devices->first(), $actor), 403);
                }
            }
            return DB::transaction(function () use ($operation, $actor, $source, $scheduleKey, $config, $devices, $busy, $recentReboots, $targets, $addressCounts): array {
                $runId = DB::table('fingerprint_fleet_runs')->insertGetId([
                    'requested_by' => $actor?->id, 'source' => $source, 'operation' => $operation,
                    'schedule_key' => $scheduleKey, 'configuration' => json_encode($config, JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $queued = $skipped = 0;
                foreach ($devices as $device) {
                    $reason = null;
                    $target = $targets[(int) $device->id] ?? null;
                    $matches = fn ($item) => (int) $item->device_id === (int) $device->id
                        || ($target !== null && $item->target_ip === $target);
                    if (! self::allowed($device, $actor, $operation, $source)) {
                        $reason = 'Hak akses tidak berlaku.';
                    } elseif ($target === null || ! FingerprintBulkRebootService::isEligible($device)
                        || FingerprintDevice::address($device) !== $target) {
                        $reason = 'Management IPv4 tidak valid atau berubah.';
                    } elseif (($addressCounts[$target] ?? 0) !== 1) {
                        $reason = 'Management IPv4 dipakai lebih dari satu fingerprint; koreksi CMDB dahulu.';
                    } elseif ($busy->contains($matches)) {
                        $reason = 'Operasi lain masih aktif pada perangkat atau endpoint.';
                    } elseif ($operation === 'reboot' && $recentReboots->contains($matches)) {
                        $reason = 'Reboot sebelumnya masih dalam cooldown 10 menit.';
                    }
                    $available = now()->addSeconds($queued * 2);
                    $itemId = DB::table('fingerprint_fleet_items')->insertGetId([
                        'run_id' => $runId, 'device_id' => $device->id, 'device_name' => $device->nama, 'target_ip' => $target,
                        'target_port' => FingerprintDevice::port($device), 'target_config_revision' => FingerprintDevice::revision($device),
                        'status' => $reason ? 'skipped' : 'queued', 'message' => $reason,
                        'available_at' => $reason ? null : $available,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    if ($reason) {
                        $skipped++;
                        continue;
                    }
                    // Insert the database queue row within this same transaction.
                    // A failed enqueue rolls back the item/run instead of stranding it.
                    self::dispatchItem($itemId, 0, $available);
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

    public static function assertQueueDatabase(): void
    {
        $queue = config('queue.connections.'.FingerprintQueue::CONNECTION);
        if (($queue['driver'] ?? null) !== 'database'
            || ($queue['connection'] ?? config('database.default')) !== DB::connection()->getName()) {
            throw new RuntimeException('Queue fingerprint harus memakai koneksi database aplikasi yang sama.');
        }
    }

    public static function dispatchItem(int $id, int $generation, \DateTimeInterface $available): void
    {
        self::assertQueueDatabase();
        Bus::dispatch((new ProcessFingerprintFleetItem($id, $generation))->delay($available)->beforeCommit());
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
        $now = now(config('app.timezone'));
        // Mark stranded jobs terminal, but never automatically replay an uncertain reboot.
        $this->expireItems();
        // Keep the original opt-in reboot at the configured time unless replaced by an enabled custom reboot schedule.
        $customReboot = $config['enabled'] && $config['schedules']['reboot']['enabled'];
        if (! $customReboot && $now->format('H:i') === config('cmdb.fingerprint.legacy_reboot_time')) {
            $this->schedule('reboot', 'legacy', $now, []);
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

    public static function clockRecoveryEnabled(array $settings, int $deviceId, \Carbon\CarbonInterface $now): bool
    {
        $clock = $settings['schedules']['clock'];
        return $settings['enabled'] && $settings['clock_on_reconnect'] && $clock['enabled']
            && in_array($now->dayOfWeekIso, $clock['days'], true)
            && ! in_array($deviceId, $clock['exclude'], true);
    }

    /** Called only after an authorized CONNECT replaces a known failed state. */
    public function requestClockRecovery(int $deviceId, int $connectionItemId): void
    {
        if (! self::clockRecoveryEnabled(self::settings(), $deviceId, now(config('app.timezone')))) {
            return;
        }
        try {
            // Same clock operation, permissions, manifest, endpoint validation,
            // queue and busy checks as the periodic schedule. Idempotent per probe.
            $this->start('clock', null, 'scheduled', [$deviceId], null, 'clock-recovery:'.$connectionItemId);
        } catch (Throwable $e) {
            Log::warning('Pemulihan sinkronisasi waktu tidak dapat diantrikan; jadwal berikutnya tetap berlaku.',
                ['device_id' => $deviceId, 'item_id' => $connectionItemId]);
        }
    }

    private function expireItems(): void
    {
        $rules = [
            ['queued', 'available_at', now()->subHour(), 'failed', 'Antrean kedaluwarsa; periksa worker fingerprint.'],
            ['running', 'updated_at', now()->subMinutes(5), 'uncertain', 'Worker berhenti; verifikasi mesin sebelum retry.'],
            ['syncing', 'updated_at', now()->subMinutes(5), 'uncertain', 'Worker berhenti; verifikasi mesin sebelum retry.'],
            ['waiting', 'deadline_at', now(), 'timeout', 'Batas tunggu post-reboot terlampaui.'],
        ];
        foreach ($rules as [$status, $field, $cutoff, $terminal, $message]) {
            DB::table('fingerprint_fleet_items')->where('status', $status)->where($field, '<', $cutoff)
                ->chunkById(100, function ($items) use ($status, $field, $cutoff, $terminal, $message): void {
                    foreach ($items as $item) {
                        $updated = DB::table('fingerprint_fleet_items')->where('id', $item->id)
                            ->where('status', $status)->where('generation', $item->generation)->where($field, '<', $cutoff)
                            ->update(['status' => $terminal, 'message' => $message, 'updated_at' => now()]);
                        if ($updated === 1) {
                            $run = DB::table('fingerprint_fleet_runs')->find($item->run_id);
                            if ($run) {
                                self::notifyFailure($run, self::normalize(json_decode($run->configuration, true) ?: []), $item->id, $terminal);
                            }
                        }
                    }
                });
        }
    }

    public static function notifyFailure(object $run, array $config, int $itemId, string $status): void
    {
        if (! $config['notify'] || ! in_array($status, ['failed', 'timeout', 'uncertain'], true)) {
            return;
        }
        try {
            $item = DB::table('fingerprint_fleet_items')->find($itemId);
            $recipients = $run->requested_by ? User::whereKey($run->requested_by)->get() : User::role('super_admin')->get();
            foreach ($recipients as $recipient) {
                if ($recipient->is_active !== false) {
                    $detail = (string) ($item?->message ?? '');
                    // Protocol diagnostics contain only numeric header fields, not keys or payload.
                    // Do not echo arbitrary database/exception text into notifications.
                    $detail = (str_starts_with($detail, 'ZK ') || str_starts_with($detail, 'NTP server: '))
                        ? ' — '.$detail : ' — lihat Keterangan pada Riwayat.';
                    \Filament\Notifications\Notification::make()->title('Operasi fingerprint bermasalah')
                        ->body(e('Run #'.$run->id.' / item #'.$itemId.' / '.($item?->device_name ?? 'Perangkat').': '.$status.$detail))
                        ->danger()->sendToDatabase($recipient);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Notifikasi fingerprint gagal.', ['item_id' => $itemId, 'error' => $e->getMessage()]);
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
