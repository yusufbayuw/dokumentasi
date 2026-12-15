<?php

namespace App\Console;

use App\Jobs\PingIpAddress;
use App\Jobs\DispatchNetworkQuality;
use App\Jobs\DispatchSnmpPolling;
use App\Jobs\AnalyzeNetworkIncidents;
use App\Jobs\BuildNetworkSlaDaily;
use Illuminate\Support\Facades\DB;
use App\Models\DeviceMonitoringCheck;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    private function withOperationalSettings(string $command, \Closure $run)
    {
        if (! in_array($command, ['schedule:run','schedule:list','dokumentasi:audit','cctv:password','dokumentasi:ping','cctv:ping','cctv:live-view','dokumentasi:scan'], true)) {
            return $run();
        }
        $this->bootstrap();
        $settings = $this->app->make(\App\Support\OperationalSettings::class);
        $settings->enter();
        $this->app->forgetInstance(Schedule::class);
        try {
            return $run();
        } finally {
            $settings->leave();
            $this->app->forgetInstance(Schedule::class);
        }
    }

    public function handle($input, $output = null)
    {
        return $this->withOperationalSettings((string) $input->getFirstArgument(),
            fn () => parent::handle($input, $output));
    }

    public function call($command, array $parameters = [], $outputBuffer = null)
    {
        $name = is_string($command) ? explode(' ', trim($command), 2)[0] : '';
        return $this->withOperationalSettings($name,
            fn () => parent::call($command, $parameters, $outputBuffer));
    }

    protected function schedule(Schedule $schedule): void
    {
        $schedule->call(fn () => \App\Support\OperationalStatus::recordSchedulerTick())
            ->name('observe-scheduler-tick')
            ->everyMinute();

        $schedule->call(function (): void {
            $retentionDays = max(7, (int) config('nac.auth_history_retention_days', 90));
            \App\Models\NacAuthEvent::query()
                ->where('occurred_at', '<', now()->subDays($retentionDays))
                ->delete();
        })
            ->name('prune-nac-auth-history')
            ->dailyAt(config('cmdb.maintenance.prune_nac_at'))
            ->withoutOverlapping(30);

        // Local cleanup only, including after provisioning is disabled.
        // Never sends network requests or changes router configuration.
        $schedule->call(fn () => \App\Services\AaaLocalChangeService::expire())
            ->name('expire-aaa-local-changes')
            ->everyFiveMinutes()
            ->withoutOverlapping(5)
            ->when(fn (): bool => \Illuminate\Support\Facades\Schema::hasTable('aaa_local_changes'));

        // Dispatch only opted-in, read-only inventory refreshes. Existing AAA
        // worker and per-backend locking/revalidation remain authoritative.
        $schedule->call(fn () => app(\App\Services\AaaInventoryService::class)->schedule())
            ->name('refresh-aaa-inventory')
            ->everyFiveMinutes()
            ->withoutOverlapping(5)
            ->when(fn (): bool => (bool) config('aaa.enabled', false)
                && \Illuminate\Support\Facades\Schema::hasColumn('aaa_backends', 'auto_refresh_by'));

        $minutes = max(1, min(60, (int) config('cmdb.monitoring.schedule_minutes', 5)));

        // Dispatch from the scheduler itself so monitoring does not depend on
        // a separate worker listening to the default queue.
        $schedule->call(fn () => app(PingIpAddress::class)->handle())
            ->cron("*/{$minutes} * * * *")
            ->name('monitor-infrastructure')
            ->withoutOverlapping(10);

        $schedule->call(fn () => app(\App\Services\IpAuditService::class)->schedule())
            ->name('audit-ip-segments')
            ->dailyAt(config('ip_audit.schedule_at'))
            ->withoutOverlapping(5)
            ->when(fn (): bool => (bool) config('ip_audit.scheduled')
                && \Illuminate\Support\Facades\Schema::hasTable('ip_audit_runs'));

        $schedule->call(fn () => app(\App\Services\IpAuditService::class)->prune())
            ->name('prune-ip-audits')->dailyAt(config('cmdb.maintenance.prune_monitoring_at'))
            ->withoutOverlapping(10)
            ->when(fn (): bool => \Illuminate\Support\Facades\Schema::hasTable('ip_audit_runs'));

        $schedule->call(fn () => app(\App\Services\CctvFleetService::class)->tick())
            ->name('monitor-cctv-isapi')->everyMinute()->withoutOverlapping(5);
        $schedule->call(fn () => \App\Support\CctvHealth::notify())
            ->name('notify-cctv-health')->everyFiveMinutes()->withoutOverlapping(5);
        $schedule->call(fn () => app(\App\Services\CctvFleetService::class)->prune())
            ->name('prune-cctv-operations')->dailyAt(config('cmdb.maintenance.prune_monitoring_at'))->withoutOverlapping(10);

        // The new quality engine is opt-in and never mutates legacy ICMP health.
        $schedule->job(new DispatchNetworkQuality(), 'network-quality')
            ->everyMinute()
            ->name('monitor-network-quality')
            ->withoutOverlapping(5)
            ->when(fn (): bool => (bool) config('network_quality.enabled', false));

        $schedule->job(new DispatchSnmpPolling(), 'network-quality')
            ->everyMinute()
            ->name('monitor-network-snmp')
            ->withoutOverlapping(5)
            ->when(fn (): bool => (bool) config('network_quality.enabled', false)
                && (bool) config('network_quality.snmp.enabled', false));

        // Phase 6: incident evaluation and observed availability aggregation.
        // Both are opt-in and run through the existing network-quality worker.
        $schedule->job(new AnalyzeNetworkIncidents(), 'network-quality')
            ->everyFiveMinutes()
            ->name('analyze-network-incidents')
            ->withoutOverlapping(10)
            ->when(fn (): bool => (bool) config('network_quality.enabled', false)
                && (bool) config('network_quality.incidents.enabled', false));

        $schedule->job(new BuildNetworkSlaDaily(), 'network-quality')
            ->hourly()
            ->name('build-network-sla-observed')
            ->withoutOverlapping(30)
            ->when(fn (): bool => (bool) config('network_quality.enabled', false)
                && (bool) config('network_quality.incidents.enabled', false));

        $schedule->call(function (): void {
            $days = max(7, (int) config('network_quality.retention_days', 14));
            DB::table('network_quality_measurements')
                ->where('checked_at', '<', now()->subDays($days))
                ->delete();

            // Retain historical interface metrics (legacy view) as before.
            if (config('network_quality.snmp.enabled', false)) {
                DB::table('network_interface_samples')
                    ->where('checked_at', '<', now()->subDays($days))
                    ->delete();

                // Raw snapshots are much larger; own conservative retention.
                // Cascade deletes encrypted OID values without exporting them.
                $snapshotDays = (int) config('network_quality.snmp.snapshot_retention_days', 3);
                \App\Models\NetworkSnmpSnapshot::query()
                    ->where('status', '!=', 'running')
                    ->where('started_at', '<', now()->subDays($snapshotDays))
                    ->orderBy('id')->limit(100)->get(['id'])
                    ->each(fn ($snapshot) => $snapshot->delete());
            }
        })
            ->name('prune-network-quality')
            ->dailyAt(config('cmdb.maintenance.prune_network_at'))
            ->withoutOverlapping(30)
            ->when(fn (): bool => (bool) config('network_quality.enabled', false));

        // Replaces the old 03:00 dispatcher; the service preserves legacy opt-in
        // while allowing an explicitly enabled custom reboot schedule.
        $schedule->call(fn () => app(\App\Services\FingerprintFleetService::class)->tick())
            ->name('schedule-fingerprint-fleet')
            ->everyMinute()
            ->withoutOverlapping(5);

        $schedule->call(function (): void {
            $retentionDays = max(7, (int) config('cmdb.monitoring.history_retention_days', 90));

            DeviceMonitoringCheck::query()
                ->where('checked_at', '<', now()->subDays($retentionDays))
                ->delete();
        })
            ->name('prune-monitoring-history')
            ->dailyAt(config('cmdb.maintenance.prune_monitoring_at'))
            ->withoutOverlapping(30);
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
