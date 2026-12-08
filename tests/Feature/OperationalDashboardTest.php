<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\InfrastructureOverview;
use App\Filament\Widgets\OperationalReadiness;
use App\Models\User;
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
}
