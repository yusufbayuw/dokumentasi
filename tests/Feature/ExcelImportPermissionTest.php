<?php

namespace Tests\Feature;

use App\Models\User;
use EightyNine\ExcelImport\ExcelImportAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ExcelImportPermissionTest extends TestCase
{
    public function test_import_and_upsert_actions_use_existing_permissions(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        (require database_path('migrations/2014_10_12_000000_create_users_table.php'))->up();
        (require database_path('migrations/2023_11_05_061128_create_permission_tables.php'))->up();
        (require database_path('migrations/2026_10_07_070000_create_breezy_sessions_table.php'))->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::create(['name' => 'QA', 'username' => 'qa-import']);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        $resources = [
            'Device' => ['Devices', 'device'],
            'Gedung' => ['Gedungs', 'gedung'],
            'Lantai' => ['Lantais', 'lantai'],
            'Ruangan' => ['Ruangans', 'ruangan'],
            'Topology' => ['Topologies', 'topology'],
            'TypeDevice' => ['TypeDevices', 'type::device'],
            'Unit' => ['Units', 'unit'],
            'User' => ['Users', 'user'],
        ];
        $actions = function (string $name, string $plural): array {
            $page = 'App\\Filament\\Resources\\'.$name.'Resource\\Pages\\List'.$plural;
            $method = new ReflectionMethod($page, 'getHeaderActions');
            return collect($method->invoke(new $page))
                ->filter(fn ($action) => $action instanceof ExcelImportAction)
                ->keyBy(fn ($action) => $action->getName())
                ->all();
        };

        foreach ($resources as $name => [$plural, $permission]) {
            $view = Permission::findOrCreate('view_any_'.$permission, 'web');
            $create = Permission::findOrCreate('create_'.$permission, 'web');
            $user->givePermissionTo($view);
            $this->assertTrue($actions($name, $plural)['import']->isDisabled(), $name.' view-only import');
            $user->givePermissionTo($create);
            $this->assertFalse($actions($name, $plural)['import']->isDisabled(), $name.' authorized import');

            if (in_array($name, ['Topology', 'User'], true)) {
                $update = Permission::findOrCreate('update_'.$permission, 'web');
                $this->assertTrue($actions($name, $plural)['update']->isDisabled(), $name.' upsert without update');
                $user->givePermissionTo($update);
                $this->assertFalse($actions($name, $plural)['update']->isDisabled(), $name.' authorized upsert');
                $user->revokePermissionTo($create);
                $this->assertTrue($actions($name, $plural)['update']->isDisabled(), $name.' upsert without create');
                $user->revokePermissionTo($update);
            } else {
                $user->revokePermissionTo($create);
            }
        }
    }
}
