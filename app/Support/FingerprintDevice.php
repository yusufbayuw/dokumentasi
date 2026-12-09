<?php

namespace App\Support;

use App\Models\Device;
use App\Models\FingerprintConnectionProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class FingerprintDevice
{
    private static function typeCodes(): array
    {
        return self::normalizedList(config('cmdb.fingerprint.type_codes', []));
    }

    private static function legacyTypeTokens(): array
    {
        return self::normalizedList(config('cmdb.fingerprint.legacy_type_tokens', []));
    }

    private static function normalizedList(array $values): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($value) => mb_strtolower(trim((string) $value)), $values),
            fn ($value) => $value !== '',
        )));
    }

    public static function isSupported(Device $device): bool
    {
        $type = $device->type;
        if (! $type) {
            return false;
        }
        $codes = self::typeCodes();
        if ($codes !== []) {
            return in_array(mb_strtolower(trim((string) $type->kode)), $codes, true);
        }
        $name = mb_strtolower((string) $type->nama);
        foreach (self::legacyTypeTokens() as $token) {
            if (str_contains($name, $token)) {
                return true;
            }
        }

        return false;
    }

    /** The same selection is used by fleet operations and individual devices. */
    public static function filterTypes(Builder $query): void
    {
        $codes = self::typeCodes();
        if ($codes !== []) {
            $query->whereIn(DB::raw('LOWER(TRIM(kode))'), $codes);
            return;
        }
        $tokens = self::legacyTypeTokens();
        $query->where(function (Builder $query) use ($tokens): void {
            $query->whereRaw('1 = 0');
            foreach ($tokens as $token) {
                // Treat wildcard characters in configured names literally.
                $literal = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $token);
                $query->orWhereRaw("LOWER(nama) LIKE ? ESCAPE '!'", ['%'.$literal.'%']);
            }
        });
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
