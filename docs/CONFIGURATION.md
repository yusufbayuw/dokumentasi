# Konfigurasi instalasi dan operasional

Buka **Administrator → Pengaturan**. Halaman existing menggunakan formulir Filament dengan tab Umum, CCTV, Monitoring, Kualitas & Insiden, SNMP, Fingerprint, dan AAA & RADIUS. Super admin aktif dengan izin `view_any_pengaturan` dapat membaca; izin `update_pengaturan` juga diperlukan untuk Simpan dan Impor.

Pengaturan operasional tersimpan di tabel `pengaturans` existing dengan nama kunci `runtime.*`. Urutan pembacaan: nilai UI (database) → default instalasi dari `.env` → default aplikasi. Jika nilai dikembalikan sama dengan default server, override dihapus. Tidak ada tabel, migration, role, permission, worker atau menu baru. Record lama tanpa prefix tidak dipakai dan tidak muncul pada formulir.

- **Simpan konfigurasi** berlaku pada request web berikutnya, job berikutnya, dan eksekusi scheduler berikutnya. Tidak perlu edit .env, menjalankan config:clear atau restart worker untuk perubahan UI. Saat pertama deploy kode ini, restart worker sebagaimana prosedur upgrade biasa.
- **Excel (XLSX)** mengekspor nilai efektif yang boleh dikelola UI. Impor dari file hasil ekspor memuat formulir untuk ditinjau; tidak menyimpan sampai tombol Simpan ditekan. Tidak memuat kredensial atau kunci infrastruktur.
- **Pulihkan default server** hanya mengisi ulang formulir; simpan untuk menghapus override. Jangan mengubah nilai tanpa memahami dampak operasional.
- Jika tabel belum dibuat pada instalasi baru, gunakan default server. Jika database/override tidak dapat dibaca, request dan eksekusi operasional gagal aman, bukan diam-diam mengaktifkan kembali konfigurasi lama.

## Batas konfigurasi server

Koneksi database, APP_KEY, kredensial dan transport mail/queue/cache, endpoint/DSN/CA yang dipercayai, aturan provisioning per endpoint, dan kunci API NAC tetap dikelola di server. UI mengatur koneksi AAA dari endpoint yang telah disetujui melalui Backend Connections. Akun layanan backend tetap dikelola di formulir existing dengan enkripsi.

UI dapat mengaktifkan AAA read-only, monitoring kualitas, SNMP, remote probe, analisis insiden, dan notifikasi. Write AAA, integrasi Hotspot lama, SNMP v2c dan metrik interface legacy hanya boleh diaktifkan dalam izin server yang tersedia. UI tidak dapat memperluas CIDR, domain, port atau root OID di luar allowlist server, tetapi bisa memilih subsetnya. Jika server mencabut izin, nilai database tidak mengalahkan pembatasan tersebut. Remote probe memiliki izin independen pada JSON lokal. Operator server yang benar-benar perlu mengubah batas kepercayaan dapat mengubah `.env`, refresh config cache, dan restart worker.

Tabel berikut mendokumentasikan default instalasi. Semua parameter operasional dalam tabel juga tersedia pada formulir Pengaturan; tidak perlu memasukkan nama environment secara manual. Konfigurasi perangkat, target, backend dan penjadwalan kustom fingerprint tetap pada menu masing-masing.

## Identitas

| Environment | Default |
|---|---|
| APP_NAME | Dokumentasi ICT YTB |
| APP_ORGANIZATION_NAME | Yayasan Taruna Bakti |
| APP_DIAGRAM_LABEL | APP_NAME (contoh .env: ICT YTB) |
| APP_BRAND_LOGO | images/brand.png |
| APP_FAVICON | images/favicon.png |
| APP_TIMEZONE | Asia/Jakarta |

Logo/favicon dapat diganti melalui **Unggah logo / favicon** pada halaman Pengaturan. Pilih jenis aset dan unggah PNG, JPEG, atau WebP (maksimal 1 MiB dan 2048 × 2048 piksel); tombol Unggah & terapkan langsung menyimpan aset yang dipilih tanpa mengubah pengaturan lain. Simpan perubahan formulir lainnya sebelum unggah. Aset diproses ulang menjadi PNG dengan GD, disimpan di storage/app/branding, dan disajikan melalui rute gambar terbatas tanpa memerlukan storage:link. Path aset deployment existing tetap didukung. Backup juga folder storage/app/branding; file ekspor XLSX hanya menyimpan referensi aset, bukan isi gambar. File gambar yang pernah digunakan dipertahankan untuk pemulihan; kelola retensinya bersama backup. Zona waktu UI mengendalikan jadwal, laporan PDF dan konversi jam fingerprint, bukan zona waktu penyimpanan timestamp database. Periksa jadwal dan jam mesin jika mengubah zona waktu.

## CCTV

RFC1918 tetap diizinkan secara default. Operator server dapat menyetujui subnet internal non-RFC1918 yang spesifik melalui `CCTV_APPROVED_CIDRS` (kosong secara default; CIDR canonical /16–/32), setelah memastikan routing dan pembatasan akses keluar menuju VLAN CCTV, bukan internet. Setelah batas keamanan tersebut diterapkan, super admin dapat memilih subset melalui tab **CCTV → Allowed CCTV CIDR tambahan**; perubahan UI tidak perlu restart. CIDR yang tidak disetujui, loopback, link-local dan multicast ditolak. Lihat [CCTV-ISAPI.md](CCTV-ISAPI.md).

Pengaturan CCTV tambahan di UI (default aman): pemeriksaan ISAPI/NVR otomatis nonaktif, interval 120 menit, maksimum lima perangkat per menit, toleransi jam 30 detik, notifikasi ringkasan nonaktif. Pemeriksaan hanya membaca perangkat yang pernah terverifikasi dan ping online terbaru. Gunakan scheduler, cache bersama, dan worker default yang sudah ada. Tidak perlu variabel lingkungan tambahan.

## Fingerprint

- FINGERPRINT_TYPE_CODES: daftar kode Tipe Perangkat dipisahkan koma. Isi berdasarkan kode master existing, misalnya `FP,ZK` apabila kedua kode itu memang milik mesin fingerprint. Jika terisi, hanya kode tersebut yang boleh dipakai; nama jenis tidak menjadi fallback.
- FINGERPRINT_LEGACY_TYPE_TOKENS: daftar token nama untuk kompatibilitas jika kode belum ditentukan (default `finger`). Kosongkan untuk menonaktifkan pencocokan nama. Klasifikasi digunakan secara konsisten pada operasi fleet dan individual; nama diagram lain hanya petunjuk visual.
- FINGERPRINT_LEGACY_REBOOT_TIME: default 03:00; berlaku pada perangkat opt-in jika jadwal reboot kustom tidak aktif. Jadwal kustom tetap dikelola dari menu Fingerprint. Port perangkat tetap diatur dari Fingerprint Connection Settings; 4370 adalah default protokol.
- Jadwal pruning: CMDB_MONITORING_PRUNE_AT=02:30, NETWORK_QUALITY_PRUNE_AT=02:35, NAC_PRUNE_AT=02:40. Gunakan HH:MM; nilai tidak valid kembali ke default.

## Kapasitas operasional

| Environment | Default | Batas aman |
|---|---:|---:|
| DOCUMENTATION_XLSX_MAX_ROWS | 25 | 1–50 |
| DOCUMENTATION_XLSX_MAX_KIB | 1024 | 64–4096 |
| AAA_INVENTORY_MAX_ROWS | 5000 | 100–10000 |
| AAA_INVENTORY_MAX_MIB | 4 | 1–8 |
| AAA_SNAPSHOT_MAX_AGE_MINUTES | 60 | 5–120 |
| AAA_AUTO_REFRESH_MINUTES | 30 | 5–1440 |
| AAA_REFRESH_MAX_PER_CYCLE | 10 | 1–20 |
| AAA_PROVISIONING_EXPIRY_MINUTES | 10 | 2–15 |
| CMDB_PING_COUNT | 1 | 1–3 |
| CMDB_PING_TIMEOUT_SECONDS | 2 | 1–2 |

Batas XLSX berlaku untuk impor baru (bukan plugin impor legacy). Jadwal fingerprint menggunakan jumlah kunci setting yang tersedia. Batas ukuran ZIP setelah dekompresi, jumlah objek, formula, dan validasi transaksi tetap dilindungi. Batas upload PHP, web server dan Livewire tetap harus mendukung nilai yang dipilih. Batch AAA berjalan melalui antrean berurutan, bukan operasi paralel; expiry dan batas freshness bisa menolak batch yang terlalu besar atau lambat. Auto refresh dipertimbangkan oleh scheduler setiap lima menit dan hanya untuk backend yang opt-in.

## Kualitas jaringan

| Environment | Default |
|---|---:|
| NETWORK_QUALITY_LOSS_DEGRADED_PCT | 1 |
| NETWORK_QUALITY_LOSS_BAD_PCT | 5 |
| NETWORK_QUALITY_LATENCY_DEGRADED_MS | 150 |
| NETWORK_QUALITY_LATENCY_BAD_MS | 350 |
| NETWORK_QUALITY_VARIATION_DEGRADED_MS | 50 |
| NETWORK_QUALITY_VARIATION_BAD_MS | 100 |
| NETWORK_QUALITY_ALLOWED_TCP_PORTS | 53,80,443,8080,8443 |
| NETWORK_QUALITY_ALLOWED_HTTPS_PORTS | 443,8443 |

Ambang buruk tidak boleh lebih rendah dari ambang degradasi. Allowlist port tetap dibatasi ke bilangan bulat 1–65535 dan CIDR/domain trusted yang sudah dikonfigurasi. Remote probe memiliki allowlist independen pada JSON lokal: `allowed_tcp_ports` dan `allowed_https_ports`; server tidak mengirimkan atau memperluas izin agent. Jika tidak ada, agent memakai daftar default sebelumnya. Sesuaikan kedua sisi secara eksplisit jika menambah port.

## Pembersihan legacy

Resource Pengaturan tidak lagi memiliki aksi ranking/kuota atau ketergantungan pada ID record tertentu. DatabaseSeeder dan PengaturanSeeder tidak lagi membuat data contoh dari aplikasi lama. Tidak ada migrasi destruktif terhadap pengaturan existing; jika record lama masih ada, record itu hanya data pasif dan tidak menjalankan logika lama. Backup dan tinjau data sebelum menghapusnya secara operasional.

Kode protokol, status workflow, identitas role internal, batas resource/keamanan dan struktur schema bukan konfigurasi bebas. Jangan membuat pengaturan yang dapat menonaktifkan validasi keamanan secara tidak sengaja.
