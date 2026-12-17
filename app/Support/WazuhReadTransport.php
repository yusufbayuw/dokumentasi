<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Shared server-owned, verified HTTPS transport for Wazuh read integrations. */
final class WazuhReadTransport
{
    private const MAX_BODY = 524288;

    public static function configuration(mixed $url, mixed $username, mixed $password, mixed $ca): ?array
    {
        if (!is_string($url) || !is_string($username) || !is_string($password)
            || $username === '' || $password === '' || str_contains($username, ':')
            || preg_match('/[\x00-\x20\x7f]/', $url)
            || preg_match('/[\x00-\x1f\x7f]/', $username.$password)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)
            || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
            return null;
        }
        $host = $parts['host'];
        if (!filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)
            && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }
        if ($ca !== null && $ca !== '' && (!is_string($ca) || !str_starts_with($ca, '/')
            || !is_file($ca) || !is_readable($ca))) {
            return null;
        }

        return ['url' => rtrim($url, '/'), 'username' => $username, 'password' => $password,
            'verify' => $ca === null || $ca === '' ? true : $ca];
    }

    public static function request(array $config): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(3)->timeout(6)->withOptions([
            'verify' => $config['verify'],
            'allow_redirects' => false,
            'proxy' => '',
            'progress' => static function ($total, $downloaded): void {
                if ($total > self::MAX_BODY || $downloaded > self::MAX_BODY) {
                    throw new RuntimeException('Response exceeds limit');
                }
            },
        ]);
    }

    public static function body(Response $response): string
    {
        if (!$response->successful()) {
            throw new RuntimeException('Remote request failed');
        }
        $stream = $response->toPsrResponse()->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = $stream->read(self::MAX_BODY + 1);
        if (strlen($body) > self::MAX_BODY || !$stream->eof()) {
            throw new RuntimeException('Response exceeds limit');
        }

        return $body;
    }

    public static function field(mixed $value, int $limit = 200): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return mb_substr(preg_replace('/[\x00-\x1f\x7f]/', ' ', $value), 0, $limit);
    }
}
