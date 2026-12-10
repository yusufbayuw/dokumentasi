<?php

namespace App\Services;

use App\Models\CctvProfile;
use App\Models\Device;
use App\Models\DeviceCredential;
use App\Support\CctvDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** One-time, interactive provisioning of known credentials for inventory cameras. */
final class CctvProvisioning
{
    public const MAX_PASSWORDS = 3;
    private const COOLDOWN_HOURS = 1;
    private const LIMITS = 'cctv_provisioning_limits';

    public function plan(?int $selected = null): array
    {
        $devices = CctvDevice::query()->orderBy('id')->get();
        $addresses = [];
        foreach ($devices as $device) {
            $addresses[$device->id] = $this->address($device);
        }
        $counts = array_count_values(array_filter($addresses, 'is_string'));
        $rows = [];
        foreach ($devices as $device) {
            if ($selected !== null && $selected !== $device->id) {
                continue;
            }
            $address = $addresses[$device->id];
            $state = $this->eligibility($device, $address);
            if ($state === 'ready' && ($counts[$address] ?? 0) > 1) {
                $state = 'duplicate';
            }
            if ($state === 'ready' && $this->coolingDown($address)) {
                $state = 'cooldown';
            }
            $rows[] = ['device' => $device, 'address' => $address ?? CctvDevice::inventoryAddress($device), 'state' => $state];
        }

        return $rows;
    }

    private function address(Device $device): ?string
    {
        try {
            return CctvDevice::address($device);
        } catch (Throwable) {
            return null;
        }
    }

    private function eligibility(Device $device, ?string $address): string
    {
        if (! CctvDevice::supported($device)) {
            return 'not_camera';
        }
        if ($address === null) {
            return 'invalid_ip';
        }
        // Do not overwrite even an unverified or disabled existing ISAPI account.
        if ($device->credentials()->where('credential_type', 'cctv-isapi')->exists()) {
            return 'configured';
        }
        $status = app(DeviceHealthService::class)->status($device);
        if ($status !== 'online') {
            return $status;
        }

        // The last successful ICMP result must refer to the current inventory IP.
        $check = $device->monitoringChecks()
            ->where('check_type', 'icmp')->where('ip_address', $address)
            ->orderByDesc('checked_at')->orderByDesc('id')->first();
        $minutes = max(1, (int) config('cmdb.monitoring.stale_minutes', 15));
        if (! $check || $check->status !== 'online'
            || ! $check->checked_at || $check->checked_at->lt(now()->subMinutes($minutes))) {
            return 'no_current_ping';
        }

        return 'ready';
    }

    private function duplicateAddress(int $id, string $address): bool
    {
        return CctvDevice::query()->where('id', '!=', $id)
            ->where(function ($query) use ($address): void {
                $query->whereHas('ip', fn ($ip) => $ip->where('nama', $address))
                    ->orWhereHas('managementInterface.ipAddress', fn ($ip) => $ip->where('nama', $address));
            })->get()->contains(fn (Device $device): bool => $this->address($device) === $address);
    }

    private function coolingDown(string $address): bool
    {
        return DB::table(self::LIMITS)->where('address', $address)->where('next_attempt_at', '>', now())->exists();
    }

    private function claim(string $address): bool
    {
        // Durable reservation before any network request, including if a process dies.
        DB::table(self::LIMITS)->insertOrIgnore(['address' => $address, 'next_attempt_at' => now()->subSecond()]);
        return DB::table(self::LIMITS)->where('address', $address)->where('next_attempt_at', '<=', now())
            ->update(['next_attempt_at' => now()->addHours(self::COOLDOWN_HOURS)]) === 1;
    }

    public function provision(int $id, string $expectedAddress, string $scheme, int $port, string $username, #[\SensitiveParameter] array $passwords): string
    {
        if (! app()->runningInConsole()
            || ! in_array($scheme, ['http', 'https'], true) || $port < 1 || $port > 65535
            || $username === '' || mb_strlen($username) > 128 || count($passwords) < 1 || count($passwords) > self::MAX_PASSWORDS) {
            return 'invalid_input';
        }
        foreach ($passwords as $password) {
            if (! is_string($password) || $password === '' || mb_strlen($password) > 256) {
                return 'invalid_input';
            }
        }
        $passwords = array_values(array_unique($passwords, SORT_STRING));
        try {
            $device = CctvDevice::query()->find($id);
            if (! $device || $this->address($device) !== $expectedAddress
                || $this->eligibility($device, $expectedAddress) !== 'ready') {
                return 'changed';
            }
            if ($this->duplicateAddress($id, $expectedAddress)) {
                return 'duplicate';
            }
            $p = $device->cctvProfile ?? new CctvProfile([
                'device_id' => $id, 'scheme' => $scheme, 'port' => $port, 'verify_tls' => true,
                'rtsp_port' => 554, 'channel' => 1, 'enabled' => false, 'live_enabled' => false,
            ]);
            $revision = $device->cctvProfile?->revision;
            if (! $this->claim($expectedAddress)) {
                return 'cooldown';
            }
            $result = 'unconfirmed';
            foreach ($passwords as $password) {
                $current = CctvDevice::query()->find($id);
                if (! $current || $this->address($current) !== $expectedAddress
                    || $this->eligibility($current, $expectedAddress) !== 'ready'
                    || $current->cctvProfile?->revision !== $revision
                    || $this->duplicateAddress($id, $expectedAddress)) {
                    return 'changed';
                }
                $probe = app(CctvIsapi::class)->verifyCredential($device, $p, $username, $password);
                $result = $probe['state'];
                if ($result === 'verified') {
                    return $this->persist($id, $expectedAddress, $revision, $p, $username, $password, $probe['identity'])
                        ? 'saved' : 'changed';
                }
                if ($result === 'locked') {
                    $seconds = (int) ($probe['unlock_seconds'] ?? 0);
                    if ($seconds > self::COOLDOWN_HOURS * 3600 && $seconds <= 31536000) {
                        DB::table(self::LIMITS)->where('address', $expectedAddress)
                            ->update(['next_attempt_at' => now()->addSeconds($seconds)]);
                    }
                }
                // Do not try another credential for unknown errors, denied access,
                // locked accounts, absent retry metadata or low remaining budget.
                if ($result !== 'rejected' || ! ($probe['can_continue'] ?? false)) {
                    break;
                }
            }
            app(ActivityLogger::class)->log('cctv.provisioning_checked', $device, [], ['result' => $result],
                'Pemeriksaan kredensial CCTV melalui Artisan tidak menghasilkan konfigurasi baru.');

            return $result;
        } catch (Throwable) {
            // Even verbose Artisan output must not show passwords or upstream XML.
            return 'error';
        }
    }

    private function persist(int $id, string $address, ?string $revision, CctvProfile $settings, string $username, #[\SensitiveParameter] string $password, array $identity): bool
    {
        return DB::transaction(function () use ($id, $address, $revision, $settings, $username, $password, $identity): bool {
            $device = Device::query()->lockForUpdate()->find($id);
            if (! $device || $this->address($device) !== $address || $this->eligibility($device, $address) !== 'ready') {
                return false;
            }
            $p = $device->cctvProfile()->first();
            if ($p?->revision !== $revision || $this->duplicateAddress($id, $address)) {
                return false;
            }
            $credential = new DeviceCredential(['device_id' => $id, 'credential_type' => 'cctv-isapi']);
            $credential->username = $username;
            $credential->secret = $password;
            $credential->rotated_at = now();
            $credential->save();

            $p ??= new CctvProfile(['device_id' => $id, 'scheme' => $settings->scheme, 'port' => $settings->port,
                'verify_tls' => $settings->verify_tls, 'rtsp_port' => $settings->rtsp_port, 'channel' => $settings->channel]);
            $p->fill([
                'enabled' => true, 'live_enabled' => false, 'revision' => (string) Str::uuid(),
                'summary' => ['identity' => $identity], 'state' => 'connected', 'checked_at' => now(),
            ])->save();
            // The existing inventory is authoritative. Fill only missing identity fields.
            foreach (['model' => 'model', 'serial_number' => 'serialNumber', 'firmware_version' => 'firmwareVersion'] as $column => $field) {
                if (blank($device->{$column}) && filled($identity[$field] ?? null)) {
                    $device->{$column} = $identity[$field];
                }
            }
            if ($device->isDirty()) {
                $device->saveQuietly();
            }
            app(ActivityLogger::class)->log('cctv.provisioned', $device, [], [
                'enabled' => true, 'live_enabled' => false, 'scheme' => $p->scheme, 'port' => $p->port,
                'credential_configured' => true,
            ], 'Kredensial ISAPI terverifikasi dan tersimpan melalui Artisan.');

            return true;
        });
    }
}
