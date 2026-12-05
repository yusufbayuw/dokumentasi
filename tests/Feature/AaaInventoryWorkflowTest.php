<?php

namespace Tests\Feature;

use App\Filament\Pages\AaaBackendConnections;
use App\Filament\Pages\AaaFreeRadius;
use App\Filament\Pages\AaaMikrotikLocal;
use App\Filament\Pages\AaaUserManager;
use App\Jobs\RefreshAaaInventory;
use App\Models\AaaBackend;
use App\Models\User;
use App\Services\AaaInventoryReader;
use App\Services\AaaInventoryService;
use App\Services\AaaLocalChangeService;
use App\Services\AaaRouterLocalWriter;
use App\Models\AaaLocalChange;
use App\Models\AaaLocalWriter;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Request;
use App\Services\ActivityLogger;
use App\Support\AaaInventoryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class AaaInventoryWorkflowTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:',
            'database.connections.sqlite.foreign_key_constraints'=>true,'cache.default'=>'array','aaa.enabled'=>true,
            'aaa.endpoints'=>['router'=>['type'=>'routeros','url'=>'https://router.example.test']]]);
        DB::purge('sqlite');
        Cache::flush();
        Schema::create('devices', function (Blueprint $t): void {$t->id();$t->string('nama');});
        Schema::create('users', function (Blueprint $t): void {$t->id();$t->string('name');$t->boolean('is_active');});
        (require database_path('migrations/2024_04_02_105858_create_jobs_table.php'))->up();
        // Reuse real auth migrations so the User model's eager-loaded Breezy
        // relation and Spatie role queries use the same schema as production.
        (require database_path('migrations/2023_11_05_061128_create_permission_tables.php'))->up();
        (require database_path('migrations/2026_10_07_070000_create_breezy_sessions_table.php'))->up();
        (require database_path('migrations/2026_12_04_000005_create_aaa_inventory_tables.php'))->up();
        (require database_path('migrations/2026_12_04_000006_create_aaa_local_change_tables.php'))->up();
        (require database_path('migrations/2026_12_05_000007_add_aaa_user_manager_details.php'))->up();
        DB::table('users')->insert([['id'=>1,'name'=>'Admin','is_active'=>true],['id'=>2,'name'=>'Operator','is_active'=>true]]);
        DB::table('roles')->insert(['id'=>1,'name'=>'super_admin','guard_name'=>'web']);
        DB::table('model_has_roles')->insert(['role_id'=>1,'model_type'=>User::class,'model_id'=>1]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin = User::findOrFail(1);
        $logger = Mockery::mock(ActivityLogger::class);
        $logger->shouldReceive('log')->andReturnNull();
        $this->app->instance(ActivityLogger::class,$logger);
    }

    private function createBackend(): AaaBackend
    {
        return app(AaaInventoryService::class)->save($this->admin, [
            'name'=>'Router test','mode'=>'mikrotik_local','endpoint_key'=>'router','username'=>'read-user',
            'new_password'=>'synthetic-only-password','enabled'=>true,
        ]);
    }

    private function reader(array $rows): AaaInventoryReader
    {
        $mock = Mockery::mock(AaaInventoryReader::class);
        $mock->shouldReceive('read')->once()->andReturn($rows);
        return $mock;
    }

    public function test_all_three_pages_are_disabled_by_default_and_protected_by_role(): void
    {
        $pages = [AaaBackendConnections::class,AaaMikrotikLocal::class,AaaUserManager::class,AaaFreeRadius::class];
        $this->actingAs(User::findOrFail(2));
        foreach ($pages as $page) {$this->assertFalse($page::canAccess());}
        $this->actingAs($this->admin);
        config(['aaa.enabled'=>false]);
        foreach ($pages as $page) {$this->assertFalse($page::canAccess());}
        config(['aaa.enabled'=>true]);
        foreach ($pages as $page) {$this->assertTrue($page::canAccess());}
    }

    public function test_encrypted_backend_and_atomic_read_only_snapshot_preserved_on_failure(): void
    {
        $backend = $this->createBackend();
        $this->assertNotSame('synthetic-only-password',DB::table('aaa_backends')->where('id',$backend->id)->value('password'));
        $this->assertArrayNotHasKey('password',$backend->toArray());
        $service = app(AaaInventoryService::class);
        $id = $service->request($this->admin,$backend->id);
        $this->assertStringNotContainsString('synthetic-only-password', DB::table('jobs')->value('payload'));
        $this->assertSame('aaa',DB::table('jobs')->value('queue'));
        $reader = $this->reader([['category'=>'hotspot_user','external_key'=>hash('sha256','*1'),'name'=>'example','profile'=>'staff','disabled'=>false]]);
        (new RefreshAaaInventory($id))->handle($service,$reader);
        (new RefreshAaaInventory($id))->handle($service,$reader);
        $this->assertSame('success',DB::table('aaa_inventory_runs')->where('id',$id)->value('status'));
        $this->assertSame('example',DB::table('aaa_inventory_entries')->value('name'));
        $next = $service->request($this->admin,$backend->id);
        $failure = Mockery::mock(AaaInventoryReader::class);
        $failure->shouldReceive('read')->once()->andThrow(new AaaInventoryException('Synthetic failure.'));
        (new RefreshAaaInventory($next))->handle($service,$failure);
        $this->assertSame('failed',DB::table('aaa_inventory_runs')->where('id',$next)->value('status'));
        $this->assertSame('example',DB::table('aaa_inventory_entries')->value('name'));
    }

    public function test_changed_endpoint_or_disabled_backend_cancels_queued_refresh(): void
    {
        $backend = $this->createBackend();
        $service = app(AaaInventoryService::class);
        $id = $service->request($this->admin,$backend->id);
        config(['aaa.endpoints.router.url'=>'https://different.example.test']);
        $reader = Mockery::mock(AaaInventoryReader::class);
        $reader->shouldNotReceive('read');
        (new RefreshAaaInventory($id))->handle($service,$reader);
        $this->assertSame('cancelled',DB::table('aaa_inventory_runs')->where('id',$id)->value('status'));
        $next = $service->request($this->admin,$backend->id);
        $service->save($this->admin,['name'=>'Router test','mode'=>'mikrotik_local','endpoint_key'=>'router','username'=>'read-user','new_password'=>null,'enabled'=>false],$backend->id);
        (new RefreshAaaInventory($next))->handle($service,$reader);
        $this->assertSame('cancelled',DB::table('aaa_inventory_runs')->where('id',$next)->value('status'));
        $this->assertSame('synthetic-only-password',$backend->fresh()->password);
    }

    public function test_non_admin_cannot_create_backend_or_request_refresh(): void
    {
        $backend = $this->createBackend();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(AaaInventoryService::class)->request(User::findOrFail(2),$backend->id);
    }

    public function test_refresh_rejects_revoked_actor_after_enqueue(): void
    {
        $backend = $this->createBackend();
        $service = app(AaaInventoryService::class);
        $id = $service->request($this->admin,$backend->id);
        DB::table('users')->where('id',1)->update(['is_active'=>false]);
        $reader = Mockery::mock(AaaInventoryReader::class);
        $reader->shouldNotReceive('read');
        (new RefreshAaaInventory($id))->handle($service,$reader);
        $this->assertSame('cancelled',DB::table('aaa_inventory_runs')->where('id',$id)->value('status'));
        $this->assertSame(0, DB::table('aaa_inventory_entries')->count());
    }

    public function test_duplicate_refresh_is_rejected_and_lock_contention_does_not_consume_job(): void
    {
        $backend = $this->createBackend();
        $service = app(AaaInventoryService::class);
        $id = $service->request($this->admin,$backend->id);
        try {
            $service->request($this->admin,$backend->id);
            $this->fail('Duplicate refresh must be rejected');
        } catch (AaaInventoryException $e) {
            $this->assertStringContainsString('masih aktif',$e->getMessage());
        }
        $lock = Cache::lock(AaaInventoryService::lockKey($backend->id),220);
        $this->assertTrue($lock->get());
        try {
            $reader = Mockery::mock(AaaInventoryReader::class);
            $reader->shouldNotReceive('read');
            $this->assertFalse($service->execute($id,$reader));
            $this->assertSame('queued',DB::table('aaa_inventory_runs')->where('id',$id)->value('status'));
        } finally {
            $lock->release();
        }
        $this->assertTrue($service->execute($id,$this->reader([])));
        $this->assertSame('success',DB::table('aaa_inventory_runs')->where('id',$id)->value('status'));
    }

    private function localBackend(): AaaBackend
    {
        config(['aaa.local_write_enabled'=>true,'aaa.local_write_rules'=>['router'=>[
            'prefix'=>'ytb-aaa-',
            'existing'=>['hotspot_user'=>['staff-existing'],'hotspot_profile'=>['staff-rate'],'system_user'=>['viewer-existing']],
            'assignments'=>['hotspot_user'=>['staff'],'ppp_secret'=>['vpn'],'system_user'=>['readonly-custom']],
            'protected'=>['emergency-admin'],
        ]]]);
        $backend = $this->createBackend();
        app(AaaLocalChangeService::class)->configureWriter($this->admin,$backend->id,[
            'username'=>'write-user','new_password'=>'synthetic-writer-secret','enabled'=>true,
        ]);
        $backend->forceFill(['last_status'=>'success','last_success_at'=>now()])->save();
        return $backend;
    }

    private function localEntry(AaaBackend $backend,string $name='staff-existing',string $category='hotspot_user',
        ?string $profile='staff',?bool $disabled=false,string $key='*A',?string $rate=null): int
    {
        return DB::table('aaa_inventory_entries')->insertGetId([
            'aaa_backend_id'=>$backend->id,'category'=>$category,'external_key'=>hash('sha256',$key),
            'name'=>$name,'profile'=>$profile,'disabled'=>$disabled,'rate_limit'=>$rate,'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public function test_local_create_uses_separate_writer_and_clears_pending_secret_before_send(): void
    {
        $backend = $this->localBackend();
        $service = app(AaaLocalChangeService::class);
        $id = $service->request($this->admin,$backend->id,'hotspot_user','create',null,[
            'name'=>'ytb-aaa-guest','profile'=>'staff','new_password'=>'synthetic-new-secret',
        ]);
        $change = AaaLocalChange::findOrFail($id);
        $this->assertSame('synthetic-new-secret',$change->secret);
        $this->assertNotSame('synthetic-new-secret',DB::table('aaa_local_changes')->where('id',$id)->value('secret'));
        $this->assertArrayNotHasKey('secret',$change->toArray());
        $this->assertArrayNotHasKey('password',AaaLocalWriter::findOrFail($backend->id)->toArray());
        $this->assertStringNotContainsString('synthetic-new-secret',DB::table('jobs')->value('payload'));
        $this->assertStringNotContainsString('synthetic-new-secret',json_encode($change->payload));
        try {
            app(AaaInventoryService::class)->request($this->admin,$backend->id);
            $this->fail('Refresh must not overlap queued mutation.');
        } catch(AaaInventoryException $e) {
            $this->assertStringContainsString('perubahan MikroTik aktif',$e->getMessage());
        }
        Http::preventStrayRequests();
        $created = false;
        $writes = 0;
        Http::fake(function(Request $r) use ($id,&$created,&$writes) {
            $path = parse_url($r->url(),PHP_URL_PATH);
            $this->assertTrue($r->hasHeader('Authorization','Basic '.base64_encode('write-user:synthetic-writer-secret')));
            if ($r->method()==='PUT') {
                $writes++;
                $this->assertSame('/rest/ip/hotspot/user',$path);
                $this->assertSame('sending',DB::table('aaa_local_changes')->where('id',$id)->value('status'));
                $this->assertNull(DB::table('aaa_local_changes')->where('id',$id)->value('secret'));
                $this->assertSame('ytb-aaa-guest',$r['name']);
                $this->assertSame('staff',$r['profile']);
                $this->assertSame('true',$r['disabled']);
                $this->assertSame('synthetic-new-secret',$r['password']);
                $created = true;
                return Http::response(['.id'=>'*A','password'=>'synthetic-new-secret'],200);
            }
            $this->assertSame('GET',$r->method());
            $this->assertStringNotContainsString('password',$r->url());
            if ($path==='/rest/ip/hotspot/user/profile') {
                return Http::response([['.id'=>'*B','name'=>'staff']],200);
            }
            $this->assertSame('/rest/ip/hotspot/user',$path);
            return Http::response($created?[['.id'=>'*A','name'=>'ytb-aaa-guest','profile'=>'staff','disabled'=>'true']]:[],200);
        });
        $adapter = app(AaaRouterLocalWriter::class);
        $this->assertTrue($service->execute($id,$adapter));
        $this->assertTrue($service->execute($id,$adapter));
        $this->assertSame(1,$writes);
        $this->assertSame('acknowledged',$change->fresh()->status);
        $this->assertNull($change->fresh()->secret);
        $this->assertSame('needs_refresh',$backend->fresh()->last_status);
        $this->assertStringNotContainsString('synthetic-new-secret',json_encode($change->fresh()->toArray()));
    }

    public function test_local_suspend_checks_snapshot_and_verifies_live_status(): void
    {
        $backend = $this->localBackend();
        $entry = $this->localEntry($backend);
        $service = app(AaaLocalChangeService::class);
        $id = $service->request($this->admin,$backend->id,'hotspot_user','suspend',$entry,[]);
        $disabled = false;
        $writes = 0;
        Http::preventStrayRequests();
        Http::fake(function(Request $r) use (&$disabled,&$writes) {
            $path = parse_url($r->url(),PHP_URL_PATH);
            if ($r->method()==='PATCH') {
                $this->assertSame('/rest/ip/hotspot/user/*A',$path);
                $this->assertSame(['disabled'=>'true'],$r->data());
                $disabled=true;
                $writes++;
                return Http::response([],200);
            }
            $this->assertSame('GET',$r->method());
            if ($path==='/rest/ip/hotspot/user/profile') {
                return Http::response([['.id'=>'*B','name'=>'staff']],200);
            }
            return Http::response([['.id'=>'*A','name'=>'staff-existing','profile'=>'staff','disabled'=>$disabled?'true':'false']],200);
        });
        $service->execute($id,app(AaaRouterLocalWriter::class));
        $this->assertSame(1,$writes);
        $this->assertSame('verified',AaaLocalChange::findOrFail($id)->status);
    }

    public function test_local_changed_identity_blocks_write_and_preserves_snapshot(): void
    {
        $backend = $this->localBackend();
        $entry = $this->localEntry($backend);
        $service = app(AaaLocalChangeService::class);
        $id = $service->request($this->admin,$backend->id,'hotspot_user','reset_password',$entry,['new_password'=>'synthetic-password']);
        Http::preventStrayRequests();
        Http::fake(function(Request $r) {
            $this->assertSame('GET',$r->method());
            return Http::response([['.id'=>'*DIFFERENT','name'=>'staff-existing','profile'=>'staff','disabled'=>'false']],200);
        });
        $service->execute($id,app(AaaRouterLocalWriter::class));
        $result = AaaLocalChange::findOrFail($id);
        $this->assertSame('failed',$result->status);
        $this->assertStringContainsString('Identitas router berbeda',$result->message);
        $this->assertNull($result->secret);
        $this->assertSame('success',$backend->fresh()->last_status);
        Http::assertSentCount(1);
    }

    public function test_local_lost_write_response_is_uncertain_and_never_replayed(): void
    {
        $backend = $this->localBackend();
        $entry = $this->localEntry($backend);
        $service = app(AaaLocalChangeService::class);
        $id = $service->request($this->admin,$backend->id,'hotspot_user','reset_password',$entry,['new_password'=>'synthetic-password']);
        $writes=0;
        Http::preventStrayRequests();
        Http::fake(function(Request $r) use (&$writes) {
            if ($r->method()==='PATCH') {
                $writes++;
                return Http::response(['message'=>'untrusted-response-details'],504);
            }
            $this->assertSame('GET',$r->method());
            if (str_contains($r->url(),'/user/profile?')) {
                return Http::response([['.id'=>'*B','name'=>'staff']],200);
            }
            return Http::response([['.id'=>'*A','name'=>'staff-existing','profile'=>'staff','disabled'=>'false']],200);
        });
        $adapter = app(AaaRouterLocalWriter::class);
        $service->execute($id,$adapter);
        $service->execute($id,$adapter);
        $result = AaaLocalChange::findOrFail($id);
        $this->assertSame(1,$writes);
        $this->assertSame('uncertain',$result->status);
        $this->assertNull($result->secret);
        $this->assertStringNotContainsString('untrusted-response-details',$result->message);
        $this->assertSame('needs_refresh',$backend->fresh()->last_status);
    }

    public function test_local_system_group_live_policy_blocks_privileged_account_creation(): void
    {
        $backend = $this->localBackend();
        $service = app(AaaLocalChangeService::class);
        $id = $service->request($this->admin,$backend->id,'system_user','create',null,[
            'name'=>'ytb-aaa-viewer','profile'=>'readonly-custom','new_password'=>'synthetic-password',
        ]);
        Http::preventStrayRequests();
        Http::fake(function(Request $r) {
            $this->assertSame('GET',$r->method());
            if (str_contains($r->url(),'/rest/user/group?')) {
                return Http::response([['.id'=>'*B','name'=>'readonly-custom','policy'=>'read,ssh,sensitive']],200);
            }
            return Http::response([],200);
        });
        $service->execute($id,app(AaaRouterLocalWriter::class));
        $result = AaaLocalChange::findOrFail($id);
        $this->assertSame('failed',$result->status);
        $this->assertStringContainsString('policy istimewa',$result->message);
        Http::assertSentCount(2);
    }

    public function test_local_scope_protects_admin_and_existing_enabled_accounts_from_delete(): void
    {
        $backend = $this->localBackend();
        $service = app(AaaLocalChangeService::class);
        $cases = [
            ['system_user','reset_password',$this->localEntry($backend,'admin','system_user','readonly-custom',false,'*B')],
            ['hotspot_user','delete',$this->localEntry($backend)],
            ['system_user','delete',$this->localEntry($backend,'viewer-existing','system_user','readonly-custom',true,'*C')],
            ['hotspot_user','suspend',$this->localEntry($backend,'dokumentasi-1','hotspot_user','staff',false,'*D')],
        ];
        foreach($cases as [$category,$operation,$entry]) {
            try {
                $service->request($this->admin,$backend->id,$category,$operation,$entry,['new_password'=>'synthetic-password']);
                $this->fail('Protected operation was accepted.');
            } catch(AaaInventoryException $e) {
                $this->assertNotSame('',$e->getMessage());
            }
        }
        $this->assertSame(0,DB::table('aaa_local_changes')->count());
    }

    public function test_local_writer_rotation_cancels_queue_and_removes_secret(): void
    {
        $backend = $this->localBackend();
        $service = app(AaaLocalChangeService::class);
        $id = $service->request($this->admin,$backend->id,'ppp_secret','create',null,[
            'name'=>'ytb-aaa-vpn','profile'=>'vpn','service'=>'ovpn','new_password'=>'synthetic-password',
        ]);
        $service->configureWriter($this->admin,$backend->id,['username'=>'write-user','new_password'=>null,'enabled'=>false]);
        $result = AaaLocalChange::findOrFail($id);
        $this->assertSame('cancelled',$result->status);
        $this->assertNull($result->secret);
        $adapter = Mockery::mock(AaaRouterLocalWriter::class);
        $adapter->shouldNotReceive('apply');
        $service->execute($id,$adapter);
        $this->assertSame('synthetic-writer-secret',AaaLocalWriter::findOrFail($backend->id)->password);
    }

    public function test_local_profile_rate_readback_supports_router_normalized_units(): void
    {
        $backend = $this->localBackend();
        $entry = $this->localEntry($backend,'staff-rate','hotspot_profile',null,null,'*B','1M/2M');
        $service = app(AaaLocalChangeService::class);
        $id = $service->request($this->admin,$backend->id,'hotspot_profile','edit',$entry,['upload_kbps'=>5000,'download_kbps'=>10000]);
        $rate = '1M/2M';
        Http::preventStrayRequests();
        Http::fake(function(Request $r) use (&$rate) {
            if ($r->method()==='PATCH') {
                $this->assertSame('/rest/ip/hotspot/user/profile/*B',parse_url($r->url(),PHP_URL_PATH));
                $this->assertSame(['rate-limit'=>'5000k/10000k'],$r->data());
                $rate = '5M/10M';
                return Http::response([],200);
            }
            $this->assertSame('GET',$r->method());
            return Http::response([['.id'=>'*B','name'=>'staff-rate','rate-limit'=>$rate]],200);
        });
        $service->execute($id,app(AaaRouterLocalWriter::class));
        $this->assertSame('verified',AaaLocalChange::findOrFail($id)->status);
    }

    public function test_local_expiry_sweep_removes_secret_without_network(): void
    {
        $backend = $this->localBackend();
        $service = app(AaaLocalChangeService::class);
        $id = $service->request($this->admin,$backend->id,'hotspot_user','create',null,[
            'name'=>'ytb-aaa-guest','profile'=>'staff','new_password'=>'synthetic-password',
        ]);
        DB::table('aaa_local_changes')->where('id',$id)->update(['expires_at'=>now()->subSecond()]);
        AaaLocalChangeService::expire();
        $result = AaaLocalChange::findOrFail($id);
        $this->assertSame('cancelled',$result->status);
        $this->assertNull($result->secret);
    }
}
