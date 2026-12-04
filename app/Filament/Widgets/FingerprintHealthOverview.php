<?php

namespace App\Filament\Widgets;

use App\Services\FingerprintFleetService;
use App\Support\FingerprintHealth;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FingerprintHealthOverview extends StatsOverviewWidget
{
    protected static bool $isDiscovered = false;
    protected static bool $isLazy = false;
    protected static ?string $pollingInterval = '10s';

    public static function canView(): bool
    {
        return FingerprintFleetService::isAdmin(auth()->user());
    }

    protected function getStats(): array
    {
        abort_unless(static::canView(), 403);
        $settings = FingerprintFleetService::settings();
        $freshness = FingerprintHealth::freshnessMinutes($settings);
        $devices = FingerprintFleetService::devices()->with('fingerprintSnapshot')->get();
        $counts = $devices->countBy(fn ($device) => FingerprintHealth::status($device->fingerprintSnapshot, $freshness));
        $drift = $devices->filter(fn ($device) => FingerprintHealth::clockStatus($device->fingerprintSnapshot, $freshness) === 'ready'
            && $device->fingerprintSnapshot?->clock_checked_at?->gte(now()->subMinutes($freshness))
            && abs((int) $device->fingerprintSnapshot?->time_drift_seconds) > $settings['tolerance'])->count();

        return [
            Stat::make('Fingerprint', $devices->count())->icon('heroicon-o-finger-print'),
            Stat::make('Terhubung (UDP)', $counts->get('online', 0))->description("Hasil dalam {$freshness} menit")->color('success'),
            Stat::make('Tidak merespons', $counts->get('offline', 0))->color('danger'),
            Stat::make('Autentikasi / protokol / lokal', $counts->get('unauthorized', 0) + $counts->get('incompatible', 0) + $counts->get('error', 0))->color('warning'),
            Stat::make('Belum diketahui / data lama', $counts->get('unknown', 0) + $counts->get('stale', 0))->color('gray'),
            Stat::make('Time Drift > '.$settings['tolerance'].' s', $drift)->description('Pengukuran terbaru')->color('warning'),
            Stat::make('Reboot opt-in', $devices->where('auto_reboot_enabled', true)->count())->description('Otomasi baru '.($settings['enabled'] ? 'aktif' : 'nonaktif')),
        ];
    }
}
