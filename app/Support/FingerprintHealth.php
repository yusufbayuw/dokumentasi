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
        return $snapshot->protocol_ok ? 'online' : 'offline';
    }
}
