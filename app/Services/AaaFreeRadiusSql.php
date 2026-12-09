<?php

namespace App\Services;

use App\Support\AaaInventoryException;
use PDO;
use Throwable;

/** Simple, explicitly supported RADIUS SQL account/group shapes only. */
final class AaaFreeRadiusSql
{
    private const PASSWORD = 'Cleartext-Password';
    private const RATE = 'Mikrotik-Rate-Limit';

    public function __construct(private PDO $db)
    {
    }

    private function query(string $sql, #[\SensitiveParameter] array $params = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    private function rows(string $sql, array $params): array
    {
        return $this->query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function exists(string $table, string $column, string $name): bool
    {
        // Identifiers are fixed internal constants, never user input.
        return (bool) $this->query("SELECT 1 FROM $table WHERE $column = ? LIMIT 1", [$name])->fetchColumn();
    }

    private function fail(string $message): never
    {
        throw new AaaInventoryException($message);
    }

    public function transaction(callable $callback, bool $audit): void
    {
        $tables = ['radcheck', 'radreply', 'radusergroup', 'radgroupcheck', 'radgroupreply'];
        if ($audit) {
            $tables[] = 'manager_audit';
        }
        $marks = implode(',', array_fill(0, count($tables), '?'));
        $count = $this->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($marks) AND ENGINE = 'InnoDB'", $tables)->fetchColumn();
        if ((int) $count !== count($tables)) {
            $this->fail('Schema FreeRADIUS harus lengkap dan menggunakan tabel InnoDB.');
        }
        $this->db->exec('SET SESSION innodb_lock_wait_timeout = 5');
        // Same database-server lock as the standalone Radius manager.
        if ((int) $this->db->query("SELECT GET_LOCK('radius_manager_crud', 5)")->fetchColumn() !== 1) {
            $this->fail('Perubahan FreeRADIUS lain sedang diproses.');
        }
        try {
            $this->db->beginTransaction();
            try {
                $callback();
                $this->db->commit();
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $e;
            }
        } finally {
            // The non-persistent PDO connection also releases this lock on close.
            try {
                $this->db->query("SELECT RELEASE_LOCK('radius_manager_crud')");
            } catch (Throwable) {
                // Do not misreport an already committed change as failed.
            }
        }
    }

    public function user(string $name): array
    {
        $rows = $this->rows("SELECT username, attribute, op, CASE WHEN attribute = 'Auth-Type' THEN value ELSE NULL END AS auth_type FROM radcheck WHERE username = ? LIMIT 3", [$name]);
        $memberships = $this->rows('SELECT username, groupname, priority FROM radusergroup WHERE username = ? LIMIT 2', [$name]);
        $passwords = 0;
        $rejects = 0;
        foreach ($rows as $row) {
            if ($row['username'] !== $name || $row['op'] !== ':=') {
                $this->fail('Akun memiliki atribut khusus atau nama berbeda; tidak dapat dikelola di sini.');
            }
            if ($row['attribute'] === self::PASSWORD) {
                $passwords++;
            } elseif ($row['attribute'] === 'Auth-Type' && $row['auth_type'] === 'Reject') {
                $rejects++;
            } else {
                $this->fail('Akun memiliki atribut khusus; tidak dapat dikelola di sini.');
            }
        }
        if ($passwords !== 1 || $rejects > 1 || count($memberships) > 1
            || ($memberships && ($memberships[0]['username'] !== $name || (int) $memberships[0]['priority'] !== 1))
            || $this->exists('radreply', 'username', $name)) {
            $this->fail('Akun tidak ditemukan atau bukan akun FreeRADIUS sederhana.');
        }

        return ['enabled' => $rejects === 0, 'group' => $memberships[0]['groupname'] ?? null];
    }

    public function group(string $name): array
    {
        $rows = $this->rows("SELECT groupname, attribute, op, CASE WHEN attribute IN ('Mikrotik-Rate-Limit', 'Session-Timeout') THEN value ELSE NULL END AS value FROM radgroupreply WHERE groupname = ? LIMIT 3", [$name]);
        $values = [];
        foreach ($rows as $row) {
            if ($row['groupname'] !== $name || $row['op'] !== ':='
                || ! in_array($row['attribute'], [self::RATE, 'Session-Timeout'], true)
                || array_key_exists($row['attribute'], $values)) {
                $this->fail('Grup memiliki aturan khusus; tidak dapat dikelola di sini.');
            }
            $values[$row['attribute']] = $row['value'];
        }
        if ($this->exists('radgroupcheck', 'groupname', $name)
            || ! preg_match('/\A([1-9][0-9]{0,5})M\/([1-9][0-9]{0,5})M\z/', $values[self::RATE] ?? '', $matches)
            || (int) $matches[1] > 100000 || (int) $matches[2] > 100000
            || (isset($values['Session-Timeout']) && (! ctype_digit((string) $values['Session-Timeout'])
                || (int) $values['Session-Timeout'] < 60 || (int) $values['Session-Timeout'] > 31536000))) {
            $this->fail('Grup tidak ditemukan atau memiliki aturan yang tidak didukung.');
        }

        return ['upload' => (int) $matches[1], 'download' => (int) $matches[2],
            'session_timeout' => isset($values['Session-Timeout']) ? (int) $values['Session-Timeout'] : null];
    }

    private function assign(string $name, ?string $group): void
    {
        if ($group !== null) {
            $this->group($group);
        }
        $this->query('DELETE FROM radusergroup WHERE username = ?', [$name]);
        if ($group !== null) {
            $this->query('INSERT INTO radusergroup (username, groupname, priority) VALUES (?, ?, 1)', [$name, $group]);
        }
    }

    /** Add a membership without replacing an existing assignment or changing account status. */
    public function assignNewMembership(string $name, string $group): void
    {
        if ($this->user($name)['group'] !== null) {
            $this->fail('User sudah memiliki grup; gunakan Edit jika memang ingin mengganti.');
        }
        $this->assign($name, $group);
    }

    public function changeUser(string $operation, string $name, #[\SensitiveParameter] array $data): void
    {
        if ($operation === 'create') {
            foreach (['radcheck', 'radreply', 'radusergroup'] as $table) {
                if ($this->exists($table, 'username', $name)) {
                    $this->fail('Username sudah digunakan.');
                }
            }
            $this->query("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Cleartext-Password', ':=', ?)", [$name, $data['new_password']]);
            $this->assign($name, $data['group'] ?? null);
            if (! ($data['enabled'] ?? false)) {
                $this->query("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Auth-Type', ':=', 'Reject')", [$name]);
            }
            return;
        }

        $current = $this->user($name);
        switch ($operation) {
            case 'edit':
                if ($current['group'] !== ($data['group'] ?? null)) {
                    $this->assign($name, $data['group'] ?? null);
                }
                if ($current['enabled'] && ! $data['enabled']) {
                    $this->query("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Auth-Type', ':=', 'Reject')", [$name]);
                } elseif (! $current['enabled'] && $data['enabled']) {
                    if (isset($data['group'])) {
                        $this->group($data['group']);
                    }
                    $this->query("DELETE FROM radcheck WHERE username = ? AND attribute = 'Auth-Type' AND value = 'Reject' AND op = ':='", [$name]);
                }
                break;
            case 'reset_password':
                $this->query("UPDATE radcheck SET value = ? WHERE username = ? AND attribute = 'Cleartext-Password'", [$data['new_password'], $name]);
                break;
            case 'suspend':
                if (! $current['enabled']) {
                    $this->fail('Akun sudah nonaktif.');
                }
                $this->query("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Auth-Type', ':=', 'Reject')", [$name]);
                break;
            case 'resume':
                if ($current['enabled']) {
                    $this->fail('Akun sudah aktif.');
                }
                if ($current['group'] !== null) {
                    $this->group($current['group']);
                }
                $this->query("DELETE FROM radcheck WHERE username = ? AND attribute = 'Auth-Type' AND value = 'Reject' AND op = ':='", [$name]);
                break;
            case 'delete':
                if ($current['enabled']) {
                    $this->fail('Nonaktifkan akun sebelum menghapus.');
                }
                $this->query('DELETE FROM radusergroup WHERE username = ?', [$name]);
                $this->query('DELETE FROM radcheck WHERE username = ?', [$name]);
                break;
            default:
                $this->fail('Operasi akun tidak didukung.');
        }
    }

    public function changeGroup(string $operation, string $name, array $data): void
    {
        if ($operation === 'create') {
            foreach (['radgroupcheck', 'radgroupreply', 'radusergroup'] as $table) {
                if ($this->exists($table, 'groupname', $name)) {
                    $this->fail('Nama grup sudah digunakan.');
                }
            }
        } else {
            $this->group($name);
        }

        if ($operation === 'delete') {
            if ($this->exists('radusergroup', 'groupname', $name)) {
                $this->fail('Pindahkan anggota sebelum menghapus grup.');
            }
            $this->query('DELETE FROM radgroupreply WHERE groupname = ?', [$name]);
            return;
        }
        if (! in_array($operation, ['create', 'edit'], true)) {
            $this->fail('Operasi grup tidak didukung.');
        }
        $rate = $data['upload'].'M/'.$data['download'].'M';
        if ($operation === 'create') {
            $this->query("INSERT INTO radgroupreply (groupname, attribute, op, value) VALUES (?, 'Mikrotik-Rate-Limit', ':=', ?)", [$name, $rate]);
        } else {
            $this->query("UPDATE radgroupreply SET value = ? WHERE groupname = ? AND attribute = 'Mikrotik-Rate-Limit'", [$rate, $name]);
            $this->query("DELETE FROM radgroupreply WHERE groupname = ? AND attribute = 'Session-Timeout'", [$name]);
        }
        if (isset($data['session_timeout'])) {
            $this->query("INSERT INTO radgroupreply (groupname, attribute, op, value) VALUES (?, 'Session-Timeout', ':=', ?)", [$name, (string) $data['session_timeout']]);
        }
    }

    public function audit(string $actor, string $action, string $name): void
    {
        $this->query('INSERT INTO manager_audit (actor, action, subject) VALUES (?, ?, ?)', [$actor, $action, $name]);
    }
}
