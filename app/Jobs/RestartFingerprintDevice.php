<?php

namespace App\Jobs;

use App\Models\Device;
use App\Support\FingerprintQueue;
use App\Services\ActivityLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RestartFingerprintDevice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 20;
    public bool $failOnTimeout = true;

    public function __construct(
        public int $deviceId,
        public ?int $requestedBy = null,
        public string $source = 'scheduled',
    ) {
        $this->onConnection(FingerprintQueue::CONNECTION)
            ->onQueue(FingerprintQueue::NAME);
    }

    /**
     * Compatibility for pre-deployment queue payloads only.
     * New UI and scheduler use FingerprintFleetService. Never repeat an
     * old job whose earlier delivery might already have sent a reboot.
     */
    public function handle(): void
    {
        if ($this->attempts() > 1) {
            throw new \RuntimeException('Reboot lama tidak boleh diulang tanpa verifikasi.');
        }
        $device = Device::with(['type', 'ip', 'managementInterface.ipAddress'])->find($this->deviceId);
        if (! $device || ! \App\Support\FingerprintDevice::isSupported($device)) {
            return;
        }
        if (\App\Support\FingerprintDevice::revision($device) !== null) {
            throw new \RuntimeException('Reboot lama tidak memuat revisi konfigurasi koneksi. Jadwalkan ulang setelah verifikasi.');
        }
        $actor = $this->requestedBy ? \App\Models\User::find($this->requestedBy) : null;
        $fleet = app(\App\Services\FingerprintFleetService::class);
        if ($this->source === 'scheduled') {
            if ($this->requestedBy !== null || ! $device->auto_reboot_enabled) {
                return;
            }
            $fleet->start('reboot', null, 'legacy', [$device->id], false,
                'legacy-queue:'.$device->id.':'.now(config('app.timezone'))->format('Ymd'));
        } else {
            if (! $actor || ! \App\Services\FingerprintFleetService::allowed($device, $actor, 'reboot', 'individual')
                || ($this->source === 'bulk' && ! \App\Services\FingerprintFleetService::isAdmin($actor))) {
                throw new \RuntimeException('Hak reboot lama tidak berlaku.');
            }
            $fleet->start('reboot', $actor, 'individual', [$device->id], false);
        }
    }

    public function failed(Throwable $exception): void
    {
        $device = Device::query()->find($this->deviceId);

        if (! $device) {
            return;
        }

        app(ActivityLogger::class)->log(
            'device.reboot_failed',
            $device,
            [],
            ['source' => $this->source],
            'Reboot fingerprint gagal setelah seluruh retry: ' . $exception->getMessage(),
            $this->requestedBy,
        );
    }

    public function backoff(): array
    {
        return [30, 120];
    }
}
