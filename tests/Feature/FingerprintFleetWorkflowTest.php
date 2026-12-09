<?php

namespace Tests\Feature;

use App\Jobs\ProcessFingerprintFleetItem;
use App\Models\Device;
use App\Services\ActivityLogger;
use App\Services\FingerprintFleetService;
use App\Services\FingerprintService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class FingerprintFleetWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true, 'cache.default' => 'array']);
        DB::purge('sqlite');
        Cache::flush();
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('type_devices', function (Blueprint $table): void {
            $table->id(); $table->string('nama');
        });
        Schema::create('ip_addresses', function (Blueprint $table): void {
            $table->id(); $table->string('nama');
        });
        Schema::create('devices', function (Blueprint $table): void {
            $table->id(); $table->string('nama'); $table->unsignedBigInteger('type_device_id');
            $table->unsignedBigInteger('ip_address_id')->nullable();
            $table->boolean('auto_reboot_enabled')->default(false);
            $table->timestamp('last_auto_reboot_at')->nullable(); $table->timestamps();
        });
        Schema::create('device_interfaces', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('device_id'); $table->unsignedBigInteger('ip_address_id')->nullable();
            $table->boolean('is_management')->default(false);
        });
        (require database_path('migrations/2024_04_02_105858_create_jobs_table.php'))->up();
        (require database_path('migrations/2026_10_13_000000_create_fingerprint_management_tables.php'))->up();
        (require database_path('migrations/2026_12_04_000001_create_fingerprint_fleet_tables.php'))->up();
        (require database_path('migrations/2026_12_04_000003_add_fingerprint_protocol_diagnostics.php'))->up();
        (require database_path('migrations/2026_12_04_000004_create_fingerprint_connection_profiles.php'))->up();
        DB::table('type_devices')->insert(['id' => 1, 'nama' => 'Finger Print']);
        DB::table('ip_addresses')->insert(['id' => 1, 'nama' => '192.0.2.5']);
        DB::table('devices')->insert(['id' => 1, 'nama' => 'Synthetic fingerprint', 'type_device_id' => 1, 'ip_address_id' => 1, 'auto_reboot_enabled' => true]);
        $logger = Mockery::mock(ActivityLogger::class);
        $logger->shouldReceive('log')->andReturnNull();
        $this->app->instance(ActivityLogger::class, $logger);
        $settings = FingerprintFleetService::normalize(['enabled' => true, 'post_reboot' => true, 'notify' => false]);
        DB::table('fingerprint_settings')->insert(['id' => 1, 'configuration' => json_encode($settings)]);
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 4)->setTime(3, 0));
    }

    private function startRun(string $key = 'synthetic:1'): object
    {
        $result = app(FingerprintFleetService::class)->start('reboot', null, 'legacy', [1], null, $key);
        $this->assertSame(1, $result['queued']);
        return DB::table('fingerprint_fleet_items')->where('run_id', $result['id'])->first();
    }

    private function item(int $id): object
    {
        return DB::table('fingerprint_fleet_items')->find($id);
    }

    public function test_explicit_configured_type_codes_control_fleet_and_single_device_consistently(): void
    {
        Schema::table('type_devices', function (Blueprint $table): void {
            $table->string('kode')->nullable();
        });
        DB::table('type_devices')->where('id',1)->update(['kode'=>'old-fingerprint']);
        DB::table('type_devices')->insert(['id'=>2,'nama'=>'Mesin Presensi','kode'=>'FP-QA']);
        DB::table('devices')->insert(['id'=>2,'nama'=>'New device type','type_device_id'=>2]);
        $this->assertSame([1], FingerprintFleetService::devices()->pluck('id')->all());
        config(['cmdb.fingerprint.type_codes'=>['fp-qa']]);
        $this->assertSame([2], FingerprintFleetService::devices()->pluck('id')->all());
        $this->assertFalse(\App\Support\FingerprintDevice::isSupported(Device::findOrFail(1)));
        $this->assertTrue(\App\Support\FingerprintDevice::isSupported(Device::findOrFail(2)));
        config(['cmdb.fingerprint.type_codes'=>[], 'cmdb.fingerprint.legacy_type_tokens'=>['%']]);
        $this->assertSame([], FingerprintFleetService::devices()->pluck('id')->all());
        $this->assertFalse(\App\Support\FingerprintDevice::isSupported(Device::findOrFail(2)));
    }

    public function test_post_reboot_waits_for_protocol_then_verifies_clock_and_rejects_replays(): void
    {
        $item = $this->startRun();
        $this->assertSame(1, DB::table('jobs')->where('queue','fingerprint')->count());
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('restart')->once()->with(Mockery::type(Device::class));
        $service->shouldReceive('readClockDrift')->once()->andThrow(new RuntimeException('Booting'));
        $service->shouldReceive('readClockDrift')->once()->andReturn(12);
        $service->shouldReceive('syncClockVerified')->once()->andReturn(['before' => 12, 'after' => 1, 'corrected' => true]);

        (new ProcessFingerprintFleetItem($item->id, 0))->handle($service);
        $this->assertSame('waiting', $this->item($item->id)->status);
        $this->assertSame(1, (int) $this->item($item->id)->generation);
        (new ProcessFingerprintFleetItem($item->id, 0))->handle($service);
        $this->assertSame('waiting', $this->item($item->id)->status);

        $this->travel(30)->seconds();
        (new ProcessFingerprintFleetItem($item->id, 1))->handle($service);
        $this->assertSame('waiting', $this->item($item->id)->status);
        $this->assertSame(2, (int) $this->item($item->id)->generation);
        $this->travel(15)->seconds();
        (new ProcessFingerprintFleetItem($item->id, 2))->handle($service);
        $this->assertSame('success', $this->item($item->id)->status);
        $this->assertSame(1, (int) $this->item($item->id)->drift_after);
        (new ProcessFingerprintFleetItem($item->id, 2))->handle($service);
        $this->assertSame(3, DB::table('jobs')->count());
    }

    public function test_expired_post_reboot_does_not_send_clock_or_repeat_reboot(): void
    {
        $item = $this->startRun();
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('restart')->once();
        $service->shouldNotReceive('readClockDrift');
        $service->shouldNotReceive('syncClockVerified');
        (new ProcessFingerprintFleetItem($item->id, 0))->handle($service);
        $this->travel(301)->seconds();
        (new ProcessFingerprintFleetItem($item->id, 1))->handle($service);
        $this->assertSame('timeout', $this->item($item->id)->status);
    }

    public function test_reboot_uncertain_is_not_replayed_or_scheduled_again_during_cooldown(): void
    {
        $item = $this->startRun();
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('restart')->once()->andThrow(new RuntimeException('No ACK'));
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $this->assertSame('uncertain', $this->item($item->id)->status);
        $result = app(FingerprintFleetService::class)->start('reboot', null, 'legacy', [1], null, 'synthetic:2');
        $this->assertSame(0, $result['queued']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_enqueue_failure_rolls_back_the_manifest(): void
    {
        Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Queue insert failure'));
        try {
            $this->startRun();
            $this->fail('Expected dispatch failure');
        } catch (RuntimeException $e) {
            $this->assertSame('Queue insert failure', $e->getMessage());
        }
        $this->assertSame(0, DB::table('fingerprint_fleet_runs')->count());
        $this->assertSame(0, DB::table('fingerprint_fleet_items')->count());
    }

    public function test_duplicate_schedule_key_does_not_enqueue_again(): void
    {
        $this->startRun();
        $result = app(FingerprintFleetService::class)->start('reboot', null, 'legacy', [1], null, 'synthetic:1');
        $this->assertSame(0, $result['queued']);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_queued_target_cannot_follow_a_changed_ip(): void
    {
        $item = $this->startRun();
        $this->assertSame('192.0.2.5', $item->target_ip);
        DB::table('ip_addresses')->where('id', 1)->update(['nama' => '192.0.2.6']);
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldNotReceive('restart');
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $this->assertSame('failed', $this->item($item->id)->status);
    }

    public function test_duplicate_management_address_is_skipped_even_for_one_selected_device(): void
    {
        DB::table('devices')->insert(['id' => 2, 'nama' => 'Duplicate', 'type_device_id' => 1, 'ip_address_id' => 1, 'auto_reboot_enabled' => true]);
        $result = app(FingerprintFleetService::class)->start('reboot', null, 'legacy', [1], null, 'synthetic:1');
        $this->assertSame(0, $result['queued']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertStringContainsString('lebih dari satu', DB::table('fingerprint_fleet_items')->value('message'));
    }

    public function test_post_reboot_cannot_follow_changed_endpoint_or_run_early(): void
    {
        $item = $this->startRun();
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('restart')->once();
        $service->shouldNotReceive('readClockDrift');
        $service->shouldNotReceive('syncClockVerified');
        (new ProcessFingerprintFleetItem($item->id, 0))->handle($service);
        // A premature delivery does not perform a readiness check.
        (new ProcessFingerprintFleetItem($item->id, 1))->handle($service);
        $this->assertSame('waiting', $this->item($item->id)->status);
        DB::table('ip_addresses')->where('id', 1)->update(['nama' => '192.0.2.6']);
        $this->travel(30)->seconds();
        (new ProcessFingerprintFleetItem($item->id, 1))->handle($service);
        $this->assertSame('failed', $this->item($item->id)->status);
    }

    public function test_master_off_during_legacy_recovery_preserves_sent_status_and_cooldown(): void
    {
        $item = $this->startRun();
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('restart')->once();
        $service->shouldNotReceive('readClockDrift');
        $service->shouldNotReceive('syncClockVerified');
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $settings = FingerprintFleetService::normalize(['enabled' => false, 'post_reboot' => true, 'notify' => false]);
        DB::table('fingerprint_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        $this->travel(30)->seconds();
        (new ProcessFingerprintFleetItem($item->id, 1))->handle($service);
        $this->assertSame('sent', $this->item($item->id)->status);
        $result = app(FingerprintFleetService::class)->start('reboot', null, 'legacy', [1], null, 'synthetic:2');
        $this->assertSame(0, $result['queued']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_disabling_a_custom_schedule_after_reboot_keeps_cooldown(): void
    {
        $settings = FingerprintFleetService::normalize([
            'enabled' => true, 'post_reboot' => true, 'notify' => false,
            'schedules' => ['reboot' => ['enabled' => true]],
        ]);
        DB::table('fingerprint_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        $result = app(FingerprintFleetService::class)->start('reboot', null, 'scheduled', [1], null, 'synthetic:custom');
        $item = DB::table('fingerprint_fleet_items')->where('run_id', $result['id'])->first();
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('restart')->once();
        $service->shouldNotReceive('readClockDrift');
        $service->shouldNotReceive('syncClockVerified');
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $settings['schedules']['reboot']['enabled'] = false;
        DB::table('fingerprint_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        $this->travel(30)->seconds();
        (new ProcessFingerprintFleetItem($item->id, 1))->handle($service);
        $this->assertSame('sent', $this->item($item->id)->status);
        $result = app(FingerprintFleetService::class)->start('reboot', null, 'legacy', [1], null, 'synthetic:legacy');
        $this->assertSame(0, $result['queued']);
    }

    private function startProbe(string $operation): object
    {
        $settings = FingerprintFleetService::normalize(['enabled' => true, 'notify' => false,
            'schedules' => [$operation => ['enabled' => true]]]);
        DB::table('fingerprint_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        $result = app(FingerprintFleetService::class)->start($operation, null, 'scheduled', [1], null, 'probe:'.$operation);
        $this->assertSame(1, $result['queued']);
        return DB::table('fingerprint_fleet_items')->where('run_id', $result['id'])->first();
    }

    public function test_connection_does_not_require_clock_or_modify_clock_snapshot(): void
    {
        $item = $this->startProbe('connection');
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('checkConnection')->once();
        $service->shouldNotReceive('readClockDrift');
        $service->shouldNotReceive('syncClockVerified');
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $snapshot = DB::table('fingerprint_device_snapshots')->first();
        $this->assertSame('success', $this->item($item->id)->status);
        $this->assertSame('authorized', $snapshot->protocol_state);
        $this->assertNull($snapshot->clock_ready);
        $this->assertNull($snapshot->clock_checked_at);
    }

    public function test_unauthorized_response_is_not_labeled_offline_or_success(): void
    {
        $item = $this->startProbe('connection');
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('checkConnection')->once()->andThrow(new \App\Support\FingerprintProtocolException('CONNECT', 'unauthorized', 'ACK=2005'));
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $snapshot = DB::table('fingerprint_device_snapshots')->first();
        $this->assertSame('failed', $this->item($item->id)->status);
        $this->assertSame('unauthorized', $snapshot->protocol_state);
        $this->assertStringContainsString('ACK=2005', $this->item($item->id)->message);
    }

    public function test_clock_failure_does_not_make_authorized_connection_offline(): void
    {
        $item = $this->startProbe('drift');
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('readClockDrift')->once()->andThrow(new \App\Support\FingerprintProtocolException('GET_TIME', 'rejected', 'Reply ID tidak valid.'));
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $snapshot = DB::table('fingerprint_device_snapshots')->first();
        $this->assertSame('failed', $this->item($item->id)->status);
        $this->assertSame('authorized', $snapshot->protocol_state);
        $this->assertSame(0, (int) $snapshot->clock_ready);
        $this->assertStringContainsString('Reply ID', $snapshot->clock_error);
    }

    public function test_smart_clock_run_records_no_change_when_within_tolerance(): void
    {
        $item = $this->startProbe('clock');
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('syncClockVerified')->once()->with(Mockery::type(Device::class), null, 3)
            ->andReturn(['before' => -2, 'after' => -2, 'corrected' => false]);
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $result = $this->item($item->id);
        $this->assertSame('success', $result->status);
        $this->assertSame(0, (int) $result->records);
        $this->assertStringContainsString('tidak ada penulisan', $result->message);
    }

    public function test_failed_readback_is_recorded_as_failure_not_success(): void
    {
        $item = $this->startProbe('clock');
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('syncClockVerified')->once()->andReturn(['before' => 20, 'after' => 12, 'corrected' => true]);
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $result = $this->item($item->id);
        $this->assertSame('failed', $result->status);
        $this->assertSame(12, (int) $result->drift_after);
        $this->assertSame(1, (int) $result->records);
        $this->assertStringContainsString('Tidak ada penulisan ulang otomatis', $result->message);
    }

    public function test_untrusted_reference_preserves_network_state_and_marks_clock_untrusted(): void
    {
        $item = $this->startProbe('clock');
        DB::table('fingerprint_device_snapshots')->insert([
            'device_id' => 1, 'protocol_ok' => true, 'protocol_state' => 'authorized',
            'protocol_checked_at' => now(), 'clock_ready' => true, 'clock_probe_at' => now(),
            'time_drift_seconds' => 1, 'clock_checked_at' => now(),
        ]);
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('syncClockVerified')->once()
            ->andThrow(new \App\Support\ServerClockUntrusted('NTP server: synthetic unsynchronized'));
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $snapshot = DB::table('fingerprint_device_snapshots')->first();
        $this->assertSame('failed', $this->item($item->id)->status);
        $this->assertSame('authorized', $snapshot->protocol_state);
        $this->assertNull($snapshot->clock_ready);
        $this->assertSame(1, (int) $snapshot->time_drift_seconds);
        $this->assertStringStartsWith('NTP server: ', $snapshot->clock_error);
    }

    public function test_connection_recovery_enqueues_one_existing_clock_job_and_no_reboot(): void
    {
        $item = $this->startProbe('connection');
        $settings = FingerprintFleetService::normalize(['enabled' => true, 'notify' => false,
            'schedules' => ['connection' => ['enabled' => true], 'clock' => ['enabled' => true]]]);
        DB::table('fingerprint_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        DB::table('fingerprint_device_snapshots')->insert([
            'device_id' => 1, 'protocol_ok' => false, 'protocol_state' => 'no_response',
            'protocol_checked_at' => now()->subMinutes(15),
        ]);
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('checkConnection')->once();
        $service->shouldNotReceive('restart');
        $service->shouldNotReceive('syncClockVerified');
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $this->assertSame('success', $this->item($item->id)->status);
        $run = DB::table('fingerprint_fleet_runs')->where('schedule_key', 'clock-recovery:'.$item->id)->first();
        $this->assertNotNull($run);
        $this->assertSame('clock', $run->operation);
        $this->assertSame(1, DB::table('fingerprint_fleet_items')->where('run_id', $run->id)->where('status','queued')->count());
        $this->assertSame(2, DB::table('jobs')->count());

        // Disabling recovery after enqueue also prevents execution.
        $settings['clock_on_reconnect'] = false;
        DB::table('fingerprint_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        $recovery = DB::table('fingerprint_fleet_items')->where('run_id', $run->id)->first();
        (new ProcessFingerprintFleetItem($recovery->id))->handle($service);
        $this->assertSame('skipped', $this->item($recovery->id)->status);
    }

    public function test_recovery_respects_clock_schedule_exclusion(): void
    {
        $item = $this->startProbe('connection');
        $settings = FingerprintFleetService::normalize(['enabled' => true, 'notify' => false,
            'schedules' => ['connection' => ['enabled' => true], 'clock' => ['enabled' => true, 'exclude' => [1]]]]);
        DB::table('fingerprint_settings')->where('id', 1)->update(['configuration' => json_encode($settings)]);
        DB::table('fingerprint_device_snapshots')->insert([
            'device_id' => 1, 'protocol_ok' => false, 'protocol_state' => 'no_response',
            'protocol_checked_at' => now()->subMinutes(15),
        ]);
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldReceive('checkConnection')->once();
        $service->shouldNotReceive('syncClockVerified');
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $this->assertSame(1, DB::table('fingerprint_fleet_runs')->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    private function profileAdmin(bool $allowed = true): \App\Models\User
    {
        $admin = Mockery::mock(\App\Models\User::class)->makePartial();
        $admin->forceFill(['id' => 7, 'is_active' => true]);
        $admin->shouldReceive('hasRole')->with('super_admin')->andReturn($allowed);
        return $admin;
    }

    public function test_profile_is_encrypted_and_form_never_returns_secret(): void
    {
        $device = Device::findOrFail(1);
        $settings = app(\App\Services\FingerprintConnectionSettings::class);
        $admin = $this->profileAdmin();
        $settings->save($device, $admin, ['port' => 4380, 'new_comm_key' => '123456']);
        $row = DB::table('fingerprint_connection_profiles')->where('device_id', 1)->first();
        // Query builder returns the actual ciphertext, not the decrypted cast.
        $this->assertNotNull($row->comm_key);
        $this->assertNotSame('123456', $row->comm_key);
        $profile = \App\Models\FingerprintConnectionProfile::query()->findOrFail(1);
        $this->assertSame('123456', $profile->comm_key);
        $this->assertArrayNotHasKey('comm_key', $profile->toArray());
        $this->assertSame(['port' => 4380, 'new_comm_key' => null, 'clear_comm_key' => false], $settings->formData($device, $admin));
        $revision = $profile->revision;
        $settings->save($device, $admin, ['port' => 4380, 'new_comm_key' => '']);
        $this->assertSame($revision, $profile->fresh()->revision);
        $this->assertSame('123456', $profile->fresh()->comm_key);
        $settings->save($device, $admin, ['port' => 4380, 'new_comm_key' => '0']);
        $this->assertSame('0', $profile->fresh()->comm_key);
        $settings->save($device, $admin, ['port' => 4380, 'clear_comm_key' => true]);
        $this->assertNull($profile->fresh()->comm_key);
    }

    public function test_non_admin_cannot_set_profile(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Services\FingerprintConnectionSettings::class)->save(Device::findOrFail(1), $this->profileAdmin(false), ['port' => 4370, 'new_comm_key' => '1234']);
    }

    public function test_queued_operation_cannot_follow_changed_key_or_port(): void
    {
        $settings = app(\App\Services\FingerprintConnectionSettings::class);
        $admin = $this->profileAdmin();
        $device = Device::findOrFail(1);
        $settings->save($device, $admin, ['port' => 4380, 'new_comm_key' => '1234']);
        $item = $this->startProbe('connection');
        $profile = \App\Models\FingerprintConnectionProfile::query()->findOrFail(1);
        $this->assertSame(4380, (int) $item->target_port);
        $this->assertSame($profile->revision, $item->target_config_revision);
        $this->assertStringNotContainsString('comm_key', DB::table('jobs')->value('payload'));
        $settings->save($device, $admin, ['port' => 4380, 'new_comm_key' => '5678']);
        $service = Mockery::mock(FingerprintService::class);
        $service->shouldNotReceive('checkConnection');
        (new ProcessFingerprintFleetItem($item->id))->handle($service);
        $this->assertSame('failed', $this->item($item->id)->status);
        $this->assertStringContainsString('kredensial berubah', $this->item($item->id)->message);
    }
}
