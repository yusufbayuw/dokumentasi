<?php

namespace Tests\Feature;

use App\Jobs\PingIpAddress;
use App\Jobs\SinglePingIpAddress;
use App\Models\Device;
use App\Services\DeviceHealthService;
use App\Support\OperationalStatus;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MonitoringRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:',
            'cache.default'=>'array','queue.default'=>'database','cmdb.monitoring.stale_minutes'=>15,
            'cmdb.monitoring.ping_count'=>1,'cmdb.monitoring.ping_timeout_seconds'=>2,
            'cmdb.monitoring.offline_after_failures'=>3]);
        DB::purge('sqlite');
        Schema::create('type_devices', function (Blueprint $t): void {
            $t->id(); $t->string('nama'); $t->string('kode')->nullable();
        });
        Schema::create('ip_addresses', function (Blueprint $t): void {
            $t->id(); $t->string('nama'); $t->boolean('status')->default(false); $t->timestamps();
        });
        Schema::create('devices', function (Blueprint $t): void {
            $t->id(); $t->string('nama'); $t->foreignId('type_device_id');
            $t->foreignId('ip_address_id')->nullable(); $t->boolean('monitoring_enabled')->default(true);
            $t->string('monitoring_status')->default('online'); $t->timestamp('last_checked_at')->nullable();
            $t->timestamp('last_seen_at')->nullable(); $t->decimal('last_latency_ms',10,2)->nullable();
            $t->unsignedInteger('consecutive_failures')->default(0); $t->timestamps();
        });
        Schema::create('device_interfaces', function (Blueprint $t): void {
            $t->id(); $t->foreignId('device_id'); $t->foreignId('ip_address_id')->nullable(); $t->boolean('is_management')->default(false);
        });
        (require database_path('migrations/2026_09_16_151100_create_device_monitoring_checks_table.php'))->up();
        DB::table('type_devices')->insert([['id'=>1,'nama'=>'CCTV','kode'=>'CAM'],['id'=>2,'nama'=>'Router','kode'=>'RTR']]);
        DB::table('ip_addresses')->insert([
            ['id'=>1,'nama'=>'198.51.100.10'], ['id'=>2,'nama'=>'10.0.0.2'], ['id'=>3,'nama'=>'10.0.0.3'],
            ['id'=>4,'nama'=>'10.0.0.4'], ['id'=>5,'nama'=>'10.0.0.5'],
        ]);
        foreach ([
            ['id'=>1,'nama'=>'Camera one','type_device_id'=>1,'ip_address_id'=>1],
            ['id'=>2,'nama'=>'Camera two','type_device_id'=>1,'ip_address_id'=>null],
            ['id'=>3,'nama'=>'Router','type_device_id'=>2,'ip_address_id'=>3],
            ['id'=>4,'nama'=>'Disabled','type_device_id'=>1,'ip_address_id'=>4,'monitoring_enabled'=>false],
            ['id'=>5,'nama'=>'No address','type_device_id'=>1,'ip_address_id'=>null],
        ] as $d) {
            DB::table('devices')->insert($d + ['last_checked_at'=>now()->subHour()]);
        }
        DB::table('device_interfaces')->insert([
            ['device_id'=>1,'ip_address_id'=>1,'is_management'=>true],
            ['device_id'=>2,'ip_address_id'=>2,'is_management'=>true],
            ['device_id'=>2,'ip_address_id'=>5,'is_management'=>false],
        ]);
        Process::fake(fn ($process) => Process::result('reply time=3.42 ms'));
    }

    public function test_dry_run_and_scheduler_use_only_unique_monitored_inventory_ips(): void
    {
        $this->assertSame([1,2,3], PingIpAddress::targets()->pluck('id')->all());
        $this->artisan('cctv:ping',['--dry-run'=>true])->expectsOutput('Target IP monitoring: 2')->assertSuccessful();
        Process::assertNothingRan();
        $this->assertSame(0, DB::table('device_monitoring_checks')->count());
        Queue::fake();
        app(PingIpAddress::class)->handle();
        Queue::assertPushedOn('monitoring',SinglePingIpAddress::class);
        Queue::assertPushed(SinglePingIpAddress::class,3);
    }

    public function test_cctv_ping_runs_synchronously_and_updates_existing_history(): void
    {
        Queue::fake();
        $this->artisan('cctv:ping')->expectsOutput('Respons: 2 | Tidak merespons: 0 | Dilewati: 0 | Error: 0')->assertSuccessful();
        Queue::assertNothingPushed();
        Process::assertRanTimes(fn ($p) => true,2);
        Process::assertRan(fn ($p) => in_array('198.51.100.10',$p->command,true));
        $this->assertSame([1,2],DB::table('device_monitoring_checks')->orderBy('device_id')->pluck('device_id')->all());
        $this->assertSame('online',Device::findOrFail(1)->monitoring_status);
        $this->assertSame('3.42',Device::findOrFail(1)->last_latency_ms);
        $this->assertSame('stale',app(DeviceHealthService::class)->status(Device::findOrFail(3)));
        $this->assertSame('Data terbaru',OperationalStatus::latestPingObservation()['label']);
    }

    public function test_manual_all_scope_and_device_selection(): void
    {
        $this->artisan('dokumentasi:ping',['--device'=>3])->expectsOutput('Respons: 1 | Tidak merespons: 0 | Dilewati: 0 | Error: 0')->assertSuccessful();
        $this->artisan('cctv:ping',['--device'=>3])->assertFailed();
        $this->artisan('dokumentasi:ping',['--dry-run'=>true])->expectsOutput('Target IP monitoring: 3')->assertSuccessful();
        Process::assertRanTimes(fn ($p) => true,1);
        $this->assertSame(3,DB::table('device_monitoring_checks')->value('device_id'));
    }

    public function test_os_ping_error_does_not_create_false_fresh_offline_result(): void
    {
        Process::fake(fn ($process) => Process::result(errorOutput:'permission denied',exitCode:2));
        $this->artisan('cctv:ping',['--device'=>1])->expectsOutput('Respons: 0 | Tidak merespons: 0 | Dilewati: 0 | Error: 1')->assertFailed();
        $this->assertSame(0,DB::table('device_monitoring_checks')->count());
        $this->assertSame('stale',app(DeviceHealthService::class)->status(Device::findOrFail(1)));
    }

    public function test_no_ping_reply_is_recorded_but_existing_failure_threshold_is_respected(): void
    {
        Process::fake(fn ($process) => Process::result(exitCode:1));
        $this->artisan('cctv:ping',['--device'=>1])->expectsOutput('Respons: 0 | Tidak merespons: 1 | Dilewati: 0 | Error: 0')->assertSuccessful();
        $this->assertSame('offline',DB::table('device_monitoring_checks')->value('status'));
        $this->assertSame('unknown',Device::findOrFail(1)->monitoring_status);
        $this->assertSame(1,Device::findOrFail(1)->consecutive_failures);
    }

    public function test_changed_or_removed_inventory_ip_is_not_probed(): void
    {
        $this->assertNull((new SinglePingIpAddress('198.51.100.11',1))->handle());
        DB::table('devices')->where('id',1)->update(['monitoring_enabled'=>false]);
        $this->assertNull((new SinglePingIpAddress('198.51.100.10',1))->handle());
        Process::assertNothingRan();
        $this->assertSame(0,DB::table('device_monitoring_checks')->count());
    }

    public function test_stale_filter_excludes_disabled_no_address_and_fresh_records(): void
    {
        DB::table('devices')->where('id',3)->update(['last_checked_at'=>now()]);
        $this->assertSame(2,Device::findOrFail(2)->managementInterface?->ip_address_id);
        $this->assertSame([1,2],DeviceHealthService::staleQuery(Device::query())->orderBy('id')->pluck('id')->all());
    }
}
