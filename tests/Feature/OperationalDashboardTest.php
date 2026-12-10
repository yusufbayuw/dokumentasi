<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\InfrastructureOverview;
use App\Filament\Widgets\OperationalReadiness;
use App\Models\User;
use App\Services\OperationalPeriodSummary;
use App\Filament\Widgets\NetworkSlaOverview;
use App\Support\OperationalStatus;
use Filament\Facades\Filament;
use Filament\Widgets\AccountWidget;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OperationalDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'queue.default' => 'database', 'aaa.enabled' => false,
            'network_quality.enabled' => false, 'cmdb.monitoring.stale_minutes' => 15]);
        DB::purge('sqlite');
        Cache::flush();
        (require database_path('migrations/2014_10_12_000000_create_users_table.php'))->up();
        (require database_path('migrations/2023_11_05_061128_create_permission_tables.php'))->up();
        (require database_path('migrations/2026_10_07_070000_create_breezy_sessions_table.php'))->up();
        (require database_path('migrations/2024_04_02_105858_create_jobs_table.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
    }

    private function stats(string $widget): array
    {
        return collect((new ReflectionMethod($widget, 'getStats'))->invoke(new $widget))
            ->keyBy(fn ($stat) => (string) $stat->getLabel())->all();
    }

    public function test_scheduler_observations_distinguish_missing_recent_stale_and_invalid(): void
    {
        $this->assertSame('Belum teramati', OperationalStatus::schedulerObservation()['label']);
        OperationalStatus::recordSchedulerTick();
        $this->assertSame(now()->timestamp, Cache::get(OperationalStatus::SCHEDULER_KEY));
        $this->assertSame('Teramati', OperationalStatus::schedulerObservation()['label']);
        $this->travel(4)->minutes();
        $this->assertSame('Terlambat', OperationalStatus::schedulerObservation()['label']);
        Cache::put(OperationalStatus::SCHEDULER_KEY, now()->addMinute()->timestamp, 600);
        $this->assertSame('Belum teramati', OperationalStatus::schedulerObservation()['label']);
    }

    public function test_dashboard_widgets_follow_existing_permissions(): void
    {
        $operator = User::create(['name' => 'Operator', 'username' => 'qa-dashboard']);
        $this->actingAs($operator);
        $this->assertSame([AccountWidget::class], array_values((new Dashboard())->getVisibleWidgets()));
        $operator->givePermissionTo(Permission::findOrCreate('view_any_device', 'web'));
        $this->assertSame([InfrastructureOverview::class, AccountWidget::class], array_values((new Dashboard())->getVisibleWidgets()));
        $operator->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->assertSame([InfrastructureOverview::class, OperationalReadiness::class, AccountWidget::class], array_values((new Dashboard())->getVisibleWidgets()));
    }

    private function createDeviceTables(): void
    {
        Schema::create('type_devices', function (Blueprint $table): void {
            $table->id(); $table->string('nama');
        });
        Schema::create('devices', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('type_device_id')->nullable();
            $table->unsignedBigInteger('ip_address_id')->nullable();
            $table->boolean('monitoring_enabled')->default(true);
            $table->string('monitoring_status')->default('unknown');
            $table->timestamp('last_checked_at')->nullable();
            $table->string('criticality')->default('normal');
            $table->date('warranty_until')->nullable();
        });
        Schema::create('device_interfaces', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('device_id'); $table->unsignedBigInteger('ip_address_id')->nullable();
            $table->boolean('is_management')->default(false);
        });
        (require database_path('migrations/2026_09_17_060100_create_device_maintenances_table.php'))->up();
        (require database_path('migrations/2026_12_04_000005_create_aaa_inventory_tables.php'))->up();
    }

    public function test_dashboard_counts_unknown_and_stale_separately_from_offline(): void
    {
        $this->createDeviceTables();
        $operator = User::create(['name' => 'Operator', 'username' => 'qa-device-summary']);
        $operator->givePermissionTo(Permission::findOrCreate('view_any_device', 'web'));
        $this->actingAs($operator);
        $empty = $this->stats(InfrastructureOverview::class);
        $this->assertSame('gray', $empty['Perangkat tidak terjangkau']->getColor());
        $this->assertSame('Belum ada hasil monitoring terbaru', $empty['Perangkat tidak terjangkau']->getDescription());
        foreach ([
            ['monitoring_status' => 'offline', 'last_checked_at' => now(), 'ip_address_id' => 1, 'criticality' => 'critical'],
            ['monitoring_status' => 'offline', 'last_checked_at' => now()->subHour(), 'ip_address_id' => 2],
            ['monitoring_status' => 'unknown', 'last_checked_at' => null, 'ip_address_id' => 3],
            ['monitoring_status' => 'online', 'last_checked_at' => now(), 'ip_address_id' => 4],
            ['monitoring_status' => 'offline', 'last_checked_at' => now(), 'ip_address_id' => 5, 'monitoring_enabled' => false],
        ] as $device) {
            DB::table('devices')->insert($device);
        }
        $stats = $this->stats(InfrastructureOverview::class);
        $this->assertSame('1', $stats['Perangkat tidak terjangkau']->getValue());
        $this->assertSame('2', $stats['Monitoring perlu diperiksa']->getValue());
        $this->assertSame('1 data lama, 1 belum diketahui', $stats['Monitoring perlu diperiksa']->getDescription());
        $this->assertSame('1 / 4', $stats['Online / monitoring aktif']->getValue());
        $this->assertArrayNotHasKey('Insiden belum selesai', $stats);
        $this->assertArrayNotHasKey('Kualitas jaringan menurun', $stats);
    }

    public function test_readiness_ignores_delayed_reserved_and_unobserved_queue_jobs(): void
    {
        $this->createDeviceTables();
        $admin = User::create(['name' => 'Admin', 'username' => 'qa-readiness']);
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        $timestamp = now()->timestamp;
        foreach ([
            ['queue' => 'monitoring', 'available_at' => $timestamp - 600, 'reserved_at' => null],
            ['queue' => 'monitoring', 'available_at' => $timestamp + 60, 'reserved_at' => null],
            ['queue' => 'monitoring', 'available_at' => $timestamp - 600, 'reserved_at' => $timestamp - 1],
            ['queue' => 'network-quality', 'available_at' => $timestamp - 600, 'reserved_at' => null],
            ['queue' => 'other', 'available_at' => $timestamp - 600, 'reserved_at' => null],
        ] as $job) {
            DB::table('jobs')->insert($job + ['payload' => '{}', 'attempts' => 0, 'created_at' => $timestamp - 600]);
        }
        $stats = $this->stats(OperationalReadiness::class);
        $this->assertSame('Belum teramati', $stats['Scheduler']->getValue());
        $this->assertSame('1', $stats['Antrean DB menunggu > 5 menit']->getValue());
        $this->assertSame('Nonaktif', $stats['AAA']->getValue());
        $this->assertSame('Belum ada mesin', $stats['Fingerprint perlu diperiksa']->getValue());
        config(['aaa.enabled' => true]);
        $stats = $this->stats(OperationalReadiness::class);
        $this->assertSame('Belum ada backend aktif', $stats['AAA perlu refresh']->getValue());
    }
    private function createReportTables(): void
    {
        Schema::create('device_monitoring_checks', function (Blueprint $table): void {
            $table->id(); $table->timestamp('checked_at'); $table->string('check_type'); $table->string('status');
        });
        Schema::create('network_sla_daily', function (Blueprint $table): void {
            $table->id(); $table->date('report_date');
            foreach (['total', 'up', 'down', 'error', 'degraded', 'bad'] as $name) {
                $table->unsignedInteger($name.'_samples')->default(0);
            }
        });
        Schema::create('network_incident_events', function (Blueprint $table): void {
            $table->id(); $table->timestamp('created_at'); $table->string('event_type');
        });
        Schema::create('fingerprint_fleet_items', function (Blueprint $table): void {
            $table->id(); $table->timestamp('created_at'); $table->string('status');
        });
    }

    public function test_period_report_is_permission_scoped_and_excludes_today_and_old_data(): void
    {
        $operator = User::create(['name' => 'Operator', 'username' => 'qa-report']);
        $this->actingAs($operator);
        $this->assertFalse(OperationalPeriodSummary::canView());
        $actions = (new ReflectionMethod(Dashboard::class, 'getHeaderActions'))->invoke(new Dashboard());
        $this->assertTrue($actions[0]->isHidden());
        try {
            app(OperationalPeriodSummary::class)->report();
            $this->fail('Report must deny unauthorized users before querying');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Deliberately do not create any other module's table.
        Schema::create('device_monitoring_checks', function (Blueprint $table): void {
            $table->id(); $table->timestamp('checked_at'); $table->string('check_type'); $table->string('status');
        });
        $operator->givePermissionTo(Permission::findOrCreate('view_any_device', 'web'));
        $this->assertTrue(OperationalPeriodSummary::canView());
        $this->assertFalse($actions[0]->isHidden());
        $empty = app(OperationalPeriodSummary::class)->report();
        $this->assertSame('Belum terukur', $empty['rows'][0]['cells'][2]['value']);
        foreach ([
            [1, 'online'], [1, 'online'], [1, 'online'], [1, 'offline'], [1, 'error'],
            [7, 'online'], [30, 'offline'], [31, 'offline'], [0, 'offline'],
        ] as [$age, $status]) {
            DB::table('device_monitoring_checks')->insert([
                'checked_at' => now()->subDays($age)->startOfDay(), 'status' => $status, 'check_type' => 'icmp',
            ]);
        }
        DB::table('device_monitoring_checks')->insert([
            'checked_at' => now()->subDay(), 'status' => 'offline', 'check_type' => 'other',
        ]);
        $report = app(OperationalPeriodSummary::class)->report();
        $this->assertCount(1, $report['rows']);
        $this->assertSame(['2026-12-07', '2026-12-01', '2026-11-08'], array_column($report['periods'], 'from'));
        $this->assertSame(['2026-12-07', '2026-12-07', '2026-12-07'], array_column($report['periods'], 'until'));
        $this->assertSame(['75,00% terjangkau', '80,00% terjangkau', '66,67% terjangkau'],
            array_column($report['rows'][0]['cells'], 'value'));
        $this->assertStringContainsString('1 hasil lain/error; 1/1 hari', $report['rows'][0]['cells'][0]['detail']);
        $this->assertStringContainsString('3/30 hari memiliki data', $report['rows'][0]['cells'][2]['detail']);
        $html = view('filament.pages.modals.operational-report', $report)->render();
        $this->assertStringContainsString('75,00% terjangkau', $html);
        $this->assertStringContainsString('lg:grid-cols-[--cols-lg]', $html);
        $this->assertStringContainsString('--cols-lg: repeat(3, minmax(0, 1fr))', $html);
        $this->assertStringNotContainsString('Operasi fingerprint', $html);
    }

    public function test_period_report_uses_weighted_samples_and_preserves_incident_reopen_events(): void
    {
        $this->createReportTables();
        config(['network_quality.enabled' => true, 'network_quality.incidents.enabled' => true]);
        $admin = User::create(['name' => 'Admin', 'username' => 'qa-report-admin']);
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $admin->givePermissionTo(Permission::findOrCreate('view_any_device', 'web'));
        $this->actingAs($admin);
        foreach ([
            [1, 9, 1, 2], [1, 0, 9, 0], [7, 0, 0, 5], [30, 10, 0, 0], [0, 100, 0, 0], [31, 100, 0, 0],
        ] as [$age, $up, $down, $error]) {
            DB::table('network_sla_daily')->insert([
                'report_date' => now()->subDays($age)->toDateString(), 'up_samples' => $up,
                'down_samples' => $down, 'error_samples' => $error, 'total_samples' => $up + $down + $error,
                'degraded_samples' => 1,
            ]);
        }
        foreach (['opened', 'reopened', 'resolved', 'resolved_manually', 'acknowledged'] as $event) {
            DB::table('network_incident_events')->insert(['created_at' => now()->subDay(), 'event_type' => $event]);
        }
        DB::table('network_incident_events')->insert(['created_at' => now(), 'event_type' => 'opened']);
        foreach (['success', 'timeout', 'uncertain', 'queued', 'skipped'] as $status) {
            DB::table('fingerprint_fleet_items')->insert(['created_at' => now()->subDay(), 'status' => $status]);
        }
        DB::table('fingerprint_fleet_items')->insert(['created_at' => now(), 'status' => 'success']);
        $report = app(OperationalPeriodSummary::class)->report();
        $rows = collect($report['rows'])->keyBy('label');
        $this->assertCount(4, $rows);
        $this->assertSame('47,37% terjangkau', $rows['Kualitas layanan jaringan']['cells'][0]['value']);
        $this->assertStringContainsString('7 hasil lain/error; 2/7 hari', $rows['Kualitas layanan jaringan']['cells'][1]['detail']);
        $this->assertStringContainsString('2 sampel kualitas menurun/buruk', $rows['Kualitas layanan jaringan']['cells'][0]['detail']);
        $this->assertSame('2 dibuka', $rows['Insiden jaringan']['cells'][0]['value']);
        $this->assertStringContainsString('2 diselesaikan', $rows['Insiden jaringan']['cells'][0]['detail']);
        $this->assertSame('1 berhasil', $rows['Operasi fingerprint']['cells'][0]['value']);
        $this->assertStringContainsString('2 gagal/tidak pasti; 2 lainnya', $rows['Operasi fingerprint']['cells'][0]['detail']);
        $sla = $this->stats(NetworkSlaOverview::class);
        $this->assertSame('65.52%', $sla['Terjangkau saat diperiksa']->getValue());
        $this->assertStringContainsString('3/30 hari memiliki data', $sla['Sampel (30 hari)']->getDescription());

        $admin->removeRole('super_admin');
        $report = app(OperationalPeriodSummary::class)->report();
        $this->assertCount(3, $report['rows']);
        $this->assertNotContains('Operasi fingerprint', array_column($report['rows'], 'label'));
        config(['network_quality.incidents.enabled' => false]);
        $this->assertCount(1, app(OperationalPeriodSummary::class)->report()['rows']);
    }

    public function test_monitoring_worker_uses_only_async_ping_evidence_and_detects_backlog(): void
    {
        $job = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $job->shouldReceive('payload')->andReturn(['displayName'=>\App\Jobs\SinglePingIpAddress::class]);
        OperationalStatus::recordMonitoringWorker(new \Illuminate\Queue\Events\JobProcessed('sync',$job));
        $this->assertSame('Belum teramati',OperationalStatus::monitoringWorkerObservation()['label']);
        OperationalStatus::recordMonitoringWorker(new \Illuminate\Queue\Events\JobProcessed('database',$job));
        $this->assertSame('Teramati',OperationalStatus::monitoringWorkerObservation()['label']);
        DB::table('jobs')->insert(['queue'=>'monitoring','available_at'=>now()->subMinutes(6)->timestamp,
            'reserved_at'=>now()->subMinutes(4)->timestamp,'payload'=>'{}','attempts'=>1,'created_at'=>now()->subMinutes(6)->timestamp]);
        $this->assertSame('Antrean tertunda',OperationalStatus::monitoringWorkerObservation()['label']);
        $this->travel(10)->minutes();
        $this->assertSame('Perlu diperiksa',OperationalStatus::monitoringWorkerObservation()['label']);
        DB::table('jobs')->delete();
        $this->assertSame('Terlambat',OperationalStatus::monitoringWorkerObservation()['label']);
        config(['queue.default'=>'sync']);
        $this->assertSame('Mode sinkron',OperationalStatus::monitoringWorkerObservation()['label']);
    }
}
