# Fingerprint Management Advanced

Menu Infrastruktur → Fingerprint (super_admin) berisi Overview & Perangkat, Penjadwalan, Pengguna, Absensi, dan Riwayat. Header Perangkat memiliki ActionGroup Fingerprint dengan tooltip. Reboot All menggunakan modal konfirmasi biasa dengan checkbox Sync Time setelah perangkat siap, tanpa teks REBOOT ALL. Pengelolaan individual existing tetap tersedia dan sekarang memakai manifest/queue fleet yang sama. Semua operasi hanya untuk fingerprint dengan IPv4 valid.

## Penjadwalan

Master dan semua jadwal baru default OFF. Reboot opt-in existing tetap pukul 03:00 WIB kecuali jadwal reboot kustom aktif. Jadwal kustom tetap menghormati auto_reboot_enabled. Pengecualian tiap operasi dikelola melalui form jadwal. Interval tersedia dalam kelipatan waktu harian WIB. Jika master OFF atau jadwal dimatikan, job scheduled yang masih antre dilewati. Perubahan jadwal tidak mengirim operasi yang terlewat secara retroaktif.

Post-reboot otomatis baru default OFF, aktifkan bersama master secara eksplisit. Manual reboot memilih checkbox per permintaan (default ON jika berhak mengubah jam). Jeda awal 30 detik, pengecekan ulang 15 detik, batas tunggu 300 detik, toleransi 3 detik. Set waktu hanya setelah respons pembacaan jam valid. Jam diverifikasi dengan pembacaan kembali. Queue tetap serial, bukan sleep. Respons UDP tidak membuktikan reboot fisik; status sent dan uncertain dipisahkan. Reboot tidak diulang otomatis. Cooldown 10 menit per mesin setelah hasil reboot.

## Deployment / acceptance

1. Jangan merge sebelum Quality Guard dan pengujian fixture lulus. Backup database. Hentikan scheduler dan drain worker fingerprint lama sebelum migrasi. Jangan ulangi job reboot lama yang hasilnya tidak diketahui.
2. Jalankan php artisan migrate --force, php artisan filament:clear-cached-components, php artisan optimize:clear, php artisan queue:restart. Pastikan tabel jobs dan manifest berada pada database connection yang sama. Pertahankan queue worker fingerprint terpisah: php artisan queue:work fingerprint --queue=fingerprint --sleep=2 --tries=1 --timeout=200 (1 process); retry_after 240.
3. Pertahankan scheduler Laravel existing (schedule:run setiap menit). Periksa schedule:list; hanya ada satu dispatcher schedule-fingerprint-fleet. Cache lock harus shared dan writable.
4. Uji dengan satu mesin non-produksi di luar jam absensi: Check Connection, Check Time Drift, Sync Time dan readback, Reboot + Sync Time. Pastikan mesin yang tidak merespons tidak mendapat set-time, log lama tidak dihapus, tidak ada perintah reboot ganda, dan notifikasi muncul di bell. Uji firmware dan ACK/sequence UDP; adapter kontrol memakai respons UDP dari IP/port yang terhubung dan timeout 3 detik. Kompatibilitas fisik belum dibuktikan oleh tes unit.
5. UI: uji dropdown hover pada light/dark mode, filter tabel, akses non-super_admin, ekspor XLSX/CSV, opt-in/pengecualian, history dan retry. Data snapshot bukan live; status lama ditandai.
6. Aktifkan otomasi secara bertahap. Jangan jadwalkan semua penarikan log berdekatan; operasi besar masih dapat memerlukan hingga 180 detik per mesin. Ekspor besar memakai mekanisme download existing dan perlu uji volume.

## Catatan keselamatan

rats/zkteco V002 memiliki die($t) pada helper set-time. Adapter kontrol terpisah menghindarinya, membaca respons dengan timeout terbatas dan memeriksa ACK, sesi dan reply ID. Library existing masih dipakai untuk membaca pengguna/log/info; tidak menyimpan password atau template biometrik, tidak menghapus log mesin. Koneksi yang tidak terkonfirmasi tidak diperlakukan sebagai berhasil. Notifikasi tidak mengulang reboot. CSV menetralkan teks formula, XLSX menyimpan nilai string secara eksplisit. Akses pusat pengelolaan dibatasi super_admin; hak akses individual existing dipertahankan.

Riwayat fleet menunjukkan queued/running/waiting/syncing/sent/success/failed/timeout/uncertain/skipped. Antrean yang tidak diproses lebih dari satu jam menjadi gagal, tidak diputar ulang otomatis. Reboot uncertain tidak boleh di-retry dari riwayat. Operasi lain dapat diulang pada perangkat failed/timeout saja.

## Final review: target and cancellation safeguards

Manifest pins the selected management IPv4. Ambiguous duplicate addresses are skipped; if a device's endpoint changes before execution or during recovery, the pending operation stops without writing to the new endpoint. A canceled post-reboot workflow retains `sent` if the reboot was acknowledged, and the 10-minute cooldown continues. The database queue's availability time is also checked by the job. The control path refuses time writes after the readiness deadline. These are software checks, not hardware identity authentication; ensure the management network and IP assignment are trusted. Existing devices may not support strict UDP acknowledgement/session/reply checks; hardware acceptance remains mandatory. No production device was tested.

## Hotfix: connection versus clock compatibility

Run #1 in production showed protocol validation failures on eight of thirteen devices, without raw response header evidence. Check Connection now verifies only an authorized UDP CONNECT. The initial reply seed is taken from the peer on a new socket; subsequent GET_TIME can learn echo or immediate-successor reply convention. Writes/reboot require two consistent valid clock reads, a matching session and positive ACK. No automatic authentication attempt, no fallback to accepting unauthorized responses, and no repeated reboot. Unsupported/unauthorized/timeouts/local errors have distinct diagnostic states. The history and protocol notification include phase and numeric header metadata, not payload or credentials. Run migrations (including 2026_12_04_000003) before restarting the fingerprint queue worker. Retry Check Connection All, then Check Time Drift All; verify the failed targets individually before any Sync Time or Reboot. This is a compatibility candidate, not proof of the particular hardware response convention.
