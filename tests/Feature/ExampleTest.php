<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']);
        \Illuminate\Support\Facades\DB::purge('sqlite');
        (require database_path('migrations/2023_12_29_203154_create_pengaturans_table.php'))->up();
    }

    public function test_root_redirects_to_filament_panel(): void
    {
        $this->get('/')
            ->assertRedirect('/app');
    }
}
