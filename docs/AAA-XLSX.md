# Excel (XLSX) untuk AAA & RADIUS

**Konfigurasi operasional UI:** Administrator → Pengaturan menyimpan override database untuk pengaturan yang didukung (lihat [CONFIGURATION.md](CONFIGURATION.md)). Nilai environment di bawah menjadi default dan pembatasan keamanan server; endpoint, CA, izin write, kredensial dan aturan keamanan tetap tidak dapat dilewati dari UI.


Pada halaman MikroTik Local, MikroTik User Manager, dan FreeRADIUS, buka **Excel (XLSX)**:
1. **Ekspor XLSX** mengekspor seluruh snapshot yang sesuai filter/pencarian tabel (bukan hanya halaman aktif), termasuk sesi/accounting yang diaktifkan. Tidak ada password, secret, OTP, atau kredensial layanan.
2. **Template XLSX**: pilih jenis data, isi header yang tersedia tanpa mengganti nama kolom atau menambahkan sheet.
3. **Impor XLSX**: pilih backend yang sudah siap write dan jenis yang sama dengan template. Unggah satu file .xlsx default maksimal 1 MiB, 25 baris data per file (dapat diatur melalui DOCUMENTATION_XLSX_MAX_ROWS dan DOCUMENTATION_XLSX_MAX_KIB). Gunakan file lokal privat dan hapus salinan yang berisi password setelah tidak diperlukan.

Impor hanya menambah data atau penugasan, bukan menimpa, menghapus, atau mengaktifkan akun existing. User baru dibuat nonaktif. Gunakan Edit/Reset Password/Aktif untuk perubahan existing. Password baru untuk user wajib 12–128 karakter sesuai aturan masing-masing backend; formatkan nama dan password sebagai teks. Formula, nama duplikat, header tidak cocok, dan sheet tambahan ditolak. Tidak ada hak akses atau worker baru.

## Kolom template

| Mode | Jenis | Kolom |
|---|---|---|
| MikroTik Local | hotspot_user | name, profile, new_password |
| MikroTik Local | ppp_secret | name, profile, service, new_password |
| MikroTik Local | system_user | name, profile, new_password |
| MikroTik Local | hotspot_profile / ppp_profile | name, upload_kbps, download_kbps |
| User Manager | um_user | name, group, shared_users, new_password |
| User Manager | um_group | name, preset |
| User Manager | um_profile | name, validity_days, starts_when |
| User Manager | um_limitation | name, transfer_mb, uptime_minutes |
| User Manager | um_assignment | name (user), profile |
| User Manager | um_profile_limitation | name (profile), limitation |
| FreeRADIUS | radius_user | name, group (opsional), new_password |
| FreeRADIUS | radius_group | name, upload (Mbps), download (Mbps), session_timeout (detik, opsional) |
| FreeRADIUS | radius_membership | name (user tanpa grup), group |

Service PPP: pppoe, l2tp, sstp atau ovpn. Preset User Manager: ttls atau peap jika diizinkan. starts_when: first-auth atau assigned. Batas angka mengikuti form manual. Profil/grup/limitation rujukan harus sudah dibuat, diizinkan operator, dan dibaca melalui Test & Refresh. System User tetap dibatasi pada grup read-only yang disetujui; System Group, sesi dan accounting hanya dapat diekspor.

## Hasil dan pengamanan

- MikroTik: seluruh baris divalidasi sebelum antrean dibuat. Existing AAA worker memproses satu operasi pada satu waktu dengan validasi live. Setiap row dapat dilihat di Provisioning History. Jika satu baris gagal/tidak pasti, baris berikutnya dibatalkan; baris yang sudah berhasil tidak di-rollback pada router. Jika seluruh baris berhasil, satu refresh otomatis diantrikan. Batas kedaluwarsa default 10 menit (AAA_PROVISIONING_EXPIRY_MINUTES) untuk keamanan secret; file yang lebih besar atau jaringan lambat perlu dibagi menjadi beberapa batch.
- FreeRADIUS: satu transaksi InnoDB dan lock database untuk seluruh file. Duplikat/kegagalan rollback seluruh batch. Audit metadata mengikuti pengaturan backend dan satu refresh diantrikan setelah commit. Membership hanya ditambahkan ke user sederhana tanpa grup; tidak mengganti grup.
- Impor tersembunyi jika akun write belum tersedia, snapshot stale, atau temporary upload Livewire tidak menggunakan disk local privat. File upload dihapus setelah percobaan impor; unggahan yang ditinggalkan mengikuti pembersihan sementara Livewire. Jangan aktifkan logging isi request, SQL binding, atau debug pada production. Template dan ekspor tidak berisi password.
- Ekspor adalah metadata snapshot, bukan backup kredensial atau bukti login. Validasi autentikasi dan enforcement di perangkat nyata tetap diperlukan.
