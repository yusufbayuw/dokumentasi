<?php

namespace Tests\Feature;

use App\Filament\Pages\SocWazuh;
use App\Models\User;
use App\Services\WazuhManagerClient;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WazuhSocTest extends TestCase
{
    private const ORIGIN = 'https://manager.example.test:55000';
    private const TOKEN = 'synthetic.header.signature';
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'wazuh.enabled' => true, 'wazuh.manager_url' => self::ORIGIN,
            'wazuh.username' => 'fixture-reader', 'wazuh.password' => 'fixture-secret', 'wazuh.ca_bundle' => null]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
        $this->admin = User::create(['name' => 'SOC QA', 'username' => 'soc-qa', 'is_active' => true]);
        $this->admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        Http::preventStrayRequests();
    }

    private function client(): WazuhManagerClient
    {
        return app(WazuhManagerClient::class);
    }

    private function agent(string $id = '001'): array
    {
        return ['id' => $id, 'name' => '<script>example</script>', 'ip' => '192.0.2.20',
            'status' => 'active', 'version' => 'Wazuh v4.14', 'os' => ['name' => 'Ubuntu', 'version' => '24.04'],
            'lastKeepAlive' => '2026-12-17T01:00:00Z', 'secret' => 'unexpected-secret'];
    }

    private function envelope(array $items, ?int $total = null): array
    {
        return ['error' => 0, 'data' => ['affected_items' => $items,
            'total_affected_items' => $total ?? count($items), 'total_failed_items' => 0, 'failed_items' => []]];
    }

    private function fakeInventory(array $payload): void
    {
        Http::fake([
            self::ORIGIN.'/security/user/authenticate?raw=true' => Http::response(self::TOKEN),
            self::ORIGIN.'/agents?*' => Http::response($payload),
        ]);
    }

    public function test_cmdb_reconciliation_is_read_only_and_distinguishes_candidates_conflicts_and_unknowns(): void
    {
        $network = DB::table('networks')->insertGetId([
            'address' => '192.0.2.0', 'netmask' => '255.255.255.0', 'netmask_original' => 24,
            'network' => '192.0.2.0', 'broadcast' => '192.0.2.255', 'hostMin' => '192.0.2.1',
            'hostMax' => '192.0.2.254', 'hostPerNet' => '254',
        ]);
        $type = DB::table('type_devices')->insertGetId(['nama' => 'Server', 'kode' => 'SRV', 'keterangan' => 'QA']);
        $ips = [];
        foreach ([20, 21, 22] as $suffix) {
            $ips[$suffix] = DB::table('ip_addresses')->insertGetId([
                'network_id' => $network, 'nama' => '192.0.2.'.$suffix, 'status' => true,
            ]);
        }
        $legacy = DB::table('devices')->insertGetId(['nama' => 'Server A', 'type_device_id' => $type, 'ip_address_id' => $ips[20]]);
        $interface = DB::table('devices')->insertGetId(['nama' => 'Server B', 'type_device_id' => $type]);
        DB::table('devices')->insertGetId(['nama' => 'Server C', 'type_device_id' => $type, 'ip_address_id' => $ips[22]]);
        DB::table('devices')->insert(['nama' => 'Server C', 'type_device_id' => $type]);
        $numeric = DB::table('devices')->insertGetId(['nama' => '0', 'type_device_id' => $type]);
        DB::table('device_interfaces')->insert([
            ['device_id' => $legacy, 'name' => 'eth0', 'ip_address_id' => $ips[20], 'is_management' => true],
            ['device_id' => $interface, 'name' => 'eth0', 'ip_address_id' => $ips[21], 'is_management' => false],
            ['device_id' => $interface, 'name' => 'eth1', 'ip_address_id' => $ips[22], 'is_management' => false],
        ]);
        $items = [
            ['id' => '001', 'ip' => '192.0.2.20', 'name' => 'SERVER A'],
            ['id' => '002', 'ip' => '192.0.2.21', 'name' => 'unmatched hostname'],
            ['id' => '003', 'ip' => '192.0.2.22', 'name' => null],
            ['id' => '004', 'ip' => '192.0.2.20', 'name' => 'Server B'],
            ['id' => '005', 'ip' => 'any', 'name' => 'Server C'],
            ['id' => '006', 'ip' => '192.0.2.250', 'name' => 'unmatched'],
            ['id' => '007', 'ip' => 'any', 'name' => null],
            ['id' => '008', 'ip' => 'any', 'name' => 'Server B'],
            ['id' => '000', 'ip' => '192.0.2.20', 'name' => 'Server A'],
            ['id' => '009', 'ip' => '127.0.0.1', 'name' => null],
            ['id' => '010', 'ip' => 'any', 'name' => '0'],
        ];
        $before = DB::table('devices')->orderBy('id')->get()->toArray();
        $beforeInterfaces = DB::table('device_interfaces')->orderBy('id')->get()->toArray();
        $this->fakeInventory($this->envelope($items));
        $page = Livewire::test(SocWazuh::class)->call('refreshInventory')
            ->assertSet('snapshot.status', 'connected')
            ->assertSee('Rekonsiliasi CMDB')->assertSee('Kandidat unik (IP)')
            ->assertSee('Konflik IP dan nama')->assertSee('Ambigu')->assertSee('Belum terpetakan');
        $mapped = array_column($page->get('snapshot')['agents'], 'cmdb');
        $this->assertSame([
            'candidate', 'candidate', 'ambiguous', 'conflict', 'ambiguous', 'unmapped',
            'unknown', 'name_candidate', 'manager', 'unknown', 'name_candidate',
        ], array_column($mapped, 'status'));
        $this->assertSame($legacy, $mapped[0]['device_id']);
        $this->assertSame(1, $mapped[0]['ip_matches']);
        $this->assertSame(1, $mapped[0]['name_matches']);
        $this->assertSame($interface, $mapped[1]['device_id']);
        $this->assertSame(2, $mapped[2]['ip_matches']);
        $this->assertSame(2, $mapped[4]['name_matches']);
        $this->assertSame($interface, $mapped[7]['device_id']);
        $this->assertNull($mapped[8]['ip_matches']);
        $this->assertSame($numeric, $mapped[10]['device_id']);
        foreach ([2, 3, 4, 5, 6, 8, 9] as $index) {
            $this->assertNull($mapped[$index]['device_id']);
        }
        $this->assertEquals($before, DB::table('devices')->orderBy('id')->get()->toArray());
        $this->assertEquals($beforeInterfaces, DB::table('device_interfaces')->orderBy('id')->get()->toArray());
        Http::assertSentCount(2);
    }

    public function test_reconciliation_rejects_unauthorized_actor(): void
    {
        $this->expectException(HttpException::class);
        \App\Support\WazuhAgentInventory::reconcile([], null);
    }

    public function test_disabled_and_unauthorized_users_cannot_read_or_navigate(): void
    {
        Http::fake();
        config(['wazuh.enabled' => false]);
        $this->assertFalse(SocWazuh::canAccess());
        $this->assertFalse(SocWazuh::shouldRegisterNavigation());
        try {
            $this->client()->inventory($this->admin);
            $this->fail('Disabled integration was accessible');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        config(['wazuh.enabled' => true]);
        $user = User::create(['name' => 'SOC viewer', 'username' => 'soc-viewer', 'is_active' => true]);
        $this->actingAs($user);
        $this->assertFalse(SocWazuh::canAccess());
        Livewire::test(SocWazuh::class)->assertForbidden();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $user->update(['is_active' => false]);
        $this->assertFalse(WazuhManagerClient::allowed($user));
        $this->assertFalse(WazuhManagerClient::allowed(null));
        Http::assertNothingSent();
    }

    public function test_untrusted_or_incomplete_configuration_never_sends_credentials(): void
    {
        Http::fake();
        foreach (['http://manager.example.test', 'https://user:password@manager.example.test',
            'https://manager.example.test/agents', 'https://manager.example.test?foo=bar',
            'https://manager.example.test#fragment', "https://manager.example.test\n", 'https://bad host'] as $url) {
            config(['wazuh.manager_url' => $url]);
            $this->assertSame('unconfigured', $this->client()->inventory($this->admin)['status'], $url);
        }
        config(['wazuh.manager_url' => self::ORIGIN, 'wazuh.ca_bundle' => '/missing/soc-ca-bundle.pem']);
        $this->assertFalse($this->client()->configured());
        config(['wazuh.ca_bundle' => false]);
        $this->assertFalse($this->client()->configured());
        config(['wazuh.ca_bundle' => null, 'wazuh.password' => '']);
        $this->assertFalse($this->client()->configured());
        Http::assertNothingSent();
    }

    public function test_manual_read_only_inventory_has_separate_auth_and_bearer_requests_and_no_secrets(): void
    {
        $this->fakeInventory($this->envelope([$this->agent()]));
        $page = Livewire::test(SocWazuh::class)->assertSee('Belum diperiksa');
        Http::assertNothingSent();
        $page->call('refreshInventory')->assertSet('snapshot.status', 'connected')
            ->assertSet('snapshot.total', 1)->assertSet('snapshot.agents.0.id', '001')
            ->assertSee('Ubuntu')->assertSee('192.0.2.20')
            ->assertDontSee('fixture-secret')->assertDontSee(self::TOKEN)->assertDontSee('unexpected-secret')
            ->assertDontSeeHtml('<script>example</script>');
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::ORIGIN.'/security/user/authenticate?raw=true'
            && $request->body() === ''
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('fixture-reader:fixture-secret')));
        Http::assertSent(function (Request $request): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            return $request->method() === 'GET' && str_starts_with($request->url(), self::ORIGIN.'/agents?')
                && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
                && $query['offset'] === '0' && $query['limit'] === '50' && $query['sort'] === '+id'
                && $query['select'] === 'id,name,ip,status,version,os.name,os.version,lastKeepAlive';
        });
    }

    public function test_tls_verification_and_request_bounds_apply_to_both_calls(): void
    {
        $optionsSeen = [];
        Http::fake(function (Request $request, array $options) use (&$optionsSeen) {
            $optionsSeen[] = $options;
            return $request->method() === 'POST' ? Http::response(self::TOKEN) :
                Http::response($this->envelope([]));
        });
        $this->assertSame('connected', $this->client()->inventory($this->admin)['status']);
        $ca = tempnam(sys_get_temp_dir(), 'soc-ca-');
        try {
            config(['wazuh.ca_bundle' => $ca]);
            $this->assertSame('connected', $this->client()->inventory($this->admin)['status']);
            $this->assertCount(4, $optionsSeen);
            foreach ($optionsSeen as $i => $options) {
                $this->assertSame($i < 2 ? true : $ca, $options['verify']);
                $this->assertFalse($options['allow_redirects']);
                $this->assertSame('', $options['proxy']);
                $this->assertEquals(3, $options['connect_timeout']);
                $this->assertEquals(6, $options['timeout']);
                $this->assertIsCallable($options['progress']);
            }
        } finally {
            unlink($ca);
        }
    }

    public function test_invalid_token_stops_before_inventory(): void
    {
        Http::fake([self::ORIGIN.'/security/user/authenticate?raw=true' => Http::response('not-a-jwt')]);
        $this->assertSame('unavailable', $this->client()->inventory($this->admin)['status']);
        Http::assertSentCount(1);
    }

    public function test_pagination_is_bounded_and_missing_values_remain_unknown(): void
    {
        $first = array_map(fn ($id) => $this->agent(sprintf('%03d', $id)), range(1, 50));
        Http::fake([
            self::ORIGIN.'/security/user/authenticate?raw=true' => Http::response(self::TOKEN),
            self::ORIGIN.'/agents?*' => function (Request $request) use ($first) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                return Http::response($this->envelope($query['offset'] === '0' ? $first :
                    [['id' => '051', 'status' => 'unexpected']], 51));
            },
        ]);
        $page = Livewire::test(SocWazuh::class)->call('refreshInventory')->assertSet('snapshot.total', 51)
            ->call('nextPage')->assertSet('snapshot.offset', 50)
            ->assertSet('snapshot.agents.0.status', 'unknown')->assertSet('snapshot.agents.0.os', null)
            ->call('nextPage')->assertSet('snapshot.offset', 50)
            ->call('previousPage')->assertSet('snapshot.offset', 0);
        Http::assertSentCount(6);
        $this->assertCount(50, $page->get('snapshot')['agents']);
    }

    public function test_redirect_and_invalid_auth_response_stop_before_inventory(): void
    {
        Http::fake([self::ORIGIN.'/security/user/authenticate?raw=true' => Http::response('', 302,
            ['Location' => 'https://other.example.test/'])]);
        $this->assertSame('unavailable', $this->client()->inventory($this->admin)['status']);
        Http::assertSentCount(1);
    }

    public function test_auth_denied_does_not_attempt_inventory(): void
    {
        Http::fake([self::ORIGIN.'/security/user/authenticate?raw=true' => Http::response('fixture-secret', 401)]);
        $result = $this->client()->inventory($this->admin);
        $this->assertSame('authentication_failed', $result['status']);
        $this->assertNull($result['total']);
        $this->assertSame([], $result['agents']);
        Http::assertSentCount(1);
    }

    public function test_permission_failure_clears_old_snapshot_without_false_zero(): void
    {
        Http::fake([
            self::ORIGIN.'/security/user/authenticate?raw=true' => Http::response(self::TOKEN),
            self::ORIGIN.'/agents?*' => Http::sequence()->push($this->envelope([$this->agent()]))
                ->push('fixture-secret', 403),
        ]);
        Livewire::test(SocWazuh::class)->call('refreshInventory')->assertSet('snapshot.total', 1)
            ->call('refreshInventory')->assertSet('snapshot.status', 'inventory_forbidden')
            ->assertSet('snapshot.total', null)->assertSet('snapshot.agents', [])
            ->assertDontSee('fixture-secret')->assertDontSee('192.0.2.20');
    }

    public function test_empty_inventory_is_distinct_from_invalid_partial_duplicate_or_oversize_response(): void
    {
        Http::fake([
            self::ORIGIN.'/security/user/authenticate?raw=true' => Http::response(self::TOKEN),
            self::ORIGIN.'/agents?*' => Http::sequence()->push($this->envelope([]))
                ->push($this->envelope([$this->agent()], 2))
                ->push($this->envelope([$this->agent(), $this->agent()]))
                ->push(['error' => 1, 'data' => $this->envelope([])['data']])
                ->push(str_repeat('x', 524289)),
        ]);
        $empty = $this->client()->inventory($this->admin);
        $this->assertSame('connected', $empty['status']);
        $this->assertSame(0, $empty['total']);
        for ($i = 0; $i < 4; $i++) {
            $result = $this->client()->inventory($this->admin);
            $this->assertSame('unavailable', $result['status']);
            $this->assertNull($result['total']);
            $this->assertSame([], $result['agents']);
        }
    }
}
