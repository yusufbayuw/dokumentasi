<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\ActivityLogger;
use App\Support\CctvDevice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class CctvLiveView extends Command
{
    protected $signature = 'cctv:live-view
        {--device= : Batasi ke ID perangkat CCTV tertentu}
        {--dry-run : Tampilkan target tanpa mengubah data}';

    protected $description = 'Aktifkan Live View untuk kamera dengan ISAPI terverifikasi, tanpa memulai streaming';

    private const LABELS = [
        'ready' => 'Siap diaktifkan',
        'active' => 'Live View sudah aktif',
        'disabled' => 'ISAPI belum aktif',
        'unverified' => 'ISAPI belum terverifikasi',
        'invalid_ip' => 'IP management tidak valid/diizinkan',
        'credential' => 'Kredensial tidak tersedia, kedaluwarsa, atau tidak dapat dibaca',
        'invalid_stream' => 'Port RTSP atau kanal tidak valid',
        'changed' => 'Data berubah; dilewati',
        'saved' => 'Live View diaktifkan',
        'error' => 'Gagal menyimpan konfigurasi',
    ];

    private function eligibility(Device $device): string
    {
        if (! CctvDevice::supported($device)) {
            return 'changed';
        }
        $profile = $device->cctvProfile;
        if (! $profile?->enabled) {
            return 'disabled';
        }
        if ($profile->live_enabled) {
            return 'active';
        }
        if (! CctvDevice::allowsAddress(CctvDevice::inventoryAddress($device))) {
            return 'invalid_ip';
        }
        if ($profile->rtsp_port < 1 || $profile->rtsp_port > 65535
            || $profile->channel < 1 || $profile->channel > 64) {
            return 'invalid_stream';
        }
        try {
            $credential = CctvDevice::credential($device);
        } catch (Throwable) {
            return 'credential';
        }
        // Use only existing positive ISAPI evidence; do not try passwords,
        // open RTSP, or invalidate a working camera's configuration.
        if ($profile->state !== 'connected' || ! $profile->checked_at
            || ($credential->rotated_at && $credential->rotated_at->gt($profile->checked_at))) {
            return 'unverified';
        }

        return 'ready';
    }

    public function handle(): int
    {
        $selected = $this->option('device');
        if ($selected !== null && filter_var($selected, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Gunakan --device dengan ID perangkat positif.');

            return self::FAILURE;
        }

        try {
            $query = CctvDevice::query()->orderBy('id');
            if ($selected !== null) {
                $query->whereKey((int) $selected);
            }
            $devices = $query->get();
            if ($selected !== null && $devices->isEmpty()) {
                $this->error('ID tersebut tidak ditemukan dalam inventaris CCTV.');

                return self::FAILURE;
            }

            $rows = $devices->map(fn (Device $device): array => [
                'device' => $device,
                'state' => $this->eligibility($device),
            ]);
            $targets = $rows->where('state', 'ready');
            $this->table(['ID', 'Perangkat', 'Kondisi'], $rows->map(fn (array $row): array => [
                $row['device']->id, $this->safeText($row['device']->nama), self::LABELS[$row['state']],
            ])->all());
            $this->info('Total CCTV: '.$rows->count().' | Target: '.$targets->count().' | Sudah aktif: '.$rows->where('state', 'active')->count());

            if ($this->option('dry-run')) {
                $this->info('Dry-run: tidak ada koneksi kamera, streaming, atau perubahan database.');

                return self::SUCCESS;
            }

            $saved = $skipped = $errors = 0;
            foreach ($targets as $target) {
                $device = $target['device'];
                try {
                    $result = DB::transaction(function () use ($device): string {
                        // Coordinate with the existing profile settings and provisioning writers.
                        $fresh = Device::query()->lockForUpdate()->find($device->id);
                        if (! $fresh || $fresh->cctvProfile?->revision !== $device->cctvProfile?->revision
                            || CctvDevice::inventoryAddress($fresh) !== CctvDevice::inventoryAddress($device)
                            || $this->eligibility($fresh) !== 'ready') {
                            return 'changed';
                        }
                        $fresh->cctvProfile->update([
                            'live_enabled' => true,
                            'revision' => (string) Str::uuid(),
                        ]);
                        app(ActivityLogger::class)->log('cctv.live_enabled', $fresh,
                            ['live_enabled' => false], ['live_enabled' => true],
                            'Live View diaktifkan melalui Artisan; tidak memulai streaming.');

                        return 'saved';
                    });
                } catch (Throwable) {
                    $result = 'error';
                }
                match ($result) {
                    'saved' => $saved++, 'error' => $errors++, default => $skipped++,
                };
                $this->line('#'.$device->id.' '.$this->safeText($device->nama).' — '.self::LABELS[$result]);
            }
            $this->info("Diaktifkan: {$saved} | Dilewati: ".($rows->count() - $targets->count() + $skipped)." | Error: {$errors}");
            $this->line('Streaming tetap on-demand saat pengguna membuka Live View.');

            return $errors > 0 ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('Live View belum dapat dikonfigurasi. Periksa migrasi, APP_KEY, dan database.');

            return self::FAILURE;
        }
    }

    private function safeText(?string $text): string
    {
        return OutputFormatter::escape(preg_replace('/[\x00-\x1f\x7f]/', '', (string) $text) ?? '');
    }
}
