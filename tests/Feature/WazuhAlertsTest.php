<?php

namespace Tests\Feature;

use App\Filament\Pages\SocAlerts;
use App\Models\User;
use App\Services\WazuhAlertsClient;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WazuhAlertsTest extends TestCase
{
    private const ORIGIN = 'https://indexer.example.test:9200';
    private const ENDPOINT = self::ORIGIN.'/wazuh-alerts-4.x-*/_search?allow_partial_search_results=false&allow_no_indices=false&ignore_unavailable=false';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'wazuh.enabled' => true, 'wazuh.alerts_enabled' => true,
            'wazuh.indexer_url' => self::ORIGIN, 'wazuh.indexer_username' => 'alert-reader',
            'wazuh.indexer_password' => 'fixture-password', 'wazuh.indexer_ca_bundle' => null]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
        $this->admin = User::create(['name' => 'Alerts QA', 'username' => 'alerts-qa', 'is_active' => true]);
        $this->admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        Http::preventStrayRequests();
    }

    private function client(): WazuhAlertsClient
    {
        return app(WazuhAlertsClient::class);
    }

    private function hit(int $level = 14, ?array $agent = null): array
    {
        return ['_index' => 'wazuh-alerts-4.x-2026.12.17', '_id' => 'fixture',
            '_source' => [
                'timestamp' => '2026-12-17T00:30:00.000+0000',
                'rule' => ['id' => '5710', 'level' => $level, 'description' => '<script>example</script>'],
                'agent' => $agent ?? ['id' => '001', 'ip' => '192.0.2.20', 'name' => 'Synthetic host'],
                'full_log' => 'raw-sensitive-fixture', 'data' => ['password' => 'unexpected-secret'],
            ]];
    }

    private function envelope(array $hits, ?int $total = null, string $relation = 'eq'): array
    {
        return ['timed_out' => false, '_shards' => ['total' => 2, 'successful' => 2, 'failed' => 0, 'skipped' => 0],
            'hits' => ['total' => ['value' => $total ?? count($hits), 'relation' => $relation], 'hits' => $hits]];
    }

    public function test_flags_and_active_super_admin_are_required_at_both_boundaries(): void
    {
        Http::fake();
        config(['wazuh.alerts_enabled' => false]);
        $this->assertFalse(SocAlerts::canAccess());
        $this->assertFalse(SocAlerts::shouldRegisterNavigation());
        foreach ([
            ['wazuh.alerts_enabled' => false, 'wazuh.enabled' => true],
            ['wazuh.alerts_enabled' => true, 'wazuh.enabled' => false],
        ] as $settings) {
            config($settings);
            try {
                $this->client()->search($this->admin);
                $this->fail('Disabled feature accessible');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        config(['wazuh.enabled' => true, 'wazuh.alerts_enabled' => true]);
        $user = User::create(['name' => 'viewer', 'username' => 'alerts-viewer', 'is_active' => true]);
        $this->actingAs($user);
        $this->assertFalse(SocAlerts::canAccess());
        Livewire::test(SocAlerts::class)->assertForbidden();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $user->update(['is_active' => false]);
        $this->assertFalse(WazuhAlertsClient::allowed($user));
        $this->assertFalse(WazuhAlertsClient::allowed(null));
        Http::assertNothingSent();
    }

    public function test_manual_native_action_projects_only_allowed_fields_and_uses_fixed_query(): void
    {
        $this->travelTo(now()->parse('2026-12-17T01:00:00Z'));
        Http::fake([self::ORIGIN.'/*' => Http::response($this->envelope([$this->hit()]))]);
        $page = Livewire::test(SocAlerts::class)->assertSee('Belum diperiksa');
        Http::assertNothingSent();
        $page->callAction('search', data: ['window' => '1h', 'severity' => 'critical', 'agent_id' => '001', 'rule_id' => '5710'])
            ->assertHasNoActionErrors()->assertSet('snapshot.status', 'connected')->assertSet('snapshot.total', 1)
            ->assertSet('snapshot.alerts.0.level', 14)->assertSet('snapshot.alerts.0.severity', 'critical')
            ->assertSee('Critical (14)')->assertSee('Synthetic host')->assertSee('Kandidat CMDB')
            ->assertDontSeeHtml('<script>example</script>')->assertDontSee('raw-sensitive-fixture')
            ->assertDontSee('unexpected-secret')->assertDontSee('fixture-password');
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();
            return $request->method() === 'POST' && $request->url() === self::ENDPOINT
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('alert-reader:fixture-password'))
                && $body === [
                    'size' => 50, 'track_total_hits' => 10000, 'timeout' => '4s',
                    'sort' => [['timestamp' => ['order' => 'desc']]],
                    '_source' => ['timestamp', 'rule.id', 'rule.level', 'rule.description', 'agent.id', 'agent.name', 'agent.ip'],
                    'query' => ['bool' => ['filter' => [
                        ['range' => ['timestamp' => ['gte' => '2026-12-17T00:00:00+00:00', 'lte' => '2026-12-17T01:00:00+00:00']]],
                        ['range' => ['rule.level' => ['gte' => 14, 'lte' => 16]]],
                        ['term' => ['agent.id' => '001']], ['term' => ['rule.id' => '5710']],
                    ]]],
                ];
        });
    }

    public function test_reconciliation_reuses_existing_cmdb_for_historical_agent_not_attacker_ip(): void
    {
        $network = DB::table('networks')->insertGetId([
            'address' => '192.0.2.0', 'netmask' => '255.255.255.0', 'netmask_original' => 24,
            'network' => '192.0.2.0', 'broadcast' => '192.0.2.255', 'hostMin' => '192.0.2.1',
            'hostMax' => '192.0.2.254', 'hostPerNet' => '254',
        ]);
        $type = DB::table('type_devices')->insertGetId(['nama' => 'Server', 'kode' => 'SRV', 'keterangan' => 'QA']);
        $ip = DB::table('ip_addresses')->insertGetId(['network_id' => $network, 'nama' => '192.0.2.20', 'status' => true]);
        $device = DB::table('devices')->insertGetId(['nama' => 'Synthetic host', 'type_device_id' => $type]);
        DB::table('device_interfaces')->insert(['device_id' => $device, 'name' => 'eth0', 'ip_address_id' => $ip, 'is_management' => false]);
        DB::table('devices')->insert(['nama' => 'Different host', 'type_device_id' => $type]);
        $before = DB::table('devices')->orderBy('id')->get()->toArray();
        $beforeInterfaces = DB::table('device_interfaces')->get()->toArray();
        $hits = [
            $this->hit(),
            $this->hit(8, ['id' => '002', 'ip' => '192.0.2.20', 'name' => 'Different host']),
            $this->hit(6, ['id' => '000', 'ip' => '192.0.2.20', 'name' => 'Synthetic host']),
            $this->hit(5, ['ip' => '192.0.2.20', 'name' => 'Synthetic host']),
        ];
        $hits[3]['_source']['data']['srcip'] = '192.0.2.20';
        Http::fake([self::ORIGIN.'/*' => Http::response($this->envelope($hits))]);
        $page = Livewire::test(SocAlerts::class)->call('searchAlerts')
            ->assertSee('Kandidat unik (IP)')->assertSee('Konflik IP dan nama')->assertSee('Manager (tidak dipetakan)');
        $mappings = array_column($page->get('snapshot')['alerts'], 'cmdb');
        $this->assertSame(['candidate', 'conflict', 'manager', 'unknown'], array_column($mappings, 'status'));
        $this->assertSame($device, $mappings[0]['device_id']);
        $this->assertNull($mappings[1]['device_id']);
        $this->assertNull($mappings[2]['device_id']);
        $this->assertNull($mappings[3]['device_id']);
        $this->assertEquals($before, DB::table('devices')->orderBy('id')->get()->toArray());
        $this->assertEquals($beforeInterfaces, DB::table('device_interfaces')->get()->toArray());
        Http::assertSentCount(1);
    }

    public function test_severity_boundaries_and_unknown_are_not_promoted(): void
    {
        foreach ([0 => 'low', 5 => 'low', 6 => 'medium', 9 => 'medium', 10 => 'high', 13 => 'high',
            14 => 'critical', 16 => 'critical', 17 => 'unknown', -1 => 'unknown'] as $level => $expected) {
            $this->assertSame($expected, WazuhAlertsClient::severity($level));
        }
        $this->assertSame('unknown', WazuhAlertsClient::severity(null));
    }

    public function test_invalid_filters_and_configuration_never_send_requests(): void
    {
        Http::fake();
        foreach ([['window' => '365d'], ['severity' => 'arbitrary'], ['agent_id' => '*'], ['rule_id' => '5710 OR *'],
            ['index' => '_all'], ['agent_id' => ['001']], ['rule_id' => 5710]] as $filters) {
            try {
                $this->client()->search($this->admin, $filters);
                $this->fail('Invalid filters accepted');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
        foreach (['http://indexer.example.test:9200', self::ORIGIN.'/evil', self::ORIGIN.'?q=x',
            'https://name:pass@indexer.example.test:9200'] as $url) {
            config(['wazuh.indexer_url' => $url]);
            $this->assertSame('unconfigured', $this->client()->search($this->admin)['status']);
        }
        config(['wazuh.indexer_url' => self::ORIGIN, 'wazuh.indexer_ca_bundle' => '/nonexistent/ca.pem']);
        $this->assertSame('unconfigured', $this->client()->search($this->admin)['status']);
        Http::assertNothingSent();
    }

    public function test_no_index_forbidden_partial_timeout_and_malformed_responses_are_not_empty_success(): void
    {
        $partial = $this->envelope([]);
        $partial['_shards']['failed'] = 1;
        $timeout = $this->envelope([]);
        $timeout['timed_out'] = true;
        $wrongIndex = $this->hit();
        $wrongIndex['_index'] = 'other-index';
        $sequence = Http::sequence()
            ->push($this->envelope([$this->hit()]))->pushStatus(403)->pushStatus(404)
            ->push($partial)->push($timeout)->push($this->envelope([], 2))
            ->push($this->envelope([$wrongIndex]))->push('not json')->push(str_repeat('x', 524289))
            ->push($this->envelope([]));
        Http::fake([self::ORIGIN.'/*' => $sequence]);
        $page = Livewire::test(SocAlerts::class)->call('searchAlerts')->assertSet('snapshot.total', 1);
        foreach (['forbidden', 'index_missing', 'unavailable', 'unavailable', 'unavailable', 'unavailable', 'unavailable', 'unavailable'] as $status) {
            $page->call('searchAlerts')->assertSet('snapshot.status', $status)->assertSet('snapshot.total', null)
                ->assertSet('snapshot.alerts', [])->assertDontSee('Synthetic host');
        }
        $page->call('searchAlerts')->assertSet('snapshot.status', 'connected')->assertSet('snapshot.total', 0)->assertSee('Tidak ada alert');
        Http::assertSentCount(10);
    }

    public function test_result_limit_and_lower_bound_are_visible_without_local_log_copies(): void
    {
        Http::fake([self::ORIGIN.'/*' => Http::response($this->envelope(array_fill(0, 50, $this->hit(10)), 10000, 'gte'))]);
        $page = Livewire::test(SocAlerts::class)->call('searchAlerts')
            ->assertSet('snapshot.total_relation', 'gte')->assertSee('minimal 10,000')->assertSee('Persempit filter');
        $this->assertCount(50, $page->get('snapshot')['alerts']);
        Http::assertSentCount(1);
    }
}
