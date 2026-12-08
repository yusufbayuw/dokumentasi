<?php

namespace App\Services;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Support\AaaEndpoint;
use App\Support\AaaInventoryException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use PDO;
use PDOException;
use Throwable;

/**
 * Read-only inventory. A projection, not raw RouterOS/SQL data, is persisted.
 * No credentials of network users are requested. No remote writes are present.
 */
class AaaInventoryReader
{
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 4 * 1024 * 1024;
    public const UM_DETAILS = [
        'um_user'=>['shared-users'],
        'um_group'=>['outer-auths','inner-auths'],
        'um_profile'=>['validity','starts-when'],
        'um_limitation'=>['transfer-limit','uptime-limit'],
        'um_assignment'=>['state','end-time'],
        'um_profile_limitation'=>['from-time','till-time','weekdays'],
    ];
    public const ROUTER_DATASETS = [
        'mikrotik_local' => [
            'hotspot_user' => ['/rest/ip/hotspot/user', 'name', 'profile', 'disabled'],
            'hotspot_profile' => ['/rest/ip/hotspot/user/profile', 'name', null, null],
            'ppp_secret' => ['/rest/ppp/secret', 'name', 'profile', 'disabled'],
            'ppp_profile' => ['/rest/ppp/profile', 'name', null, null],
            'system_user' => ['/rest/user', 'name', 'group', 'disabled'],
            'system_group' => ['/rest/user/group', 'name', null, null],
        ],
        'user_manager' => [
            'um_user' => ['/rest/user-manager/user', 'name', 'group', 'disabled'],
            'um_group' => ['/rest/user-manager/user/group', 'name', null, null],
            'um_profile' => ['/rest/user-manager/profile', 'name', null, null],
            'um_limitation' => ['/rest/user-manager/limitation', 'name', null, null],
            'um_assignment' => ['/rest/user-manager/user-profile', 'user', 'profile', null],
            'um_profile_limitation' => ['/rest/user-manager/profile-limitation', 'profile', 'limitation', null],
        ],
    ];
    private const ROUTER_SESSION_DATASETS = [
        'mikrotik_local' => [
            AaaInventoryEntry::HOTSPOT_SESSION => ['/rest/ip/hotspot/active', 'user', null, null],
            AaaInventoryEntry::PPP_SESSION => ['/rest/ppp/active', 'name', null, null],
        ],
        'user_manager' => [
            AaaInventoryEntry::UM_SESSION => ['/rest/user-manager/session', 'user', null, null],
        ],
    ];

    public function read(AaaBackend $backend): array
    {
        $endpoint = AaaEndpoint::resolve($backend->mode, $backend->endpoint_key);
        try {
            if ($backend->mode === 'freeradius') {
                $pdo = $this->openSql($endpoint, $backend->username, $backend->password);
                $rows = $this->readSql($pdo);
                if (isset($endpoint['accounting'])) {
                    $rows = array_merge($rows, $this->readAccounting($pdo));
                }
            } else {
                $rows = $this->readRouter($this->routerClient($endpoint, $backend->username, $backend->password),
                    $backend->mode, isset($endpoint['sessions']));
            }
            $seen = [];
            foreach ($rows as $row) {
                $identity = $row['category'].':'.$row['external_key'];
                if (isset($seen[$identity])) {
                    throw new AaaInventoryException('Identitas sumber duplikat; snapshot lama dipertahankan.');
                }
                $seen[$identity] = true;
            }
            return $rows;
        } catch (AaaInventoryException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Do not log exceptions, request objects, SQL or credentials.
            throw new AaaInventoryException('Koneksi atau pembacaan backend gagal. Periksa akses, TLS dan schema.');
        }
    }

    protected function routerClient(array $endpoint, string $username, #[\SensitiveParameter] string $password): PendingRequest
    {
        return Http::baseUrl($endpoint['url'])->withBasicAuth($username, $password)
            ->acceptJson()->connectTimeout(3)->timeout(8)
            ->withOptions(['verify' => $endpoint['ca'] ?? true, 'allow_redirects' => false, 'stream'=>true, 'read_timeout'=>3]);
    }

    private function readRouter(PendingRequest $client, string $mode, bool $sessions): array
    {
        $result = [];
        $sessionDatasets = $sessions ? self::ROUTER_SESSION_DATASETS[$mode] : [];
        $datasets = self::ROUTER_DATASETS[$mode] + $sessionDatasets;
        foreach ($datasets as $category => [$path, $nameField, $profileField, $disabledField]) {
            $isSession = isset($sessionDatasets[$category]);
            $isUserManagerSession = $category === AaaInventoryEntry::UM_SESSION;
            $rate = in_array($category, ['hotspot_profile','ppp_profile'], true);
            $details = self::UM_DETAILS[$category] ?? [];
            $projection = array_values(array_unique(array_filter(['.id', $nameField, $profileField, $disabledField, $rate ? 'rate-limit' : null, ...$details])));
            $query = [];
            if ($isUserManagerSession) {
                $query['active'] = 'true';
                $projection[] = 'active';
            }
            $query['.proplist'] = implode(',', $projection);
            $response = $client->get($path, $query);
            $stream = $response->toPsrResponse()->getBody();
            if (! $response->successful() || ($isSession && $response->status() !== 200)) {
                $stream->close();
                throw new AaaInventoryException('RouterOS menolak pembacaan '.$category.' (HTTP '.$response->status().').');
            }
            $body = '';
            $deadline = microtime(true) + 8;
            try {
                while (! $stream->eof()) {
                    $chunk = $stream->read(8192);
                    $body .= $chunk;
                    if (strlen($body) > self::MAX_BYTES || microtime(true) > $deadline || ($chunk === '' && ! $stream->eof())) {
                        throw new AaaInventoryException('Respons RouterOS terlalu besar atau pembacaan tidak lengkap.');
                    }
                }
            } finally {
                $stream->close();
            }
            $records = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($records) || ! array_is_list($records) || count($records) > self::MAX_ROWS
                || ($isSession && ! str_starts_with(ltrim($body), '['))) {
                throw new AaaInventoryException('Daftar RouterOS tidak valid atau melampaui batas inventaris.');
            }
            foreach ($records as $row) {
                if (! is_array($row) || ! is_string($row['.id'] ?? null) || ! preg_match('/\A\*[a-zA-Z0-9]+\z/', $row['.id'])) {
                    throw new AaaInventoryException('Identitas record RouterOS tidak valid.');
                }
                if ($isUserManagerSession && ! in_array($row['active'] ?? null, [true, 'true', 'yes'], true)) {
                    throw new AaaInventoryException('Status active sesi User Manager tidak valid; snapshot lama dipertahankan.');
                }
                $disabled = null;
                if ($disabledField !== null && array_key_exists($disabledField, $row)) {
                    $disabled = match ($row[$disabledField]) {
                        true, 'true', 'yes' => true, false, 'false', 'no' => false,
                        default => throw new AaaInventoryException('Status record RouterOS tidak valid.'),
                    };
                }
                $entry = $this->entry($category, $row['.id'], $row[$nameField] ?? null,
                    $profileField === null ? null : ($row[$profileField] ?? null), $disabled);
                if ($rate) {
                    $value = $row['rate-limit'] ?? '';
                    if (! is_string($value) || strlen($value)>255 || preg_match('/[\x00-\x1f\x7f]/',$value)) {
                        throw new AaaInventoryException('Rate limit pada snapshot tidak valid.');
                    }
                    $entry['rate_limit'] = $value;
                }
                if ($details !== []) {
                    $entry['um_details'] = [];
                    foreach ($details as $field) {
                        $value = $row[$field] ?? null;
                        if ($value === null) {
                            continue;
                        }
                        if ((! is_string($value) && ! is_int($value)) || strlen((string)$value)>255 || preg_match('/[\x00-\x1f\x7f]/',(string)$value)) {
                            throw new AaaInventoryException('Metadata User Manager tidak valid.');
                        }
                        $entry['um_details'][$field] = (string)$value;
                    }
                }
                $result[] = $entry;
            }
        }
        return $result;
    }

    protected function openSql(array $endpoint, string $username, #[\SensitiveParameter] string $password): PDO
    {
        if (! extension_loaded('pdo_mysql')) {
            throw new AaaInventoryException('Ekstensi pdo_mysql belum aktif pada worker.');
        }
        $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT=>3,
            PDO::ATTR_EMULATE_PREPARES=>false, PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false];
        if (isset($endpoint['socket'])) {
            $dsn = 'mysql:unix_socket='.$endpoint['socket'].';dbname='.$endpoint['database'].';charset=utf8mb4';
        } else {
            $dsn = 'mysql:host='.$endpoint['host'].';port='.$endpoint['port'].';dbname='.$endpoint['database'].';charset=utf8mb4';
            $options[PDO::MYSQL_ATTR_SSL_CA] = $endpoint['ca'];
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
        $pdo = new PDO($dsn, $username, $password, $options);
        if (! isset($endpoint['socket'])) {
            // A TCP client must not silently negotiate a plaintext session.
            $status = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
            if (! is_array($status) || ! is_string($status[1] ?? null) || $status[1] === '') {
                throw new AaaInventoryException('Koneksi SQL TCP tidak menggunakan TLS.');
            }
        }
        return $pdo;
    }

    protected function readSql(PDO $pdo): array
    {
        // Standard FreeRADIUS 3.x MySQL schema. Only identity fields are needed here.
        $queries = [
            'radius_user' => 'SELECT username AS name FROM radcheck UNION SELECT username FROM radreply UNION SELECT username FROM radusergroup',
            'radius_group' => 'SELECT groupname AS name FROM radgroupcheck UNION SELECT groupname FROM radgroupreply UNION SELECT groupname FROM radusergroup',
            'radius_membership' => 'SELECT DISTINCT username AS name, groupname AS profile FROM radusergroup',
        ];
        $result = [];
        foreach ($queries as $category => $sql) {
            $statement = $pdo->query($sql.' LIMIT '.(self::MAX_ROWS + 1));
            $count = 0;
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                if (++$count > self::MAX_ROWS) {
                    throw new AaaInventoryException('Inventaris FreeRADIUS melebihi batas; snapshot lama dipertahankan.');
                }
                $profile = $row['profile'] ?? null;
                $result[] = $this->entry($category, json_encode([$row['name'], $profile], JSON_THROW_ON_ERROR), $row['name'], $profile, null);
            }
            $statement->closeCursor();
        }
        return $result;
    }

    private function readAccounting(PDO $pdo): array
    {
        $from = ' FROM radacct WHERE acctstoptime IS NULL LIMIT '.(self::MAX_ROWS + 1);
        try {
            $statement = $pdo->query('SELECT radacctid, username, acctupdatetime, groupname'.$from);
        } catch (PDOException $e) {
            // Some standard schemas omit groupname. Retry only on MySQL's unknown-column error.
            if (($e->errorInfo[0] ?? null) !== '42S22' || ($e->errorInfo[1] ?? null) !== 1054) {
                throw $e;
            }
            $statement = $pdo->query('SELECT radacctid, username, acctupdatetime, NULL AS groupname'.$from);
        }

        $result = [];
        // Validate the wall-clock value without converting the source time.
        $timezone = new DateTimeZone('UTC');
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (count($result) >= self::MAX_ROWS) {
                throw new AaaInventoryException('Accounting FreeRADIUS melebihi batas; snapshot lama dipertahankan.');
            }
            $id = $row['radacctid'] ?? null;
            if ((! is_int($id) && ! is_string($id)) || ! preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $id)
                || ! array_key_exists('groupname', $row) || ! array_key_exists('acctupdatetime', $row)) {
                throw new AaaInventoryException('Record accounting FreeRADIUS tidak lengkap atau tidak valid.');
            }
            $updated = $row['acctupdatetime'];
            if ($updated !== null) {
                $format = 'Y-m-d H:i:s';
                $date = is_string($updated) ? DateTimeImmutable::createFromFormat('!'.$format, $updated, $timezone) : false;
                if ($date === false || $date->format($format) !== $updated || str_starts_with($updated, '0000-')) {
                    throw new AaaInventoryException('Waktu pembaruan accounting FreeRADIUS tidak valid.');
                }
            }
            $entry = $this->entry(AaaInventoryEntry::RADIUS_ACCOUNTING_OPEN, (string) $id, $row['username'] ?? null,
                $row['groupname'] === '' ? null : $row['groupname'], null);
            $entry['accounting_updated_at'] = $updated;
            $result[] = $entry;
        }
        if ($statement->errorCode() !== '00000' || ! $statement->closeCursor()) {
            throw new AaaInventoryException('Pembacaan accounting FreeRADIUS tidak lengkap.');
        }
        return $result;
    }

    private function entry(string $category, string $identity, mixed $name, mixed $profile, ?bool $disabled): array
    {
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 253
            || preg_match('/[\x00-\x1f\x7f]/', $name)
            || ($profile !== null && (! is_string($profile) || mb_strlen($profile) > 253 || preg_match('/[\x00-\x1f\x7f]/', $profile)))) {
            throw new AaaInventoryException('Metadata identitas sumber tidak valid.');
        }
        return ['category'=>$category,'external_key'=>hash('sha256', $identity),'name'=>$name,'profile'=>$profile,'disabled'=>$disabled];
    }
}
