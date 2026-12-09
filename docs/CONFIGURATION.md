# Konfigurasi instalasi dan operasional

Atur di `.env` server tanpa mengubah source code. Default di bawah mempertahankan perilaku instalasi lama. Tidak ada menu atau role baru. Pengaturan yang sudah bisa diubah dari Filament (misalnya konfigurasi endpoint, perangkat, target layanan, jadwal fingerprint) tetap di sana. Perubahan environment memerlukan `php artisan config:clear`/config cache ulang dan restart worker sesuai panduan deployment. Jangan mengganti APP_KEY yang sudah digunakan.

## Identitas

| Environment | Default |
|---|---|
| APP_NAME | Dokumentasi ICT YTB |
| APP_ORGANIZATION_NAME | Yayasan Taruna Bakti |
| APP_DIAGRAM_LABEL | APP_NAME (contoh .env: ICT YTB) |
| APP_BRAND_LOGO | images/brand.png |
| APP_FAVICON | images/favicon.png |
| APP_TIMEZONE | Asia/Jakarta |

Logo/favicon dapat diganti dengan path aset deployment. Zona waktu mengendalikan tampilan laporan, penjadwalan, dan konversi jam fingerprint. Gunakan zona IANA valid; jangan mengganti zona waktu server yang sudah operasional tanpa menguji jadwal, jam mesin, dan interpretasi riwayat.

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
