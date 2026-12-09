<?php

namespace Tests\Feature;

use App\Services\AaaFreeRadiusSql;
use App\Support\AaaInventoryException;
use PDO;
use PHPUnit\Framework\TestCase;

class AaaFreeRadiusSqlTest extends TestCase
{
    private PDO $pdo;
    private AaaFreeRadiusSql $sql;
    private bool $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = getenv('AAA_TEST_SQL_SOCKET');
        $this->mysql = is_string($socket) && $socket !== '';
        // MySQL mode is exclusively for an explicitly supplied disposable lab.
        $this->pdo = $this->mysql
            ? new PDO('mysql:unix_socket='.$socket.';dbname=radius_crud_test;charset=utf8mb4', 'radius_crud_test', (string) getenv('AAA_TEST_SQL_PASSWORD'))
            : new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (['radcheck', 'radreply', 'radgroupcheck', 'radgroupreply', 'radusergroup', 'manager_audit', 'radacct'] as $table) {
            $this->pdo->exec('DROP TABLE IF EXISTS '.$table);
        }
        $engine = $this->mysql ? ' ENGINE=InnoDB' : '';
        foreach (['radcheck', 'radreply', 'radgroupcheck', 'radgroupreply'] as $table) {
            $column = str_starts_with($table, 'radgroup') ? 'groupname' : 'username';
            $this->pdo->exec("CREATE TABLE $table ($column VARCHAR(64) NOT NULL, attribute VARCHAR(64) NOT NULL, op VARCHAR(2) NOT NULL, value VARCHAR(253) NOT NULL)".$engine);
        }
        $this->pdo->exec('CREATE TABLE radusergroup (username VARCHAR(64), groupname VARCHAR(64), priority INT)'.$engine);
        $this->pdo->exec('CREATE TABLE manager_audit (actor VARCHAR(64), action VARCHAR(64), subject VARCHAR(64))'.$engine);
        $this->pdo->exec('CREATE TABLE radacct (username VARCHAR(64))'.$engine);
        $this->sql = new AaaFreeRadiusSql($this->pdo);
    }

    private function runChange(callable $callback, bool $audit = false): void
    {
        if ($this->mysql) {
            $this->sql->transaction($callback, $audit);
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $callback();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    private function reject(callable $callback): void
    {
        try {
            $this->runChange($callback);
            self::fail('Expected operation to be refused');
        } catch (AaaInventoryException) {
            self::assertTrue(true);
        }
    }

    public function test_user_and_group_lifecycle_and_accounting_preservation(): void
    {
        $this->runChange(fn () => $this->sql->changeGroup('create', 'staff', ['upload'=>10, 'download'=>20, 'session_timeout'=>3600]));
        self::assertSame(['upload'=>10,'download'=>20,'session_timeout'=>3600], $this->sql->group('staff'));
        $this->runChange(fn () => $this->sql->changeUser('create', 'alice', ['new_password'=>'synthetic-only-password', 'enabled'=>false, 'group'=>'staff']));
        self::assertSame(['enabled'=>false,'group'=>'staff'], $this->sql->user('alice'));
        $this->reject(fn () => $this->sql->changeGroup('delete', 'staff', []));
        $this->runChange(fn () => $this->sql->changeUser('edit', 'alice', ['enabled'=>true, 'group'=>'staff']));
        self::assertTrue($this->sql->user('alice')['enabled']);
        $this->reject(fn () => $this->sql->changeUser('delete', 'alice', []));
        $this->runChange(function (): void {
            $this->sql->changeUser('reset_password', 'alice', ['new_password'=>'synthetic-updated-password']);
            $this->sql->audit('dokumentasi:1', 'radius_user.reset_password', 'alice');
        }, true);
        self::assertSame('synthetic-updated-password', $this->pdo->query("SELECT value FROM radcheck WHERE attribute='Cleartext-Password'")->fetchColumn());
        self::assertSame('radius_user.reset_password', $this->pdo->query('SELECT action FROM manager_audit')->fetchColumn());
        $this->runChange(fn () => $this->sql->changeGroup('edit', 'staff', ['upload'=>15,'download'=>30,'session_timeout'=>null]));
        self::assertSame(['upload'=>15,'download'=>30,'session_timeout'=>null], $this->sql->group('staff'));
        $this->pdo->exec("INSERT INTO radacct VALUES ('alice')");
        $this->runChange(fn () => $this->sql->changeUser('suspend', 'alice', []));
        $this->runChange(fn () => $this->sql->changeUser('delete', 'alice', []));
        $this->runChange(fn () => $this->sql->changeGroup('delete', 'staff', []));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM radcheck')->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM radacct')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM radgroupreply')->fetchColumn());
    }

    public function test_unsupported_records_and_duplicate_names_are_preserved_and_failed_create_rolls_back(): void
    {
        $this->reject(fn () => $this->sql->changeUser('create', 'alice', ['new_password'=>'synthetic-only-password','enabled'=>false,'group'=>'missing']));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM radcheck')->fetchColumn());
        $this->pdo->exec("INSERT INTO radcheck VALUES ('alice','Cleartext-Password',':=','fixture'), ('alice','Calling-Station-Id','==','fixture-mac')");
        $this->reject(fn () => $this->sql->changeUser('reset_password', 'alice', ['new_password'=>'new-fixture']));
        $this->reject(fn () => $this->sql->changeUser('create', 'alice', ['new_password'=>'new-fixture','enabled'=>false]));
        self::assertSame('fixture', $this->pdo->query("SELECT value FROM radcheck WHERE attribute='Cleartext-Password'")->fetchColumn());
        $this->pdo->exec("INSERT INTO radgroupreply VALUES ('complex','Mikrotik-Rate-Limit',':=','10M/20M'),('complex','Framed-Pool',':=','special')");
        $this->reject(fn () => $this->sql->changeGroup('delete', 'complex', []));
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM radgroupreply')->fetchColumn());
    }
    public function test_batch_duplicate_rolls_back_preceding_create_and_shared_audit(): void
    {
        try {
            $this->runChange(function (): void {
                $data = ['new_password'=>'synthetic-only-password','enabled'=>false];
                $this->sql->changeUser('create','alice',$data);
                $this->sql->audit('dokumentasi:1','radius_user.create','alice');
                $this->sql->changeUser('create','alice',$data);
            },true);
            self::fail('Duplicate must reject the entire transaction.');
        } catch (AaaInventoryException) {
            self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM radcheck')->fetchColumn());
            self::assertSame(0,(int)$this->pdo->query('SELECT COUNT(*) FROM manager_audit')->fetchColumn());
        }
    }

    public function test_membership_import_only_adds_a_group_to_unassigned_user(): void
    {
        $this->runChange(function (): void {
            $this->sql->changeGroup('create', 'staff', ['upload'=>10, 'download'=>20]);
            $this->sql->changeUser('create', 'alice', ['new_password'=>'synthetic-only-password', 'enabled'=>false]);
            $this->sql->assignNewMembership('alice', 'staff');
        });
        self::assertSame(['enabled'=>false,'group'=>'staff'], $this->sql->user('alice'));
        $this->reject(fn () => $this->sql->assignNewMembership('alice','staff'));
        self::assertSame(1,(int)$this->pdo->query('SELECT COUNT(*) FROM radusergroup')->fetchColumn());
    }

}
