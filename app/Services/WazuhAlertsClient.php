<?php

namespace App\Services;

use App\Models\User;
use App\Support\WazuhReadTransport;
use RuntimeException;
use Throwable;

final class WazuhAlertsClient
{
    public const LIMIT = 50;
    public const SEVERITIES = [
        'low' => [0, 5],
        'medium' => [6, 9],
        'high' => [10, 13],
        'critical' => [14, 16],
    ];
    public const WINDOWS = ['1h' => 1, '24h' => 24, '7d' => 168];
    public const DEFAULT_FILTERS = ['window' => '24h', 'severity' => 'all', 'agent_id' => null, 'rule_id' => null];

    public static function allowed(?User $actor): bool
    {
        return config('wazuh.alerts_enabled') === true && WazuhManagerClient::allowed($actor);
    }

    public function configured(): bool
    {
        return $this->configuration() !== null;
    }

    /** No arbitrary DSL, index, path or raw logs. POST to _search is a read operation. */
    public function search(?User $actor, array $filters = []): array
    {
        abort_unless(self::allowed($actor), 403);
        $filters = self::normalize($filters);
        $end = now()->utc();
        $start = $end->copy()->subHours(self::WINDOWS[$filters['window']]);
        $result = [
            'status' => 'unconfigured', 'checked_at' => $end->toIso8601String(),
            'from' => $start->toIso8601String(), 'filters' => $filters,
            'total' => null, 'total_relation' => null, 'alerts' => [],
        ];
        $config = $this->configuration();
        if ($config === null) {
            return $result;
        }

        $terms = [['range' => ['timestamp' => ['gte' => $result['from'], 'lte' => $result['checked_at']]]]];
        if ($filters['severity'] !== 'all') {
            [$min, $max] = self::SEVERITIES[$filters['severity']];
            $terms[] = ['range' => ['rule.level' => ['gte' => $min, 'lte' => $max]]];
        }
        foreach (['agent_id' => 'agent.id', 'rule_id' => 'rule.id'] as $key => $field) {
            if ($filters[$key] !== null) {
                $terms[] = ['term' => [$field => $filters[$key]]];
            }
        }

        try {
            $response = WazuhReadTransport::request($config)->withBasicAuth($config['username'], $config['password'])
                ->post($config['url'].'/wazuh-alerts-4.x-*/_search?allow_partial_search_results=false&allow_no_indices=false&ignore_unavailable=false', [
                    'size' => self::LIMIT,
                    'track_total_hits' => 10000,
                    'timeout' => '4s',
                    'sort' => [['timestamp' => ['order' => 'desc']]],
                    '_source' => ['timestamp', 'rule.id', 'rule.level', 'rule.description', 'agent.id', 'agent.name', 'agent.ip'],
                    'query' => ['bool' => ['filter' => $terms]],
                ]);
            if (in_array($response->status(), [401, 403], true)) {
                return array_replace($result, ['status' => 'forbidden']);
            }
            if ($response->status() === 404) {
                return array_replace($result, ['status' => 'index_missing']);
            }
            $payload = json_decode(WazuhReadTransport::body($response), true, 32, JSON_THROW_ON_ERROR);
            $hits = $payload['hits']['hits'] ?? null;
            $total = $payload['hits']['total']['value'] ?? null;
            $relation = $payload['hits']['total']['relation'] ?? null;
            if (($payload['timed_out'] ?? null) !== false || ($payload['_shards']['failed'] ?? null) !== 0
                || !is_int($payload['_shards']['total'] ?? null) || $payload['_shards']['total'] < 1
                || ($payload['_shards']['successful'] ?? null) !== $payload['_shards']['total']
                || ($payload['terminated_early'] ?? false) !== false
                || !is_int($total) || $total < 0 || !in_array($relation, ['eq', 'gte'], true)
                || !is_array($hits) || !array_is_list($hits)
                || count($hits) !== min(self::LIMIT, $total)
                || ($relation === 'gte' && $total < self::LIMIT)) {
                throw new RuntimeException('Incomplete alert search');
            }
            $alerts = [];
            foreach ($hits as $hit) {
                $source = $hit['_source'] ?? null;
                if (!is_array($source) || !is_string($hit['_index'] ?? null)
                    || !str_starts_with($hit['_index'], 'wazuh-alerts-4.x-')) {
                    throw new RuntimeException('Invalid alert');
                }
                $level = $source['rule']['level'] ?? null;
                $level = is_int($level) && $level >= 0 && $level <= 16 ? $level : null;
                $id = $source['agent']['id'] ?? null;
                $id = is_string($id) && preg_match('/^[0-9]{3,8}$/D', $id) ? $id : null;
                $rule = $source['rule']['id'] ?? null;
                $rule = is_string($rule) && preg_match('/^[0-9]{1,10}$/D', $rule) ? $rule : null;
                $alerts[] = [
                    'timestamp' => WazuhReadTransport::field($source['timestamp'] ?? null, 64),
                    'rule_id' => $rule,
                    'level' => $level, 'severity' => self::severity($level),
                    'description' => WazuhReadTransport::field($source['rule']['description'] ?? null, 300),
                    'agent' => ['id' => $id, 'name' => WazuhReadTransport::field($source['agent']['name'] ?? null),
                        'ip' => WazuhReadTransport::field($source['agent']['ip'] ?? null, 64)],
                ];
            }

            return array_replace($result, ['status' => 'connected', 'total' => $total, 'total_relation' => $relation, 'alerts' => $alerts]);
        } catch (Throwable) {
            // Never log credentials, alert bodies, origin, or raw transport exceptions.
            return array_replace($result, ['status' => 'unavailable']);
        }
    }

    public static function severity(?int $level): string
    {
        foreach (self::SEVERITIES as $key => [$min, $max]) {
            if ($level !== null && $level >= $min && $level <= $max) {
                return $key;
            }
        }

        return 'unknown';
    }

    private static function normalize(array $filters): array
    {
        abort_unless(array_diff_key($filters, self::DEFAULT_FILTERS) === [], 422);
        $filters = array_replace(self::DEFAULT_FILTERS, $filters);
        abort_unless(is_string($filters['window']) && isset(self::WINDOWS[$filters['window']]), 422);
        abort_unless(is_string($filters['severity']) && ($filters['severity'] === 'all' || isset(self::SEVERITIES[$filters['severity']])), 422);
        foreach (['agent_id' => '/^[0-9]{3,8}$/D', 'rule_id' => '/^[0-9]{1,10}$/D'] as $key => $pattern) {
            if ($filters[$key] === '') {
                $filters[$key] = null;
            }
            abort_unless($filters[$key] === null || (is_string($filters[$key]) && preg_match($pattern, $filters[$key])), 422);
        }

        return $filters;
    }

    private function configuration(): ?array
    {
        return WazuhReadTransport::configuration(config('wazuh.indexer_url'), config('wazuh.indexer_username'),
            config('wazuh.indexer_password'), config('wazuh.indexer_ca_bundle'));
    }
}
