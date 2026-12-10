<?php

namespace App\Services;

use App\Models\CctvProfile;
use App\Models\Device;
use App\Models\DeviceCredential;
use App\Models\User;
use App\Support\CctvDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CctvSettings
{
    public function form(Device $device, ?User $user, bool $recorder = false): array
    {
        $recorder ? CctvDevice::authorizeRecorder($device,$user) : CctvDevice::authorize($device,$user);
        $p = $device->cctvProfile()->first();

        return [
            'enabled' => $p?->enabled ?? false,
            'scheme' => $p?->scheme ?? 'https',
            'port' => $p?->port ?? 443,
            'verify_tls' => $p?->verify_tls ?? true,
            'live_enabled' => $p?->live_enabled ?? false,
            'rtsp_port' => $p?->rtsp_port ?? 554,
            'channel' => $p?->channel ?? 1,
            'new_username' => null, 'new_password' => null, 'clear_credentials' => false,
        ];
    }

    public function save(Device $device, User $user, #[\SensitiveParameter] array $input, bool $recorder = false): void
    {
        $recorder ? CctvDevice::authorizeRecorder($device,$user) : CctvDevice::authorize($device,$user);
        $data = Validator::make($input, [
            'enabled' => 'required|boolean', 'scheme' => 'required|in:http,https',
            'port' => 'required|integer|min:1|max:65535', 'verify_tls' => 'required|boolean',
            'live_enabled' => 'required|boolean', 'rtsp_port' => 'required|integer|min:1|max:65535',
            'channel' => 'required|integer|min:1|max:64',
            'new_username' => 'nullable|string|max:128', 'new_password' => 'nullable|string|max:256',
            'clear_credentials' => 'required|boolean',
        ])->validate();
        $name = $data['new_username'] ?? null;
        $password = $data['new_password'] ?? null;
        if (($name === null || $name === '') !== ($password === null || $password === '')
            || ($data['clear_credentials'] && (filled($name) || filled($password)))) {
            throw ValidationException::withMessages(['new_username' => 'Isi pasangan username dan password baru, atau pilih hapus; jangan keduanya.']);
        }
        DB::transaction(function () use ($device, $user, $data, $name, $password, $recorder): void {
            $fresh = Device::query()->lockForUpdate()->findOrFail($device->id);
            $recorder ? CctvDevice::authorizeRecorder($fresh,$user) : CctvDevice::authorize($fresh,$user);
            $p = CctvProfile::query()->firstOrNew(['device_id' => $fresh->id]);
            $credential = $fresh->credentials()->where('credential_type', 'cctv-isapi')->first();
            if ($data['clear_credentials']) {
                $credential?->delete();
                $credential = null;
            } elseif (filled($name) && filled($password)) {
                $credential ??= new DeviceCredential(['device_id' => $fresh->id, 'credential_type' => 'cctv-isapi']);
                $credential->username = $name;
                $credential->secret = $password;
                $credential->rotated_at = now();
                $credential->expires_at = null;
                $credential->save();
            }
            if ($data['enabled']) {
                CctvDevice::address($fresh);
                if (! $credential || ! filled($credential->username) || ! filled($credential->secret)) {
                    throw ValidationException::withMessages(['new_username' => 'Kredensial diperlukan untuk mengaktifkan ISAPI.']);
                }
            }
            $p->fill(collect($data)->only(['enabled', 'scheme', 'port', 'verify_tls', 'live_enabled', 'rtsp_port', 'channel'])->all());
            if (! $p->enabled || $recorder) {
                $p->live_enabled = false;
            }
            $p->revision = (string) Str::uuid();
            $p->summary = null;
            $p->state = null;
            $p->checked_at = null;
            $p->save();
            app(ActivityLogger::class)->log('cctv.settings_updated', $fresh, [], [
                'enabled' => $p->enabled, 'scheme' => $p->scheme, 'port' => $p->port,
                'verify_tls' => $p->verify_tls, 'live_enabled' => $p->live_enabled,
                'credential_configured' => $credential !== null,
            ], 'Konfigurasi CCTV diperbarui.', $user->id);
        });
        $device->unsetRelation('cctvProfile');
    }
}
