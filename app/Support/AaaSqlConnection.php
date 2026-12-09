<?php

namespace App\Support;

use PDO;

final class AaaSqlConnection
{
    public static function open(array $endpoint, string $username, #[\SensitiveParameter] string $password): PDO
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
}
