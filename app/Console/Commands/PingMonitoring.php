<?php

namespace App\Console\Commands;

use App\Jobs\PingIpAddress;
use App\Jobs\SinglePingIpAddress;
use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class PingMonitoring extends Command
{
    protected $signature = 'dokumentasi:ping {--device= : ID perangkat tertentu} {--dry-run : Lihat target tanpa ping}';
    protected $description = 'Jalankan ping sinkron perangkat inventaris yang monitoring-nya aktif';

    protected function devices(): Builder
    {
        return Device::query();
    }

    public function handle(): int
    {
        $id = $this->option('device');
        if ($id !== null && filter_var($id, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false) {
            $this->error('ID perangkat tidak valid.');

            return self::FAILURE;
        }
        $devices = $this->devices();
        if ($id !== null) {
            $devices->whereKey((int) $id);
            if (! (clone $devices)->exists()) {
                $this->error('Perangkat tidak ditemukan pada cakupan perintah.');

                return self::FAILURE;
            }
        }
        $targets = PingIpAddress::targets($devices);
        $this->info('Target IP monitoring: '.$targets->count());
        if ($this->option('dry-run')) {
            $this->table(['ID IP','Alamat'], $targets->map(fn ($ip) => [$ip->id, $ip->nama])->all());
            $this->info('Dry-run: tidak ada ping maupun perubahan data.');

            return self::SUCCESS;
        }

        $online = $offline = $skipped = $errors = 0;
        foreach ($targets as $index => $ip) {
            try {
                $result = (new SinglePingIpAddress($ip->nama, $ip->id))->handle();
                match ($result) {
                    true => $online++, false => $offline++, null => $skipped++,
                };
            } catch (Throwable) {
                $errors++;
                $this->warn('Ping tidak dapat dijalankan untuk IP #'.$ip->id.'; periksa binary ping, izin OS, dan database.');
            }
            if (($index + 1) % 25 === 0) {
                $this->line('Diproses: '.($index + 1).'/'.$targets->count().' IP.');
            }
        }
        $this->info("Respons: {$online} | Tidak merespons: {$offline} | Dilewati: {$skipped} | Error: {$errors}");
        $this->line('Hasil ping ditulis langsung; status perangkat tetap mengikuti ambang kegagalan monitoring.');

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
