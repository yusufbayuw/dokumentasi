# Cakupan Excel XLSX pada panel Dokumentasi

Ekspor tersedia pada semua halaman data/tabel Filament, termasuk halaman detail yang menampilkan relasi. Data dinamis mengikuti filter dan pencarian tabel, bukan hanya halaman aktif. Menu baru memakai grup **Excel (XLSX)**. Menu yang sebelumnya memiliki ExcelImportAction mempertahankan tindakan impor/update existing; tidak mengubah hak akses atau format impor lama.

| Menu / data | Ekspor | Impor |
|---|---|---|
| Dashboard, Kualitas Data, Diagram Jaringan | Ringkasan laporan / diagram perangkat dan koneksi | Sumber data dikelola pada menu terkait |
| Unit, Gedung, Lantai, Ruangan, Tipe Perangkat | Ya | Import existing |
| Perangkat, Topologi, Anggota | Ya | Import existing (update existing pada Topologi/Anggota tetap mengikuti izin lama) |
| Jaringan | Ya | Subnet baru; pool IP dihitung otomatis dan overlap ditolak |
| IP Address | Ya | Tidak; dihasilkan otomatis oleh Jaringan/IPAM |
| Koneksi Jaringan | Ya | Koneksi manual baru, tidak menimpa hasil topologi |
| Maintenance | Ya | Riwayat maintenance baru |
| Mutasi Perangkat, Riwayat Aktivitas | Ya | Tidak; histori otomatis/audit |
| Lokasi Probe, Target Layanan | Ya | Konfigurasi baru nonaktif |
| Kualitas Jaringan, Traffic Interface, Kualitas per ISP, Laporan Ketersediaan, Insiden Jaringan | Ya | Tidak; hasil koleksi/laporan/workflow |
| Data SNMP Perangkat, Riwayat Snapshot SNMP | Metadata | Tidak; hasil pengukuran dan konfigurasi kredensial per perangkat |
| Fingerprint, Users, Attendance, History | Ya | Tidak; data mesin dibaca melalui sinkronisasi resmi |
| Penjadwalan Fingerprint | Ya, juga sebagai template | Memuat ke form untuk diperiksa; **Simpan** secara manual |
| NAC Wi-Fi Networks, Access Policies | Ya | Baru dan nonaktif |
| NAC Network Clients | Ya | Baru dengan status pending |
| NAC Certificates | Metadata | Baru untuk client pending, tanpa private key |
| NAC Auth Events | Ya | Tidak; histori autentikasi |
| Role | Nama dan metadata | Role baru tanpa permission; pemberian permission tetap melalui form Shield |
| Pengaturan | Nilai efektif yang diizinkan UI (tanpa kredensial) | Memuat formulir; simpan manual dengan izin update_pengaturan |
| AAA Backend Connections | Metadata endpoint, tanpa akun/password layanan | Backend baru nonaktif melalui service existing |
| AAA MikroTik Local, User Manager, FreeRADIUS | Ya | Semua kategori yang didukung write; lihat AAA-XLSX.md |
| AAA Refresh History, Provisioning History | Ya | Tidak; hasil operasi |

Tab detail Gedung/Lantai/Ruangan/Tipe Perangkat/Unit mengekspor data sesuai record induk. Pembuatan datanya tetap melalui menu master terkait. Tab Perangkat: Interface Jaringan dan Maintenance memiliki impor sesuai record induk; Monitoring Checks, Movements, Quality Measurements, dan Monitoring SNMP mengekspor data. Konfigurasi SNMP yang memerlukan kredensial tetap memakai formulir per perangkat.

## Cara pakai

Pilih Template XLSX, isi header sesuai template, dan unggah .xlsx. Untuk impor baru (bukan mekanisme impor legacy), default maksimal 25 baris per file dan 1 MiB (dapat diatur di Administrator → Pengaturan; environment menjadi default). Gunakan ID referensi dari hasil ekspor menu master. Isi tanggal dalam format teks YYYY-MM-DD HH:MM:SS; boolean 0/1. Template jadwal fingerprint berasal dari ekspor saat ini, jumlah baris sesuai kunci konfigurasi jadwal yang tersedia, hari serta ID pengecualian dipisahkan koma. Impor jadwal tidak langsung menyimpan atau menjalankan operasi.

Impor resource baru menggunakan validasi field eksplisit, Eloquent observers, izin view/create existing dan transaksi database. Gagal satu baris menyebabkan rollback seluruh file. Impor jaringan membatasi total IP yang dihasilkan per file sampai 65.534 host. Impor tidak mengubah data existing; duplikat yang melanggar identitas/constraint akan ditolak. Untuk operasi AAA remote, aturan khusus dan hasil per baris mengikuti AAA-XLSX.md.

Ekspor tidak mengambil password/hash/token, community SNMP, private key, nilai pengaturan rahasia, payload/secret antrean atau isi mentah old/new audit. File impor baru harus dari penyimpanan temporary lokal privat; dihapus setelah percobaan. Formula dan relasi eksternal ditolak. Tidak ada role, migration, worker, dependency atau menu baru. Hak akses existing, feature flags, dan pembatasan perangkat tetap berlaku.
