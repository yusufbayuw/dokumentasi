<?php

namespace App\Jobs;

use App\Models\Device;
use App\Models\User;
use App\Services\FingerprintFleetService;
use App\Services\FingerprintService;
use App\Support\FingerprintManagement;
use App\Support\FingerprintProtocolException;
use App\Support\ServerClockUntrusted;
use App\Support\FingerprintQueue;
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
        // The real database queue honors its delay. A stale/premature delivery must
        // not bypass the initial boot delay or the staggered release time.
        if ($item->available_at && now()->lt(\Illuminate\Support\Carbon::parse($item->available_at))) {
            return;
        }
        $run = DB::table('fingerprint_fleet_runs')->find($item->run_id);
        if (! $run) {
            return;
        }
        $config = FingerprintFleetService::normalize(json_decode($run->configuration, true) ?: []);
        $waiting = $item->status === 'waiting';
        $device = Device::with(['type', 'ip', 'managementInterface.ipAddress', 'fingerprintConnectionProfile'])->find($item->device_id);
        $actor = $run->requested_by ? User::find($run->requested_by) : null;
        if (! $device || ! FingerprintFleetService::allowed($device, $actor, $run->operation, $run->source)) {
            $this->finish($run, $config, 'failed', $waiting
                ? 'Reboot sudah dikirim; hak akses atau perangkat berubah, sinkronisasi dibatalkan.'
                : 'Perangkat atau hak akses tidak berlaku.');
            return;
        }
        if (! FingerprintFleetService::targetStillMatches($device, $item->target_ip, (int) $item->target_port, $item->target_config_revision)) {
            $this->finish($run, $config, 'failed', $waiting
                ? 'Reboot sudah dikirim; endpoint/kredensial berubah atau duplikat, sinkronisasi dibatalkan.'
                : 'Endpoint/kredensial berubah atau duplikat; perintah tidak dikirim.');
            return;
        }
        $current = FingerprintFleetService::settings();
        // A setting disabled or device excluded while queued must not execute.
        // If reboot was already sent, retain that fact and its cooldown.
        if ($run->source === 'scheduled' && (! $current['enabled']
            || ! $current['schedules'][$run->operation]['enabled']
            || in_array((int) $device->id, $current['schedules'][$run->operation]['exclude'], true))) {
            $this->finish($run, $config, $waiting ? 'sent' : 'skipped', $waiting
                ? 'Reboot sudah dikirim; jadwal dinonaktifkan atau perangkat dikecualikan.'
                : 'Jadwal dinonaktifkan atau perangkat dikecualikan.');
            return;
        }
        if ($run->operation === 'clock' && $run->source === 'scheduled'
            && str_starts_with((string) $run->schedule_key, 'clock-recovery:')
            && ! FingerprintFleetService::clockRecoveryEnabled($current, (int) $device->id, now(config('app.timezone')))) {
            $this->finish($run, $config, 'skipped', 'Koreksi setelah koneksi pulih dinonaktifkan atau di luar hari yang dipilih.');
            return;
        }
        if ($run->source === 'legacy' && $current['enabled'] && $current['schedules']['reboot']['enabled']) {
            $this->finish($run, $config, $waiting ? 'sent' : 'skipped', $waiting
                ? 'Reboot sudah dikirim; jadwal legacy telah diganti.'
                : 'Jadwal reboot legacy telah diganti.');
            return;
        }
        if ($item->status === 'queued' && $item->available_at && now()->gt(\Illuminate\Support\Carbon::parse($item->available_at)->addHour())) {
            $this->finish($run, $config, 'failed', 'Antrean kedaluwarsa; periksa worker fingerprint.');
            return;
        }
        if ($waiting && in_array($run->source, ['legacy', 'scheduled'], true)
            && (! $current['enabled'] || ! $current['post_reboot'])) {
            $this->finish($run, $config, 'sent', 'Reboot sudah dikirim; post-reboot dinonaktifkan.');
            return;
        }
        if ($waiting && now()->gte(\Illuminate\Support\Carbon::parse($item->deadline_at))) {
            $this->finish($run, $config, 'timeout', 'Mesin belum siap setelah reboot.');
            return;
        }
        $lock = Cache::lock('fingerprint-device-'.$device->id, 210);
        if (! $lock->get()) {
            if ($waiting) {
                try {
                    $this->reschedule($config['probe_interval'], 'waiting');
                } catch (Throwable $e) {
                    $this->finish($run, $config, 'failed', 'Penjadwalan pengecekan ulang gagal.');
                }
            } else {
                $this->finish($run, $config, 'failed', 'Perangkat sedang digunakan operasi lain.');
            }
            return;
        }
        try {
            // Re-resolve profile under the same per-device lock used by the
            // settings editor. Queued jobs cannot follow new ports/keys.
            $device = Device::with(['type', 'ip', 'managementInterface.ipAddress', 'fingerprintConnectionProfile'])->find($item->device_id);
            if (! $device || ! FingerprintFleetService::allowed($device, $actor, $run->operation, $run->source)
                || ! FingerprintFleetService::targetStillMatches($device, $item->target_ip, (int) $item->target_port, $item->target_config_revision)) {
                $this->finish($run, $config, 'failed', $waiting
                    ? 'Reboot sudah dikirim; konfigurasi berubah, sinkronisasi dibatalkan.'
                    : 'Konfigurasi berubah; perintah tidak dikirim.');
                return;
            }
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
                    $this->snapshot($device, $this->clockReadyFields($drift));
                } catch (Throwable $e) {
                    $this->recordProbeFailure($device, $e, true);
                    if (now()->gte(\Illuminate\Support\Carbon::parse($item->deadline_at))) {
                        $this->finish($run, $config, 'timeout', 'Mesin belum siap membaca waktu. '.mb_substr($e->getMessage(), 0, 240));
                    } else {
                        $this->reschedule($config['probe_interval'], 'running', ['message' => 'Menunggu layanan fingerprint siap. '.mb_substr($e->getMessage(), 0, 240)]);
                    }
                    return;
                }
                if (now()->gte(\Illuminate\Support\Carbon::parse($item->deadline_at))) {
                    $this->finish($run, $config, 'timeout', 'Batas waktu tunggu telah terlampaui.');
                    return;
                }
                $this->update(['status' => 'syncing', 'drift_before' => $drift]);
                $corrected = $this->verifyClock($device, $service, $config, \Illuminate\Support\Carbon::parse($item->deadline_at));
                $this->finish($run, $config, 'success', 'Layanan siap; '.$this->clockResultMessage($corrected).' (bukan bukti reboot fisik).');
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
                    $corrected = $this->verifyClock($device, $service, $config);
                    $this->finish($run, $config, 'success', $this->clockResultMessage($corrected));
                    return;
                case 'connection':
                    $previous = DB::table('fingerprint_device_snapshots')->where('device_id', $device->id)->value('protocol_state');
                    $service->checkConnection($device);
                    $this->snapshot($device, $this->connectionReadyFields());
                    $this->finish($run, $config, 'success', 'Koneksi UDP dan sesi diotorisasi; jam belum diperiksa oleh operasi ini.');
                    // Old unknown status is not evidence of recovery. Explicit
                    // transport/auth/protocol failures can trigger a fresh check.
                    if ($run->source !== 'individual' && in_array($previous, ['no_response', 'unauthorized', 'rejected'], true)) {
                        app(FingerprintFleetService::class)->requestClockRecovery((int) $device->id, $this->itemId);
                    }
                    return;
                case 'drift':
                    $drift = $service->readClockDrift($device);
                    $this->snapshot($device, $this->clockReadyFields($drift));
                    $this->update(['drift_after' => $drift]);
                    break;
                default:
                    $count = (new SyncFingerprintDevice($device->id, $actor?->id ?? 0, $run->operation))->perform($device, $service);
                    $this->update(['records' => $count]);
            }
            $this->finish($run, $config, 'success', 'Operasi selesai.');
        } catch (Throwable $e) {
            // An unhealthy server reference is not a device/network failure.
            if ($e instanceof ServerClockUntrusted) {
                $this->snapshot($device, ['clock_ready' => null, 'clock_probe_at' => now(), 'clock_error' => $e->getMessage()]);
            } elseif ($e instanceof FingerprintProtocolException || in_array($run->operation, ['connection', 'drift', 'clock'], true) || $waiting) {
                if ($e instanceof FingerprintProtocolException || in_array($run->operation, ['connection', 'drift'], true)) {
                    $this->recordProbeFailure($device, $e, in_array($run->operation, ['clock', 'drift'], true) || $waiting);
                }
            }
            $status = $run->operation === 'reboot' && ! $waiting ? 'uncertain' : 'failed';
            $this->finish($run, $config, $status, mb_substr($e->getMessage(), 0, 300));
        } finally {
            $lock->release();
        }
    }

    private function verifyClock(Device $device, FingerprintService $service, array $config, ?\DateTimeInterface $deadline = null): bool
    {
        $result = $service->syncClockVerified($device, $deadline, $config['tolerance']);
        $corrected = $result['corrected'];
        $this->update(['drift_before' => $result['before'], 'drift_after' => $result['after'], 'records' => $corrected ? 1 : 0]);
        $this->snapshot($device, $this->clockReadyFields($result['after']));
        if (abs($result['after']) > $config['tolerance']) {
            throw new RuntimeException('Selisih waktu setelah sinkronisasi melampaui toleransi: '.$result['after'].' detik. Tidak ada penulisan ulang otomatis.');
        }
        return $corrected;
    }

    private function clockResultMessage(bool $corrected): string
    {
        return $corrected ? 'Jam dikoreksi dan hasil pembacaan ulang terverifikasi.'
            : 'Jam sudah sesuai toleransi; tidak ada penulisan waktu.';
    }

    private function connectionReadyFields(): array
    {
        return ['protocol_ok' => true, 'protocol_state' => 'authorized',
            'protocol_message' => 'Koneksi UDP dan sesi diotorisasi.', 'protocol_checked_at' => now()];
    }

    private function clockReadyFields(int $drift): array
    {
        return $this->connectionReadyFields() + [
            'time_drift_seconds' => $drift, 'clock_checked_at' => now(),
            'clock_ready' => true, 'clock_probe_at' => now(), 'clock_error' => null,
        ];
    }

    private function recordProbeFailure(Device $device, Throwable $e, bool $clock): void
    {
        $message = $e instanceof FingerprintProtocolException ? $e->getMessage() : 'Pemeriksaan gagal; lihat riwayat operasi.';
        if ($e instanceof FingerprintProtocolException && in_array($e->phase, ['GET_TIME', 'SET_TIME'], true)) {
            // A clock failure is not a failed handshake. Retain the last
            // successful drift measurement, but mark the latest probe failed.
            $fields = $this->connectionReadyFields();
        } else {
            $fields = ['protocol_ok' => false, 'protocol_state' => $e instanceof FingerprintProtocolException ? $e->reason : 'local_error',
                'protocol_message' => $message, 'protocol_checked_at' => now()];
        }
        if ($clock) {
            $fields += ['clock_ready' => false, 'clock_probe_at' => now(), 'clock_error' => $message];
        }
        $this->snapshot($device, $fields);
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
        $updated = DB::table('fingerprint_fleet_items')->where('id', $this->itemId)
            ->where('generation', $this->generation)->whereIn('status', FingerprintFleetService::ACTIVE)
            ->update(['status' => $status, 'message' => $message, 'updated_at' => now()]);
        if ($updated === 1) {
            FingerprintFleetService::notifyFailure($run, $config, $this->itemId, $status);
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
