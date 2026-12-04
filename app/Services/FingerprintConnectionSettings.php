<?php

namespace App\Services;

use App\Models\Device;
use App\Models\FingerprintConnectionProfile;
use App\Models\User;
use App\Support\FingerprintCommKey;
use App\Support\FingerprintDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class FingerprintConnectionSettings
{
    public static function canManage(Device $device, ?User $user): bool
    {
        return FingerprintFleetService::isAdmin($user) && FingerprintDevice::isSupported($device);
    }

    /** Only non-secret data is returned to the Filament form. */
    public function formData(Device $device, User $actor): array
    {
        abort_unless(self::canManage($device, $actor), 403);
        $device->unsetRelation('fingerprintConnectionProfile');
        return ['port' => FingerprintDevice::port($device), 'new_comm_key' => null, 'clear_comm_key' => false];
    }

    public function save(Device $device, User $actor, #[\SensitiveParameter] array $data): void
    {
        abort_unless(self::canManage($device, $actor), 403);
        $port = filter_var($data['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) {
            throw ValidationException::withMessages(['port' => 'Port harus 1–65535.']);
        }
        $key = $data['new_comm_key'] ?? null;
        if ($key === '') {
            $key = null;
        }
        if ($key !== null && (! is_string($key) || ! FingerprintCommKey::valid($key))) {
            throw ValidationException::withMessages(['new_comm_key' => 'COMM Key harus berupa angka yang valid (0–4294967295).']);
        }
        $clear = ($data['clear_comm_key'] ?? false) === true;
        if ($clear && $key !== null) {
            throw ValidationException::withMessages(['new_comm_key' => 'Pilih ganti atau hapus COMM Key, bukan keduanya.']);
        }
        $lock = Cache::lock('fingerprint-device-'.$device->id, 210);
        if (! $lock->get()) {
            throw new RuntimeException('Operasi fingerprint sedang berjalan. Coba kembali setelah selesai.');
        }
        try {
            DB::transaction(function () use ($device, $actor, $port, $key, $clear): void {
                $fresh = Device::with('type')->findOrFail($device->id);
                abort_unless(self::canManage($fresh, $actor), 403);
                $profile = FingerprintConnectionProfile::query()->find($fresh->id);
                $oldPort = $profile?->port ?? 4370;
                $hadKey = $profile?->hasCommKey() ?? false;
                if ($port === $oldPort && $key === null && (! $clear || ! $hadKey)) {
                    return;
                }
                $profile ??= new FingerprintConnectionProfile();
                $profile->device_id = $fresh->id;
                $profile->port = $port;
                if ($clear) {
                    $profile->comm_key = null;
                } elseif ($key !== null) {
                    // Explicit zero is a real key; blank means keep existing.
                    $profile->comm_key = $key;
                }
                $profile->revision = (string) Str::uuid();
                $profile->save();
                // Old status belongs to the old endpoint/credentials.
                DB::table('fingerprint_device_snapshots')->where('device_id', $fresh->id)->update([
                    'protocol_ok' => null, 'protocol_state' => null, 'protocol_checked_at' => null,
                    'protocol_message' => 'Konfigurasi berubah; jalankan Test Connection.',
                    'clock_ready' => null, 'clock_probe_at' => null, 'clock_error' => null,
                    'clock_checked_at' => null, 'time_drift_seconds' => null, 'updated_at' => now(),
                ]);
                app(ActivityLogger::class)->log('fingerprint.connection_updated', $fresh,
                    ['port' => $oldPort, 'key_configured' => $hadKey],
                    ['port' => $port, 'key_configured' => $clear ? false : ($key !== null || $hadKey)],
                    'Konfigurasi koneksi fingerprint diperbarui.', $actor->id);
            });
            $device->unsetRelation('fingerprintConnectionProfile');
        } finally {
            $lock->release();
        }
    }
}
