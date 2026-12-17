<?php

namespace App\Support;

use App\Models\Device;
use App\Models\User;
use App\Services\WazuhManagerClient;
use Illuminate\Support\Facades\DB;

final class WazuhAgentInventory
{
    public const LABELS = [
        'candidate' => 'Kandidat unik (IP)',
        'name_candidate' => 'Kandidat nama saja',
        'ambiguous' => 'Ambigu',
        'conflict' => 'Konflik IP dan nama',
        'unmapped' => 'Belum terpetakan',
        'unknown' => 'Identitas tidak diketahui',
        'manager' => 'Manager (tidak dipetakan)',
    ];

    /** Reconcile a single live inventory page, without asserting physical identity or writing data. */
    public static function reconcile(array $agents, ?User $actor): array
    {
        abort_unless(WazuhManagerClient::allowed($actor), 403);

        $ips = [];
        $names = [];
        foreach ($agents as $agent) {
            if ($agent['id'] === '000') {
                continue;
            }
            if (($ip = self::ip($agent['ip'])) !== null) {
                $ips[$ip] = $ip;
            }
            if (($name = self::name($agent['name'])) !== null) {
                $names[$name] = $name;
            }
        }

        $ipOwners = CmdbIpOwners::owners(array_values($ips));
        $nameOwners = [];
        if ($names !== []) {
            foreach (Device::query()->whereIn(DB::raw('LOWER(nama)'), array_values($names))
                ->get(['id', 'nama']) as $device) {
                // The database collation can be broader than exact matching.
                $key = strtolower($device->nama);
                if (isset($names[$key])) {
                    $nameOwners[$key][$device->id] = $device;
                }
            }
        }

        foreach ($agents as &$agent) {
            $ip = self::ip($agent['ip']);
            $name = self::name($agent['name']);
            $byIp = $ipOwners[$ip] ?? [];
            $byName = $nameOwners[$name] ?? [];
            $status = match (true) {
                $agent['id'] === '000' => 'manager',
                $byIp !== [] && $byName !== [] && array_intersect_key($byIp, $byName) === [] => 'conflict',
                count($byIp) > 1 || count($byName) > 1 => 'ambiguous',
                count($byIp) === 1 => 'candidate',
                count($byName) === 1 => 'name_candidate',
                $ip === null && $name === null => 'unknown',
                default => 'unmapped',
            };
            $candidate = match ($status) {
                'candidate' => reset($byIp),
                'name_candidate' => reset($byName),
                default => null,
            };
            $agent['cmdb'] = [
                'status' => $status,
                'device_id' => $candidate?->id,
                'device_name' => $candidate?->nama,
                'ip_matches' => $status === 'manager' ? null : count($byIp),
                'name_matches' => $status === 'manager' ? null : count($byName),
            ];
        }
        unset($agent);

        return $agents;
    }

    private static function ip(?string $value): ?string
    {
        if ($value === null || !filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || $value === '0.0.0.0' || str_starts_with($value, '127.')) {
            return null;
        }

        return $value;
    }

    private static function name(?string $value): ?string
    {
        $value = strtolower(trim($value ?? ''));

        return $value === '' ? null : $value;
    }
}
