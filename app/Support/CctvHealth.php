<?php

namespace App\Support;

use App\Models\Device;
use App\Models\User;
use App\Services\DeviceHealthService;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CctvHealth
{
    public const ISAPI_LABELS = [
        'connected'=>'Terhubung', 'failed'=>'Bermasalah', 'stale'=>'Data lama',
        'unknown'=>'Belum diperiksa', 'disabled'=>'Belum aktif',
    ];

    public static function freshnessMinutes(): int
    {
        return max(30, (int) config('cmdb.cctv.health_interval_minutes', 120) * 2);
    }

    public static function isapi(Device $device): string
    {
        $p = $device->cctvProfile;
        if (! $p?->enabled) {
            return 'disabled';
        }
        if (! $p->checked_at || $p->checked_at->isFuture()) {
            return 'unknown';
        }
        if ($p->checked_at->lt(now()->subMinutes(self::freshnessMinutes()))) {
            return 'stale';
        }
        return $p->state === 'connected' ? 'connected' : 'failed';
    }

    public static function drift(Device $device): ?int
    {
        if (self::isapi($device) !== 'connected') {
            return null;
        }
        $clock = $device->cctvProfile?->summary['clock_observation'] ?? [];
        if (($clock['status'] ?? null) !== 'measured' || ! is_int($clock['seconds'] ?? null)) {
            return null;
        }
        try {
            $time = \Illuminate\Support\Carbon::parse($clock['checked_at'] ?? 'invalid');
            if ($time->isFuture() || $time->lt(now()->subMinutes(self::freshnessMinutes()))) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return $clock['seconds'];
    }

    public static function snapshot(): array
    {
        $devices = CctvDevice::query()->get();
        $ping = $devices->countBy(fn (Device $device) => app(DeviceHealthService::class)->status($device));
        $isapi = $devices->countBy(self::isapi(...));
        $badClock = $devices->filter(function (Device $device): bool {
            $drift = self::drift($device);
            return $drift !== null && abs($drift) > (int) config('cmdb.cctv.clock_tolerance_seconds',30);
        });
        $recorders = CctvDevice::recorderQuery()->get();
        $nvrStorage = $recorders->filter(fn (Device $d)=>CctvRecorderHealth::summary($d)['storage']==='problem');
        $nvrRecording = $recorders->filter(fn (Device $d)=>(CctvRecorderHealth::summary($d)['recording_faults']??0)>0);
        $nvrOffline = $recorders->filter(fn (Device $d)=>app(DeviceHealthService::class)->status($d)==='offline');
        $nvrIsapi = $recorders->filter(fn (Device $d)=>$d->cctvProfile?->enabled && $d->cctvProfile?->checked_at && $d->cctvProfile->state!=='connected');
        return [
            'total'=>$devices->count(),
            'nvr_total'=>$recorders->count(),
            'nvr_issues'=>$nvrStorage->merge($nvrRecording)->merge($nvrOffline)->merge($nvrIsapi)->unique('id')->count(),
            'ping'=>$ping, 'isapi'=>$isapi,
            'live'=>$devices->filter(fn (Device $d) => $d->cctvProfile?->enabled && $d->cctvProfile?->live_enabled)->count(),
            'drift'=>$badClock->count(),
            'issues'=>[
                'offline'=>$devices->filter(fn (Device $d) => app(DeviceHealthService::class)->status($d) === 'offline')->pluck('id')->sort()->values()->all(),
                // Persist a failed ISAPI incident even if the observation ages;
                // only a new successful check or disabled profile clears it.
                'isapi'=>$devices->filter(fn (Device $d) => $d->cctvProfile?->enabled && $d->cctvProfile?->checked_at
                    && $d->cctvProfile->state !== 'connected')->pluck('id')->sort()->values()->all(),
                'clock'=>$badClock->pluck('id')->sort()->values()->all(),
                'nvr_storage'=>$nvrStorage->pluck('id')->sort()->values()->all(),
                'nvr_recording'=>$nvrRecording->pluck('id')->sort()->values()->all(),
                'nvr_offline'=>$nvrOffline->pluck('id')->sort()->values()->all(),
                'nvr_isapi'=>$nvrIsapi->pluck('id')->sort()->values()->all(),
            ],
        ];
    }

    public static function notify(): void
    {
        if (! config('cmdb.cctv.alerts_enabled') || ! Schema::hasTable('notifications')) {
            return;
        }
        try {
            $issues = self::snapshot()['issues'];
            $key = 'cctv:alerts:last-issues';
            if (! array_filter($issues)) {
                Cache::forget($key);
                return;
            }
            $previous = Cache::get($key, []);
            $new = false;
            foreach ($issues as $kind => $ids) {
                $new = $new || array_diff($ids, (array) ($previous[$kind] ?? [])) !== [];
            }
            if (! $new) {
                // Record recoveries so a recurrence can alert again.
                Cache::put($key, $issues, now()->addDays(7));
                return;
            }
            if (! Cache::add('cctv:alerts:cooldown', true, now()->addHour())) {
                return;
            }
            foreach (User::role('super_admin')->get()->filter(fn (User $u) => $u->is_active !== false) as $recipient) {
                Notification::make()->title('CCTV / NVR perlu diperiksa')
                    ->body('Offline: '.count($issues['offline']).' • ISAPI gagal: '.count($issues['isapi']).' • Selisih waktu: '.count($issues['clock']).' • NVR offline/ISAPI gagal: '.count(array_unique([...$issues['nvr_offline'],...$issues['nvr_isapi']])).' • NVR storage: '.count($issues['nvr_storage']).' • NVR rekaman: '.count($issues['nvr_recording']).'. Lihat CCTV Center.')
                    ->warning()->sendToDatabase($recipient);
            }
            Cache::put($key, $issues, now()->addDays(7));
        } catch (Throwable) {
            // Notification delivery must not disrupt the monitoring scheduler.
        }
    }
}
