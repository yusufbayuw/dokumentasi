<?php

namespace Tests\Feature;

use App\Filament\Resources\NacNetworkResource;
use App\Filament\Resources\NacNetworkResource\Pages\ManageNacNetworks;
use App\Filament\Resources\NetworkResource;
use App\Models\NacNetwork;
use App\Models\Network;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\FingerprintFleetService;
use App\Support\AaaInventoryException;
use App\Support\FingerprintScheduleXlsx;
use App\Support\MenuResourceImport;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Mockery;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MenuXlsxCoverageTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:',
            'cache.default'=>'array','livewire.temporary_file_upload.disk'=>'local']);
        DB::purge('sqlite');
        (require database_path('migrations/2014_10_12_000000_create_users_table.php'))->up();
        (require database_path('migrations/2023_11_05_061128_create_permission_tables.php'))->up();
        (require database_path('migrations/2026_10_07_070000_create_breezy_sessions_table.php'))->up();
        Schema::create('devices', function (Blueprint $table) {
            $table->id(); $table->string('nama'); $table->unsignedBigInteger('ip_address_id')->nullable();
        });
        Schema::create('device_interfaces', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('device_id'); $table->unsignedBigInteger('ip_address_id')->nullable();
        });
        (require database_path('migrations/2026_10_08_010000_create_nac_tables.php'))->up();
        (require database_path('migrations/2024_01_15_092925_create_networks_table.php'))->up();
        (require database_path('migrations/2024_01_15_105654_add_netmask_slash_to_networks_table.php'))->up();
        (require database_path('migrations/2024_01_15_092940_create_ip_addresses_table.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin = User::create(['name'=>'QA admin','username'=>'qa-menu-excel']);
        $this->admin->assignRole(Role::findOrCreate('super_admin','web'));
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $logger = Mockery::mock(ActivityLogger::class);
        $logger->shouldReceive('log')->andReturnNull();
        $this->app->instance(ActivityLogger::class, $logger);
    }

    public function test_clean_seeder_does_not_insert_unrelated_settings_and_branding_uses_config(): void
    {
        (require database_path('migrations/2023_12_29_203154_create_pengaturans_table.php'))->up();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->seed(\Database\Seeders\PengaturanSeeder::class);
        $this->assertSame(0,DB::table('pengaturans')->count());
        config(['app.name'=>'Dokumentasi Uji']);
        $this->assertSame('Dokumentasi Uji',(new \App\Filament\Pages\Dashboard())->getTitle());
    }

    public function test_new_menu_import_and_export_from_filament_with_private_file_cleanup(): void
    {
        Storage::fake('local');
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        foreach ([['name','ssid'],['New WiFi','qa-staging-ssid']] as $r=>$row) {
            foreach ($row as $c=>$value) {
                $sheet->setCellValueExplicit([$c+1,$r+1],$value,DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(),'menu-xlsx-test-');
        try {
            (new Xlsx($book))->save($path);
            $book->disconnectWorksheets();
            $file = UploadedFile::fake()->createWithContent('fixture.xlsx',file_get_contents($path));
            $page = Livewire::test(ManageNacNetworks::class);
            $page->assertTableActionVisible('menuImportXlsx')
                ->assertTableActionVisible('menuExportXlsx')
                ->callTableAction('menuTemplateXlsx')->assertFileDownloaded('template-nacnetwork.xlsx');
            $page->mountTableAction('menuImportXlsx')
                ->set('mountedTableActionsData.0.file',[$file])
                ->callMountedTableAction()->assertHasNoTableActionErrors();
            $this->assertSame('qa-staging-ssid', NacNetwork::query()->sole()->ssid);
            $this->assertFalse(NacNetwork::query()->sole()->enabled);
            $this->assertSame([], Storage::disk('local')->allFiles('livewire-tmp'));
            $page->callTableAction('menuExportXlsx')->assertFileDownloaded('nacnetwork.xlsx');
        } finally {
            unlink($path);
        }
    }

    public function test_existing_create_permissions_and_atomic_rollback_apply_to_new_importer(): void
    {
        $this->admin->givePermissionTo(Permission::findOrCreate('view_any_network','web'));
        $this->assertFalse(MenuResourceImport::allowed(NetworkResource::class));
        $this->admin->givePermissionTo(Permission::findOrCreate('create_network','web'));
        $this->assertTrue(MenuResourceImport::allowed(NetworkResource::class));
        MenuResourceImport::create(NetworkResource::class, [['address'=>'192.0.2.1','netmask_original'=>'30']]);
        $this->assertSame('192.0.2.0',Network::query()->sole()->network);
        $this->assertSame(2,DB::table('ip_addresses')->count());
        try {
            MenuResourceImport::create(NetworkResource::class, [
                ['address'=>'192.0.2.5','netmask_original'=>'30'],
                ['address'=>'192.0.2.2','netmask_original'=>'30'],
            ]);
            $this->fail('Overlapping subnet must reject the full import.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame(1,Network::query()->count());
            $this->assertSame(2,DB::table('ip_addresses')->count());
        }
        $this->actingAs(User::create(['name'=>'QA operator','username'=>'qa-menu-view']));
        $this->assertFalse(MenuResourceImport::allowed(NacNetworkResource::class));
    }

    public function test_role_import_creates_empty_roles_and_cannot_modify_existing_permissions(): void
    {
        $resource = \App\Filament\Resources\Shield\RoleResource::class;
        $this->admin->givePermissionTo(Permission::findOrCreate('view_any_shield::role','web'));
        $this->admin->givePermissionTo(Permission::findOrCreate('create_shield::role','web'));
        $this->assertTrue(MenuResourceImport::allowed($resource));
        MenuResourceImport::create($resource,[['name'=>'qa-empty-role']]);
        $role = Role::where('name','qa-empty-role')->sole();
        $this->assertCount(0,$role->permissions);
        try {
            MenuResourceImport::create($resource,[['name'=>'qa-rollback-role'],['name'=>'super_admin']]);
            $this->fail('Reserved role must be refused.');
        } catch (AaaInventoryException) {
            $this->assertFalse(Role::where('name','qa-rollback-role')->exists());
        }
    }

    public function test_schedule_round_trip_never_persists_and_rejects_invalid_reboot_interval(): void
    {
        $settings = FingerprintFleetService::defaults();
        $rows = array_map(fn($row)=>['key'=>$row[0],'value'=>(string)$row[1]], FingerprintScheduleXlsx::rows($settings));
        $this->assertSame($settings, FingerprintScheduleXlsx::parse($rows));
        $this->assertFalse(Schema::hasTable('fingerprint_settings'));
        $bad = array_map(fn($row)=>$row['key']==='schedules.reboot.frequency' ? array_replace($row,['value'=>'interval']) : $row,$rows);
        $this->expectException(AaaInventoryException::class);
        FingerprintScheduleXlsx::parse($bad);
    }
}
