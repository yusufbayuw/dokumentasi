<?php

namespace Tests\Feature;

use App\Models\AaaBackend;
use App\Services\AaaInventoryReader;
use App\Support\AaaEndpoint;
use App\Support\AaaInventoryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PDO;
use Tests\TestCase;

class AaaInventoryReaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['aaa.endpoints'=>[
            'test-router'=>['type'=>'routeros','url'=>'https://router.example.test'],
            'radius'=>['type'=>'freeradius','database'=>'radius','socket'=>'/run/mysqld/mysqld.sock'],
        ]]);
        Http::preventStrayRequests();
    }

    private function backend(string $mode): AaaBackend
    {
        $backend = new AaaBackend();
        $backend->forceFill(['mode'=>$mode,'endpoint_key'=>$mode==='freeradius'?'radius':'test-router',
            'username'=>'inventory-reader','password'=>'fixture-service-password']);
        return $backend;
    }

    public function test_endpoint_is_operator_owned_and_requires_verified_transport(): void
    {
        $this->assertSame(['test-router'=>'test-router'], AaaEndpoint::options('mikrotik_local'));
        $this->assertSame(['test-router'=>'test-router'], AaaEndpoint::options('user_manager'));
        $this->assertSame(['radius'=>'radius'], AaaEndpoint::options('freeradius'));
        config(['aaa.endpoints.bad'=>['type'=>'routeros','url'=>'http://router.example.test']]);
        $this->assertArrayNotHasKey('bad', AaaEndpoint::options('mikrotik_local'));
        $this->expectException(AaaInventoryException::class);
        AaaEndpoint::resolve('mikrotik_local','unregistered');
    }

    public function test_router_modes_request_only_fixed_read_only_projections(): void
    {
        $datasets = [];
        $calls = [];
        Http::fake(function (Request $request) use (&$datasets, &$calls) {
                $this->assertSame('GET', $request->method());
                $path = parse_url($request->url(), PHP_URL_PATH);
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $spec = collect($datasets)->first(fn ($d)=>$d[0]===$path);
                $this->assertNotNull($spec);
                $this->assertStringNotContainsString('password', $request->url());
                $this->assertStringNotContainsString('otp-secret', $request->url());
                $this->assertStringNotContainsString('shared-secret', $request->url());
                $this->assertStringContainsString('.proplist=', $request->url());
                $calls[] = $path;
                return Http::response([[
                    '.id'=>'*1','name'=>'fixture-user','user'=>'fixture-user','profile'=>'staff','group'=>'staff',
                    'disabled'=>'false','password'=>'must-not-be-stored','otp-secret'=>'must-not-be-stored',
                    'limitation'=>'limit','shared-users'=>'1','validity'=>'1d','starts-when'=>'first-auth',
                ]], 200);
            });
        foreach (['mikrotik_local','user_manager'] as $mode) {
            $datasets = AaaInventoryReader::ROUTER_DATASETS[$mode];
            $calls = [];
            $rows = app(AaaInventoryReader::class)->read($this->backend($mode));
            $this->assertCount(count($datasets), $rows);
            $this->assertSame(array_keys($datasets), array_column($rows,'category'));
            $this->assertCount(count($datasets), $calls);
            $this->assertStringNotContainsString('must-not-be-stored', json_encode($rows));
            foreach ($rows as $row) {
                $expected = ['category','external_key','name','profile','disabled'];
                if (in_array($row['category'],['hotspot_profile','ppp_profile'],true)) { $expected[] = 'rate_limit'; }
                if (isset(AaaInventoryReader::UM_DETAILS[$row['category']])) { $expected[] = 'um_details'; }
                $this->assertSame($expected, array_keys($row));
            }
        }
    }

    public function test_router_http_error_and_duplicate_identity_fail_instead_of_partial_snapshot(): void
    {
        $deny = true;
        Http::fake(function () use (&$deny) {
            return $deny ? Http::response(['error'=>'private details'],403) : Http::response([
                ['.id'=>'*1','name'=>'one','user'=>'one'],['.id'=>'*1','name'=>'two','user'=>'two'],
            ],200);
        });
        try {
            app(AaaInventoryReader::class)->read($this->backend('mikrotik_local'));
            $this->fail('Expected HTTP failure');
        } catch (AaaInventoryException $e) {
            $this->assertStringContainsString('HTTP 403', $e->getMessage());
            $this->assertStringNotContainsString('private details', $e->getMessage());
        }
        $deny = false;
        $this->expectException(AaaInventoryException::class);
        app(AaaInventoryReader::class)->read($this->backend('user_manager'));
    }

    public function test_radius_reads_names_and_memberships_without_selecting_secrets(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Deliberately omit all credential/value columns. Queries must still pass.
        $pdo->exec("CREATE TABLE radcheck (username TEXT)");
        $pdo->exec("CREATE TABLE radreply (username TEXT)");
        $pdo->exec("CREATE TABLE radusergroup (username TEXT, groupname TEXT)");
        $pdo->exec("CREATE TABLE radgroupcheck (groupname TEXT)");
        $pdo->exec("CREATE TABLE radgroupreply (groupname TEXT)");
        $pdo->exec("INSERT INTO radcheck VALUES ('alice'),('alice')");
        $pdo->exec("INSERT INTO radreply VALUES ('bob')");
        $pdo->exec("INSERT INTO radusergroup VALUES ('alice','staff'),('carol','guest')");
        $pdo->exec("INSERT INTO radgroupcheck VALUES ('staff')");
        $pdo->exec("INSERT INTO radgroupreply VALUES ('lab')");
        $reader = new class($pdo) extends AaaInventoryReader {
            public function __construct(private PDO $fixture) {}
            protected function openSql(array $endpoint,string $username,string $password): PDO {return $this->fixture;}
        };
        $rows = collect($reader->read($this->backend('freeradius')));
        $this->assertCount(3, $rows->where('category','radius_user'));
        $this->assertCount(3, $rows->where('category','radius_group'));
        $this->assertCount(2, $rows->where('category','radius_membership'));
        $this->assertTrue($rows->every(fn ($row)=>$row['disabled']===null));
    }
}
