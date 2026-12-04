<?php

namespace App\Jobs;

use App\Models\Device;
use App\Models\User;
use App\Services\FingerprintFleetService;
use App\Services\FingerprintService;
use App\Support\FingerprintManagement;
use App\Support\FingerprintQueue;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ProcessFingerprintFleetItem implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 180;
    public bool $failOnTimeout = true;

    public function __construct(public int $itemId, public int $generation = 0)
    {
        $this->onConnection(FingerprintQueue::CONNECTION)->onQueue(FingerprintQueue::NAME);
    }

    public function handle(FingerprintService $service): void
    {
        $item = DB::table('fingerprint_fleet_items')->find($this->itemId);
        if (! $item || (int) $item->generation !== $this->generation || ! in_array($item->status, ['queued', 'waiting'], true)) {
            return;
        }
        $run = DB::table('fingerprint_fleet_runs')->find($item->run_id);
        $device = Device::with(['type', 'ip', 'managementInterface.ipAddress'])->find($item->device_id);
        $actor = $run?->requested_by ? User::find($run->requested_by) : null;
        if (! $run || ! $device || ! FingerprintFleetService::allowed($device, $actor, $run->operation, $run->source)) {
            $this->update(['status' => 'failed', 'message' => 'Perangkat atau hak akses tidak berlaku.']);
            return;
        }
        $config = FingerprintFleetService::normalize(json_decode($run->configuration, true) ?: []);
        $current = FingerprintFleetService::settings();
        // A setting disabled or device excluded while queued must not execute.
        if ($run->source === 'scheduled' && (! $current['enabled']
            || ! $current['schedules'][$run->operation]['enabled']
            || in_array((int) $device->id, $current['schedules'][$run->operation]['exclude'], true))) {
            $this->finish($run, $config, 'skipped', 'Jadwal dinonaktifkan atau perangkat dikecualikan.');
            return;
        }
        if ($run->source === 'legacy' && $current['enabled'] && $current['schedules']['reboot']['enabled']) {
            $this->finish($run, $config, 'skipped', 'Jadwal reboot legacy telah diganti.');
            return;
        }
        if ($item->status === 'queued' && $item->available_at && now()->gt(\Illuminate\Support\Carbon::parse($item->available_at)->addHour())) {
            $this->finish($run, $config, 'failed', 'Antrean kedaluwarsa; periksa worker fingerprint.');
            return;
        }
        $waiting = $item->status === 'waiting';
        if ($waiting && now()->gte(\Illuminate\Support\Carbon::parse($item->deadline_at))) {
            $this->finish($run, $config, 'timeout', 'Mesin belum siap setelah reboot.');
            return;
        }
        $lock = Cache::lock('fingerprint-device-'.$device->id, 210);
        if (! $lock->get()) {
            if ($waiting) {
                $this->reschedule($config['probe_interval'], 'waiting');
            } else {
                $this->finish($run, $config, 'failed', 'Perangkat sedang digunakan operasi lain.');
            }
            return;
        }
        try {
            // Claim after lock, including replay protection against duplicate deliveries.
            if (DB::table('fingerprint_fleet_items')->where('id', $this->itemId)->where('status', $item->status)->where('generation', $this->generation)
                ->update(['status' => 'running', 'updated_at' => now()]) !== 1) {
                return;
            }
            if ($waiting) {
                if ($actor && ! FingerprintManagement::canSetClock($device, $actor)) {
                    throw new RuntimeException('Hak sinkronisasi waktu tidak berlaku.');
                }
                try {
                    $drift = $service->readClockDrift($device);
                    $this->snapshot($device, ['protocol_ok' => true, 'protocol_checked_at' => now(), 'time_drift_seconds' => $drift, 'clock_checked_at' => now()]);
                } catch (Throwable $e) {
                    $this->snapshot($device, ['protocol_ok' => false, 'protocol_checked_at' => now()]);
                    if (now()->gte(\Illuminate\Support\Carbon::parse($item->deadline_at))) {
                        $this->finish($run, $config, 'timeout', 'Mesin tidak merespons pembacaan waktu.');
                    } else {
                        $this->reschedule($config['probe_interval'], 'running', ['message' => 'Menunggu layanan fingerprint siap.']);
                    }
                    return;
                }
                if (now()->gte(\Illuminate\Support\Carbon::parse($item->deadline_at))) {
                    $this->finish($run, $config, 'timeout', 'Batas waktu tunggu telah terlampaui.');
                    return;
                }
                $this->update(['status' => 'syncing', 'drift_before' => $drift]);
                $this->verifyClock($device, $service, $config);
                $this->finish($run, $config, 'success', 'Layanan siap; waktu mesin terverifikasi (bukan bukti reboot fisik).');
                return;
            }
            switch ($run->operation) {
                case 'reboot':
                    // Do not retry a write if an acknowledgement is lost.
                    if ($config['post_reboot'] && $actor && ! FingerprintManagement::canSetClock($device, $actor)) {
                        throw new RuntimeException('Hak sinkronisasi waktu tidak berlaku.');
                    }
                    $service->restart($device);
                    if (in_array($run->source, ['scheduled', 'legacy'], true)) {
                        $device->forceFill(['last_auto_reboot_at' => now()])->saveQuietly();
                    }
                    if ($config['post_reboot']) {
                        $this->reschedule($config['initial_delay'], 'running', ['deadline_at' => now()->addSeconds($config['max_wait']),
                            'message' => 'Perintah dikirim; menunggu layanan fingerprint siap.']);
                    } else {
                        $this->finish($run, $config, 'sent', 'Perintah reboot dikirim; pemulihan belum diverifikasi.');
                    }
                    return;
                case 'clock':
                    $this->verifyClock($device, $service, $config);
                    break;
                case 'drift':
                case 'connection':
                    $drift = $service->readClockDrift($device);
                    $this->snapshot($device, ['protocol_ok' => true, 'protocol_checked_at' => now(), 'time_drift_seconds' => $drift, 'clock_checked_at' => now()]);
                    $this->update(['drift_after' => $drift]);
                    break;
                default:
                    $count = (new SyncFingerprintDevice($device->id, $actor?->id ?? 0, $run->operation))->perform($device, $service);
                    $this->update(['records' => $count]);
            }
            $this->finish($run, $config, 'success', 'Operasi selesai.');
        } catch (Throwable $e) {
            if (in_array($run->operation, ['connection', 'drift'], true)) {
                $this->snapshot($device, ['protocol_ok' => false, 'protocol_checked_at' => now()]);
            }
            $status = $run->operation === 'reboot' && ! $waiting ? 'uncertain' : 'failed';
            $this->finish($run, $config, $status, mb_substr($e->getMessage(), 0, 300));
        } finally {
            $lock->release();
        }
    }

    private function verifyClock(Device $device, FingerprintService $service, array $config): void
    {
        $result = $service->syncClockVerified($device);
        $this->update(['drift_before' => $result['before'], 'drift_after' => $result['after']]);
        $this->snapshot($device, ['protocol_ok' => true, 'protocol_checked_at' => now(), 'time_drift_seconds' => $result['after'], 'clock_checked_at' => now()]);
        if (abs($result['after']) > $config['tolerance']) {
            throw new RuntimeException('Selisih waktu setelah sinkronisasi melampaui toleransi.');
        }
    }

    private function snapshot(Device $device, array $fields): void
    {
        DB::table('fingerprint_device_snapshots')->upsert([array_merge([
            'device_id' => $device->id, 'created_at' => now(), 'updated_at' => now(),
        ], $fields)], ['device_id'], [...array_keys($fields), 'updated_at']);
    }

    private function reschedule(int $seconds, string $expected, array $fields = []): void
    {
        DB::transaction(function () use ($seconds, $expected, $fields): void {
            $available = now()->addSeconds($seconds);
            $next = $this->generation + 1;
            $updated = DB::table('fingerprint_fleet_items')->where('id', $this->itemId)
                ->where('generation', $this->generation)->where('status', $expected)
                ->update(array_merge($fields, ['status' => 'waiting', 'generation' => $next,
                    'available_at' => $available, 'updated_at' => now()]));
            if ($updated === 1) {
                FingerprintFleetService::dispatchItem($this->itemId, $next, $available);
            }
        });
    }

    private function update(array $fields): void
    {
        DB::table('fingerprint_fleet_items')->where('id', $this->itemId)->where('generation', $this->generation)
            ->update(array_merge($fields, ['updated_at' => now()]));
    }

    private function finish(object $run, array $config, string $status, string $message): void
    {
        $this->update(['status' => $status, 'message' => $message]);
        if (! $config['notify'] || ! in_array($status, ['failed', 'timeout', 'uncertain'], true)) {
            return;
        }
        try {
            $recipients = $run->requested_by ? User::whereKey($run->requested_by)->get() : User::role('super_admin')->get();
            foreach ($recipients as $recipient) {
                if ($recipient->is_active !== false) {
                    Notification::make()->title('Operasi fingerprint bermasalah')->body('Run #'.$run->id.' / perangkat #'.$this->itemId.': '.$status)->danger()->sendToDatabase($recipient);
                }
            }
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Notifikasi fingerprint gagal.', ['item_id' => $this->itemId]);
        }
    }

    public function failed(Throwable $exception): void
    {
        $item = DB::table('fingerprint_fleet_items')->find($this->itemId);
        if (! $item || (int) $item->generation !== $this->generation || ! in_array($item->status, FingerprintFleetService::ACTIVE, true)) {
            return;
        }
        $run = DB::table('fingerprint_fleet_runs')->find($item->run_id);
        if ($run) {
            $this->finish($run, FingerprintFleetService::normalize(json_decode($run->configuration, true) ?: []),
                $run->operation === 'reboot' ? 'uncertain' : 'failed', 'Worker gagal atau timeout; periksa riwayat.');
        }
    }
}
