<?php

namespace App\Support;

use App\Models\FingerprintDeviceSnapshot;

final class FingerprintHealth
{
    public static function freshnessMinutes(array $settings): int
    {
        $schedule = $settings['schedules']['connection'];
        return $settings['enabled'] && $schedule['enabled'] && $schedule['frequency'] === 'interval'
            ? max(30, $schedule['interval'] * 2) : 60;
    }

    public static function status(?FingerprintDeviceSnapshot $snapshot, int $freshness): string
    {
        if (! $snapshot || $snapshot->protocol_ok === null || ! $snapshot->protocol_checked_at) {
            return 'unknown';
        }
        if ($snapshot->protocol_checked_at->lt(now()->subMinutes($freshness))) {
            return 'stale';
        }
        return match ($snapshot->protocol_state) {
            'authorized' => 'online', 'no_response' => 'offline',
            'unauthorized' => 'unauthorized', 'rejected' => 'incompatible',
            'local_error' => 'error',
            // Old "false" combined a protocol rejection and an actual timeout.
            default => $snapshot->protocol_ok ? 'online' : 'unknown',
        };
    }

    public static function clockStatus(?FingerprintDeviceSnapshot $snapshot, int $freshness): string
    {
        if ($snapshot?->clock_probe_at && $snapshot->clock_ready === null && str_starts_with((string) $snapshot->clock_error, 'NTP server: ')) {
            return $snapshot->clock_probe_at->lt(now()->subMinutes($freshness)) ? 'stale' : 'untrusted';
        }
        if (! $snapshot || $snapshot->clock_ready === null || ! $snapshot->clock_probe_at) {
            return 'unknown';
        }
        if ($snapshot->clock_probe_at->lt(now()->subMinutes($freshness))) {
            return 'stale';
        }
        return $snapshot->clock_ready ? 'ready' : 'failed';
    }
}
