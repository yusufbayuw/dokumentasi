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
    private const RECORDERS = ['nvr','dvr','xvr'];

    public static function supported(Device $device): bool
    {
        return self::supportedType($device->type);
    }

    private static function supportedType(?TypeDevice $type): bool
    {
        if (! $type || self::recorderType($type)) {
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

    private static function recorderType(?TypeDevice $type): bool
    {
        foreach ([(string) $type?->nama, (string) $type?->kode] as $value) {
            $tokens = preg_split('/[^a-z0-9]+/', strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY);
            if (array_intersect($tokens,self::RECORDERS) !== []) {
                return true;
            }
        }
        return false;
    }

    public static function isRecorder(Device $device): bool
    {
        return self::recorderType($device->type);
    }

    private static function inventoryQuery(callable $predicate): Builder
    {
        $ids = TypeDevice::query()->get(['id','nama','kode'])->filter($predicate)->pluck('id');
        return Device::query()->with(['type','ip','managementInterface.ipAddress','cctvProfile','ownerUnit'])
            ->whereIn('type_device_id',$ids);
    }

    public static function query(): Builder
    {
        return self::inventoryQuery(self::supportedType(...));
    }

    public static function recorderQuery(): Builder
    {
        return self::inventoryQuery(self::recorderType(...));
    }

    public static function managedQuery(): Builder
    {
        return self::inventoryQuery(fn (TypeDevice $type)=>self::supportedType($type)||self::recorderType($type));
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

    public static function canManageRecorder(Device $device, ?User $user): bool
    {
        return self::canAccess($user) && self::isRecorder($device);
    }

    public static function authorizeRecorder(Device $device, ?User $user): void
    {
        abort_unless(self::canManageRecorder($device,$user),403);
    }

    public static function inventoryAddress(Device $device): ?string
    {
        $ip = $device->ip?->nama ?? $device->managementInterface?->ipAddress?->nama;

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : null;
    }

    public static function approvedCidrs(): array
    {
        $approved = [];
        foreach ((array) config('cmdb.cctv.approved_cidrs', []) as $entry) {
            if (! is_string($entry) || ! preg_match('~\A([0-9.]+)/([0-9]{1,2})\z~D', $entry, $parts)
                || ! filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                continue;
            }
            $prefix = (int) $parts[2];
            // Exceptions must be specific; never permit arbitrary internet ranges.
            if ($prefix < 16 || $prefix > 32) {
                continue;
            }
            $cidr = Ipv4Cidr::from($parts[1], $prefix);
            if ($cidr->network !== $parts[1] || $entry !== $cidr->network.'/'.$prefix) {
                continue;
            }
            foreach (['0.0.0.0/8','127.0.0.0/8','169.254.0.0/16','224.0.0.0/3'] as $blocked) {
                [$network, $bits] = explode('/', $blocked);
                if ($cidr->overlaps(Ipv4Cidr::from($network, (int) $bits))) {
                    continue 2;
                }
            }
            $approved[] = $entry;
        }

        return array_values(array_unique($approved));
    }

    public static function allowsAddress(?string $ip): bool
    {
        if ($ip === null || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        $octets = array_map('intval', explode('.', $ip));
        if ($octets[0] === 10 || ($octets[0] === 172 && $octets[1] >= 16 && $octets[1] <= 31)
            || ($octets[0] === 192 && $octets[1] === 168)) {
            return true;
        }
        foreach (array_intersect(self::approvedCidrs(), (array) config('cmdb.cctv.additional_cidrs', [])) as $entry) {
            [$network, $prefix] = explode('/', $entry);
            if (Ipv4Cidr::from($network, (int) $prefix)->contains($ip)) {
                return true;
            }
        }

        return false;
    }

    public static function address(Device $device): string
    {
        $ip = self::inventoryAddress($device);
        if ($ip === null) {
            throw new RuntimeException('IP management CCTV belum valid.');
        }
        if (! self::allowsAddress($ip)) {
            throw new RuntimeException('IP CCTV di luar subnet yang diizinkan. Periksa Pengaturan > CCTV dan persetujuan server.');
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
