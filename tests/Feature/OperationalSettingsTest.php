<?php

namespace Tests\Feature;

use App\Filament\Resources\PengaturanResource;
use App\Filament\Resources\PengaturanResource\Pages\ManagePengaturans;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\OperationalSettings;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OperationalSettingsTest extends TestCase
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
        (require database_path('migrations/2023_12_29_203154_create_pengaturans_table.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin = User::create(['name'=>'QA Settings Admin','username'=>'qa-settings-admin']);
        $this->admin->assignRole(Role::findOrCreate('super_admin','web'));
        $this->admin->givePermissionTo(
            Permission::findOrCreate('view_any_pengaturan','web'),
            Permission::findOrCreate('update_pengaturan','web'),
        );
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $logger = Mockery::mock(ActivityLogger::class);
        $logger->shouldReceive('log')->andReturnNull();
        $this->app->instance(ActivityLogger::class,$logger);
    }

    public function test_native_ui_saves_effective_overrides_and_preserves_legacy_data(): void
    {
        DB::table('pengaturans')->insert(['nama'=>'legacy-placeholder','nilai'=>'old']);
        $baseline = config('app.name');
        $page = Livewire::test(ManagePengaturans::class)
            ->assertSee('Simpan konfigurasi')
            ->assertActionVisible('exportSettingsXlsx')
            ->assertActionVisible('importSettingsXlsx')
            ->fillForm([
                'app__name'=>'Dokumentasi QA',
                'cmdb__xlsx__max_rows'=>12,
                'aaa__enabled'=>true,
                'aaa__auto_refresh_minutes'=>15,
            ])->call('save')->assertHasNoFormErrors()->assertRedirect();
        $this->assertSame('old',DB::table('pengaturans')->where('nama','legacy-placeholder')->value('nilai'));
        $this->assertSame('"Dokumentasi QA"',DB::table('pengaturans')->where('nama','runtime.app.name')->value('nilai'));
        $this->assertSame(5,DB::table('pengaturans')->count());
        $this->assertSame($baseline,config('app.name'));

        Route::get('/qa-settings-read',fn () => [
            'name'=>config('app.name'), 'rows'=>\App\Support\AaaWorkbook::maxRows(),
            'aaa'=>config('aaa.enabled'),'brand'=>Filament::getDefaultPanel()->getBrandName(),
        ]);
        $this->getJson('/qa-settings-read')->assertOk()->assertExactJson([
            'name'=>'Dokumentasi QA','rows'=>12,'aaa'=>true,'brand'=>'Dokumentasi QA',
        ]);
        $this->assertSame($baseline,config('app.name'));
        // Actual panel GET exercises the global runtime middleware.
        $this->get(PengaturanResource::getUrl())->assertOk()->assertSee('Dokumentasi QA');
        // Livewire's direct component test helper bypasses global middleware.
        $settings = app(OperationalSettings::class);
        $settings->enter();
        try {
            Livewire::test(ManagePengaturans::class)->assertFormSet(['app__name'=>'Dokumentasi QA','cmdb__xlsx__max_rows'=>12])
                ->callAction('exportSettingsXlsx')->assertFileDownloaded('pengaturan.xlsx');
        } finally {
            $settings->leave();
        }
    }

    public function test_worker_and_scheduler_load_latest_settings_without_polluting_baseline(): void
    {
        $settings = app(OperationalSettings::class);
        $baseline = config('cmdb.monitoring.schedule_minutes');
        $data = $settings->formData();
        $data['cmdb__monitoring__schedule_minutes'] = 13;
        $data['cmdb__maintenance__prune_monitoring_at'] = '04:12';
        $settings->save($this->admin,$data);

        $job = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $job->shouldReceive('payload')->andReturn([]);
        Event::dispatch(new \Illuminate\Queue\Events\JobProcessing('database',$job));
        $this->assertSame(13,config('cmdb.monitoring.schedule_minutes'));
        Event::dispatch(new \Illuminate\Queue\Events\JobProcessed('database',$job));
        $this->assertSame($baseline,config('cmdb.monitoring.schedule_minutes'));

        Artisan::call('schedule:list');
        $output = Artisan::output();
        $this->assertStringContainsString('*/13', $output);
        $this->assertMatchesRegularExpression('/12\s+4\s+\*/',$output);
        $this->assertSame($baseline,config('cmdb.monitoring.schedule_minutes'));

        $data['cmdb__monitoring__schedule_minutes'] = 9;
        $settings->save($this->admin,$data);
        Event::dispatch(new \Illuminate\Queue\Events\JobProcessing('database',$job));
        $this->assertSame(9,config('cmdb.monitoring.schedule_minutes'));
        Event::dispatch(new \Illuminate\Queue\Events\JobExceptionOccurred('database',$job,new \RuntimeException('synthetic')));
        $this->assertSame($baseline,config('cmdb.monitoring.schedule_minutes'));
    }

    public function test_permissions_server_ceiling_and_cross_field_limits_cannot_be_bypassed(): void
    {
        $settings = app(OperationalSettings::class);
        $data = $settings->formData();
        foreach ([
            ['aaa__freeradius_write_enabled'=>true],
            ['network_quality__allowed_tcp_ports'=>'22'],
            ['cmdb__xlsx__max_rows'=>999],
            ['network_quality__quality__latency_bad_ms'=>1],
            ['app__brand_logo'=>'../../.env'],
        ] as $overrides) {
            try {
                $settings->save($this->admin,array_replace($data,$overrides));
                $this->fail('Unsafe configuration must be refused.');
            } catch (ValidationException) {
                $this->assertSame(0,DB::table('pengaturans')->count());
            }
        }
        try {
            $settings->preview([['key'=>'app.key','value'=>'unapproved']]);
            $this->fail('Unapproved key must not be imported.');
        } catch (\App\Support\AaaInventoryException) {
            $this->assertSame(0,DB::table('pengaturans')->count());
        }
        $viewer = User::create(['name'=>'Read only user','username'=>'qa-settings-viewer']);
        $viewer->assignRole(Role::findOrCreate('super_admin','web'));
        $viewer->givePermissionTo(Permission::findOrCreate('view_any_pengaturan','web'));
        $this->actingAs($viewer);
        Livewire::test(ManagePengaturans::class)->assertActionHidden('importSettingsXlsx')->call('save')->assertForbidden();
        $operator = User::create(['name'=>'Operator','username'=>'qa-settings-operator']);
        $operator->givePermissionTo(Permission::findOrCreate('view_any_pengaturan','web'));
        $this->actingAs($operator);
        $this->assertFalse(PengaturanResource::canViewAny());
        Livewire::test(ManagePengaturans::class)->assertForbidden();
    }

    public function test_xlsx_upload_previews_settings_without_saving_and_cleans_up(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $book->getActiveSheet()->fromArray([
            ['key','value'],['cmdb.xlsx.max_rows',14],['app.name','Dokumentasi XLSX QA'],
        ]);
        $path = tempnam(sys_get_temp_dir(),'settings-upload-');
        try {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $book->disconnectWorksheets();
            $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('fixture.xlsx',file_get_contents($path));
            $page = Livewire::test(ManagePengaturans::class)->mountAction('importSettingsXlsx')
                ->set('mountedActionsData.0.file',[$file])->callMountedAction()
                ->assertHasNoActionErrors()->assertFormSet([
                    'cmdb__xlsx__max_rows'=>14,'app__name'=>'Dokumentasi XLSX QA',
                ]);
            $this->assertSame(0,DB::table('pengaturans')->count());
            $this->assertSame([],\Illuminate\Support\Facades\Storage::disk('local')->allFiles('livewire-tmp'));
            $page->call('save')->assertHasNoFormErrors();
            $this->assertSame('14',DB::table('pengaturans')->where('nama','runtime.cmdb.xlsx.max_rows')->value('nilai'));
        } finally {
            unlink($path);
        }
    }

    public function test_branding_upload_applies_only_selected_asset_and_serves_png_without_public_symlink(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $settings = app(OperationalSettings::class);
        $data = $settings->formData();
        $data['cmdb__xlsx__max_rows'] = 13;
        $settings->save($this->admin,$data);
        $file = \Illuminate\Http\UploadedFile::fake()->image('logo.jpg',120,60);
        Livewire::test(ManagePengaturans::class)->assertActionVisible('uploadBranding')->mountAction('uploadBranding')
            ->setActionData(['kind'=>'app.brand_logo'])
            ->set('mountedActionsData.0.file',[$file])
            ->callMountedAction()->assertHasNoActionErrors()->assertRedirect();
        $path = json_decode(DB::table('pengaturans')->where('nama','runtime.app.brand_logo')->value('nilai'),true);
        $this->assertMatchesRegularExpression('~^branding/[a-f0-9]{32}\.png$~',$path);
        $this->assertSame('13',DB::table('pengaturans')->where('nama','runtime.cmdb.xlsx.max_rows')->value('nilai'));
        $this->assertNull(DB::table('pengaturans')->where('nama','runtime.app.favicon')->value('nilai'));
        $this->assertSame([],\Illuminate\Support\Facades\Storage::disk('local')->allFiles('livewire-tmp'));
        $png = \Illuminate\Support\Facades\Storage::disk('local')->get($path);
        $this->assertSame(IMAGETYPE_PNG,getimagesizefromstring($png)[2]);
        $response = $this->get('/'.$path)->assertOk()->assertHeader('Content-Type','image/png')
            ->assertHeader('X-Content-Type-Options','nosniff');
        $this->assertSame($png,$response->streamedContent());
        $this->get('/branding/not-a-generated-file.png')->assertNotFound();
        $settings->enter();
        try {
            $this->assertSame($path,config('app.brand_logo'));
            $this->assertStringEndsWith('/'.$path,Filament::getDefaultPanel()->getBrandLogo());
        } finally {
            $settings->leave();
        }
    }

    public function test_branding_rejects_non_raster_and_excess_dimensions_and_unapproved_save(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $path = tempnam(sys_get_temp_dir(),'branding-qa-');
        try {
            file_put_contents($path,'<svg xmlns="http://www.w3.org/2000/svg"><script>unsafe</script></svg>');
            foreach ([false,true] as $wide) {
                if ($wide) {
                    $image = imagecreatetruecolor(2049,1);
                    imagepng($image,$path);
                }
                try {
                    \App\Support\BrandingAssets::store($path);
                    $this->fail('Unsupported image must not be stored.');
                } catch (\App\Support\AaaInventoryException) {
                    $this->assertSame([],\Illuminate\Support\Facades\Storage::disk('local')->allFiles('branding'));
                }
            }
        } finally {
            unlink($path);
        }
        $viewer = User::create(['name'=>'Viewer','username'=>'qa-branding-viewer']);
        $viewer->assignRole(Role::findOrCreate('super_admin','web'));
        $viewer->givePermissionTo(Permission::findOrCreate('view_any_pengaturan','web'));
        $this->actingAs($viewer);
        Livewire::test(ManagePengaturans::class)->assertActionHidden('uploadBranding');
        $this->assertSame(0,DB::table('pengaturans')->count());
    }

    public function test_server_revocation_cannot_be_overridden_by_saved_settings(): void
    {
        config(['aaa.freeradius_write_enabled'=>true,'network_quality.allowed_tcp_ports'=>[443,8443]]);
        $settings = app(OperationalSettings::class);
        $data = $settings->formData();
        $data['aaa__freeradius_write_enabled'] = false;
        $data['network_quality__allowed_tcp_ports'] = '8443';
        $settings->save($this->admin,$data);
        $settings->enter();
        $this->assertFalse(config('aaa.freeradius_write_enabled'));
        $this->assertSame([8443],config('network_quality.allowed_tcp_ports'));
        $settings->leave();
        // Simulate a previously stored enabled override and revoked server approval.
        DB::table('pengaturans')->where('nama','runtime.aaa.freeradius_write_enabled')->update(['nilai'=>'true']);
        config(['aaa.freeradius_write_enabled'=>false,'network_quality.allowed_tcp_ports'=>[443]]);
        $settings->enter();
        $this->assertFalse(config('aaa.freeradius_write_enabled'));
        $this->assertSame([],config('network_quality.allowed_tcp_ports'));
        $settings->leave();
    }

    public function test_import_preview_and_reset_use_the_existing_database_and_only_save_explicitly(): void
    {
        $settings = app(OperationalSettings::class);
        $preview = $settings->preview([
            ['key'=>'cmdb.xlsx.max_rows','value'=>'14'],
            ['key'=>'network_quality.allowed_tcp_ports','value'=>'443'],
        ]);
        $this->assertSame(14,$preview['cmdb__xlsx__max_rows']);
        $this->assertSame('443',$preview['network_quality__allowed_tcp_ports']);
        $this->assertSame(0,DB::table('pengaturans')->count());
        $settings->save($this->admin,$preview);
        $this->assertSame(2,DB::table('pengaturans')->count());
        $settings->enter();
        $this->assertSame([443],config('network_quality.allowed_tcp_ports'));
        $settings->save($this->admin,$settings->formData($settings->defaults()));
        $settings->leave();
        $this->assertSame(0,DB::table('pengaturans')->count());
    }
    public function test_cctv_cidr_requires_server_approval_and_ui_opt_in(): void
    {
        config(['cmdb.cctv.approved_cidrs'=>['198.51.100.0/24','169.254.0.0/16','0.0.0.0/0','198.51.100.12/24'],
            'cmdb.cctv.additional_cidrs'=>[]]);
        $settings = app(OperationalSettings::class);
        $this->assertSame(['198.51.100.0/24'],\App\Support\CctvDevice::approvedCidrs());
        $this->assertFalse(\App\Support\CctvDevice::allowsAddress('198.51.100.12'));
        $this->assertTrue(\App\Support\CctvDevice::allowsAddress('10.0.0.1'));

        $data = $settings->formData();
        $field = 'cmdb__cctv__additional_cidrs';
        try {
            $settings->save($this->admin,array_replace($data,[$field=>'169.254.0.0/16']));
            $this->fail('Reserved subnet must never be allowed.');
        } catch (ValidationException) {
            $this->assertSame(0,DB::table('pengaturans')->count());
        }

        Livewire::test(ManagePengaturans::class)->fillForm([$field=>'198.51.100.0/24'])
            ->call('save')->assertHasNoFormErrors();
        $settings->enter();
        try {
            $this->assertTrue(\App\Support\CctvDevice::allowsAddress('198.51.100.12'));
            $this->assertFalse(\App\Support\CctvDevice::allowsAddress('203.0.113.12'));
            config(['cmdb.cctv.approved_cidrs'=>[]]);
            $this->assertFalse(\App\Support\CctvDevice::allowsAddress('198.51.100.12'));
        } finally {
            $settings->leave();
        }
        $settings->enter();
        try {
            $this->assertSame([],config('cmdb.cctv.additional_cidrs'));
        } finally {
            $settings->leave();
        }
    }
}
