<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\AaaBackendConnections;
use App\Filament\Pages\FingerprintCenter;
use App\Models\AaaBackend;
use App\Services\FingerprintFleetService;
use App\Support\FingerprintHealth;
use App\Support\OperationalStatus;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OperationalReadiness extends StatsOverviewWidget
{
    protected static ?string $pollingInterval = '60s';

    protected ?string $heading = 'Kesiapan sistem';

    protected ?string $description = 'Khusus administrator: bukti aktivitas terakhir, bukan pemeriksaan proses server secara langsung.';

    public static function canView(): bool
    {
        return FingerprintFleetService::isAdmin(auth()->user());
    }

    protected function getStats(): array
    {
        abort_unless(static::canView(), 403);

        $scheduler = OperationalStatus::schedulerObservation();
        $stats = [
            Stat::make('Scheduler', $scheduler['label'])
                ->description($scheduler['description'])
                ->color($scheduler['color'])
                ->icon('heroicon-o-clock'),
        ];

        $worker = OperationalStatus::monitoringWorkerObservation();
        $ping = OperationalStatus::latestPingObservation();
        $stats[] = Stat::make('Worker monitoring', $worker['label'])
            ->description($worker['description'])->color($worker['color'])->icon('heroicon-o-queue-list');
        $stats[] = Stat::make('Ping terakhir', $ping['label'])
            ->description($ping['description'])->color($ping['color'])->icon('heroicon-o-signal');

        $queues = [];
        if (config('queue.default') === 'database') {
            $queues['database'] = ['default', 'monitoring'];
            if (config('network_quality.enabled', false)) {
                $queues['database'][] = 'network-quality';
            }
        }
        $queues['fingerprint'] = ['fingerprint'];
        if (config('aaa.enabled', false)) {
            $queues['aaa'] = ['aaa'];
        }
        $observable = [];
        foreach ($queues as $connection => $names) {
            $config = config("queue.connections.{$connection}", []);
            if (($config['driver'] ?? null) === 'database'
                && ($config['table'] ?? null) === 'jobs'
                && ($config['connection'] ?? config('database.default')) === DB::connection()->getName()) {
                $observable = array_merge($observable, $names);
            }
        }
        $waiting = $observable !== [] && Schema::hasTable('jobs')
            ? DB::table('jobs')->whereIn('queue', $observable)->whereNull('reserved_at')
                ->where('available_at', '<=', now()->subMinutes(5)->timestamp)->count()
            : null;
        $stats[] = Stat::make('Antrean DB menunggu > 5 menit', $waiting === null ? 'Tidak terukur' : number_format($waiting))
            ->description('Job siap yang belum diambil; antrean kosong tidak membuktikan worker aktif.')
            ->color($waiting > 0 ? 'warning' : 'gray')
            ->icon('heroicon-o-queue-list');

        if (AaaBackendConnections::canAccess()) {
            $backends = AaaBackend::query()->where('enabled', true)->get(['id', 'last_status', 'last_success_at']);
            $attention = $backends->filter(fn (AaaBackend $backend): bool => $backend->last_status !== 'success'
                || ! $backend->last_success_at || $backend->last_success_at->lt(now()->subMinutes((int) config('aaa.snapshot_max_age_minutes'))))->count();
            $stats[] = Stat::make('AAA perlu refresh', $backends->isEmpty() ? 'Belum ada backend aktif' : number_format($attention))
                ->description($backends->count().' backend aktif; snapshot terbaru maksimal '.config('aaa.snapshot_max_age_minutes').' menit')
                ->color($attention > 0 ? 'warning' : 'gray')
                ->url(AaaBackendConnections::getUrl())
                ->icon('heroicon-o-server');
        } else {
            $stats[] = Stat::make('AAA', 'Nonaktif')->description('Modul belum diaktifkan')->color('gray');
        }

        if (FingerprintCenter::canAccess()) {
            $settings = FingerprintFleetService::settings();
            $freshness = FingerprintHealth::freshnessMinutes($settings);
            $devices = FingerprintFleetService::devices()->with('fingerprintSnapshot')->get(['id']);
            $attention = $devices->filter(fn ($device): bool =>
                FingerprintHealth::status($device->fingerprintSnapshot, $freshness) !== 'online'
                || FingerprintHealth::clockStatus($device->fingerprintSnapshot, $freshness) !== 'ready')->count();
            $stats[] = Stat::make('Fingerprint perlu diperiksa', $devices->isEmpty() ? 'Belum ada mesin' : number_format($attention))
                ->description($settings['enabled'] ? 'Jadwal fleet aktif; periksa respons dan jam' : 'Jadwal fleet nonaktif; reboot opt-in lama tetap berlaku')
                ->color($attention > 0 ? 'warning' : 'gray')
                ->url(FingerprintCenter::getUrl())
                ->icon('heroicon-o-finger-print');
        }

        return $stats;
    }
}
