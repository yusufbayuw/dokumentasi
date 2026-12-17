<?php

namespace App\Support;

use App\Models\Device;
use App\Models\User;

final class CctvRecorderInventory
{
    public const LABELS = [
        'candidate'=>'Kandidat kamera (IP)',
        'unmapped'=>'Belum terpetakan (IP)',
        'duplicate'=>'IP berulang di NVR ini',
        'ambiguous'=>'Beberapa perangkat CMDB',
        'other'=>'Tipe bukan kamera',
        'unknown'=>'IP belum diketahui',
        'stale'=>'Tidak dinilai (data tidak terkini)',
    ];

    /** Compare observations to existing IP assignments, not physical camera identity. */
    public static function compare(Device $recorder, ?User $actor): array
    {
        CctvDevice::authorizeRecorder($recorder, $actor);
        $rows = CctvRecorderHealth::channelDetails($recorder);
        $fresh = CctvHealth::isapi($recorder) === 'connected';
        $ips = [];
        if ($fresh) {
            foreach ($rows as $row) {
                if (is_string($row['ip']) && filter_var($row['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $ips[] = $row['ip'];
                }
            }
        }
        $frequency = array_count_values($ips);
        $owners = CmdbIpOwners::owners(array_keys($frequency));
        $counts = array_fill_keys(array_keys(self::LABELS), 0);
        foreach ($rows as &$row) {
            $ip = $row['ip'];
            $matches = is_string($ip) ? ($owners[$ip] ?? []) : [];
            $candidate = count($matches) === 1 ? reset($matches) : null;
            $status = match (true) {
                ! $fresh => 'stale',
                ! is_string($ip) || ! isset($frequency[$ip]) => 'unknown',
                $frequency[$ip] > 1 => 'duplicate',
                count($matches) > 1 => 'ambiguous',
                $candidate === null => 'unmapped',
                ! CctvDevice::supported($candidate) => 'other',
                default => 'candidate',
            };
            $row['inventory_status'] = $status;
            $row['inventory_name'] = in_array($status, ['candidate', 'other'], true) ? $candidate->nama : null;
            $row['inventory_count'] = $fresh && is_string($ip) && isset($frequency[$ip]) ? count($matches) : null;
            $counts[$status]++;
        }
        unset($row);

        return ['fresh'=>$fresh, 'rows'=>$rows, 'counts'=>$counts];
    }
}
