<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\EditDevice;
use App\Filament\Resources\DeviceResource\RelationManagers\SnmpProfilesRelationManager;
use App\Filament\Resources\GedungResource\Pages\EditGedung;
use App\Filament\Resources\GedungResource\RelationManagers\LantaisRelationManager;
use App\Filament\Resources\LantaiResource\Pages\ListLantais;
use App\Models\Device;
use App\Models\Gedung;
use App\Models\Lantai;
use App\Models\NetworkSnmpProfile;
use App\Models\NetworkSnmpSnapshot;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InlineViewerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default'=>'sqlite', 'database.connections.sqlite.database'=>':memory:',
            'cache.default'=>'array', 'network_quality.enabled'=>true, 'network_quality.snmp.enabled'=>true,
            'filament.default_filesystem_disk'=>'public',
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force'=>true]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $user = User::create(['name'=>'Viewer QA', 'username'=>'viewer-qa', 'is_active'=>true]);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        foreach (['view_any_device','update_device','view_any_lantai','view_lantai','view_any_gedung','view_gedung','update_gedung'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
    }

    public function test_floor_plan_has_the_same_inline_viewer_on_floor_list_and_building_relation(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('qa-floor.png', 'synthetic fixture');
        $buildingId = DB::table('gedungs')->insertGetId(['nama'=>'Gedung QA','keterangan'=>'Synthetic']);
        $floor = Lantai::findOrFail(DB::table('lantais')->insertGetId([
            'gedung_id'=>$buildingId, 'nama'=>'Lantai QA', 'image_path'=>'qa-floor.png',
        ]));

        Livewire::test(ListLantais::class)
            ->assertTableActionVisible('viewFloorPlan', $floor)
            ->mountTableAction('viewFloorPlan', $floor)
            ->assertSee('Denah — Lantai QA')
            ->assertSee('qa-floor.png');

        Livewire::test(LantaisRelationManager::class, [
            'ownerRecord'=>Gedung::findOrFail($buildingId), 'pageClass'=>EditGedung::class,
        ])->assertTableActionVisible('viewFloorPlan', $floor)
            ->mountTableAction('viewFloorPlan', $floor)
            ->assertSee('Denah — Lantai QA')
            ->assertSee('qa-floor.png');

        Storage::disk('public')->delete('qa-floor.png');
        Livewire::test(ListLantais::class)->mountTableAction('viewFloorPlan', $floor)
            ->assertSee('Denah tidak tersedia atau file bukan gambar yang dapat ditampilkan.');
    }

    public function test_snmp_data_action_displays_only_selected_profile_and_requires_operator_permission(): void
    {
        $typeId = DB::table('type_devices')->insertGetId(['nama'=>'Router','kode'=>'RTR','keterangan'=>'Synthetic']);
        $device = Device::findOrFail(DB::table('devices')->insertGetId(['nama'=>'Router QA','type_device_id'=>$typeId]));
        $profile = NetworkSnmpProfile::create(['device_id'=>$device->id, 'version'=>'3', 'enabled'=>false]);
        NetworkSnmpSnapshot::create([
            'device_id'=>$device->id, 'network_snmp_profile_id'=>$profile->id, 'snmp_version'=>'3',
            'status'=>'completed', 'roots'=>[], 'snapshot_max_oids'=>100, 'snapshot_max_value_bytes'=>100,
            'started_at'=>now(), 'oid_count'=>1,
        ]);
        Livewire::test(SnmpProfilesRelationManager::class, ['ownerRecord'=>$device, 'pageClass'=>EditDevice::class])
            ->assertTableActionVisible('data', $profile)
            ->mountTableAction('data', $profile)
            ->assertSee('Data SNMP: Router QA')
            ->assertSee('Jumlah OID:')
            ->assertSee('Nilai terlalu besar:');

        $reader = User::create(['name'=>'Reader QA','username'=>'viewer-reader','is_active'=>true]);
        $reader->givePermissionTo(Permission::findOrCreate('view_any_device', 'web'));
        $this->actingAs($reader);
        Livewire::test(SnmpProfilesRelationManager::class, ['ownerRecord'=>$device, 'pageClass'=>EditDevice::class])
            ->assertTableActionHidden('data', $profile);
    }
}
