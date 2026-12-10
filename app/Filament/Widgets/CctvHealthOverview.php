<?php

namespace App\Filament\Widgets;

use App\Support\CctvDevice;
use App\Support\CctvHealth;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class CctvHealthOverview extends StatsOverviewWidget
{
    protected static bool $isDiscovered = false;
    protected static bool $isLazy = false;
    protected static ?string $pollingInterval = '30s';

    public static function canView(): bool
    {
        return CctvDevice::canAccess(auth()->user());
    }

    protected function getStats(): array
    {
        abort_unless(static::canView(),403);
        $s = CctvHealth::snapshot();
        $p = $s['ping'];
        $i = $s['isapi'];
        return [
            Stat::make('Total CCTV',$s['total'])->description('Inventaris perangkat'),
            Stat::make('Ping online',$p->get('online',0))->description($p->get('offline',0).' offline; '.($p->get('stale',0)+$p->get('unknown',0)+$p->get('disabled',0)).' data lama/belum diketahui/nonaktif')->color('success'),
            Stat::make('ISAPI terhubung',$i->get('connected',0))->description(count($s['issues']['isapi']).' kegagalan terakhir; '.$i->get('disabled',0).' belum aktif; '.($i->get('stale',0)+$i->get('unknown',0)).' perlu diperiksa')->color(count($s['issues']['isapi']) ? 'warning' : 'success'),
            Stat::make('Live View terkonfigurasi',$s['live'])->description('Bukan bukti video sedang tersedia'),
            Stat::make('Selisih waktu > '.config('cmdb.cctv.clock_tolerance_seconds',30).' s',$s['drift'])->description('Hanya pengukuran waktu yang valid')->color($s['drift'] ? 'warning' : 'gray'),
            Stat::make('NVR bermasalah',$s['nvr_issues'])->description('Dari '.$s['nvr_total'].' NVR/DVR; lihat NVR Health')->color($s['nvr_issues']?'warning':'gray'),
            Stat::make('Cek ISAPI otomatis',config('cmdb.cctv.health_enabled') ? 'Aktif' : 'Nonaktif')
                ->description('Interval '.config('cmdb.cctv.health_interval_minutes',120).' menit; maks. '.config('cmdb.cctv.health_max_per_cycle',5).'/menit'),
        ];
    }
}
