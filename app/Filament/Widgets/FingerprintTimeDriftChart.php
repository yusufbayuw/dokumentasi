<?php

namespace App\Filament\Widgets;

use App\Services\FingerprintFleetService;
use App\Support\FingerprintHealth;
use Filament\Widgets\ChartWidget;

class FingerprintTimeDriftChart extends ChartWidget
{
    protected static bool $isDiscovered = false;
    protected static ?string $heading = 'Selisih waktu fingerprint terhadap server (detik)';
    protected static ?string $maxHeight = '240px';
    protected static ?string $pollingInterval = '30s';

    public static function canView(): bool
    {
        return FingerprintFleetService::isAdmin(auth()->user());
    }

    protected function getData(): array
    {
        abort_unless(static::canView(), 403);
        $freshness = FingerprintHealth::freshnessMinutes(FingerprintFleetService::settings());
        $devices = FingerprintFleetService::devices()->with('fingerprintSnapshot')->get()
            ->filter(fn ($d) => FingerprintHealth::clockStatus($d->fingerprintSnapshot, $freshness) === 'ready'
                && $d->fingerprintSnapshot?->clock_checked_at?->gte(now()->subMinutes($freshness))
                && $d->fingerprintSnapshot->time_drift_seconds !== null)
            ->sortByDesc(fn ($d) => abs($d->fingerprintSnapshot->time_drift_seconds))->take(20)->values();
        return [
            'datasets' => [['label' => 'Time Drift (s)', 'data' => $devices->map(fn ($d) => $d->fingerprintSnapshot->time_drift_seconds)->all()]],
            'labels' => $devices->pluck('nama')->all(),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
