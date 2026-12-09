<?php

namespace Tests\Feature;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Services\AaaInventoryReader;
use App\Support\AaaEndpoint;
use App\Support\AaaInventoryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PDO;
use PDOException;
use PDOStatement;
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

    public function test_router_session_reads_are_strictly_opted_in_and_use_mode_specific_gets(): void
    {
        $legacyEndpoint = ['type'=>'routeros', 'url'=>'https://router.example.test', 'ca'=>null];
        $baseline = hash('sha256', json_encode($legacyEndpoint, JSON_THROW_ON_ERROR));
        $sessionCalls = [];
        Http::fake(function (Request $request) use (&$sessionCalls) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_starts_with($path, '/rest/user-manager/session')) {
                $sessionCalls[] = [$request->method(), $request->url()];
                return Http::response([
                    ['.id'=>'*U1', 'user'=>'fixture-user', 'active'=>true, 'address'=>'extra'],
                    ['.id'=>'*U2', 'user'=>'fixture-user', 'active'=>'true'],
                    ['.id'=>'*U3', 'user'=>'fixture-user', 'active'=>'yes'],
                ], 200);
            }
            if (in_array($path, ['/rest/ip/hotspot/active', '/rest/ppp/active'], true)) {
                $sessionCalls[] = [$request->method(), $request->url()];
                return Http::response([['.id'=>'*A', 'user'=>'hotspot-name', 'name'=>'ppp-name', 'address'=>'extra']], 200);
            }
            return Http::response([], 200);
        });
        $reader = app(AaaInventoryReader::class);
        foreach (['mikrotik_local', 'user_manager'] as $mode) {
            foreach ([null, false, 'true'] as $off) {
                $option = $mode === 'user_manager' ? 'user_manager_sessions' : 'sessions';
                config(['aaa.endpoints.test-router.'.$option => $off]);
                $this->assertSame($baseline, AaaEndpoint::digest($mode, 'test-router'));
                $this->assertSame([], AaaEndpoint::options($mode, sessions: true));
                $this->assertSame([], $reader->read($this->backend($mode)));
            }
        }
        $this->assertSame([], $sessionCalls);

        $radiusBaseline = AaaEndpoint::digest('freeradius', 'radius');
        config(['aaa.endpoints.test-router.sessions' => true, 'aaa.endpoints.radius.sessions' => true]);
        $this->assertNotSame($baseline, AaaEndpoint::digest('mikrotik_local', 'test-router'));
        $this->assertSame($baseline, AaaEndpoint::digest('user_manager', 'test-router'));
        $this->assertSame([], $reader->read($this->backend('user_manager')));
        $this->assertSame([], $sessionCalls);
        config(['aaa.endpoints.test-router.user_manager_sessions' => true]);
        $this->assertNotSame($baseline, AaaEndpoint::digest('user_manager', 'test-router'));
        $this->assertSame($radiusBaseline, AaaEndpoint::digest('freeradius', 'radius'));
        $this->assertArrayNotHasKey('sessions', AaaEndpoint::resolve('freeradius', 'radius'));

        $this->assertSame([
            ['category'=>'hotspot_session', 'external_key'=>hash('sha256', '*A'), 'name'=>'hotspot-name', 'profile'=>null, 'disabled'=>null],
            ['category'=>'ppp_session', 'external_key'=>hash('sha256', '*A'), 'name'=>'ppp-name', 'profile'=>null, 'disabled'=>null],
        ], $reader->read($this->backend('mikrotik_local')));
        $this->assertSame([
            ['GET', 'https://router.example.test/rest/ip/hotspot/active?.proplist=.id%2Cuser'],
            ['GET', 'https://router.example.test/rest/ppp/active?.proplist=.id%2Cname'],
        ], $sessionCalls);

        $sessionCalls = [];
        $this->assertSame(array_map(fn ($id) => [
            'category'=>AaaInventoryEntry::UM_SESSION, 'external_key'=>hash('sha256', $id),
            'name'=>'fixture-user', 'profile'=>null, 'disabled'=>null,
        ], ['*U1', '*U2', '*U3']), $reader->read($this->backend('user_manager')));
        $this->assertSame([
            ['GET', 'https://router.example.test/rest/user-manager/session?active=true&.proplist=.id%2Cuser%2Cactive'],
        ], $sessionCalls);
    }

    public function test_radius_reads_names_and_memberships_without_selecting_secrets(): void
    {
        $reader = $this->radiusReader($this->radiusFixture());
        $baseline = AaaEndpoint::digest('freeradius', 'radius');
        $rows = $reader->read($this->backend('freeradius'));
        $inventory = collect($rows);
        $this->assertCount(3, $inventory->where('category', 'radius_user'));
        $this->assertCount(3, $inventory->where('category', 'radius_group'));
        $this->assertCount(2, $inventory->where('category', 'radius_membership'));
        $this->assertTrue($inventory->every(fn ($row) => $row['disabled'] === null));

        foreach ([false, 'true'] as $disabled) {
            config(['aaa.endpoints.radius.accounting' => $disabled]);
            $this->assertSame($baseline, AaaEndpoint::digest('freeradius', 'radius'));
            $this->assertSame($rows, $reader->read($this->backend('freeradius')));
        }
    }

    public function test_opted_in_radius_reads_only_open_accounting_metadata(): void
    {
        $pdo = $this->radiusFixture();
        $pdo->exec('CREATE TABLE radacct (radacctid INTEGER PRIMARY KEY, username TEXT, acctupdatetime TEXT, groupname TEXT, acctstoptime TEXT)');
        $pdo->exec("INSERT INTO radacct VALUES
            (10, 'alice', '2026-12-08 01:02:03', 'staff', NULL),
            (11, 'alice', NULL, '', NULL),
            (12, 'bob', NULL, NULL, '2026-12-08 01:02:03')");
        $pdo->exec('PRAGMA query_only = ON');
        $baseline = AaaEndpoint::digest('freeradius', 'radius');
        config(['aaa.endpoints.radius.accounting' => true]);
        $this->assertNotSame($baseline, AaaEndpoint::digest('freeradius', 'radius'));

        $rows = collect($this->radiusReader($pdo)->read($this->backend('freeradius')));
        $category = AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN;
        $this->assertCount(10, $rows);
        $this->assertEqualsCanonicalizing([
            ['category' => $category, 'external_key' => hash('sha256', '10'), 'name' => 'alice',
                'profile' => 'staff', 'disabled' => null, 'accounting_updated_at' => '2026-12-08 01:02:03'],
            ['category' => $category, 'external_key' => hash('sha256', '11'), 'name' => 'alice',
                'profile' => null, 'disabled' => null, 'accounting_updated_at' => null],
        ], $rows->where('category', $category)->values()->all());
    }

    public function test_radius_accounting_supports_stock_schema_without_groupname(): void
    {
        config(['aaa.endpoints.radius.accounting' => true]);
        $fixture = $this->radiusFixture();
        $fixture->exec('CREATE TABLE radacct (radacctid INTEGER PRIMARY KEY, username TEXT, acctupdatetime TEXT, acctstoptime TEXT)');
        $fixture->exec("INSERT INTO radacct VALUES (10, 'alice', NULL, NULL)");
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(5))->method('query')->willReturnCallback(function (string $sql) use ($fixture) {
            if (str_contains($sql, 'acctupdatetime, groupname FROM radacct')) {
                $exception = new PDOException('Synthetic unknown column');
                $exception->errorInfo = ['42S22', 1054];
                throw $exception;
            }
            return $fixture->query($sql);
        });

        $rows = collect($this->radiusReader($pdo)->read($this->backend('freeradius')));
        $row = $rows->sole('category', AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN);
        $this->assertSame('alice', $row['name']);
        $this->assertNull($row['profile']);
    }

    public function test_radius_accounting_supports_column_grants_without_groupname(): void
    {
        config(['aaa.endpoints.radius.accounting' => true]);
        $fixture = $this->radiusFixture();
        $fixture->exec('CREATE TABLE radacct (radacctid INTEGER PRIMARY KEY, username TEXT, acctupdatetime TEXT, acctstoptime TEXT)');
        $fixture->exec("INSERT INTO radacct VALUES (10, 'alice', '2026-12-08 01:02:03', NULL), (11, 'bob', NULL, '2026-12-08 01:02:03')");
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(5))->method('query')->willReturnCallback(function (string $sql) use ($fixture) {
            if (str_contains($sql, 'acctupdatetime, groupname FROM radacct')) {
                $exception = new PDOException('Synthetic column access denied');
                $exception->errorInfo = ['42000', 1143];
                throw $exception;
            }
            return $fixture->query($sql);
        });

        $rows = collect($this->radiusReader($pdo)->read($this->backend('freeradius')));
        $row = $rows->sole('category', AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN);
        $this->assertSame('alice', $row['name']);
        $this->assertNull($row['profile']);
        $this->assertSame('2026-12-08 01:02:03', $row['accounting_updated_at']);
    }

    public function test_radius_accounting_still_fails_if_required_column_access_is_denied(): void
    {
        config(['aaa.endpoints.radius.accounting' => true]);
        $fixture = $this->radiusFixture();
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(5))->method('query')->willReturnCallback(function (string $sql) use ($fixture) {
            if (str_contains($sql, 'FROM radacct')) {
                $exception = new PDOException('Synthetic required column access denied');
                $exception->errorInfo = ['42000', 1143];
                throw $exception;
            }
            return $fixture->query($sql);
        });

        $this->expectException(AaaInventoryException::class);
        $this->expectExceptionMessage('Koneksi atau pembacaan backend gagal. Periksa akses, TLS dan schema.');
        $this->radiusReader($pdo)->read($this->backend('freeradius'));
    }

    public function test_radius_accounting_rejects_a_fetch_error_after_valid_rows(): void
    {
        config(['aaa.endpoints.radius.accounting' => true]);
        $fixture = $this->radiusFixture();
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects($this->exactly(2))->method('fetch')->with(PDO::FETCH_ASSOC)->willReturnOnConsecutiveCalls(
            ['radacctid' => 10, 'username' => 'alice', 'groupname' => null, 'acctupdatetime' => null], false,
        );
        $statement->method('errorCode')->willReturn('08S01');
        $pdo = $this->createMock(PDO::class);
        $pdo->method('query')->willReturnCallback(fn (string $sql) => str_contains($sql, 'FROM radacct') ? $statement : $fixture->query($sql));

        $this->expectException(AaaInventoryException::class);
        $this->expectExceptionMessage('Pembacaan accounting FreeRADIUS tidak lengkap.');
        $this->radiusReader($pdo)->read($this->backend('freeradius'));
    }

    private function radiusFixture(): PDO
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
        return $pdo;
    }

    private function radiusReader(PDO $pdo): AaaInventoryReader
    {
        return new class($pdo) extends AaaInventoryReader {
            public function __construct(private PDO $fixture) {}
            protected function openSql(array $endpoint,string $username,string $password): PDO {return $this->fixture;}
        };
    }
}
