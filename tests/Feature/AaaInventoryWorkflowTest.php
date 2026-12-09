<?php

namespace Tests\Feature;

use App\Filament\Pages\AaaBackendConnections;
use App\Filament\Pages\AaaFreeRadius;
use App\Filament\Pages\AaaMikrotikLocal;
use App\Filament\Pages\AaaUserManager;
use App\Jobs\RefreshAaaInventory;
use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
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
use App\Support\AaaUserManagerPolicy;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mockery;
use PDO;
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
        (require database_path('migrations/2026_12_08_000001_add_accounting_updated_at_to_aaa_inventory_entries.php'))->up();
        (require database_path('migrations/2026_12_08_000002_add_scheduled_aaa_refresh.php'))->up();
        DB::table('users')->insert([['id'=>1,'name'=>'Admin','is_active'=>true],['id'=>2,'name'=>'Operator','is_active'=>true]]);
        DB::table('roles')->insert(['id'=>1,'name'=>'super_admin','guard_name'=>'web']);
        DB::table('model_has_roles')->insert(['role_id'=>1,'model_type'=>User::class,'model_id'=>1]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin = User::findOrFail(1);
        $logger = Mockery::mock(ActivityLogger::class);
        $logger->shouldReceive('log')->andReturnNull();
        $this->app->instance(ActivityLogger::class,$logger);
    }

    private function createBackend(string $endpoint = 'router'): AaaBackend
    {
        return app(AaaInventoryService::class)->save($this->admin, [
            'name'=>'Router test','mode'=>'mikrotik_local','endpoint_key'=>$endpoint,'username'=>'read-user',
            'new_password'=>'synthetic-only-password','enabled'=>true,
        ]);
    }

    private function reader(array $rows): AaaInventoryReader
    {
        $mock = Mockery::mock(AaaInventoryReader::class);
        $mock->shouldReceive('read')->once()->andReturn($rows);
        return $mock;
    }

    public function test_freeradius_crud_reuses_writer_and_is_hidden_until_explicitly_enabled(): void
    {
        config(['aaa.endpoints.radius'=>['type'=>'freeradius','database'=>'radius','socket'=>'/tmp/radius-test.sock','write'=>true,'network_only'=>true]]);
        $backend = app(AaaInventoryService::class)->save($this->admin, [
            'name'=>'Radius test','mode'=>'freeradius','endpoint_key'=>'radius','username'=>'read-user',
            'new_password'=>'synthetic-reader-secret','enabled'=>true,
        ]);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $this->assertFalse(\App\Support\AaaFreeRadiusPolicy::configured($backend, $this->admin));
        Livewire::test(AaaFreeRadius::class)->assertActionHidden('createRadiusUser')->assertActionHidden('createRadiusGroup');
        config(['aaa.freeradius_write_enabled'=>true]);
        app(AaaLocalChangeService::class)->configureWriter($this->admin, $backend->id, [
            'username'=>'write-user','new_password'=>'synthetic-writer-secret','enabled'=>true,
        ]);
        $backend->forceFill(['last_status'=>'success','last_success_at'=>now()])->save();
        $entry = AaaInventoryEntry::findOrFail($this->localEntry($backend, 'alice', 'radius_user', null, null));
        $membership = AaaInventoryEntry::findOrFail($this->localEntry($backend, 'alice', 'radius_membership', 'staff', null, 'membership'));
        $page = Livewire::test(AaaFreeRadius::class);
        $page->assertActionVisible('createRadiusUser')->assertActionVisible('createRadiusGroup')
            ->assertTableActionVisible('editRadius', $entry)
            ->assertTableActionVisible('resetRadiusPassword', $entry)
            ->assertTableActionHidden('editRadius', $membership)
            ->call('mountTableAction', 'resetRadiusPassword')->assertOk()->assertSet('mountedTableActions', []);
        $this->assertNotSame('synthetic-writer-secret', DB::table('aaa_local_writers')->where('aaa_backend_id',$backend->id)->value('password'));
        config(['aaa.endpoints.radius.network_only'=>false]);
        Livewire::test(AaaFreeRadius::class)->assertActionHidden('createRadiusUser')->assertTableActionHidden('editRadius',$entry);
        $this->actingAs(User::findOrFail(2));
        Livewire::test(AaaFreeRadius::class)->assertForbidden();
    }

    public function test_backend_and_history_menus_have_xlsx_without_importing_logs(): void
    {
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        config(['livewire.temporary_file_upload.disk'=>'local']);
        \Illuminate\Support\Facades\Storage::fake('local');
        $page = Livewire::test(AaaBackendConnections::class);
        $page->assertTableActionVisible('menuExportXlsx')->assertTableActionVisible('menuImportXlsx')
            ->callTableAction('menuTemplateXlsx')->assertFileDownloaded('template-aaa-backends.xlsx');
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        foreach ([
            ['name','device_id','mode','endpoint_key','username','new_password'],
            ['Imported router',null,'mikrotik_local','router','reader-imported','synthetic-backend-only'],
        ] as $r=>$row) {
            foreach ($row as $c=>$value) {
                if ($value !== null) {
                    $sheet->setCellValueExplicit([$c+1,$r+1],$value,\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
            }
        }
        $path = tempnam(sys_get_temp_dir(),'aaa-backend-upload-');
        try {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $book->disconnectWorksheets();
            $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('fixture.xlsx',file_get_contents($path));
            $page->mountTableAction('menuImportXlsx')->set('mountedTableActionsData.0.file',[$file])
                ->callMountedTableAction()->assertHasNoTableActionErrors();
            $backend = AaaBackend::query()->sole();
            $this->assertFalse($backend->enabled);
            $this->assertNull($backend->auto_refresh_by);
            $this->assertSame('synthetic-backend-only',$backend->password);
            $this->assertNotSame('synthetic-backend-only',DB::table('aaa_backends')->value('password'));
            $this->assertSame([],\Illuminate\Support\Facades\Storage::disk('local')->allFiles('livewire-tmp'));
            $page->callTableAction('menuExportXlsx')->assertFileDownloaded('aaa-backends.xlsx');
        } finally {
            unlink($path);
        }
        foreach ([\App\Filament\Pages\AaaRefreshHistory::class=>'aaarefreshhistory.xlsx',
            \App\Filament\Pages\AaaLocalChangeHistory::class=>'aaalocalchangehistory.xlsx'] as $class=>$filename) {
            Livewire::test($class)->assertTableActionVisible('menuExportXlsx')->assertTableActionDoesNotExist('menuImportXlsx')
                ->callTableAction('menuExportXlsx')->assertFileDownloaded($filename);
        }
    }

    public function test_xlsx_actions_all_modes_and_read_only_access(): void
    {
        $local = $this->localBackend();
        $um = $this->umBackend();
        config(['aaa.endpoints.radius'=>['type'=>'freeradius','database'=>'radius','socket'=>'/tmp/radius-test.sock','write'=>true,'network_only'=>true]]);
        $radius = app(AaaInventoryService::class)->save($this->admin, [
            'name'=>'Radius test','mode'=>'freeradius','endpoint_key'=>'radius','username'=>'read-user',
            'new_password'=>'synthetic-reader-secret','enabled'=>true,
        ]);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        config(['livewire.temporary_file_upload.disk'=>'local']);
        Livewire::test(AaaMikrotikLocal::class)->assertActionVisible('importXlsx')->assertActionVisible('exportXlsx');
        Livewire::test(AaaUserManager::class)->assertActionVisible('importXlsx')->assertActionVisible('templateXlsx');
        Livewire::test(AaaFreeRadius::class)->assertActionHidden('importXlsx')->assertActionVisible('exportXlsx')
            ->callAction('templateXlsx', ['category'=>'radius_user'])->assertFileDownloaded('template-radius_user.xlsx');
        $entry = $this->localEntry($radius, '=1+1','radius_user',null,null);
        Livewire::test(AaaFreeRadius::class)->callAction('exportXlsx')->assertFileDownloaded('aaa-freeradius.xlsx');
        $query = AaaInventoryEntry::query()->whereKey($entry)->with('backend');
        $raw = \Maatwebsite\Excel\Facades\Excel::raw(new \App\Exports\AaaInventoryExport($query), \Maatwebsite\Excel\Excel::XLSX);
        $path = tempnam(sys_get_temp_dir(), 'aaa-export-test-');
        try {
            file_put_contents($path, $raw);
            $book = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
            $this->assertSame('=1+1', $book->getActiveSheet()->getCell('D2')->getValue());
            $this->assertSame('s', $book->getActiveSheet()->getCell('D2')->getDataType());
            $this->assertStringNotContainsString('synthetic-reader-secret', json_encode($book->getActiveSheet()->toArray()));
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        config(['livewire.temporary_file_upload.disk'=>'public']);
        Livewire::test(AaaMikrotikLocal::class)->assertActionHidden('importXlsx')->assertActionVisible('exportXlsx');
    }

    public function test_xlsx_upload_through_filament_queues_rows_and_removes_temporary_file(): void
    {
        $backend = $this->localBackend();
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        config(['livewire.temporary_file_upload.disk'=>'local']);
        \Illuminate\Support\Facades\Storage::fake('local');
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([
            ['name','profile','new_password'],
            ['ytb-aaa-imported','staff','synthetic-password-only'],
        ]);
        $path = tempnam(sys_get_temp_dir(),'aaa-upload-fixture-');
        try {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $book->disconnectWorksheets();
            $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('fixture.xlsx',file_get_contents($path));
            $page = Livewire::test(AaaMikrotikLocal::class)->mountAction('importXlsx')
                ->setActionData(['backend_id'=>$backend->id,'category'=>'hotspot_user'])
                ->set('mountedActionsData.0.file',[$file])
                ->callMountedAction()->assertHasNoActionErrors();
            $this->assertSame('ytb-aaa-imported',AaaLocalChange::query()->sole()->target_name);
            $this->assertSame(1,DB::table('jobs')->count());
            $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles('livewire-tmp'));
        } finally {
            unlink($path);
        }
    }

    public function test_xlsx_router_batch_chains_only_after_verified_write_and_refreshes_once(): void
    {
        $backend = $this->localBackend();
        $service = app(AaaLocalChangeService::class);
        $ids = $service->importCreates($this->admin, $backend->id, 'hotspot_user', [
            ['name'=>'ytb-aaa-one','profile'=>'staff','new_password'=>'synthetic-password-one'],
            ['name'=>'ytb-aaa-two','profile'=>'staff','new_password'=>'synthetic-password-two'],
        ]);
        $this->assertCount(2,$ids);
        $this->assertSame(1,DB::table('jobs')->count());
        $this->assertStringNotContainsString('synthetic-password', json_encode(DB::table('jobs')->get()));
        $adapter = Mockery::mock(AaaRouterLocalWriter::class);
        $adapter->shouldReceive('apply')->twice()->andReturnUsing(function ($b,$w,$c,$o,$p,$secret,$send) {
            $this->assertSame('create',$o);
            $this->assertStringStartsWith('synthetic-password-', $secret);
            $send();
            return 'acknowledged';
        });
        $service->execute($ids[0],$adapter);
        $this->assertSame('acknowledged', AaaLocalChange::find($ids[0])->status);
        $this->assertSame('queued', AaaLocalChange::find($ids[1])->status);
        $this->assertSame(2,DB::table('jobs')->count());
        $service->execute($ids[1],$adapter);
        $service->execute($ids[1],$adapter);
        $this->assertSame('acknowledged',AaaLocalChange::find($ids[1])->status);
        $this->assertSame(0,AaaLocalChange::query()->whereNotNull('secret')->count());
        $this->assertSame(1,DB::table('aaa_inventory_runs')->where('aaa_backend_id',$backend->id)->count());
    }

    public function test_xlsx_router_batch_rejects_invalid_file_atomically_and_stops_after_uncertainty(): void
    {
        $backend = $this->localBackend();
        $service = app(AaaLocalChangeService::class);
        $one = ['name'=>'ytb-aaa-one','profile'=>'staff','new_password'=>'synthetic-password-one'];
        $two = ['name'=>'ytb-aaa-two','profile'=>'staff','new_password'=>'synthetic-password-two'];
        try {
            $service->importCreates($this->admin,$backend->id,'hotspot_user',[$one,array_replace($two,['profile'=>'unapproved'])]);
            $this->fail('Invalid row must roll back the entire enqueue.');
        } catch (AaaInventoryException) {
            $this->assertSame(0,AaaLocalChange::query()->count());
            $this->assertSame(0,DB::table('jobs')->count());
        }
        $ids = $service->importCreates($this->admin,$backend->id,'hotspot_user',[$one,$two]);
        $adapter = Mockery::mock(AaaRouterLocalWriter::class);
        $adapter->shouldReceive('apply')->once()->andReturnUsing(function ($b,$w,$c,$o,$p,$secret,$send) {
            $send();
            throw new AaaInventoryException('Unconfirmed.');
        });
        $service->execute($ids[0],$adapter);
        $service->execute($ids[1],$adapter);
        $this->assertSame('uncertain',AaaLocalChange::find($ids[0])->status);
        $this->assertSame('cancelled',AaaLocalChange::find($ids[1])->status);
        $this->assertSame(0,AaaLocalChange::query()->whereNotNull('secret')->count());
        $this->assertSame(1,DB::table('jobs')->count());
    }

    public function test_xlsx_user_manager_import_uses_existing_assignment_policy(): void
    {
        $backend = $this->umBackend();
        $id = $this->umEntry($backend,'um_user','staff-existing','staff-eap',true);
        $ids = app(AaaLocalChangeService::class)->importCreates($this->admin,$backend->id,'um_assignment',[
            ['name'=>'staff-existing','profile'=>'ytb-um-plan'],
        ]);
        $change = AaaLocalChange::findOrFail($ids[0]);
        $this->assertSame('assign_profile',$change->operation);
        $this->assertSame('um_user',$change->category);
        $this->assertSame('ytb-um-plan',$change->payload['profile']);
        $this->assertSame(AaaInventoryEntry::find($id)->external_key,$change->payload['expected_key']);
        $this->assertNull($change->secret);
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

    public function test_radius_accounting_refresh_keeps_previous_snapshot_on_limit_or_schema_failure(): void
    {
        config(['aaa.endpoints.radius' => [
            'type' => 'freeradius', 'database' => 'radius', 'socket' => '/run/mysqld/mysqld.sock', 'accounting' => true,
        ]]);
        $service = app(AaaInventoryService::class);
        $backend = $service->save($this->admin, [
            'name' => 'Radius test', 'mode' => 'freeradius', 'endpoint_key' => 'radius', 'username' => 'read-user',
            'new_password' => 'synthetic-only-password', 'enabled' => true,
        ]);
        $pdo = new PDO('sqlite::memory:');
        foreach (['radcheck'=>'username', 'radreply'=>'username', 'radusergroup'=>'username, groupname',
            'radgroupcheck'=>'groupname', 'radgroupreply'=>'groupname'] as $table => $columns) {
            $pdo->exec("CREATE TABLE $table ($columns)");
        }
        $pdo->exec("INSERT INTO radcheck VALUES ('user-inventory')");
        $pdo->exec('CREATE TABLE radacct (radacctid INTEGER PRIMARY KEY, username TEXT, acctupdatetime TEXT, groupname TEXT, acctstoptime TEXT)');
        $pdo->exec("INSERT INTO radacct VALUES (1, 'user-accounting', '2026-12-08 01:02:03', 'staff', NULL)");
        $reader = new class($pdo) extends AaaInventoryReader {
            public function __construct(private PDO $fixture) {}

            protected function openSql(array $endpoint, string $username, string $password): PDO
            {
                return $this->fixture;
            }
        };
        $refresh = function (string $status) use ($service, $backend, $reader): void {
            $id = $service->request($this->admin, $backend->id);
            (new RefreshAaaInventory($id))->handle($service, $reader);
            $this->assertSame($status, DB::table('aaa_inventory_runs')->where('id', $id)->value('status'));
        };

        $refresh('success');
        $entries = AaaInventoryEntry::query()->where('aaa_backend_id', $backend->id);
        $previous = $entries->orderBy('id')->get()->toArray();
        $open = $entries->get()->sole('category', AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN);
        $this->assertSame('2026-12-08 01:02:03', $open->accounting_updated_at);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        Livewire::test(AaaFreeRadius::class)
            ->filterTable('category', AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN)
            ->assertSee('Terbuka menurut accounting')
            ->assertCanSeeTableRecords([$open])
            ->assertDontSee('user-inventory');

        $pdo->exec("WITH RECURSIVE ids(n) AS (SELECT 2 UNION ALL SELECT n+1 FROM ids WHERE n<=5000)
            INSERT INTO radacct (radacctid, username) SELECT n, 'extra' FROM ids");
        $refresh('failed');
        $this->assertSame($previous, $entries->get()->toArray());

        $pdo->exec('DROP TABLE radacct');
        $refresh('failed');
        $this->assertSame($previous, $entries->get()->toArray());

        config(['aaa.endpoints.radius.accounting' => false]);
        Livewire::test(AaaFreeRadius::class)
            ->assertCanNotSeeTableRecords([$open])
            ->assertTableColumnHidden('accounting_updated_at')
            ->assertSee('user-inventory');
        $refresh('success');
        $this->assertSame(['user-inventory'], $entries->pluck('name')->all());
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

    private function setAutoRefresh(AaaBackend $backend, bool $enabled, bool $autoRefresh): AaaBackend
    {
        return app(AaaInventoryService::class)->save($this->admin, [
            'name' => $backend->name, 'mode' => $backend->mode, 'endpoint_key' => $backend->endpoint_key,
            'username' => $backend->username, 'new_password' => null,
            'enabled' => $enabled, 'auto_refresh' => $autoRefresh,
        ], $backend->id);
    }

    public function test_configured_aaa_age_refresh_and_provisioning_limits_are_enforced(): void
    {
        config(['aaa.snapshot_max_age_minutes'=>10, 'aaa.auto_refresh_minutes'=>5,
            'aaa.provisioning_expiry_minutes'=>3, 'cmdb.xlsx.max_rows'=>1,
            'aaa.inventory_max_rows'=>100, 'aaa.inventory_max_bytes'=>1024*1024]);
        $this->travelTo(now()->setDate(2026,12,8)->setTime(12,0));
        $backend = $this->setAutoRefresh($this->localBackend(), true, true);
        $service = app(AaaInventoryService::class);
        $this->assertSame(1, $service->schedule());
        $run = DB::table('aaa_inventory_runs')->sole();
        $this->assertTrue($service->execute($run->id,$this->reader([])));
        $backend->refresh();
        $this->assertTrue(AaaLocalChangeService::fresh($backend));
        $this->travel(4)->minutes();
        $this->assertSame(0,$service->schedule());
        $this->travel(1)->minutes();
        $this->assertSame(1,$service->schedule());
        $this->assertSame(100,AaaInventoryReader::maxRows());
        $this->assertSame(1024*1024,AaaInventoryReader::maxBytes());
        $second = DB::table('aaa_inventory_runs')->orderByDesc('id')->first();
        $this->assertTrue($service->execute($second->id,$this->reader([])));
        $backend->refresh();
        $row = ['name'=>'ytb-aaa-one','profile'=>'staff','new_password'=>'synthetic-password-one'];
        try {
            app(AaaLocalChangeService::class)->importCreates($this->admin,$backend->id,'hotspot_user',[$row,array_replace($row,['name'=>'ytb-aaa-two'])]);
            $this->fail('Configured import limit must be enforced in the service.');
        } catch (AaaInventoryException $e) {
            $this->assertStringContainsString('1–1 baris',$e->getMessage());
            $this->assertSame(0,AaaLocalChange::count());
        }
        $id = app(AaaLocalChangeService::class)->importCreates($this->admin,$backend->id,'hotspot_user',[$row])[0];
        $this->assertEquals(now()->addMinutes(3),AaaLocalChange::findOrFail($id)->expires_at);
        $this->travel(11)->minutes();
        $this->assertFalse(AaaLocalChangeService::fresh($backend));
        AaaLocalChangeService::expire();
        $this->assertNull(AaaLocalChange::findOrFail($id)->secret);
    }

    public function test_scheduled_read_only_refresh_is_opt_in_and_reuses_manual_queue(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
        $backend = $this->createBackend();
        $service = app(AaaInventoryService::class);
        $this->assertNull($backend->auto_refresh_by);
        $this->assertSame(0, $service->schedule());
        $backend = $this->setAutoRefresh($backend, true, true);
        $this->assertEquals($this->admin->id, $backend->auto_refresh_by);
        config(['aaa.enabled' => false]);
        $this->assertSame(0, $service->schedule());
        config(['aaa.enabled' => true]);

        $this->assertSame(1, $service->schedule());
        $run = DB::table('aaa_inventory_runs')->first();
        $this->assertSame('scheduled', $run->source);
        $this->assertEquals($this->admin->id, $run->requested_by);
        $this->assertSame('aaa', DB::table('jobs')->value('queue'));
        $this->assertSame(0, $service->schedule());
        $this->assertTrue($service->execute($run->id, $this->reader([
            ['category' => 'hotspot_user', 'external_key' => hash('sha256', 'fixture'),
                'name' => 'fixture', 'profile' => 'staff', 'disabled' => false],
        ])));
        $this->travel(29)->minutes();
        $this->assertSame(0, $service->schedule());

        $this->travel(1)->minutes();
        $this->assertSame(1, $service->schedule());
        $second = DB::table('aaa_inventory_runs')->orderByDesc('id')->first();
        $reader = Mockery::mock(AaaInventoryReader::class);
        $reader->shouldReceive('read')->once()->andThrow(new AaaInventoryException('Synthetic failure.'));
        $this->assertTrue($service->execute($second->id, $reader));
        $this->assertSame('failed', DB::table('aaa_inventory_runs')->where('id', $second->id)->value('status'));
        $this->assertSame('fixture', DB::table('aaa_inventory_entries')->value('name'));
        $this->assertSame(0, $service->schedule());
    }

    public function test_recent_manual_refresh_delays_automation_and_busy_backend_is_skipped(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
        $backend = $this->setAutoRefresh($this->createBackend(), true, true);
        $service = app(AaaInventoryService::class);
        $lock = Cache::lock(AaaInventoryService::lockKey($backend->id), 220);
        $this->assertTrue($lock->get());
        try {
            $this->assertSame(0, $service->schedule());
        } finally {
            $lock->release();
        }
        $run = $service->request($this->admin, $backend->id);
        $this->assertSame('manual', DB::table('aaa_inventory_runs')->where('id', $run)->value('source'));
        $this->travel(30)->minutes();
        $this->assertSame(0, $service->schedule()); // Existing manual job is still active.
        $this->assertSame(1, DB::table('aaa_inventory_runs')->count());
        $this->assertTrue($service->execute($run, $this->reader([])));
        $manual = $service->request($this->admin, $backend->id);
        $this->assertTrue($service->execute($manual, $this->reader([])));
        $this->assertSame(0, $service->schedule());
    }

    public function test_scheduled_refresh_requires_current_approval_and_stops_after_opt_out(): void
    {
        $backend = $this->setAutoRefresh($this->createBackend(), true, true);
        $service = app(AaaInventoryService::class);
        $this->assertSame(1, $service->schedule());
        $run = DB::table('aaa_inventory_runs')->first();
        DB::table('users')->where('id', $this->admin->id)->update(['is_active' => false]);
        $reader = Mockery::mock(AaaInventoryReader::class);
        $reader->shouldNotReceive('read');
        $this->assertTrue($service->execute($run->id, $reader));
        $this->assertSame('cancelled', DB::table('aaa_inventory_runs')->where('id', $run->id)->value('status'));
        $this->travel(31)->minutes();
        $this->assertSame(0, $service->schedule());
        DB::table('users')->where('id', $this->admin->id)->update(['is_active' => true]);
        $this->admin->refresh();
        $backend = $this->setAutoRefresh($backend, true, true);
        $this->assertSame(1, $service->schedule());
        $pending = DB::table('aaa_inventory_runs')->orderByDesc('id')->first();
        $backend = $this->setAutoRefresh($backend, true, false);
        $this->assertNull($backend->auto_refresh_by);
        $this->assertTrue($service->execute($pending->id, $reader));
        $this->assertSame('cancelled', DB::table('aaa_inventory_runs')->where('id', $pending->id)->value('status'));
        $this->assertSame(0, $service->schedule());
        $backend = $this->setAutoRefresh($backend, false, true);
        $this->assertNull($backend->auto_refresh_by);
        $this->assertSame(0, $service->schedule());
    }

    public function test_scheduled_refresh_supports_all_three_modes_without_new_worker(): void
    {
        config(['aaa.endpoints.radius' => ['type' => 'freeradius', 'database' => 'radius_fixture', 'socket' => '/tmp/fixture.sock']]);
        $service = app(AaaInventoryService::class);
        foreach (['mikrotik_local' => 'router', 'user_manager' => 'router', 'freeradius' => 'radius'] as $mode => $endpoint) {
            $service->save($this->admin, [
                'name' => $mode, 'mode' => $mode, 'endpoint_key' => $endpoint, 'username' => 'fixture-reader',
                'new_password' => 'synthetic-only', 'enabled' => true, 'auto_refresh' => true,
            ]);
        }
        $this->assertSame(3, $service->schedule());
        $this->assertSame(3, DB::table('jobs')->where('queue', 'aaa')->count());
        $this->assertSame(3, DB::table('aaa_inventory_runs')->where('source', 'scheduled')->count());
        $this->assertSame(0, $service->schedule());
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

    public function test_backend_row_actions_require_a_record(): void
    {
        $backend = $this->localBackend();
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        $page = Livewire::test(AaaBackendConnections::class);
        foreach (['configure', 'configureWriter', 'refreshInventory'] as $operation) {
            $page->call('mountTableAction', $operation)
                ->assertOk()
                ->assertSet('mountedTableActions', [])
                ->assertNotDispatched('open-modal')
                ->assertTableActionVisible($operation, $backend);
        }
        $page->call('mountTableAction', 'refreshInventory', (string) $backend->id)
            ->assertSet('mountedTableActions', ['refreshInventory']);
    }

    public function test_local_row_action_requires_a_record(): void
    {
        $backend = $this->localBackend();
        $entryId = $this->localEntry($backend);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        Livewire::test(AaaMikrotikLocal::class)
            ->call('mountTableAction', 'reset_password')
            ->assertOk()
            ->assertSet('mountedTableActions', [])
            ->assertNotDispatched('open-modal')
            ->call('mountTableAction', 'reset_password', (string) $entryId)
            ->assertSet('mountedTableActions', ['reset_password']);
    }

    public function test_local_session_read_failures_preserve_the_entire_previous_snapshot(): void
    {
        config(['aaa.endpoints.router.sessions' => true]);
        $backend = $this->createBackend();
        $service = app(AaaInventoryService::class);
        $name = 'previous-account';
        $ppp = Http::response([['.id'=>'*P', 'name'=>'snapshot-ppp']], 200);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$name, &$ppp) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/rest/ip/hotspot/user' => Http::response([['.id'=>'*U', 'name'=>$name]], 200),
                '/rest/ip/hotspot/active' => Http::response([['.id'=>'*H', 'user'=>'snapshot-hotspot']], 200),
                '/rest/ppp/active' => $ppp,
                default => Http::response([], 200),
            };
        });
        $refresh = function (string $expected) use ($service, $backend): void {
            $id = $service->request($this->admin, $backend->id);
            (new RefreshAaaInventory($id))->handle($service, app(AaaInventoryReader::class));
            $this->assertSame($expected, DB::table('aaa_inventory_runs')->where('id', $id)->value('status'));
        };
        $refresh('success');
        $entries = AaaInventoryEntry::query()->where('aaa_backend_id', $backend->id)->orderBy('id');
        $this->assertSame([$name, 'snapshot-hotspot', 'snapshot-ppp'], $entries->pluck('name')->all());
        $previous = $entries->get()->toArray();
        $name = 'changed-account';

        foreach ([
            Http::response([], 404),
            Http::response([], 206),
            Http::response('{}', 200),
            Http::response([['.id'=>'*P', 'user'=>'wrong-field']], 200),
            Http::response([['.id'=>'invalid', 'name'=>'snapshot-ppp']], 200),
            Http::response(array_map(fn ($id) => ['.id'=>'*'.$id, 'name'=>'snapshot-ppp'],
                range(1, AaaInventoryReader::maxRows() + 1)), 200),
            Http::response(str_repeat(' ', AaaInventoryReader::maxBytes()).'[{".id":"*P","name":"snapshot-ppp"}]', 200),
        ] as $failure) {
            $ppp = $failure;
            $refresh('failed');
            $this->assertSame($previous, $entries->get()->toArray());
        }

        config(['aaa.endpoints.router.sessions' => false]);
        $refresh('success');
        $this->assertSame([$name], $entries->pluck('name')->all());
    }

    public function test_local_session_rows_are_read_only_and_hidden_for_opted_out_endpoints(): void
    {
        config(['aaa.endpoints.router.sessions' => true, 'aaa.endpoints.other' => [
            'type'=>'routeros', 'url'=>'https://other-router.example.test',
        ]]);
        $backend = $this->localBackend();
        $other = $this->createBackend('other');
        $name = 'ytb-aaa-subscriber';
        $account = $this->localEntry($backend, $name);
        $hidden = $this->localEntry($other, $name, 'hotspot_session', null, null);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $changeService = app(AaaLocalChangeService::class);
        $sessions = [];
        foreach (['hotspot_session', 'ppp_session'] as $category) {
            $session = $this->localEntry($backend, $name, $category, null, null);
            $sessions[] = $session;
            $page = Livewire::test(AaaMikrotikLocal::class)
                ->filterTable('category', $category)
                ->assertCanSeeTableRecords([$session])
                ->assertCanNotSeeTableRecords([$hidden, $account])
                ->assertSee('Terhubung saat snapshot');
            foreach (['edit', 'suspend', 'resume', 'reset_password', 'delete'] as $operation) {
                $page->assertTableActionHidden($operation, $session);
            }
            $page->call('mountTableAction', 'reset_password', (string) $session)
                ->assertSet('mountedTableActions', []);
            foreach ([$category => 'Kategori, operasi atau nama target tidak diizinkan.',
                'hotspot_user' => 'Target snapshot tidak ditemukan pada backend ini.'] as $target => $message) {
                try {
                    $changeService->request($this->admin, $backend->id, $target, 'reset_password', $session, []);
                    $this->fail('Expected session target to be rejected');
                } catch (AaaInventoryException $e) {
                    $this->assertSame($message, $e->getMessage());
                }
            }
        }
        $this->assertSame(0, AaaLocalChange::query()->count());
        config(['aaa.endpoints.router.sessions' => false]);
        Livewire::test(AaaMikrotikLocal::class)
            ->assertCanNotSeeTableRecords([...$sessions, $hidden])
            ->assertDontSee('Sesi HotSpot')
            ->assertDontSee('Sesi PPP')
            ->assertCanSeeTableRecords([$account])
            ->assertTableActionVisible('reset_password', $account);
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

    private function umBackend(): AaaBackend
    {
        config(['aaa.user_manager_write_enabled'=>true,'aaa.user_manager_write_rules'=>['router'=>[
            'network_only'=>true,'prefix'=>'ytb-um-',
            'existing'=>['um_user'=>['staff-existing']],
            'groups'=>['staff-eap'],'profiles'=>['ytb-um-plan'],'limitations'=>['ytb-um-limit'],
            'group_presets'=>['ttls'],'protected'=>['emergency-user'],
        ]]]);
        $backend = app(AaaInventoryService::class)->save($this->admin,[
            'name'=>'User Manager test','mode'=>'user_manager','endpoint_key'=>'router','username'=>'um-reader',
            'new_password'=>'synthetic-reader-secret','enabled'=>true,
        ]);
        app(AaaLocalChangeService::class)->configureWriter($this->admin,$backend->id,[
            'username'=>'um-writer','new_password'=>'synthetic-writer-secret','enabled'=>true,
        ]);
        $backend->forceFill(['last_status'=>'success','last_success_at'=>now()])->save();
        return $backend;
    }

    private function umEntry(AaaBackend $backend,string $category,string $name,?string $group=null,?bool $disabled=null): int
    {
        return DB::table('aaa_inventory_entries')->insertGetId([
            'aaa_backend_id'=>$backend->id,'category'=>$category,'external_key'=>hash('sha256','*A'),
            'name'=>$name,'profile'=>$group,'disabled'=>$disabled,'um_details'=>json_encode(['shared-users'=>'1']),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public function test_um_session_filter_failures_keep_the_entire_previous_snapshot(): void
    {
        config(['aaa.endpoints.router.user_manager_sessions' => true]);
        $backend = $this->umBackend();
        $service = app(AaaInventoryService::class);
        $name = 'previous-account';
        $active = ['.id'=>'*S', 'user'=>'snapshot-session', 'active'=>'yes'];
        $sessions = Http::response([$active], 200);
        $sessionRequests = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$name, &$sessions, &$sessionRequests) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_starts_with($path, '/rest/user-manager/session')) {
                $sessionRequests[] = [$request->method(), $request->url()];
                return $sessions;
            }
            return $path === '/rest/user-manager/user'
                ? Http::response([['.id'=>'*A', 'name'=>$name]], 200)
                : Http::response([], 200);
        });
        $refresh = function (string $expected, bool $optedIn = true) use ($service, $backend, &$sessionRequests): void {
            $sessionRequests = [];
            $id = $service->request($this->admin, $backend->id);
            (new RefreshAaaInventory($id))->handle($service, app(AaaInventoryReader::class));
            $this->assertSame($expected, DB::table('aaa_inventory_runs')->where('id', $id)->value('status'));
            $this->assertSame($optedIn ? [
                ['GET', 'https://router.example.test/rest/user-manager/session?active=true&.proplist=.id%2Cuser%2Cactive'],
            ] : [], $sessionRequests);
        };
        $refresh('success');
        $entries = AaaInventoryEntry::query()->where('aaa_backend_id', $backend->id)->orderBy('id');
        $this->assertSame([$name, 'snapshot-session'], $entries->pluck('name')->all());
        $previous = $entries->get()->toArray();
        $name = 'changed-account';

        $invalid = ['.id'=>'*T', 'user'=>'other-session'];
        $failures = [Http::response([], 400), Http::response([], 404), Http::response([], 206), Http::response('{}', 200),
            Http::response([$active, $invalid], 200)];
        foreach ([false, 'false', 'no', null, 1, '1', 'TRUE', ['true']] as $value) {
            $failures[] = Http::response([$active, $invalid + ['active'=>$value]], 200);
        }
        foreach ($failures as $sessions) {
            $refresh('failed');
            $this->assertSame($previous, $entries->get()->toArray());
        }

        config(['aaa.endpoints.router.user_manager_sessions' => false]);
        $refresh('success', false);
        $this->assertSame([$name], $entries->pluck('name')->all());

        config(['aaa.endpoints.router.user_manager_sessions' => true]);
        $sessions = Http::response([], 200);
        $refresh('success');
        $this->assertSame([$name], $entries->pluck('name')->all());
    }

    public function test_um_session_rows_are_read_only_and_hidden_for_opted_out_endpoints(): void
    {
        config(['aaa.endpoints.router.user_manager_sessions' => true, 'aaa.endpoints.other' => [
            'type'=>'routeros', 'url'=>'https://other-router.example.test',
        ]]);
        $backend = $this->umBackend();
        $other = app(AaaInventoryService::class)->save($this->admin, [
            'name'=>'Other User Manager', 'mode'=>'user_manager', 'endpoint_key'=>'other', 'username'=>'um-reader',
            'new_password'=>'synthetic-reader-secret', 'enabled'=>true,
        ]);
        $account = $this->umEntry($backend, 'um_user', 'staff-existing', 'staff-eap', false);
        $session = $this->umEntry($backend, AaaInventoryEntry::UM_SESSION, 'staff-existing');
        $hidden = $this->umEntry($other, AaaInventoryEntry::UM_SESSION, 'other-subscriber');
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        $page = Livewire::test(AaaUserManager::class)
            ->filterTable('category', AaaInventoryEntry::UM_SESSION)
            ->assertCanSeeTableRecords([$session])
            ->assertCanNotSeeTableRecords([$account, $hidden])
            ->assertSee('Aktif menurut accounting saat snapshot');
        foreach (['edit', 'suspend', 'resume', 'reset_password', 'delete', 'assign_profile', 'attach_limitation'] as $operation) {
            $page->assertTableActionHidden($operation, $session);
        }
        $page->call('mountTableAction', 'reset_password', (string) $session)
            ->assertSet('mountedTableActions', []);
        $service = app(AaaLocalChangeService::class);
        foreach ([AaaInventoryEntry::UM_SESSION => 'Operasi atau nama User Manager tidak diizinkan.',
            'um_user' => 'Target snapshot User Manager tidak ditemukan.'] as $category => $message) {
            try {
                $service->request($this->admin, $backend->id, $category, 'reset_password', $session, []);
                $this->fail('Expected session target to be rejected');
            } catch (AaaInventoryException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
        $this->assertSame(0, AaaLocalChange::query()->count());

        $this->actingAs(User::findOrFail(2));
        Livewire::test(AaaUserManager::class)->assertForbidden();

        $this->actingAs($this->admin);
        config(['aaa.endpoints.router.user_manager_sessions' => false]);
        Livewire::test(AaaUserManager::class)
            ->assertCanNotSeeTableRecords([$session, $hidden])
            ->assertDontSee('Sesi User Manager')
            ->assertCanSeeTableRecords([$account])
            ->assertTableActionVisible('reset_password', $account);
    }

    public function test_um_row_action_requires_a_record(): void
    {
        $backend = $this->umBackend();
        $entryId = $this->umEntry($backend, 'um_user', 'staff-existing', 'staff-eap', false);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        Livewire::test(AaaUserManager::class)
            ->call('mountTableAction', 'reset_password')
            ->assertOk()
            ->assertSet('mountedTableActions', [])
            ->assertNotDispatched('open-modal')
            ->call('mountTableAction', 'reset_password', (string) $entryId)
            ->assertSet('mountedTableActions', ['reset_password']);
    }

    private function refreshUmSnapshot(AaaBackend $backend, array $rows): void
    {
        $inventory = app(AaaInventoryService::class);
        $run = $inventory->request($this->admin, $backend->id);
        (new RefreshAaaInventory($run))->handle($inventory, $this->reader($rows));
        $this->assertSame('success', DB::table('aaa_inventory_runs')->where('id', $run)->value('status'));
        $this->assertTrue(AaaLocalChangeService::fresh($backend->refresh()));
    }

    public function test_um_create_user_disabled_uses_separate_writer_and_replay_is_safe(): void
    {
        $backend=$this->umBackend();
        $service=app(AaaLocalChangeService::class);
        $id=$service->request($this->admin,$backend->id,'um_user','create',null,[
            'name'=>'ytb-um-guest','group'=>'staff-eap','shared_users'=>1,'new_password'=>'synthetic-user-password',
        ]);
        $this->assertStringNotContainsString('synthetic-user-password',DB::table('jobs')->value('payload'));
        $this->assertNotSame('synthetic-user-password',DB::table('aaa_local_changes')->where('id',$id)->value('secret'));
        $created=false;
        $writes=0;
        Http::preventStrayRequests();
        Http::fake(function(Request $r) use($id,&$created,&$writes) {
            $this->assertTrue($r->hasHeader('Authorization','Basic '.base64_encode('um-writer:synthetic-writer-secret')));
            $path=parse_url($r->url(),PHP_URL_PATH);
            if ($r->method()==='PUT') {
                $writes++;
                $this->assertSame('/rest/user-manager/user',$path);
                $this->assertSame('true',$r['disabled']);
                $this->assertSame('staff-eap',$r['group']);
                $this->assertSame('1',$r['shared-users']);
                $this->assertSame('synthetic-user-password',$r['password']);
                $this->assertNull(DB::table('aaa_local_changes')->where('id',$id)->value('secret'));
                $this->assertSame('sending',DB::table('aaa_local_changes')->where('id',$id)->value('status'));
                $created=true;
                return Http::response([],200);
            }
            $this->assertSame('GET',$r->method());
            $this->assertStringNotContainsString('password',$r->url());
            $this->assertStringNotContainsString('otp-secret',$r->url());
            if ($path==='/rest/user-manager/user/group') {
                return Http::response([['.id'=>'*B','name'=>'staff-eap','outer-auths'=>'eap-ttls','inner-auths'=>'ttls-pap']],200);
            }
            $this->assertSame('/rest/user-manager/user',$path);
            return Http::response($created?[['.id'=>'*A','name'=>'ytb-um-guest','group'=>'staff-eap','disabled'=>'yes','shared-users'=>'1']]:[],200);
        });
        $local=Mockery::mock(AaaRouterLocalWriter::class);
        $local->shouldNotReceive('apply');
        $service->execute($id,$local);
        $service->execute($id,$local);
        $this->assertSame(1,$writes);
        $this->assertSame('acknowledged',AaaLocalChange::findOrFail($id)->status);
        $this->assertNull(AaaLocalChange::findOrFail($id)->secret);
        $this->assertSame('needs_refresh',$backend->fresh()->last_status);
    }

    public function test_um_provisioning_requires_independent_network_only_policy_and_correct_category(): void
    {
        $backend=$this->umBackend();
        $service=app(AaaLocalChangeService::class);
        foreach ([
            ['hotspot_user','ytb-um-guest','staff-eap'],
            ['um_user','admin','staff-eap'],
            ['um_user','ytb-um-guest','default-anonymous'],
        ] as [$category,$name,$group]) {
            try {
                $service->request($this->admin,$backend->id,$category,'create',null,[
                    'name'=>$name,'group'=>$group,'shared_users'=>1,'new_password'=>'synthetic-user-password',
                ]);
                $this->fail('Out-of-scope request accepted.');
            } catch (AaaInventoryException $e) {
                $this->assertNotSame('',$e->getMessage());
            }
        }
        config(['aaa.user_manager_write_rules.router.network_only'=>false]);
        $this->expectException(AaaInventoryException::class);
        $service->request($this->admin,$backend->id,'um_user','create',null,[
            'name'=>'ytb-um-guest','group'=>'staff-eap','shared_users'=>1,'new_password'=>'synthetic-user-password',
        ]);
    }

    public function test_um_profile_group_and_limitation_creation_verify_metadata(): void
    {
        $backend=$this->umBackend();
        $service=app(AaaLocalChangeService::class);
        $objects=[
            ['um_group','ytb-um-group',['preset'=>'ttls'],'/rest/user-manager/user/group',
                ['outer-auths'=>'eap-ttls','inner-auths'=>'ttls-pap'],['outer-auths'=>'eap-ttls','inner-auths'=>'ttls-pap']],
            ['um_profile','ytb-um-plan',['validity_days'=>7,'starts_when'=>'first-auth'],'/rest/user-manager/profile',
                ['validity'=>'7d','starts-when'=>'first-auth'],['validity'=>'1w','starts-when'=>'first-auth']],
            ['um_limitation','ytb-um-limit',['transfer_mb'=>10,'uptime_minutes'=>60],'/rest/user-manager/limitation',
                ['transfer-limit'=>'10000000B','uptime-limit'=>'60m'],['transfer-limit'=>'10000000B','uptime-limit'=>'01:00:00']],
        ];
        $activePath='';$activeName='';$want=[];$reply=[];$created=false;$writes=0;
        Http::preventStrayRequests();
        Http::fake(function(Request $r) use(&$activePath,&$activeName,&$want,&$reply,&$created,&$writes) {
            $this->assertSame($activePath,parse_url($r->url(),PHP_URL_PATH));
            if ($r->method()==='PUT') {
                $writes++;
                $this->assertSame(['name'=>$activeName]+$want,$r->data());
                $created=true;
                return Http::response([],200);
            }
            $this->assertSame('GET',$r->method());
            return Http::response($created?[['.id'=>'*A','name'=>$activeName]+$reply]:[],200);
        });
        $snapshot = [];
        foreach($objects as [$category,$name,$input,$activePath,$want,$reply]) {
            $activeName=$name;$created=false;
            $this->refreshUmSnapshot($backend, $snapshot);
            $id=$service->request($this->admin,$backend->id,$category,'create',null,['name'=>$name]+$input);
            $service->execute($id,app(AaaRouterLocalWriter::class));
            $this->assertSame('verified',AaaLocalChange::findOrFail($id)->status,$category);
            $this->assertSame('needs_refresh', $backend->fresh()->last_status);
            $snapshot[] = [
                'category'=>$category,'external_key'=>hash('sha256','*A'),'name'=>$name,
                'profile'=>null,'disabled'=>null,'um_details'=>$reply,
            ];
        }
        $this->assertSame(3,$writes);
    }

    public function test_um_profile_assignment_creates_one_link_and_refuses_duplicates(): void
    {
        $backend=$this->umBackend();
        $entry=$this->umEntry($backend,'um_user','staff-existing','staff-eap',true);
        $service=app(AaaLocalChangeService::class);
        $assigned=false;$writes=0;
        Http::preventStrayRequests();
        Http::fake(function(Request $r) use(&$assigned,&$writes) {
            $path=parse_url($r->url(),PHP_URL_PATH);
            if ($r->method()==='PUT') {
                $writes++;
                $this->assertSame('/rest/user-manager/user-profile',$path);
                $this->assertSame(['user'=>'staff-existing','profile'=>'ytb-um-plan'],$r->data());
                $assigned=true;
                return Http::response([],200);
            }
            $this->assertSame('GET',$r->method());
            return Http::response(match($path) {
                '/rest/user-manager/user'=>[['.id'=>'*A','name'=>'staff-existing','group'=>'staff-eap','disabled'=>'true','shared-users'=>'1']],
                '/rest/user-manager/user/group'=>[['.id'=>'*B','name'=>'staff-eap']],
                '/rest/user-manager/profile'=>[['.id'=>'*C','name'=>'ytb-um-plan','validity'=>'7d','starts-when'=>'first-auth']],
                '/rest/user-manager/user-profile'=>$assigned?[['.id'=>'*D','user'=>'staff-existing','profile'=>'ytb-um-plan']]:[],
            },200);
        });
        $adapter=app(AaaRouterLocalWriter::class);
        $id=$service->request($this->admin,$backend->id,'um_user','assign_profile',$entry,['profile'=>'ytb-um-plan']);
        $service->execute($id,$adapter);
        $this->assertSame('verified',AaaLocalChange::findOrFail($id)->status);
        $this->assertSame('needs_refresh', $backend->fresh()->last_status);
        try {
            $service->request($this->admin,$backend->id,'um_user','assign_profile',$entry,['profile'=>'ytb-um-plan']);
            $this->fail('A second mutation must require a successful refresh.');
        } catch (AaaInventoryException $e) {
            $this->assertStringContainsString('snapshot harus terbaru', $e->getMessage());
        }
        $this->refreshUmSnapshot($backend, [
            ['category'=>'um_user','external_key'=>hash('sha256','*A'),'name'=>'staff-existing',
                'profile'=>'staff-eap','disabled'=>true,'um_details'=>['shared-users'=>'1']],
            ['category'=>'um_profile','external_key'=>hash('sha256','*C'),'name'=>'ytb-um-plan',
                'profile'=>null,'disabled'=>null,'um_details'=>['validity'=>'7d','starts-when'=>'first-auth']],
        ]);
        // A successful refresh replaces snapshot rows; resolve the new local ID.
        $entry = (int) DB::table('aaa_inventory_entries')->where('aaa_backend_id',$backend->id)
            ->where('category','um_user')->where('name','staff-existing')->value('id');
        $next=$service->request($this->admin,$backend->id,'um_user','assign_profile',$entry,['profile'=>'ytb-um-plan']);
        $service->execute($next,$adapter);
        $this->assertSame('failed',AaaLocalChange::findOrFail($next)->status);
        $this->assertSame(1,$writes);
    }

    public function test_um_limitation_link_checks_no_assigned_users_and_full_week_readback(): void
    {
        $backend=$this->umBackend();
        $entry=$this->umEntry($backend,'um_profile','ytb-um-plan');
        $service=app(AaaLocalChangeService::class);
        $inUse=true;$linked=false;$writes=0;
        Http::preventStrayRequests();
        Http::fake(function(Request $r) use(&$inUse,&$linked,&$writes) {
            $path=parse_url($r->url(),PHP_URL_PATH);
            if ($r->method()==='PUT') {
                $this->assertSame('/rest/user-manager/profile-limitation',$path);
                $this->assertSame('0s',$r['from-time']);
                $this->assertSame('23h59m59s',$r['till-time']);
                $writes++;$linked=true;
                return Http::response([],200);
            }
            $this->assertSame('GET',$r->method());
            return Http::response(match($path) {
                '/rest/user-manager/profile'=>[['.id'=>'*A','name'=>'ytb-um-plan','validity'=>'7d','starts-when'=>'first-auth']],
                '/rest/user-manager/limitation'=>[['.id'=>'*B','name'=>'ytb-um-limit','transfer-limit'=>'10000000B','uptime-limit'=>'1h']],
                '/rest/user-manager/user-profile'=>$inUse?[['.id'=>'*C','user'=>'someone','profile'=>'ytb-um-plan']]:[],
                '/rest/user-manager/profile-limitation'=>$linked?[['.id'=>'*D','profile'=>'ytb-um-plan','limitation'=>'ytb-um-limit',
                    'from-time'=>'00:00:00','till-time'=>'23:59:59','weekdays'=>'monday,tuesday,wednesday,thursday,friday,saturday,sunday']]:[],
            },200);
        });
        $adapter=app(AaaRouterLocalWriter::class);
        $id=$service->request($this->admin,$backend->id,'um_profile','attach_limitation',$entry,['limitation'=>'ytb-um-limit']);
        $service->execute($id,$adapter);
        $this->assertSame('failed',AaaLocalChange::findOrFail($id)->status);
        $this->assertSame(0,$writes);
        $inUse=false;
        $next=$service->request($this->admin,$backend->id,'um_profile','attach_limitation',$entry,['limitation'=>'ytb-um-limit']);
        $service->execute($next,$adapter);
        $this->assertSame('verified',AaaLocalChange::findOrFail($next)->status);
        $this->assertSame(1,$writes);
    }

    public function test_um_edit_does_not_overwrite_changed_shared_user_count(): void
    {
        $backend=$this->umBackend();
        $entry=$this->umEntry($backend,'um_user','staff-existing','staff-eap',false);
        $service=app(AaaLocalChangeService::class);
        $id=$service->request($this->admin,$backend->id,'um_user','edit',$entry,['group'=>'staff-eap','shared_users'=>2]);
        Http::preventStrayRequests();
        Http::fake(function(Request $r) {
            $this->assertSame('GET',$r->method());
            return Http::response([['.id'=>'*A','name'=>'staff-existing','group'=>'staff-eap','disabled'=>'false','shared-users'=>'3']],200);
        });
        $service->execute($id,app(AaaRouterLocalWriter::class));
        $result=AaaLocalChange::findOrFail($id);
        $this->assertSame('failed',$result->status);
        $this->assertStringContainsString('Jumlah sesi berubah',$result->message);
        Http::assertSentCount(1);
    }

    public function test_um_write_policy_revocation_cancels_send_and_clears_secret(): void
    {
        $backend=$this->umBackend();
        $service=app(AaaLocalChangeService::class);
        $id=$service->request($this->admin,$backend->id,'um_user','create',null,[
            'name'=>'ytb-um-guest','group'=>'staff-eap','shared_users'=>1,'new_password'=>'synthetic-password',
        ]);
        config(['aaa.user_manager_write_enabled'=>false]);
        Http::preventStrayRequests();
        Http::fake();
        $service->execute($id,app(AaaRouterLocalWriter::class));
        $result=AaaLocalChange::findOrFail($id);
        $this->assertSame('failed',$result->status);
        $this->assertNull($result->secret);
        Http::assertNothingSent();
    }

    public function test_um_normalized_duration_and_byte_readback(): void
    {
        foreach (['1w','7d','7d00:00:00','168h'] as $value) {
            $this->assertSame(604800,AaaUserManagerPolicy::seconds($value));
        }
        $this->assertSame(0,AaaUserManagerPolicy::seconds('0s'));
        $this->assertNull(AaaUserManagerPolicy::seconds('unlimited'));
        $this->assertNull(AaaUserManagerPolicy::seconds('00:99:00'));
        $this->assertSame(10000000,AaaUserManagerPolicy::bytes('10000000B'));
        $this->assertSame(1048576,AaaUserManagerPolicy::bytes('1MiB'));
        $this->assertNull(AaaUserManagerPolicy::bytes('unlimited'));
    }
}
