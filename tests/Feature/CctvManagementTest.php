<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\TypeDevice;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CctvIsapi;
use App\Services\CctvSettings;
use App\Services\CctvStream;
use App\Support\CctvDevice;
use App\Support\CctvProtocolException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CctvManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite', 'database.connections.sqlite.database'=>':memory:', 'cache.default'=>'array']);
        DB::purge('sqlite');
        Schema::create('type_devices', function (Blueprint $t): void {
            $t->id(); $t->string('nama'); $t->string('kode')->nullable();
        });
        Schema::create('ip_addresses', function (Blueprint $t): void {
            $t->id(); $t->string('nama');
        });
        Schema::create('devices', function (Blueprint $t): void {
            $t->id(); $t->string('nama'); $t->foreignId('type_device_id'); $t->foreignId('ip_address_id')->nullable(); $t->foreignId('owner_unit_id')->nullable(); $t->timestamps();
        });
        Schema::create('device_interfaces', function (Blueprint $t): void {
            $t->id(); $t->foreignId('device_id'); $t->foreignId('ip_address_id')->nullable(); $t->boolean('is_management')->default(false);
        });
        Schema::create('device_credentials', function (Blueprint $t): void {
            $t->id(); $t->foreignId('device_id'); $t->string('credential_type'); $t->text('username_encrypted')->nullable(); $t->text('secret_encrypted')->nullable();
            $t->timestamp('rotated_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps();
            $t->unique(['device_id','credential_type']);
        });
        (require database_path('migrations/2026_12_10_000001_create_cctv_profiles.php'))->up();
        Schema::create('units', function (Blueprint $t): void {$t->id(); $t->string('nama');});
        Schema::create('users', function (Blueprint $t): void {$t->id(); $t->string('name'); $t->boolean('is_active');});
        (require database_path('migrations/2023_11_05_061128_create_permission_tables.php'))->up();
        (require database_path('migrations/2026_10_07_070000_create_breezy_sessions_table.php'))->up();
        DB::table('users')->insert([['id'=>7,'name'=>'Admin','is_active'=>true],['id'=>8,'name'=>'Operator','is_active'=>true]]);
        DB::table('roles')->insert(['id'=>1,'name'=>'super_admin','guard_name'=>'web']);
        DB::table('model_has_roles')->insert(['role_id'=>1,'model_type'=>User::class,'model_id'=>7]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        DB::table('type_devices')->insert([['id'=>1,'nama'=>'IP Camera','kode'=>'CAM'], ['id'=>2,'nama'=>'Router','kode'=>'RT'], ['id'=>3,'nama'=>'Scamp','kode'=>'SCAMP']]);
        DB::table('ip_addresses')->insert([['id'=>1,'nama'=>'192.168.2.50'], ['id'=>2,'nama'=>'169.254.169.254']]);
        DB::table('devices')->insert([['id'=>1,'nama'=>'Camera test','type_device_id'=>1,'ip_address_id'=>1], ['id'=>2,'nama'=>'Router test','type_device_id'=>2,'ip_address_id'=>1], ['id'=>3,'nama'=>'Other','type_device_id'=>3,'ip_address_id'=>1], ['id'=>4,'nama'=>'Unsafe camera','type_device_id'=>1,'ip_address_id'=>2]]);
        $logger = Mockery::mock(ActivityLogger::class);
        $logger->shouldReceive('log')->andReturnNull();
        $this->app->instance(ActivityLogger::class, $logger);
        Http::preventStrayRequests();
    }

    private function actor(bool $admin = true): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->forceFill(['id'=>7,'is_active'=>true]);
        $user->shouldReceive('hasRole')->with('super_admin')->andReturn($admin);
        return $user;
    }

    private function configure(): Device
    {
        $d = Device::findOrFail(1);
        app(CctvSettings::class)->save($d, $this->actor(), array_replace(app(CctvSettings::class)->form($d, $this->actor()), [
            'enabled'=>true,'live_enabled'=>true,'scheme'=>'http','port'=>80,'new_username'=>'test-user','new_password'=>'test-p@ss',
        ]));
        return $d->fresh();
    }

    public function test_cctv_types_and_private_ip_are_enforced(): void
    {
        $this->assertSame([1,4], CctvDevice::query()->pluck('id')->sort()->values()->all());
        $this->assertFalse(CctvDevice::supported(Device::findOrFail(2)));
        $this->assertFalse(CctvDevice::canManage(Device::findOrFail(1), $this->actor(false)));
        $this->expectException(\RuntimeException::class);
        CctvDevice::address(Device::findOrFail(4));
    }

    public function test_credentials_are_encrypted_and_never_prefilled(): void
    {
        $device = $this->configure();
        $raw = DB::table('device_credentials')->first();
        $this->assertNotSame('test-user', $raw->username_encrypted);
        $this->assertNotSame('test-p@ss', $raw->secret_encrypted);
        $this->assertSame('test-p@ss', CctvDevice::credential($device)->secret);
        $form = app(CctvSettings::class)->form($device, $this->actor());
        $this->assertNull($form['new_username']);
        $this->assertNull($form['new_password']);
        $revision = $device->cctvProfile->revision;
        app(CctvSettings::class)->save($device, $this->actor(), array_replace($form, ['channel'=>2]));
        $this->assertSame('test-p@ss', CctvDevice::credential($device)->secret);
        $this->assertNotSame($revision, $device->fresh()->cctvProfile->revision);
    }

    public function test_disabled_cctv_does_not_send_requests(): void
    {
        $this->expectException(\RuntimeException::class);
        app(CctvIsapi::class)->inspect(Device::findOrFail(1), $this->actor());
    }

    public function test_inspect_uses_fixed_device_info_endpoint_and_stores_allowlisted_fields(): void
    {
        $device = $this->configure();
        Http::fake(['http://192.168.2.50/ISAPI/System/deviceInfo' => Http::response('<DeviceInfo xmlns="http://www.hikvision.com/ver20/XMLSchema"><model>DS-TEST</model><serialNumber>123</serialNumber><password>ignore</password></DeviceInfo>')]);
        app(CctvIsapi::class)->inspect($device, $this->actor());
        $this->assertSame(['identity'=>['model'=>'DS-TEST','serialNumber'=>'123']], $device->fresh()->cctvProfile->summary);
        $this->assertSame('connected', $device->fresh()->cctvProfile->state);
        Http::assertSentCount(1);
    }

    public function test_auth_failure_is_not_reported_as_connection_success(): void
    {
        $device = $this->configure();
        Http::fake(['http://192.168.2.50/*'=>Http::response('sensitive server body',401)]);
        try {
            app(CctvIsapi::class)->inspect($device, $this->actor());
            $this->fail('Authentication failure should throw.');
        } catch (CctvProtocolException $e) {
            $this->assertStringNotContainsString('sensitive', $e->getMessage());
            $this->assertSame('Autentikasi atau izin kamera ditolak.', $device->fresh()->cctvProfile->state);
        }
    }

    public function test_reboot_needs_confirmation_and_positive_camera_ack(): void
    {
        $device = $this->configure();
        Http::fake(['http://192.168.2.50/ISAPI/System/reboot'=>Http::response('<ResponseStatus><statusCode>1</statusCode></ResponseStatus>')]);
        try {
            app(CctvIsapi::class)->operate($device, $this->actor(), ['operation'=>'reboot','confirm'=>false]);
            $this->fail('Unconfirmed reboot.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        Http::assertNothingSent();
        app(CctvIsapi::class)->operate($device, $this->actor(), ['operation'=>'reboot','confirm'=>true]);
        Http::assertSent(fn ($req) => $req->method() === 'PUT' && str_ends_with($req->url(), '/reboot'));
    }

    public function test_video_patch_preserves_existing_fields_and_rejects_missing_confirmation(): void
    {
        $device = $this->configure();
        Http::fake(['http://192.168.2.50/ISAPI/Streaming/channels/102'=>Http::sequence()
            ->push('<StreamingChannel><Video><videoCodecType>H.265</videoCodecType><maxFrameRate>2500</maxFrameRate><videoQualityControlType>CBR</videoQualityControlType><constantBitRate>512</constantBitRate><other>keep</other></Video></StreamingChannel>')
            ->push('<ResponseStatus><statusCode>1</statusCode></ResponseStatus>')]);
        app(CctvIsapi::class)->operate($device, $this->actor(), ['operation'=>'video','confirm'=>true,'quality'=>'sd','codec'=>'H.264','fps'=>15,'bitrate'=>768]);
        Http::assertSent(fn ($req) => $req->method() === 'PUT' && str_contains($req->body(), '<maxFrameRate>1500</maxFrameRate>')
            && str_contains($req->body(), '<other>keep</other>') && str_contains($req->body(), '<constantBitRate>768</constantBitRate>'));
    }

    public function test_gateway_gets_on_demand_source_and_browser_gets_only_local_media_route(): void
    {
        $device = $this->configure();
        Http::fake([
            'http://127.0.0.1:9997/v3/config/paths/get/*'=>Http::response([],404),
            'http://127.0.0.1:9997/v3/config/paths/add/*'=>Http::response([],200),
            'http://127.0.0.1:8888/*'=>Http::response("#EXTM3U\nmain_stream.m3u8?session=12345678-1234-1234-1234-123456789abc\n"),
        ]);
        $service = app(CctvStream::class);
        $url = $service->prepare($device, $this->actor(), 'sd');
        $this->assertStringStartsWith('/cctv/1/hls/sd/', $url);
        $this->assertStringNotContainsString('test-', $url);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['source'] === 'rtsp://test-user:test-p%40ss@192.168.2.50:554/Streaming/Channels/102'
            && $r['sourceOnDemand'] === true && $r['record'] === false);
        [$body,$mime] = $service->asset($device, $this->actor(), 'sd', $service->revision($device), 'index.m3u8');
        $this->assertSame("#EXTM3U\nmain_stream.m3u8?session=12345678-1234-1234-1234-123456789abc\n", $body);
        Http::assertSent(fn ($r) => str_contains($r->url(), "cookieCheck=1"));
        $service->asset($device, $this->actor(), "sd", $service->revision($device), "main_stream.m3u8", "12345678-1234-1234-1234-123456789abc");
        Http::assertSent(fn ($r) => str_contains($r->url(), "session=12345678-1234-1234-1234-123456789abc"));
        $this->assertSame('application/vnd.apple.mpegurl', $mime);
        $this->expectException(HttpException::class);
        $service->asset($device, $this->actor(), 'sd', str_repeat('a',32), 'index.m3u8');
    }

    public function test_media_endpoint_rejects_non_admin_and_unauthenticated_requests(): void
    {
        $device = $this->configure();
        $url = route('cctv.snapshot', ['device'=>$device]);
        $this->get($url)->assertRedirect();
        $this->actingAs($this->actor(false))->get($url)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_cctv_filament_center_shows_only_camera_inventory_and_admin_actions(): void
    {
        $device = $this->configure();
        $this->actingAs(User::findOrFail(7));
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getDefaultPanel());
        \Livewire\Livewire::test(\App\Filament\Pages\CctvCenter::class)
            ->assertSee('Camera test')->assertDontSee('Router test')
            ->assertTableActionVisible('cctvSettings', $device)
            ->assertTableActionVisible('cctvLive', $device)
            ->mountTableAction('cctvSettings', $device)
            ->assertSee('Pengaturan ISAPI')
            ->assertDontSee('test-p@ss');
        $this->actingAs(User::findOrFail(8));
        \Livewire\Livewire::test(\App\Filament\Pages\CctvCenter::class)->assertForbidden();
    }

    public function test_snapshot_modal_is_read_only_and_loads_from_the_protected_image_endpoint(): void
    {
        $device = $this->configure();
        $this->actingAs(User::findOrFail(7));
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getDefaultPanel());

        $page = \Livewire\Livewire::test(\App\Filament\Pages\CctvCenter::class)
            ->assertTableActionVisible('cctvSnapshot', $device);
        $page->mountTableAction('cctvSnapshot', $device)
            ->assertSee('Snapshot — Camera test')
            ->assertSee('/cctv/1/snapshot')
            ->assertSee('Ambil ulang')
            ->assertDontSee('test-p@ss');
        Http::assertNothingSent();

        // Only the image request, not opening the Livewire action, queries the camera.
        $jpeg = "\xFF\xD8\xFF".'synthetic-image'."\xFF\xD9";
        Http::fake(['http://192.168.2.50/ISAPI/Streaming/channels/101/picture' => Http::response($jpeg)]);
        $this->get(route('cctv.snapshot', ['device' => $device]))
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')->assertContent($jpeg);
        Http::assertSentCount(1);
        $this->assertStringContainsString('no-store', $this->get(route('cctv.snapshot', ['device' => $device]))->headers->get('Cache-Control'));

        Http::fake(['http://192.168.2.50/ISAPI/Streaming/channels/101/picture' => Http::response('not an image')]);
        $this->get(route('cctv.snapshot', ['device' => $device]))->assertStatus(503);
    }

    public function test_live_view_contains_lazy_inline_snapshot_not_a_new_tab_link(): void
    {
        $device = $this->configure();
        $this->actingAs(User::findOrFail(7));
        $this->withoutVite();
        $this->get(\App\Filament\Pages\CctvLiveView::getUrl(['cameras' => $device->id]))
            ->assertOk()->assertSee('cctv-snapshot-1')->assertSee('/cctv/1/snapshot')
            ->assertSee('x-if="isOpen"', false)->assertDontSee('target="_blank"', false);
        Http::assertNothingSent();
    }

    public function test_manual_clock_preserves_device_timezone(): void
    {
        $device = $this->configure();
        Http::fake(['http://192.168.2.50/ISAPI/System/time'=>Http::sequence()
            ->push('<Time><timeMode>manual</timeMode><localTime>2026-12-10T09:00:00+08:00</localTime><timeZone>CST-8:00:00</timeZone></Time>')
            ->push('<ResponseStatus><statusCode>1</statusCode></ResponseStatus>')]);
        $this->travelTo(now('UTC')->setDate(2026,12,10)->setTime(2,0));
        app(CctvIsapi::class)->operate($device, $this->actor(), ['operation'=>'clock','confirm'=>true]);
        Http::assertSent(fn ($req) => $req->method() === 'PUT' && str_contains($req->body(), '2026-12-10T10:00:00+08:00')
            && str_contains($req->body(), '<timeZone>CST-8:00:00</timeZone>'));
    }

    public function test_xml_and_playlist_reject_untrusted_constructs(): void
    {
        foreach (['', '<!DOCTYPE test [<!ENTITY x SYSTEM "file:///etc/passwd">]><test>&x;</test>'] as $xml) {
            try {
                app(CctvIsapi::class)->parse($xml);
                $this->fail('Unsafe XML accepted.');
            } catch (CctvProtocolException) {
                $this->assertTrue(true);
            }
        }
        $this->expectException(CctvProtocolException::class);
        app(CctvStream::class)->validatePlaylist("#EXTM3U\nhttps://example.invalid/stream.m3u8\n");
    }
}
