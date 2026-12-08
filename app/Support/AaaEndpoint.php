<?php

namespace App\Support;

use App\Models\AaaBackend;

final class AaaEndpoint
{
    public static function options(string $mode, bool $accounting = false, bool $sessions = false): array
    {
        $options = [];
        foreach ((array) config('aaa.endpoints', []) as $key => $value) {
            if (! is_string($key)) {
                continue;
            }
            try {
                $endpoint = self::resolve($mode, $key);
                if ((! $accounting || isset($endpoint['accounting'])) && (! $sessions || isset($endpoint['sessions']))) {
                    $options[$key] = $key;
                }
            } catch (AaaInventoryException $e) {
                // Invalid or incompatible server-owned endpoints are unavailable.
            }
        }
        return $options;
    }

    public static function resolve(string $mode, string $key): array
    {
        $registry = config('aaa.endpoints', []);
        if (! isset(AaaBackend::MODES[$mode]) || ! preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $key)
            || ! is_array($registry) || ! is_array($entry = $registry[$key] ?? null)) {
            throw new AaaInventoryException('Endpoint belum terdaftar pada konfigurasi server.');
        }
        if ($mode !== 'freeradius') {
            $url = $entry['url'] ?? '';
            $p = is_string($url) ? parse_url($url) : false;
            if (($entry['type'] ?? null) !== 'routeros' || ! is_array($p)
                || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])
                || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
                || ! in_array($p['path'] ?? '', ['', '/'], true)) {
                throw new AaaInventoryException('Endpoint RouterOS harus HTTPS dengan alamat dasar yang valid.');
            }
            $sessionOption = $mode === 'user_manager' ? 'user_manager_sessions' : 'sessions';
            $capability = ($entry[$sessionOption] ?? false) === true ? ['sessions' => true] : [];
            return ['type' => 'routeros', 'url' => rtrim($url, '/'), 'ca' => self::ca($entry['ca'] ?? null)] + $capability;
        }
        $database = $entry['database'] ?? '';
        if (($entry['type'] ?? null) !== 'freeradius' || ! is_string($database)
            || ! preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $database)) {
            throw new AaaInventoryException('Endpoint SQL FreeRADIUS tidak valid.');
        }
        $capability = ($entry['accounting'] ?? false) === true ? ['accounting' => true] : [];
        // Local Unix socket is supported without TLS. TCP is always verified TLS.
        $socket = $entry['socket'] ?? null;
        if (is_string($socket) && preg_match('~\A/[a-zA-Z0-9_./-]+\.sock\z~', $socket)) {
            return ['type' => 'freeradius', 'database' => $database, 'socket' => $socket] + $capability;
        }
        $host = $entry['host'] ?? '';
        $port = filter_var($entry['port'] ?? 3306, FILTER_VALIDATE_INT, ['options' => ['min_range'=>1,'max_range'=>65535]]);
        $ca = self::ca($entry['ca'] ?? null);
        if (! is_string($host) || ! preg_match('/\A[a-zA-Z0-9.-]{1,253}\z/', $host)
            || $host === 'localhost' || $port === false || $ca === null) {
            throw new AaaInventoryException('SQL TCP memerlukan host, port, dan CA TLS yang valid; gunakan socket untuk lokal.');
        }
        return ['type'=>'freeradius','database'=>$database,'host'=>$host,'port'=>$port,'ca'=>$ca] + $capability;
    }

    private static function ca(mixed $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        if (! is_string($path) || ! str_starts_with($path, '/') || ! is_file($path) || ! is_readable($path)) {
            throw new AaaInventoryException('CA endpoint tidak tersedia pada server.');
        }
        return $path;
    }

    public static function digest(string $mode, string $key): string
    {
        return hash('sha256', json_encode(self::resolve($mode, $key), JSON_THROW_ON_ERROR));
    }
}
