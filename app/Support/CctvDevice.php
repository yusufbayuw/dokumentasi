<?php

namespace App\Support;

use App\Models\CctvProfile;
use App\Models\Device;
use App\Models\DeviceCredential;
use App\Models\User;
use App\Models\TypeDevice;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

final class CctvDevice
{
    private const TYPES = ['cctv', 'camera', 'kamera', 'cam', 'ipcam', 'ip cam'];

    public static function supported(Device $device): bool
    {
        return self::supportedType($device->type);
    }

    private static function supportedType(?TypeDevice $type): bool
    {
        if (! $type) {
            return false;
        }

        foreach ([(string) $type->nama, (string) $type->kode] as $value) {
            $tokens = preg_split('/[^a-z0-9]+/', strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY);
            if (array_intersect($tokens, self::TYPES) !== []) {
                return true;
            }
        }

        return false;
    }

    public static function query(): Builder
    {
        $ids = TypeDevice::query()->get(['id', 'nama', 'kode'])->filter(self::supportedType(...))->pluck('id');
        return Device::query()->with(['type', 'ip', 'managementInterface.ipAddress', 'cctvProfile', 'ownerUnit'])
            ->whereIn('type_device_id', $ids);
    }

    // CCTV video and remote administration are more sensitive than inventory viewing.
    public static function canAccess(?User $user): bool
    {
        return $user !== null && $user->is_active !== false && $user->hasRole('super_admin');
    }

    public static function canManage(Device $device, ?User $user): bool
    {
        return self::canAccess($user) && self::supported($device);
    }

    public static function authorize(Device $device, ?User $user): void
    {
        abort_unless(self::canManage($device, $user), 403);
    }

    public static function address(Device $device): string
    {
        $ip = $device->ip?->nama ?? $device->managementInterface?->ipAddress?->nama;
        // Only RFC1918 inventory IPs; no DNS, loopback, cloud metadata or public targets.
        if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new RuntimeException('IP management CCTV belum valid.');
        }
        $octets = array_map('intval', explode('.', $ip));
        if (! ($octets[0] === 10 || ($octets[0] === 172 && $octets[1] >= 16 && $octets[1] <= 31) || ($octets[0] === 192 && $octets[1] === 168))) {
            throw new RuntimeException('ISAPI hanya diizinkan untuk IP privat jaringan lokal.');
        }

        return $ip;
    }

    public static function profile(Device $device, bool $live = false): CctvProfile
    {
        $profile = $device->cctvProfile()->first();
        if (! $profile?->enabled || ($live && ! $profile->live_enabled)) {
            throw new RuntimeException('Aktifkan koneksi CCTV terlebih dahulu.');
        }

        return $profile;
    }

    public static function credential(Device $device): DeviceCredential
    {
        $credential = $device->credentials()->where('credential_type', 'cctv-isapi')->first();
        if (! $credential || ! filled($credential->username) || ! filled($credential->secret)
            || ($credential->expires_at && $credential->expires_at->isPast())) {
            throw new RuntimeException('Kredensial CCTV belum tersedia atau sudah kedaluwarsa.');
        }

        return $credential;
    }

    public static function streamId(CctvProfile $profile, string $quality): int
    {
        abort_unless(in_array($quality, ['sd', 'hd'], true), 404);

        return $profile->channel * 100 + ($quality === 'hd' ? 1 : 2);
    }
}
