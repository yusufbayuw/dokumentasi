<?php

namespace App\Filament\Widgets;

use App\Models\Device;
use App\Models\DeviceMaintenance;
use App\Filament\Pages\DataQuality;
use App\Filament\Pages\NetworkQuality;
use App\Filament\Resources\DeviceResource;
use App\Filament\Resources\NetworkIncidentResource;
use App\Models\NetworkIncident;
use App\Services\NetworkQualitySnapshot;
use App\Services\DeviceHealthService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class InfrastructureOverview extends BaseWidget
{
    protected static ?int $sort = -10;

    protected static ?string $pollingInterval = '60s';

    protected ?string $heading = 'Perlu perhatian';

    protected ?string $description = 'Ringkasan data terakhir. Data yang belum diukur atau sudah lama bukan berarti perangkat sehat.';

    public static function canView(): bool
    {
        return auth()->user() !== null && auth()->user()->is_active !== false && DeviceResource::canViewAny();
    }

    protected function getStats(): array
    {
        abort_unless(static::canView(), 403);

        $devices = Device::query()
            ->with([
                'managementInterface' => fn ($query) => $query->select([
                    'device_interfaces.id',
                    'device_interfaces.device_id',
                    'device_interfaces.ip_address_id',
                    'device_interfaces.is_management',
                ]),
            ])
            ->get([
                'id',
                'ip_address_id',
                'monitoring_enabled',
                'monitoring_status',
                'last_checked_at',
                'criticality',
            ]);

        $health = app(DeviceHealthService::class);

        $total = $devices->count();
        $monitored = $devices->where('monitoring_enabled', true)->count();
        $online = $devices->filter(fn (Device $device): bool => $health->status($device) === 'online')->count();
        $offline = $devices->filter(fn (Device $device): bool => $health->status($device) === 'offline')->count();
        $stale = $devices->filter(fn (Device $device): bool => $health->status($device) === 'stale')->count();
        $unknown = $devices->filter(fn (Device $device): bool => $health->status($device) === 'unknown')->count();
        $withoutIp = $devices->filter(fn (Device $device): bool => ! $device->ip_address_id
            && ! $device->managementInterface?->ip_address_id)
            ->count();
        $criticalOffline = $devices
            ->where('criticality', 'critical')
            ->filter(fn (Device $device): bool => $health->status($device) === 'offline')
            ->count();

        $warrantyExpiring = Device::query()
            ->whereNotNull('warranty_until')
            ->whereBetween('warranty_until', [today(), today()->addDays(90)])
            ->count();

        $maintenanceOverdue = DeviceMaintenance::query()
            ->whereNotNull('next_due_at')
            ->where('next_due_at', '<', now())
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->count();

        $observed = $online + $offline;
        $stats = [
            Stat::make('Perangkat tidak terjangkau', number_format($offline))
                ->description($observed ? "{$criticalOffline} perangkat kritis; buka daftar perangkat" : 'Belum ada hasil monitoring terbaru')
                ->color($offline > 0 ? 'danger' : ($observed > 0 ? 'success' : 'gray'))
                ->url(DeviceResource::getUrl('index'))
                ->icon('heroicon-o-exclamation-triangle'),
            Stat::make('Monitoring perlu diperiksa', number_format($stale + $unknown))
                ->description("{$stale} data lama, {$unknown} belum diketahui")
                ->color($stale + $unknown > 0 ? 'warning' : ($monitored > 0 ? 'success' : 'gray'))
                ->url(DeviceResource::getUrl('index'))
                ->icon('heroicon-o-clock'),
        ];

        if (NetworkIncidentResource::canViewAny()) {
            $incidents = NetworkIncident::query()->whereIn('status', ['open', 'acknowledged'])->count();
            $stats[] = Stat::make('Insiden belum selesai', number_format($incidents))
                ->description('Buka insiden untuk melihat prioritas dan riwayat')
                ->color($incidents > 0 ? 'warning' : 'gray')
                ->url(NetworkIncidentResource::getUrl('index'))
                ->icon('heroicon-o-bolt');
        }

        if (NetworkQuality::canAccess()) {
            $quality = NetworkQualitySnapshot::query()
                ->selectRaw('quality, COUNT(*) AS total')->groupBy('quality')->pluck('total', 'quality');
            $issues = (int) $quality->get('bad', 0) + (int) $quality->get('degraded', 0);
            $unknownQuality = (int) $quality->get('unknown', 0);
            $stats[] = Stat::make('Kualitas jaringan menurun', $quality->isEmpty() ? 'Belum diukur' : number_format($issues))
                ->description($quality->isEmpty() ? 'Tidak ada sampel terbaru' : "{$unknownQuality} belum diketahui; buka rincian kualitas")
                ->color($issues > 0 ? 'warning' : 'gray')
                ->url(NetworkQuality::getUrl())
                ->icon('heroicon-o-signal');
        }

        $stats[] = Stat::make('Maintenance terlewat', number_format($maintenanceOverdue))
            ->description("{$warrantyExpiring} garansi berakhir dalam 90 hari")
            ->color($maintenanceOverdue + $warrantyExpiring > 0 ? 'warning' : 'gray')
            ->url(DeviceResource::getUrl('index'))
            ->icon('heroicon-o-wrench-screwdriver');
        $stats[] = Stat::make('Online / monitoring aktif', number_format($online).' / '.number_format($monitored))
            ->description("{$total} perangkat tercatat; {$withoutIp} tanpa IP manajemen")
            ->color('gray')
            ->url(DataQuality::canAccess() ? DataQuality::getUrl() : DeviceResource::getUrl('index'))
            ->icon('heroicon-o-computer-desktop');

        return $stats;
    }
}
