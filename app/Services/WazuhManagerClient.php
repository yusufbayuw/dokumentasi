<?php

namespace App\Services;

use App\Models\User;
use App\Support\WazuhReadTransport;
use RuntimeException;
use Throwable;

final class WazuhManagerClient
{
    public const PAGE_SIZE = 50;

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
            $auth = WazuhReadTransport::request($config)->withBasicAuth($config['username'], $config['password'])
                ->send('POST', $config['url'].'/security/user/authenticate?raw=true');
            if (in_array($auth->status(), [401, 403], true)) {
                return array_replace($result, ['status' => 'authentication_failed']);
            }
            $token = trim(WazuhReadTransport::body($auth));
            if (strlen($token) > 8192 || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $token)) {
                throw new RuntimeException('Invalid authentication response');
            }

            $response = WazuhReadTransport::request($config)->withToken($token)->get($config['url'].'/agents', [
                'offset' => $offset,
                'limit' => self::PAGE_SIZE,
                'sort' => '+id',
                'select' => 'id,name,ip,status,version,os.name,os.version,lastKeepAlive',
            ]);
            if (in_array($response->status(), [401, 403], true)) {
                return array_replace($result, ['status' => 'inventory_forbidden']);
            }
            $payload = json_decode(WazuhReadTransport::body($response), true, 32, JSON_THROW_ON_ERROR);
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
                    'name' => WazuhReadTransport::field($item['name'] ?? null),
                    'ip' => WazuhReadTransport::field($item['ip'] ?? null, 64),
                    'status' => in_array($status, ['active', 'disconnected', 'never_connected', 'pending'], true) ? $status : 'unknown',
                    'version' => WazuhReadTransport::field($item['version'] ?? null),
                    'os' => WazuhReadTransport::field($item['os']['name'] ?? null),
                    'os_version' => WazuhReadTransport::field($item['os']['version'] ?? null),
                    'last_keep_alive' => WazuhReadTransport::field($item['lastKeepAlive'] ?? null, 64),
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
        return WazuhReadTransport::configuration(config('wazuh.manager_url'), config('wazuh.username'),
            config('wazuh.password'), config('wazuh.ca_bundle'));
    }
}
