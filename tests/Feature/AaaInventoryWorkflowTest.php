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
}
