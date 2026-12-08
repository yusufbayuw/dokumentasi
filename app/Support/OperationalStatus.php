<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

final class OperationalStatus
{
    public const SCHEDULER_KEY = 'dokumentasi:operations:scheduler-last-seen';

    public static function recordSchedulerTick(): void
    {
        Cache::put(self::SCHEDULER_KEY, now()->timestamp, now()->addDay());
    }

    public static function schedulerObservation(): array
    {
        try {
            $timestamp = Cache::get(self::SCHEDULER_KEY);
        } catch (\Throwable) {
            return ['label' => 'Tidak terukur', 'color' => 'warning', 'description' => 'Cache scheduler tidak dapat dibaca.'];
        }
        $now = now()->timestamp;
        if (! is_int($timestamp) || $timestamp <= 0 || $timestamp > $now) {
            return ['label' => 'Belum teramati', 'color' => 'gray', 'description' => 'Pastikan scheduler dan cache bersama berjalan.'];
        }

        $last = now()->setTimestamp($timestamp)->format('d/m H:i:s');
        $late = $now - $timestamp > 180;

        return [
            'label' => $late ? 'Terlambat' : 'Teramati',
            'color' => $late ? 'warning' : 'success',
            'description' => "Tick terakhir {$last}; bukan jaminan seluruh job berhasil.",
        ];
    }
}
