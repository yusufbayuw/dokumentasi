<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceCredential;
use App\Models\CctvProfile;
use App\Services\ActivityLogger;
use App\Services\CctvProvisioning;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class CctvPasswordTest extends TestCase
{
    private const CHECK = 'http://192.168.2.50/ISAPI/Security/userCheck';
    private const INFO = 'http://192.168.2.50/ISAPI/System/deviceInfo';
    private const VERIFIED = '<userCheck><statusValue>200</statusValue><isActivated>true</isActivated></userCheck>';
    private const REJECTED = '<userCheck><statusValue>401</statusValue><lockStatus>unlock</lockStatus><retryLoginTime>4</retryLoginTime></userCheck>';
    private const IDENTITY = '<DeviceInfo xmlns="http://www.isapi.org/ver20/XMLSchema"><model>DS-QA</model><serialNumber>SN-QA</serialNumber><firmwareVersion>V5.7</firmwareVersion><password>ignore</password></DeviceInfo>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'cmdb.monitoring.stale_minutes' => 15]);
        DB::purge('sqlite');
        Schema::create('type_devices', function (Blueprint $t): void {
            $t->id(); $t->string('nama'); $t->string('kode')->nullable();
        });
        Schema::create('ip_addresses', function (Blueprint $t): void {
            $t->id(); $t->string('nama');
        });
        Schema::create('units', function (Blueprint $t): void {
            $t->id(); $t->string('nama');
        });
        Schema::create('devices', function (Blueprint $t): void {
            $t->id(); $t->string('nama'); $t->foreignId('type_device_id');
            $t->foreignId('ip_address_id')->nullable(); $t->foreignId('owner_unit_id')->nullable();
            $t->boolean('monitoring_enabled')->default(true);
            $t->string('monitoring_status')->default('unknown');
            $t->timestamp('last_checked_at')->nullable(); $t->timestamp('last_seen_at')->nullable();
            $t->string('model')->nullable(); $t->string('serial_number')->nullable(); $t->string('firmware_version')->nullable();
            $t->timestamps();
        });
        Schema::create('device_interfaces', function (Blueprint $t): void {
            $t->id(); $t->foreignId('device_id'); $t->foreignId('ip_address_id')->nullable(); $t->boolean('is_management')->default(false);
        });
        Schema::create('device_credentials', function (Blueprint $t): void {
            $t->id(); $t->foreignId('device_id'); $t->string('credential_type');
            $t->text('username_encrypted')->nullable(); $t->text('secret_encrypted')->nullable();
            $t->timestamp('rotated_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps();
            $t->unique(['device_id','credential_type']);
        });
        Schema::create('device_monitoring_checks', function (Blueprint $t): void {
            $t->id(); $t->foreignId('device_id'); $t->string('ip_address'); $t->string('check_type');
            $t->string('status'); $t->timestamp('checked_at');
        });
        (require database_path('migrations/2026_12_10_000001_create_cctv_profiles.php'))->up();
        (require database_path('migrations/2026_12_10_000002_create_cctv_provisioning_limits.php'))->up();
        DB::table('type_devices')->insert([['id'=>1, 'nama'=>'CCTV', 'kode'=>'CAM'], ['id'=>2, 'nama'=>'Router','kode'=>'RT']]);
        $this->camera(1, '192.168.2.50');
        $logger = Mockery::mock(ActivityLogger::class);
        $logger->shouldReceive('log')->andReturnNull();
        $this->app->instance(ActivityLogger::class, $logger);
        Http::preventStrayRequests();
    }

    private function camera(int $id, string $ip, string $state = 'online', bool $fresh = true, int $type = 1, ?string $pingIp = null): void
    {
        DB::table('ip_addresses')->insert(['id'=>$id,'nama'=>$ip]);
        $checked = $fresh ? now() : now()->subHours(2);
        DB::table('devices')->insert(['id'=>$id,'nama'=>'Device '.$id,'type_device_id'=>$type,'ip_address_id'=>$id,
            'monitoring_status'=>$state,'last_checked_at'=>$checked,'last_seen_at'=>$checked]);
        DB::table('device_monitoring_checks')->insert(['device_id'=>$id,'ip_address'=>$pingIp ?? $ip,'check_type'=>'icmp','status'=>$state,'checked_at'=>$checked]);
    }

    private function service(): CctvProvisioning
    {
        return app(CctvProvisioning::class);
    }

    private function runProvision(array $passwords = ['known-one','known-two']): string
    {
        return $this->service()->provision(1, '192.168.2.50', 'http', 80, 'admin', $passwords);
    }

    public function test_dry_run_filters_inventory_using_current_stored_ping_only(): void
    {
        $this->camera(2, '192.168.2.51', 'offline');
        $this->camera(3, '192.168.2.52', 'online', false);
        $this->camera(4, '192.168.2.53', 'online', true, 2);
        $this->camera(5, '169.254.169.254');
        $this->camera(6, '192.168.2.54', 'online', true, 1, '192.168.2.55');
        $states = collect($this->service()->plan())->mapWithKeys(fn ($r) => [$r['device']->id=>$r['state']])->all();
        $this->assertSame([1=>'ready',2=>'offline',3=>'stale',5=>'invalid_ip',6=>'no_current_ping'], $states);
        $this->artisan('cctv:password', ['--dry-run'=>true])
            ->expectsOutputToContain('Total CCTV: 5 | Target: 1 | Dilewati: 4')->assertSuccessful();
        $this->assertSame(0, DB::table('cctv_profiles')->count());
        $this->assertSame(0, DB::table('device_credentials')->count());
        $this->assertSame(0, DB::table('cctv_provisioning_limits')->count());
        Http::assertNothingSent();
    }

    public function test_command_uses_hidden_candidates_and_stores_only_the_successful_credential(): void
    {
        DB::table('devices')->where('id',1)->update(['model'=>'Manual model']);
        Http::fake([self::CHECK=>Http::sequence()->push(self::REJECTED,401)->push(self::VERIFIED,200),
            self::INFO=>Http::response(self::IDENTITY)]);
        $this->artisan('cctv:password', ['--device'=>1])
            ->expectsQuestion('Username kamera','admin')
            ->expectsChoice('Protokol kamera tanpa profil','http',['https','http'])
            ->expectsQuestion('Port ISAPI kamera tanpa profil','80')
            ->expectsQuestion('Password kamera #1 (kosong untuk selesai)','known-one')
            ->expectsQuestion('Password kamera #2 (kosong untuk selesai)','known-two')
            ->expectsQuestion('Password kamera #3 (kosong untuk selesai)','')
            ->expectsConfirmation('Saya berwenang mengelola kamera ini dan menyetujui provisioning 1 target?','yes')
            ->expectsOutputToContain('Berhasil: 1 | Belum tersimpan: 0')->assertSuccessful();

        $device = Device::findOrFail(1);
        $credential = $device->credentials()->where('credential_type','cctv-isapi')->sole();
        $raw = DB::table('device_credentials')->first();
        $this->assertSame('known-two', $credential->secret);
        $this->assertNotSame('known-two', $raw->secret_encrypted);
        $this->assertNotSame('admin', $raw->username_encrypted);
        $this->assertSame('Manual model', $device->model);
        $this->assertSame('SN-QA', $device->serial_number);
        $this->assertSame('V5.7', $device->firmware_version);
        $this->assertTrue($device->cctvProfile->enabled);
        $this->assertFalse($device->cctvProfile->live_enabled);
        $this->assertSame('connected', $device->cctvProfile->state);
        $this->assertSame(['model'=>'DS-QA','serialNumber'=>'SN-QA','firmwareVersion'=>'V5.7'], $device->cctvProfile->summary['identity']);
        $this->assertSame('configured', $this->service()->plan(1)[0]['state']);
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_low_remaining_budget_and_cooldown_stop_further_requests(): void
    {
        Http::fake([self::CHECK=>Http::sequence()
            ->push('<userCheck><statusValue>401</statusValue><lockStatus>unlock</lockStatus><retryLoginTime>2</retryLoginTime></userCheck>',401)
            ->push(self::VERIFIED,200)]);
        $this->assertSame('rejected',$this->runProvision());
        $this->assertSame('cooldown',$this->runProvision());
        $this->assertSame('cooldown',$this->service()->plan(1)[0]['state']);
        $this->assertSame(0, DB::table('device_credentials')->count());
        $this->assertSame(0, DB::table('cctv_profiles')->count());
        Http::assertSentCount(1);
    }

    public function test_lockout_stops_immediately_and_respects_longer_reported_duration(): void
    {
        Http::fake([self::CHECK=>Http::sequence()
            ->push('<userCheck><statusValue>401</statusValue><lockStatus>locked</lockStatus><retryLoginTime>0</retryLoginTime><unlockTime>7200</unlockTime></userCheck>',401)
            ->push(self::VERIFIED,200)]);
        $this->assertSame('locked',$this->runProvision());
        $this->travel(61)->minutes();
        DB::table('devices')->where('id',1)->update(['last_checked_at'=>now(), 'last_seen_at'=>now()]);
        DB::table('device_monitoring_checks')->where('device_id',1)->update(['checked_at'=>now()]);
        $this->assertSame('cooldown',$this->runProvision());
        Http::assertSentCount(1);
        $this->assertSame(0, DB::table('device_credentials')->count());
    }

    public function test_ambiguous_auth_failure_never_tries_another_candidate(): void
    {
        Http::fake([self::CHECK=>Http::sequence()->push('<userCheck><statusValue>401</statusValue></userCheck>',401)->push(self::VERIFIED)]);
        $this->assertSame('rejected',$this->runProvision());
        Http::assertSentCount(1);
        $this->assertSame(0, DB::table('device_credentials')->count());
    }

    public function test_unverified_identity_does_not_activate_or_store_credentials(): void
    {
        Http::fake([self::CHECK=>Http::response(self::VERIFIED),self::INFO=>Http::response('<ResponseStatus><statusCode>4</statusCode></ResponseStatus>')]);
        $this->assertSame('unconfirmed',$this->runProvision());
        $this->assertSame(0, DB::table('device_credentials')->count());
        $this->assertSame(0, DB::table('cctv_profiles')->count());
        Http::assertSentCount(2);
    }

    public function test_existing_credentials_and_duplicate_inventory_are_not_contacted(): void
    {
        $this->camera(2,'192.168.2.50');
        $this->assertSame('duplicate',$this->service()->plan(1)[0]['state']);
        $this->assertSame('duplicate',$this->runProvision());
        $credential = new DeviceCredential(['device_id'=>1,'credential_type'=>'cctv-isapi']);
        $credential->username = 'existing-user';
        $credential->secret = 'existing-secret';
        $credential->save();
        $this->assertSame('configured',$this->service()->plan(1)[0]['state']);
        $this->assertSame('changed',$this->runProvision());
        $this->assertSame('existing-secret',$credential->fresh()->secret);
        Http::assertNothingSent();
    }

    public function test_inventory_change_during_probe_does_not_save(): void
    {
        Http::fake([
            self::CHECK=>Http::response(self::VERIFIED),
            self::INFO=>function () {
                DB::table('devices')->where('id',1)->update(['monitoring_status'=>'offline']);
                return Http::response(self::IDENTITY);
            },
        ]);
        $this->assertSame('changed',$this->runProvision(['known-one']));
        $this->assertSame(0, DB::table('device_credentials')->count());
        $this->assertSame(0, DB::table('cctv_profiles')->count());
    }

    public function test_existing_endpoint_is_preserved_and_live_view_stays_disabled(): void
    {
        CctvProfile::create(['device_id'=>1,'enabled'=>false,'live_enabled'=>false,'scheme'=>'https','port'=>8443,
            'verify_tls'=>true,'rtsp_port'=>8554,'channel'=>2,'revision'=>'00000000-0000-4000-8000-000000000001']);
        Http::fake(['https://192.168.2.50:8443/ISAPI/Security/userCheck'=>Http::response(self::VERIFIED),
            'https://192.168.2.50:8443/ISAPI/System/deviceInfo'=>Http::response(self::IDENTITY)]);
        $this->assertSame('saved',$this->runProvision(['known-one']));
        $p = Device::findOrFail(1)->cctvProfile;
        $this->assertSame('https',$p->scheme);
        $this->assertSame(8443,$p->port);
        $this->assertTrue($p->verify_tls);
        $this->assertSame(8554,$p->rtsp_port);
        $this->assertSame(2,$p->channel);
        $this->assertFalse($p->live_enabled);
    }

    public function test_confirmation_decline_leaves_database_and_network_untouched(): void
    {
        $this->artisan('cctv:password', ['--device'=>1])
            ->expectsQuestion('Username kamera','admin')
            ->expectsChoice('Protokol kamera tanpa profil','https',['https','http'])
            ->expectsQuestion('Port ISAPI kamera tanpa profil','443')
            ->expectsQuestion('Password kamera #1 (kosong untuk selesai)','known-one')
            ->expectsQuestion('Password kamera #2 (kosong untuk selesai)','')
            ->expectsConfirmation('Saya berwenang mengelola kamera ini dan menyetujui provisioning 1 target?','no')
            ->expectsOutput('Dibatalkan tanpa koneksi kamera.')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(0,DB::table('cctv_provisioning_limits')->count());
        $this->assertSame(0,DB::table('device_credentials')->count());
    }

    public function test_noninteractive_execution_does_not_use_password_fallback(): void
    {
        $this->artisan('cctv:password', ['--no-interaction'=>true])
            ->expectsOutput('Provisioning memerlukan terminal interaktif untuk input password tersembunyi.')->assertFailed();
        Http::assertNothingSent();
        $this->assertSame(0,DB::table('cctv_provisioning_limits')->count());
    }

    private function liveViewFixture(int $id, array $profile = [], array $credential = []): CctvProfile
    {
        $record = CctvProfile::create(array_replace([
            'device_id'=>$id, 'enabled'=>true, 'live_enabled'=>false, 'scheme'=>'http',
            'port'=>80, 'verify_tls'=>true, 'rtsp_port'=>8554, 'channel'=>2,
            'revision'=>(string) \Illuminate\Support\Str::uuid(), 'state'=>'connected',
            'checked_at'=>now(), 'summary'=>['identity'=>['model'=>'DS-QA']],
        ], $profile));
        $account = new DeviceCredential(['device_id'=>$id, 'credential_type'=>'cctv-isapi']);
        $account->username = 'qa-user';
        $account->secret = 'qa-secret';
        $account->fill($credential)->save();

        return $record;
    }

    public function test_live_view_dry_run_and_enable_after_password_provisioning(): void
    {
        Http::fake([self::CHECK=>Http::response(self::VERIFIED),self::INFO=>Http::response(self::IDENTITY)]);
        $this->assertSame('saved',$this->runProvision(['known-one']));
        $before = CctvProfile::findOrFail(1);
        $credentials = (array) DB::table('device_credentials')->first();
        $this->artisan('cctv:live-view',['--dry-run'=>true])
            ->expectsOutputToContain('Total CCTV: 1 | Target: 1 | Sudah aktif: 0')->assertSuccessful();
        $this->assertFalse($before->fresh()->live_enabled);
        $this->artisan('cctv:live-view')
            ->expectsOutputToContain('Diaktifkan: 1 | Dilewati: 0 | Error: 0')->assertSuccessful();
        $after = $before->fresh();
        $this->assertTrue($after->live_enabled);
        $this->assertSame($before->summary,$after->summary);
        $this->assertSame($before->state,$after->state);
        $this->assertSame($before->checked_at->timestamp,$after->checked_at->timestamp);
        $this->assertSame($before->channel,$after->channel);
        $this->assertSame($credentials,(array) DB::table('device_credentials')->first());
        $this->assertNotSame($before->revision,$after->revision);
        $this->artisan('cctv:live-view')
            ->expectsOutputToContain('Diaktifkan: 0 | Dilewati: 1 | Error: 0')->assertSuccessful();
        $this->assertSame($after->revision,$after->fresh()->revision);
        // Only original provisioning made HTTP requests; the enable command did not.
        Http::assertSentCount(2);
    }

    public function test_live_view_bulk_skips_invalid_or_unverified_profiles_and_non_cameras(): void
    {
        $this->liveViewFixture(1);
        foreach (range(2, 9) as $id) {
            $this->camera($id, $id === 6 ? '169.254.169.254' : '192.168.2.'.(50+$id),
                $id === 9 ? 'offline' : 'online', true, $id === 7 ? 2 : 1);
        }
        $disabled = $this->liveViewFixture(2,['enabled'=>false]);
        $unverified = $this->liveViewFixture(3,['state'=>null]);
        $expired = $this->liveViewFixture(4,[],['expires_at'=>now()->subMinute()]);
        $active = $this->liveViewFixture(5,['live_enabled'=>true]);
        $this->liveViewFixture(6);
        $this->liveViewFixture(7);
        $this->liveViewFixture(8,[],['rotated_at'=>now()->addMinute()]);
        $this->liveViewFixture(9);

        $this->artisan('cctv:live-view')
            ->expectsOutputToContain('Total CCTV: 8 | Target: 2 | Sudah aktif: 1')
            ->expectsOutputToContain('Diaktifkan: 2 | Dilewati: 6 | Error: 0')->assertSuccessful();
        $this->assertSame([1,5,9], CctvProfile::query()->where('live_enabled',true)->orderBy('device_id')->pluck('device_id')->all());
        $this->assertSame($active->revision,$active->fresh()->revision);
        $this->assertSame($disabled->revision,$disabled->fresh()->revision);
        $this->assertSame($unverified->revision,$unverified->fresh()->revision);
        $this->assertSame($expired->revision,$expired->fresh()->revision);
        Http::assertNothingSent();
    }

    public function test_live_view_command_respects_selected_device_and_preserves_stream_settings(): void
    {
        $one = $this->liveViewFixture(1);
        $this->camera(2,'192.168.2.51');
        $two = $this->liveViewFixture(2);
        $this->artisan('cctv:live-view',['--device'=>2])->assertSuccessful();
        $this->assertFalse($one->fresh()->live_enabled);
        $this->assertTrue($two->fresh()->live_enabled);
        $this->assertSame(8554,$two->fresh()->rtsp_port);
        $this->assertSame(2,$two->fresh()->channel);
        $this->artisan('cctv:live-view',['--device'=>0])->assertFailed();
        $this->artisan('cctv:live-view',['--device'=>999])->assertFailed();
        Http::assertNothingSent();
    }

    public function test_live_view_respects_approved_cidr_and_runtime_ui_setting(): void
    {
        $this->camera(2,'198.51.100.12');
        $p = $this->liveViewFixture(2);
        config(['cmdb.cctv.approved_cidrs'=>['198.51.100.0/24'],'cmdb.cctv.additional_cidrs'=>[]]);
        Schema::create('pengaturans',function (Blueprint $t): void {
            $t->id(); $t->string('nama'); $t->text('nilai');
        });
        $this->artisan('cctv:live-view',['--device'=>2])->expectsOutputToContain('Target: 0')->assertSuccessful();
        $this->assertFalse($p->fresh()->live_enabled);
        DB::table('pengaturans')->insert([
            'nama'=>'runtime.cmdb.cctv.additional_cidrs', 'nilai'=>json_encode(['198.51.100.0/24']),
        ]);
        $this->artisan('cctv:live-view',['--device'=>2])->expectsOutputToContain('Target: 1')->assertSuccessful();
        $this->assertTrue($p->fresh()->live_enabled);
        Http::assertNothingSent();
    }
}
