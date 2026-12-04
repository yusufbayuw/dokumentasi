<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use App\Support\FingerprintDevice;
use RuntimeException;

class FingerprintBulkRebootService
{
    // Release reboot jobs two seconds apart into the isolated fingerprint queue.
    // Actual command timing depends on the worker and machine response.
    public const SPACING_SECONDS = 2;

    public static function canRequest(?User $user): bool
    {
        return $user !== null && $user->hasRole('super_admin');
    }

    public static function isEligible(Device $device): bool
    {
        if (! FingerprintDevice::isSupported($device)) {
            return false;
        }

        try {
            FingerprintDevice::address($device);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public static function delaySeconds(int $position): int
    {
        return max(0, $position) * self::SPACING_SECONDS;
    }

    /**
     * A snapshot for the confirmation modal. This deliberately ignores
     * current table tabs/filters: Reboot All means all fingerprint devices.
     *
     * @return array{total:int,eligible:int,skipped:int,ids:array<int,int>}
     */
    public function plan(): array
    {
        $ids = [];
        $total = 0;
        $skipped = 0;

        Device::query()
            ->with(['type', 'ip', 'managementInterface.ipAddress'])
            ->chunkById(150, function ($devices) use (&$ids, &$total, &$skipped): void {
                foreach ($devices as $device) {
                    if (! FingerprintDevice::isSupported($device)) {
                        continue;
                    }

                    $total++;

                    if (! self::isEligible($device)) {
                        $skipped++;

                        continue;
                    }

                    $ids[] = (int) $device->getKey();
                }
            });

        return [
            'total' => $total,
            'eligible' => count($ids),
            'skipped' => $skipped,
            'ids' => $ids,
        ];
    }

    /**
     * Schedule manual reboot jobs. No machine commands run in this request.
     * A cooldown prevents accidentally scheduling overlapping full-fleet runs.
     *
     * @return array{total:int,queued:int,skipped:int,last_delay_seconds:int}
     */
    public function enqueue(User $actor): array
    {
        abort_unless(self::canRequest($actor), 403);
        $result = app(FingerprintFleetService::class)->start('reboot', $actor);
        return $result + [
            'total' => $result['queued'] + $result['skipped'],
            'last_delay_seconds' => self::delaySeconds($result['queued'] - 1),
        ];
    }
}
