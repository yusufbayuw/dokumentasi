<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class WazuhManagerClient
{
    public const PAGE_SIZE = 50;
    private const MAX_BODY = 524288;

    public static function allowed(?User $user): bool
    {
        return config('wazuh.enabled') === true && $user !== null
            && $user->is_active === true && $user->hasRole('super_admin');
    }

    public function configured(): bool
    {
        return $this->configuration() !== null;
    }

    /**
     * No remote data or token is persisted. The only POST is authentication;
     * all subsequent requests use the one fixed read-only inventory endpoint.
     */
    public function inventory(?User $actor, int $offset = 0): array
    {
        abort_unless(self::allowed($actor), 403);
        abort_unless($offset >= 0 && $offset <= 100000000 && $offset % self::PAGE_SIZE === 0, 422);

        $checked = now()->toIso8601String();
        $result = ['status' => 'unconfigured', 'checked_at' => $checked, 'offset' => $offset,
            'total' => null, 'agents' => []];
        $config = $this->configuration();
        if ($config === null) {
            return $result;
        }

        try {
            $auth = $this->request($config)->withBasicAuth($config['username'], $config['password'])
                ->send('POST', $config['url'].'/security/user/authenticate?raw=true');
            if (in_array($auth->status(), [401, 403], true)) {
                return array_replace($result, ['status' => 'authentication_failed']);
            }
            $token = trim($this->body($auth));
            if (strlen($token) > 8192 || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $token)) {
                throw new RuntimeException('Invalid authentication response');
            }

            $response = $this->request($config)->withToken($token)->get($config['url'].'/agents', [
                'offset' => $offset,
                'limit' => self::PAGE_SIZE,
                'sort' => '+id',
                'select' => 'id,name,ip,status,version,os.name,os.version,lastKeepAlive',
            ]);
            if (in_array($response->status(), [401, 403], true)) {
                return array_replace($result, ['status' => 'inventory_forbidden']);
            }
            $payload = json_decode($this->body($response), true, 32, JSON_THROW_ON_ERROR);
            $data = $payload['data'] ?? null;
            if (($payload['error'] ?? null) !== 0 || !is_array($data)
                || ($data['total_failed_items'] ?? null) !== 0
                || !is_int($data['total_affected_items'] ?? null)
                || $data['total_affected_items'] < 0 || $data['total_affected_items'] > 100000000
                || !is_array($data['affected_items'] ?? null) || !array_is_list($data['affected_items'])
                || count($data['affected_items']) > self::PAGE_SIZE) {
                throw new RuntimeException('Invalid inventory response');
            }

            $total = $data['total_affected_items'];
            if (count($data['affected_items']) !== min(self::PAGE_SIZE, max(0, $total - $offset))) {
                throw new RuntimeException('Incomplete inventory response');
            }
            $agents = [];
            $ids = [];
            foreach ($data['affected_items'] as $item) {
                $id = $item['id'] ?? null;
                if (!is_string($id) || !preg_match('/^[0-9]{3,8}$/D', $id) || isset($ids[$id])) {
                    throw new RuntimeException('Invalid or duplicate agent ID');
                }
                $ids[$id] = true;
                $status = $item['status'] ?? null;
                $agents[] = [
                    'id' => $id,
                    'name' => $this->field($item['name'] ?? null),
                    'ip' => $this->field($item['ip'] ?? null, 64),
                    'status' => in_array($status, ['active', 'disconnected', 'never_connected', 'pending'], true) ? $status : 'unknown',
                    'version' => $this->field($item['version'] ?? null),
                    'os' => $this->field($item['os']['name'] ?? null),
                    'os_version' => $this->field($item['os']['version'] ?? null),
                    'last_keep_alive' => $this->field($item['lastKeepAlive'] ?? null, 64),
                ];
            }

            return array_replace($result, ['status' => 'connected', 'total' => $total, 'agents' => $agents]);
        } catch (Throwable) {
            // Do not expose/log exceptions, response bodies, credentials, JWTs, or origin.
            return array_replace($result, ['status' => 'unavailable']);
        }
    }

    private function configuration(): ?array
    {
        $url = config('wazuh.manager_url');
        $username = config('wazuh.username');
        $password = config('wazuh.password');
        $ca = config('wazuh.ca_bundle');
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

    private function request(array $config): PendingRequest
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

    private function body(Response $response): string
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

    private function field(mixed $value, int $limit = 200): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return mb_substr(preg_replace('/[\x00-\x1f\x7f]/', ' ', $value), 0, $limit);
    }
}
