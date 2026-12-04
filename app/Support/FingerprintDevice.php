<?php

namespace App\Support;

use App\Models\Device;
use App\Models\FingerprintConnectionProfile;
use App\Models\User;
use RuntimeException;

final class FingerprintDevice
{
    public static function isSupported(Device $device): bool
    {
        return str_contains(mb_strtolower((string) $device->type?->nama), 'finger');
    }

    /**
     * Align the row action with the management page. Shield's super_admin
     * role is not configured to implicitly satisfy Gate permissions.
     */
    public static function canRestart(Device $device, ?User $user): bool
    {
        return self::isSupported($device)
            && $user !== null
            && ($user->hasRole('super_admin') || $user->can('update_device'));
    }

    public static function profile(Device $device): ?FingerprintConnectionProfile
    {
        return $device->fingerprintConnectionProfile;
    }

    public static function port(Device $device): int
    {
        $port = self::profile($device)?->port ?? 4370;
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Port UDP fingerprint tidak valid.');
        }
        return $port;
    }

    public static function revision(Device $device): ?string
    {
        return self::profile($device)?->revision;
    }

    public static function address(Device $device): string
    {
        if (! self::isSupported($device)) {
            throw new RuntimeException('Perangkat ini bukan mesin fingerprint.');
        }

        $ip = $device->ip?->nama ?? $device->managementInterface?->ipAddress?->nama;

        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('Alamat IPv4 management fingerprint belum valid.');
        }

        return $ip;
    }
}
