<?php

namespace App\Console\Commands;

use App\Services\CctvProvisioning;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class CctvPassword extends Command
{
    protected $signature = 'cctv:password
        {--dry-run : Tampilkan target dari database tanpa koneksi kamera atau perubahan data}
        {--device= : Batasi ke ID perangkat CCTV tertentu}';

    protected $description = 'Konfigurasi awal ISAPI untuk CCTV online menggunakan kredensial milik organisasi yang sudah diketahui';

    private const LABELS = [
        'ready' => 'Target', 'configured' => 'Kredensial sudah tersimpan',
        'offline' => 'Offline', 'stale' => 'Ping kedaluwarsa', 'disabled' => 'Monitoring nonaktif',
        'unknown' => 'Status ping belum diketahui', 'invalid_ip' => 'IP management tidak valid/diizinkan',
        'no_current_ping' => 'Belum ada ping online terbaru untuk IP ini',
        'duplicate' => 'IP CCTV duplikat', 'cooldown' => 'Dalam masa jeda percobaan',
        'saved' => 'ISAPI aktif; kredensial terenkripsi tersimpan',
        'changed' => 'Data berubah; konfigurasi dilewati',
        'locked' => 'Kamera melaporkan akun terkunci; percobaan dihentikan',
        'rejected' => 'Kredensial ditolak; batas aman atau daftar password tercapai',
        'unconfirmed' => 'Login/identitas tidak terkonfirmasi; periksa ISAPI, TLS, dan jaringan secara manual',
        'error' => 'Operasi tidak selesai; periksa database atau konfigurasi aplikasi',
        'invalid_input' => 'Input tidak valid',
    ];

    public function handle(CctvProvisioning $service): int
    {
        $selected = $this->option('device');
        if ($selected !== null && filter_var($selected, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Gunakan --device dengan ID perangkat positif.');

            return self::FAILURE;
        }
        try {
            if (! Schema::hasTable('cctv_provisioning_limits')) {
                $this->error('Migrasi CCTV belum tersedia. Jalankan php artisan migrate terlebih dahulu.');

                return self::FAILURE;
            }
            $rows = $service->plan($selected === null ? null : (int) $selected);
        } catch (Throwable) {
            $this->error('Data inventaris CCTV tidak dapat dibaca.');

            return self::FAILURE;
        }
        if ($selected !== null && $rows === []) {
            $this->error('ID tersebut tidak ditemukan dalam inventaris CCTV.');

            return self::FAILURE;
        }

        $targets = array_values(array_filter($rows, fn (array $row): bool => $row['state'] === 'ready'));
        $this->info('CCTV ISAPI Credential Setup');
        $this->table(['ID', 'Perangkat', 'IP management', 'Kondisi'], array_map(fn (array $row): array => [
            $row['device']->id, $this->safeText($row['device']->nama), $row['address'] ?? '—',
            self::LABELS[$row['state']] ?? 'Dilewati',
        ], $rows));
        $this->line('Total CCTV: '.count($rows).' | Target: '.count($targets).' | Dilewati: '.(count($rows) - count($targets)));

        if ($this->option('dry-run')) {
            $this->info('Dry-run: tidak ada koneksi kamera, ping ulang, atau perubahan database.');

            return self::SUCCESS;
        }
        if ($targets === []) {
            $this->info('Tidak ada target yang memenuhi syarat.');

            return self::SUCCESS;
        }
        if (! $this->input->isInteractive()) {
            $this->error('Provisioning memerlukan terminal interaktif untuk input password tersembunyi.');

            return self::FAILURE;
        }
        try {
            // Validate encryption before contacting cameras.
            app('encrypter');
            $username = $this->ask('Username kamera', 'admin');
            if (! is_string($username) || $username === '' || mb_strlen($username) > 128 || preg_match('/[\x00-\x1f\x7f]/', $username)) {
                $this->error('Username tidak valid.');

                return self::FAILURE;
            }

            $scheme = $this->choice('Protokol kamera tanpa profil', ['https', 'http'], 0);
            $port = filter_var($this->ask('Port ISAPI kamera tanpa profil', $scheme === 'https' ? 443 : 80),
                FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false) {
                $this->error('Port tidak valid.');

                return self::FAILURE;
            }

            if ($scheme === 'http') {
                $this->warn('HTTP hanya untuk jaringan CCTV tepercaya. Konfigurasi HTTPS existing tidak diubah.');
            }
            $this->line('Profil yang sudah ada memakai protokol, port, dan kebijakan TLS tersimpan.');
            $this->line('Masukkan maksimal '.CctvProvisioning::MAX_PASSWORDS.' password milik kamera organisasi. Tidak ada password default yang dicoba otomatis.');
            $passwords = [];
            for ($i = 1; $i <= CctvProvisioning::MAX_PASSWORDS; $i++) {
                // No visible-input fallback if the terminal cannot hide secrets.
                $password = $this->secret('Password kamera #'.$i.' (kosong untuk selesai)', false);
                if ($password === null || $password === '') {
                    break;
                }
                if (! is_string($password) || mb_strlen($password) > 256) {
                    $this->error('Password tidak valid.');

                    return self::FAILURE;
                }
                if (! in_array($password, $passwords, true)) {
                    $passwords[] = $password;
                }
            }
            unset($password);
            if ($passwords === []) {
                $this->info('Tidak ada password yang dimasukkan.');

                return self::SUCCESS;
            }

            $this->warn('Percobaan login dapat memengaruhi kebijakan lockout kamera. Tidak ada penggantian password perangkat, ping ulang, reboot, atau aktivasi Live View.');
            if (! $this->confirm('Saya berwenang mengelola kamera ini dan menyetujui provisioning '.count($targets).' target?', false)) {
                $this->info('Dibatalkan tanpa koneksi kamera.');

                return self::SUCCESS;
            }

            $saved = 0;
            $notSaved = 0;
            foreach ($targets as $target) {
                $device = $target['device'];
                $result = $service->provision($device->id, $target['address'], $scheme, $port, $username, $passwords);
                $label = self::LABELS[$result] ?? 'Tidak selesai';
                $line = '#'.$device->id.' '.$this->safeText($device->nama).' — '.$label;
                if ($result === 'saved') {
                    $this->info($line);
                    $saved++;
                } else {
                    $this->warn($line);
                    $notSaved++;
                }
            }

            $this->line('Berhasil: '.$saved.' | Belum tersimpan: '.$notSaved.' | Dilewati saat pemilihan: '.(count($rows) - count($targets)));

            return $notSaved > 0 ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('Provisioning dihentikan. Periksa kemampuan terminal, APP_KEY, dan konfigurasi aplikasi.');

            return self::FAILURE;
        } finally {
            // Never persist or print candidate credentials.
            unset($password, $passwords);
        }
    }

    private function safeText(?string $text): string
    {
        return OutputFormatter::escape(preg_replace('/[\x00-\x1f\x7f]/', '', (string) $text) ?? '');
    }
}
