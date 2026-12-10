<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Queue\Events\JobProcessed;
use App\Jobs\SinglePingIpAddress;

final class OperationalStatus
{
    public const SCHEDULER_KEY = 'dokumentasi:operations:scheduler-last-seen';
    public const MONITORING_WORKER_KEY = 'dokumentasi:operations:monitoring-worker-last-seen';

    public static function recordSchedulerTick(): void
    {
        Cache::put(self::SCHEDULER_KEY, now()->timestamp, now()->addDays(7));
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
    public static function recordMonitoringWorker(JobProcessed $event): void
    {
        // Only asynchronous processing is evidence of a queue worker.
        try {
            if (config('queue.connections.'.$event->connectionName.'.driver') === 'sync'
                || $event->connectionName === 'sync'
                || ($event->job->payload()['displayName'] ?? null) !== SinglePingIpAddress::class) {
                return;
            }
            Cache::put(self::MONITORING_WORKER_KEY, now()->timestamp, now()->addDays(7));
        } catch (\Throwable) {
            // A diagnostic failure must not fail or retry an already processed job.
        }
    }

    public static function monitoringWorkerObservation(): array
    {
        $connection = config('queue.default');
        $queueConfig = config('queue.connections.'.$connection, []);
        if (($queueConfig['driver'] ?? null) === 'sync') {
            return ['label' => 'Mode sinkron', 'color' => 'gray', 'description' => 'Ping dijalankan tanpa worker antrean.'];
        }

        $waiting = null;
        try {
            if (($queueConfig['driver'] ?? null) === 'database'
                && ($queueConfig['table'] ?? null) === 'jobs'
                && ($queueConfig['connection'] ?? config('database.default')) === DB::connection()->getName()
                && Schema::hasTable('jobs')) {
                $waiting = DB::table('jobs')->where('queue', 'monitoring')
                    ->where('available_at', '<=', now()->subMinutes(5)->timestamp)
                    ->where(function ($q) use ($queueConfig): void {
                        $q->whereNull('reserved_at')->orWhere('reserved_at', '<=', now()->subSeconds(
                            max(90, (int) ($queueConfig['retry_after'] ?? 90))
                        )->timestamp);
                    })->count();
            }
            $last = Cache::get(self::MONITORING_WORKER_KEY);
        } catch (\Throwable) {
            return ['label' => 'Tidak terukur', 'color' => 'warning', 'description' => 'Cache atau antrean monitoring tidak dapat dibaca.'];
        }

        $now = now()->timestamp;
        $known = is_int($last) && $last > 0 && $last <= $now;
        $ageLimit = max(180, (int) config('cmdb.monitoring.schedule_minutes', 5) * 60 + 120);
        $recent = $known && $now - $last <= $ageLimit;
        $detail = $known ? 'Job ping terakhir '.now()->setTimestamp($last)->format('d/m H:i:s').'.' : 'Belum ada bukti job ping diproses worker.';
        if ($waiting !== null) {
            $detail .= " {$waiting} job siap menunggu > 5 menit.";
        }

        if ($waiting > 0) {
            return ['label' => $recent ? 'Antrean tertunda' : 'Perlu diperiksa', 'color' => 'warning', 'description' => $detail];
        }
        return [
            'label' => $recent ? 'Teramati' : ($known ? 'Terlambat' : 'Belum teramati'),
            'color' => $recent ? 'success' : ($known ? 'warning' : 'gray'),
            'description' => $detail.' Bukan pemeriksaan proses worker secara langsung.',
        ];
    }

    public static function latestPingObservation(): array
    {
        try {
            $last = Schema::hasTable('device_monitoring_checks')
                ? DB::table('device_monitoring_checks')->where('check_type', 'icmp')->max('checked_at')
                : null;
            if (! $last) {
                return ['label'=>'Belum ada data','color'=>'warning','description'=>'Belum ada hasil ping tersimpan.'];
            }
            $time = \Illuminate\Support\Carbon::parse($last);
            $stale = $time->lt(now()->subMinutes(max(1, (int) config('cmdb.monitoring.stale_minutes', 15)))) || $time->isFuture();
            return [
                'label'=>$stale ? 'Data stale' : 'Data terbaru',
                'color'=>$stale ? 'warning' : 'success',
                'description'=>'Hasil ICMP terakhir '.$time->format('d/m H:i:s').'; bukan status seluruh perangkat.',
            ];
        } catch (\Throwable) {
            return ['label'=>'Tidak terukur','color'=>'warning','description'=>'Riwayat ping tidak dapat dibaca.'];
        }
    }
}
