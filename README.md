# Dokumentasi ICT YTB

Sistem internal **ICT CMDB + IPAM + Network Topology + Infrastructure Monitoring + Asset Lifecycle + Maintenance Operations** berbasis Laravel 12 dan Filament 3.

## Model Data Utama

```text
Unit / Gedung / Lantai / Ruangan
                │
                ▼
              Device
        ┌───────┼────────┐
        ▼       ▼        ▼
 Interface   Lifecycle   Maintenance
    │                     │
    ▼                     ▼
IP Address            History/Audit
    │
    ▼
 Network

DeviceInterface ───── DeviceConnection ───── DeviceInterface
```

`device_interfaces` + `device_connections` adalah arah canonical model jaringan. `devices.ip_address_id` dan `topologies` tetap dipertahankan sementara sebagai compatibility layer untuk data existing.

## Fitur Operasional

- CMDB perangkat, owner, lifecycle, criticality, serial, vendor, garansi, dan lokasi fisik
- IPAM berbasis subnet dengan pool IP otomatis
- Interface jaringan terstruktur dan koneksi port-aware
- Diagram jaringan
- Monitoring ICMP terjadwal dengan status `unknown`, `online`, `offline`, `stale`, dan `disabled`
- Riwayat maintenance dan perpindahan perangkat
- Kualitas data CMDB + audit CLI
- Activity log perubahan data dan aksi perangkat
- Export dan PDF laporan
- Reboot fingerprint manual/terjadwal melalui queue
- Role dan permission melalui Filament Shield

## Konfigurasi instalasi

Identitas, zona waktu, klasifikasi fingerprint, aktivasi modul dan tuning XLSX/AAA/monitoring dapat diatur melalui Administrator → Pengaturan. Nilai database mengalahkan default .env dalam batas keamanan server. Lihat [docs/CONFIGURATION.md](docs/CONFIGURATION.md) dan .env.example. Default tetap kompatibel dengan instalasi sebelumnya.

## Persyaratan Production

- PHP 8.2+ (PHP 8.4 direkomendasikan untuk instalasi baru)
- MySQL / MariaDB
- Composer
- Node.js 22.12+ (atau 24 LTS) + npm untuk build frontend
- Perintah `ping`
- Laravel scheduler aktif
- Queue worker aktif
- `APP_KEY` stabil dan dibackup karena credential store menggunakan enkripsi aplikasi

## Instalasi

```bash
composer install
npm ci
npm run build
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan storage:link
```

## Deployment Setelah Hardening CMDB

Sebelum migrate: backup database, verifikasi restore, simpan `APP_KEY` production dengan aman, dan gunakan maintenance window bila perubahan menyentuh network/IP.

```bash
composer dump-autoload -o
php artisan filament:optimize-clear
php artisan optimize:clear
php artisan migrate --force
php artisan dokumentasi:audit --details
php artisan dokumentasi:migrate-device-credentials --dry-run
php artisan dokumentasi:migrate-device-credentials
php artisan optimize
php artisan filament:optimize
php artisan queue:restart
```

> Setiap deployment yang menambah atau mengubah Filament Resource, Page, Widget, atau Relation Manager wajib membersihkan cache komponen Filament sebelum cache aplikasi dibangun ulang. Jika tidak, Livewire dapat melempar `ComponentNotFoundException` meskipun file PHP sudah ada di server.

Command credential migration memindahkan `devices.username/password` legacy ke `device_credentials` terenkripsi, lalu mengosongkan plaintext. Jangan menjalankannya jika `APP_KEY` belum final/stabil.

## Scheduler dan Queue

Scheduler server wajib berjalan setiap menit:

```cron
* * * * * cd /path/to/dokumentasi && php artisan schedule:run >> /dev/null 2>&1
```

Scheduler aplikasi dispatch monitoring sesuai CMDB_MONITORING_SCHEDULE_MINUTES (default 5 menit) dan hanya me-reboot fingerprint dengan `auto_reboot_enabled = true` sesuai jadwal legacy (default 03:00) atau jadwal kustom yang aktif. Tidak ada lagi reboot otomatis global.

Default `.env.example` menggunakan database queue. **Pisahkan Supervisor ping/monitoring dari Supervisor fingerprint**. Gunakan direktori kerja Laravel yang sama dan user proses web (`www` pada aaPanel):

```bash
# Supervisor monitoring dan pekerjaan umum
php artisan queue:work database --queue=monitoring,default --sleep=2 --tries=3 --timeout=60

# Supervisor khusus fingerprint (1 process)
php artisan queue:work fingerprint --queue=fingerprint --sleep=2 --tries=1 --timeout=200
```

Koneksi `fingerprint` menggunakan tabel `jobs` existing dengan `retry_after=240` (lebih besar daripada job sinkronisasi 180 detik dan batas worker 200 detik), **tanpa mengubah konfigurasi queue ping**. Seluruh aksi mesin fingerprint (termasuk Reboot All 2 detik per jadwal pengiriman) menggunakan queue khusus ini. Jeda 2 detik merupakan jadwal kesiapan job, bukan interval reboot fisik yang dijamin. Job lama pada `device-actions` tidak pindah otomatis; selesaikan antrean lama secara terkendali sebelum mematikan worker sebelumnya. Lakukan `php artisan queue:restart` setelah pembaruan dan pastikan Supervisor melakukan restart worker otomatis.

CCTV Operations Center uses the existing asynchronous default queue and scheduler. Enable optional automatic ISAPI/NVR reads and summary notifications under Administrator → Pengaturan → CCTV; no automatic device writes or streaming. See [CCTV-ISAPI.md](docs/CCTV-ISAPI.md) for eligibility, safety limits and recorder compatibility.

Optional SOC Wazuh reads agent inventory from an existing Wazuh Manager API and security alerts from the Wazuh 4.x Indexer, with verified TLS, least-privilege credentials and respective feature flags disabled by default. See [SOC-WAZUH.md](docs/SOC-WAZUH.md).

## Dashboard operasional

Dashboard utama menampilkan pekerjaan yang perlu diperiksa, bukan semua grafik modul. Detail kualitas data, jaringan, ISP, SNMP, fingerprint dan laporan tetap tersedia pada halaman masing-masing sesuai izin.

Super admin dapat melihat tick scheduler terakhir, bukti job ping terakhir yang diproses worker asynchronous, hasil ICMP terbaru dan jumlah antrean database yang sudah siap lebih dari lima menit. Scheduler dan worker menyimpan timestamp di cache; gunakan cache bersama antara proses web, scheduler dan worker. Antrean kosong bukan bukti worker aktif. Ping sinkron manual tidak dihitung sebagai aktivitas worker. Data tanpa sampel atau yang sudah lama tidak dianggap sehat.

Tombol **Ringkasan laporan** di dashboard menampilkan kemarin, 7 dan 30 hari terakhir (hari yang telah selesai). Ringkasan dihitung otomatis saat dibuka dari riwayat ICMP, rekap jaringan harian, event insiden, dan operasi fleet fingerprint, hanya untuk modul yang dapat diakses pengguna. Hari tanpa data dan error kolektor tidak dianggap downtime atau kondisi sehat. Status operasi fleet adalah status terbaru untuk operasi yang dibuat pada periode tersebut. Tautan membuka halaman rincian existing. Tidak perlu scheduler tambahan atau mengatur penerima laporan; belum ada distribusi laporan melalui email otomatis.

## Monitoring

```dotenv
CMDB_MONITORING_STALE_MINUTES=15
CMDB_OFFLINE_AFTER_FAILURES=3
CMDB_MONITORING_SCHEDULE_MINUTES=5
CMDB_MONITORING_HISTORY_RETENTION_DAYS=90
```

Health: `unknown` = belum cukup data; `online` = check terbaru sukses; `offline` = gagal berturut-turut sampai threshold; `stale` = check melewati batas waktu; `disabled` = monitoring dimatikan. Riwayat monitoring lama dipangkas otomatis sesuai retention (default 90 hari).

Management IP dapat berasal dari `devices.ip_address_id` (legacy) atau `DeviceInterface` yang ditandai sebagai Interface Management.

Perintah pemulihan monitoring dapat berjalan tanpa worker, menggunakan user web dan executable PHP yang sama dengan scheduler:

```bash
php artisan cctv:ping --dry-run
php artisan cctv:ping --device=123
php artisan cctv:ping
php artisan dokumentasi:ping --dry-run
php artisan dokumentasi:ping
php artisan dokumentasi:audit --details
```

Ping manual sinkron menulis hasil ICMP dan status perangkat dengan ambang kegagalan yang sama seperti scheduler. Hanya IP unik yang sudah terdaftar pada perangkat dengan monitoring aktif (termasuk interface management), bukan pemindaian subnet. No reply dicatat sebagai hasil ping negatif; error lokal OS/binary/izin tidak dianggap offline dan tidak membuat timestamp palsu. Jalankan satu command pemulihan pada satu waktu; gunakan `--device` untuk uji awal. Pada inventaris besar command berjalan berurutan dan menampilkan progres. Perangkat dan CCTV Center memiliki kolom ping terakhir dan filter Monitoring stale.

Scheduler kini mengirim job ping langsung ke queue monitoring, tanpa mengharuskan worker default memproses job dispatcher terlebih dahulu. Tetap jalankan scheduler setiap menit serta worker monitoring. Jika worker hilang, konfigurasi Supervisor agar autostart/autorestart aktif; `queue:restart` hanya memberi sinyal restart kepada proses yang sudah berjalan.


## IPAM dan Network

Subnet adalah sumber pembentuk pool IP. Resource IP tidak menerima create/edit alamat bebas. Network menghitung derived fields di domain layer, menolak subnet overlap, menolak resize yang mengeluarkan IP aktif, serta menjaga assignment pada Device dan DeviceInterface.

### Sync Subnet

Di **Administrator → Pengaturan → Kualitas & Insiden → CIDR tujuan yang
diizinkan**, super admin dengan izin update pengaturan dapat memilih **Sync Subnet**,
memeriksa subnet terdaftar pada menu Jaringan, lalu mengonfirmasi subnet milik
organisasi yang boleh dipindai. Subnet terpilih digabungkan dengan CIDR efektif
sebelumnya tanpa duplikasi. Konfirmasi langsung menyimpan CIDR saja; tidak memulai
ping, tidak mengubah jadwal, dan tidak menyimpan perubahan kolom lain.
Subnet hasil sync harus tetap cocok dengan ID jaringan dan CIDR yang disetujui.
Jika dihapus atau diubah, persetujuan hasil sync tidak berlaku pada subnet baru.
CIDR yang disetujui langsung oleh server tetap mengikuti konfigurasi server.
Operator server dapat menonaktifkan izin hasil sync dengan
NETWORK_QUALITY_ALLOW_SUBNET_SYNC=false (default true). Alamat loopback,
link-local, unspecified, multicast, dan reserved tidak dapat ditambahkan lewat sync.
Pastikan routing internal untuk subnet non-RFC1918 sebelum persetujuan.
Setelah sinkronisasi, jalankan audit baru; histori audit lama tidak berubah.

### Audit IP & Segmen

Buka **Infrastruktur → Audit IP & Segmen** untuk memindai semua segmen, satu segmen,
atau satu host IPv4. Riwayat menyimpan snapshot pencocokan seluruh interface device
dan hasil ping secara terpisah dari health monitoring. PDF dan XLSX dari audit selesai
mencakup semua host (bukan hanya hasil filter atau device terdaftar).
PDF full color berformat A4 landscape berisi ringkasan eksekutif, komposisi status,
rekap segmen, jejak audit dan lampiran seluruh IP dengan warna klasifikasi konsisten.
Status tidak merespons tetap tidak dianggap bukti device mati atau IP kosong.

Pada deployment, jalankan composer install sesuai lockfile, migrasi, lalu
php artisan filament:upgrade dan php artisan filament:clear-cached-components
sebelum membangun kembali cache aplikasi. Sediakan executable ping Linux (paket iputils-ping pada Debian/Ubuntu) yang dapat dijalankan
oleh user web/worker dan routing menuju segmen organisasi yang disetujui. Gunakan
**satu process Supervisor terpisah** pada queue berikut:

~~~bash
php artisan queue:work ip-audit --queue=ip-audit --sleep=2 --tries=3 --timeout=180
~~~

Koneksi database khusus memakai tabel jobs existing dengan retry_after 240.
Gunakan cache bersama untuk web, scheduler, dan worker. Batas pemindaian 12 ping
paralel, 96 host per job. Snapshot besar disiapkan dalam beberapa job. Jalankan
worker pada satu host untuk seluruh audit.

~~~bash
php artisan dokumentasi:scan
php artisan dokumentasi:scan --network=12
php artisan dokumentasi:scan --network=12 --ip=10.1.2.3
~~~

Jadwal audit harian (default nonaktif), jam, dan retensi histori dapat diatur
di **Administrator → Pengaturan → Monitoring**. Default retensi 90 hari.
CIDR menggunakan pengaturan allowlist monitoring kualitas jaringan yang sudah ada;
alamat di luar allowlist tetap dilaporkan sebagai tidak diizinkan, tanpa diping.
Network/broadcast tidak termasuk host. Tidak merespons ICMP tidak membuktikan
IP kosong atau perangkat mati. Audit tidak mengubah inventaris atau status monitoring
rutin. Operator dapat membatalkan audit yang tertahan; batch aktif akan berhenti
setelah selesai. Laporan PDF sangat besar dapat membutuhkan memori/waktu lebih dari
Excel, yang menggunakan streaming XLSX; sesuaikan kapasitas PHP sesuai kebutuhan.

### Network Intelligence — Perubahan dan Kapasitas

Pada audit selesai, halaman Audit IP & Segmen menampilkan ringkasan kapasitas
setiap subnet yang dipindai penuh. Audit satu IP tidak dianggap audit kapasitas.
Terdokumentasi berarti snapshot memiliki assignment device/interface; IP aktif
tanpa assignment dihitung terpisah. Kandidat tersedia tidak menjamin IP kosong.
Error, pending dan CIDR di luar izin tanpa assignment masuk kategori belum diketahui.

Pilih Riwayat audit lalu Bandingkan audit untuk memilih hingga 100 audit sebelumnya
yang selesai dengan cakupan (ID jaringan, CIDR, host awal/akhir) dan host probe sama.
Perubahan respons hanya dihitung jika kedua ping valid; perubahan dokumentasi
membandingkan nama/jumlah device dan interface snapshot, bukan identitas fisik.
Gunakan filter perubahan untuk melihat IP terkait. PDF menyertakan ringkasan,
XLSX juga menyertakan baris perubahan (termasuk yang tidak dapat dibandingkan).
Tidak ada migrasi, probe, scheduler, queue atau perubahan inventaris tambahan.

### Network Intelligence — Prioritas tindak lanjut

Audit selesai menampilkan prioritas untuk IP merespons tanpa device dan IP
terdokumentasi yang tidak merespons. Temuan saat ini mendapat prioritas tinggi
jika kondisi yang sama teramati pada minimal satu dari maksimal dua audit
sebelumnya yang kompatibel (cakupan dan host probe sama); jika tidak, statusnya
perlu ditinjau. Ini bukan bukti bahwa perangkat fisik sama atau mati. Error,
tanpa izin dan data hilang tidak dihitung sebagai kemunculan. Gunakan filter
Prioritas temuan dan Klasifikasi pada tabel untuk tindak lanjut. Analisis
read-only memakai histori existing; tidak mengubah inventaris atau jadwal.

## Topology

`DeviceConnection` adalah model graph canonical yang dituju. `Topology` tree lama tetap dipertahankan sementara sebagai compatibility layer dan disinkronkan selama masa transisi.

## Kualitas Data

Dashboard **Kualitas Data** dan command audit memakai rule engine yang sama:

```bash
php artisan dokumentasi:audit
php artisan dokumentasi:audit --details
php artisan dokumentasi:audit --json
```

Pemeriksaan meliputi konflik IP lintas device/interface, booked mismatch, IP di luar subnet, subnet overlap, connection/interface mismatch, self-loop, credential plaintext legacy, monitoring stale/belum berjalan/tanpa management IP, critical device tanpa monitoring, lifecycle/monitoring mismatch, kelengkapan owner/lokasi/asset/serial/interface, MAC invalid, dan maintenance overdue.

## Keamanan dan Lifecycle

- akun dapat dinonaktifkan melalui `users.is_active`; user nonaktif ditolak panel;
- 2FA Breezy tersedia secara opt-in dari profil pengguna; aktifkan untuk admin/operator sensitif sebelum enforcement penuh;
- login terakhir dan waktu perubahan password dicatat;
- credential perangkat baru disimpan terenkripsi dan tidak boleh masuk export/PDF/log;
- device dan maintenance history tidak disediakan aksi delete operasional;
- destructive cascade pada TypeDevice, Network, Gedung, dan Lantai dibatasi;
- reboot perangkat diproses melalui queue dan tetap membutuhkan permission update device;
- route laporan membutuhkan `view_any_device`.

## Backup

Backup operasional harus mencakup database, `storage/public`, `storage/app/branding` (jika menggunakan unggah logo/favicon), `APP_KEY`, dan konfigurasi deployment/Supervisor. Lakukan restore drill berkala; backup yang tidak pernah diuji restore belum dapat dianggap backup operasional.

## Quality Guard / CI

GitHub Actions menjalankan PHP syntax lint, Composer validation/install, test suite pada PHP 8.2 dan 8.4, audit dependency Composer dan npm wajib lulus, dan frontend build.

## Upgrade Framework

Modernisasi keamanan menggunakan Laravel 12 dengan Filament 3. PHP 8.1 tidak lagi didukung. Sebelum upgrade instalasi existing, pastikan PHP FPM, CLI, Composer, scheduler, dan seluruh queue worker menggunakan PHP 8.2 atau lebih baru dengan ekstensi yang diperlukan (termasuk SNMP, sockets, PCNTL untuk worker, dan driver database). Uji pada staging dengan salinan database yang aman, backup database, simpan APP_KEY existing, dan siapkan rollback kode, lockfile, serta runtime PHP. Gunakan composer install sesuai lockfile, bukan composer update di production. Jalankan perintah deployment di atas setelah kesiapan runtime terverifikasi. Jangan generate ulang APP_KEY pada instalasi existing.


## Network Access Control (NAC) — Fase 1

Fondasi NAC WPA3-Enterprise telah ditambahkan sebagai modul **Network Access Control** pada Filament. Model `NacClient` untuk endpoint pengguna dipisah dari `Device` (inventaris infrastruktur), dengan relasi opsional ke CMDB. Pengelolaan hanya tersedia bagi role `super_admin`; penghapusan record NAC diblokir di UI agar jejak audit tidak hilang.

- **Wi-Fi Networks**: SSID dan status enabled, awalnya nonaktif.
- **Access Policies**: assignment VLAN berdasarkan role Spatie, prioritas tertinggi menang; awalnya nonaktif.
- **Network Clients**: pengguna, perangkat, status `pending|active|revoked`.
- **Certificates**: metadata issuer + serial + validitas + revocation; private key **tidak** disimpan.
- **Authentication Logs**: setiap keputusan otorisasi di database, dengan pembersihan terjadwal.

API otorisasi privat: `POST /api/nac/radius/authorize`, header `X-NAC-Radius-Key`, dan allowlist IP opsional. Kebijakan **fail closed** jika tidak ada jaringan, sertifikat, pengguna, perangkat, atau policy yang valid.

**Ini baru fondasi aplikasi**: FreeRADIUS, EAP-TLS, PKI, UniFi, MikroTik, SSO/OIDC external, dan onboarding otomatis **belum** dikonfigurasi. Jangan mengaktifkan SSID produksi sebelum integrasi dan pengujian sertifikat selesai. Rincian kontrak API dan langkah implementasi: [docs/NAC-WPA3.md](docs/NAC-WPA3.md).


## Integrasi MikroTik Hotspot (dipindahkan dari InvMan)

Integrasi Hotspot lama dipusatkan di sini sebagai `MikroTikHotspotService` berbasis
RouterOS v7 HTTPS REST API, dan **nonaktif secara default**. Tidak ada endpoint
captive portal publik atau password router/user hard-coded. Uji operator via
`php artisan hotspot:connect-user ... --confirm` hanya setelah pemeriksaan
sertifikat TLS, host RouterOS, dan kredensial. Fitur ini independen dari NAC
WPA3-Enterprise/EAP-TLS. Panduan: [docs/MIKROTIK-HOTSPOT.md](docs/MIKROTIK-HOTSPOT.md).
