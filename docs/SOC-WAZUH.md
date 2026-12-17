# SOC-01 / SOC-02 — Wazuh Manager (read-only)

Dokumentasi adalah portal NOC/SOC, bukan pengganti mesin SIEM/XDR Wazuh. Tidak ada instalasi Wazuh, dependensi atau lisensi tambahan, duplikasi CMDB/agent, polling terjadwal, penyimpanan token, maupun sinkronisasi database. Integrasi default OFF.

## Konfigurasi (administrator server)

Gunakan Wazuh Manager yang sudah disediakan terpisah. Variabel hanya dikelola di environment server atau secret store yang sesuai; jangan memasukkan nilai rahasia ke Git, UI, atau log. Contoh origin: https://manager.example.org:55000 (tanpa path, userinfo, query, atau fragment).

- WAZUH_ENABLED: false (default); aktifkan hanya sesudah konfigurasi dan pengujian di lingkungan non-production.
- WAZUH_MANAGER_URL: origin HTTPS tetap.
- WAZUH_MANAGER_USERNAME / WAZUH_MANAGER_PASSWORD: akun API khusus, **bukan** akun administrator Wazuh. Buat kebijakan allow minimum agent:read pada agent:id yang dibutuhkan (agent:id:* hanya jika benar-benar perlu membaca seluruh fleet). Tidak perlu izin restart, delete, enrollment, konfigurasi atau active response.
- WAZUH_MANAGER_CA_BUNDLE: kosong menggunakan CA sistem. Jika sertifikat internal, gunakan path absolut ke bundle CA tepercaya yang dapat dibaca proses PHP. Pastikan hostname cocok dengan sertifikat. Tidak ada opsi bypass TLS atau mengikuti redirect.

Jaga akses jaringan Manager API hanya pada host yang memerlukan akses; ini bukan proxy HTTP publik. Konfigurasi tidak dapat diubah lewat browser aplikasi. Pengelola konfigurasi cache Laravel perlu membangun ulang cache config sesuai prosedur lingkungan masing-masing, hanya setelah perubahan yang disetujui.

## Penggunaan

Menu **Infrastruktur → SOC Wazuh** tersedia hanya bagi super_admin aktif setelah fitur diaktifkan. Tekan Periksa koneksi & agent untuk menjalankan autentikasi POST sementara, lalu GET /agents dengan token Bearer. Tidak ada request saat halaman dibuka. Status terhubung berarti API autentikasi dan pembacaan inventaris berhasil, bukan jaminan semua daemon, agent atau Indexer sehat. Status ditolak/gagal tidak dianggap nol agent; data lama dibuang. Inventaris menampilkan 50 entri per halaman secara manual; jumlah total hanya mencakup agent yang dapat dibaca oleh akun API. Perubahan agent selama navigasi dapat menggeser halaman; tombol periksa ulang kembali ke awal.

Semua request menggunakan TLS verification, timeout koneksi 3 detik, timeout request 6 detik, tanpa redirect atau proxy dari environment, dan pembatasan respons 512 KiB per request. Tidak ada kredensial, token, respons mentah atau origin dalam tampilan status. Data agent dari Wazuh bukan inventaris perangkat Dokumentasi; tidak dilakukan pemetaan permanen atau perubahan CMDB.

## Referensi resmi

- https://documentation.wazuh.com/current/user-manual/api/reference.html
- https://documentation.wazuh.com/current/user-manual/api/rbac/reference.html
- https://documentation.wazuh.com/current/user-manual/api/rbac/configuration.html

## Cakupan pengujian

Tes HTTP fake tanpa koneksi ke Wazuh sungguhan. Validasi akses, konfigurasi, autentikasi, GET inventaris, paginasi, status kosong/gagal, parsing, respons berlebih, dan penghapusan snapshot lama. Validasi interoperabilitas sertifikat dan akun RBAC dengan Manager aktual masih perlu dilakukan di non-production jika kelak tersedia. Integrasi security alerts dari Indexer, korelasi insiden NOC/SOC, dan tindakan remediation bukan bagian SOC-01/02.

## SOC-03 — Rekonsiliasi CMDB

Setiap halaman inventaris yang berhasil dibaca dicocokkan secara read-only dengan IP IPv4 legacy dan seluruh interface (termasuk non-management), memakai pencarian pemilik IP yang sama dengan NVR Center. Perangkat dihitung sekali walaupun memiliki beberapa assignment. Nama agent dibandingkan dengan nama perangkat CMDB secara exact (huruf ASCII tidak dibedakan), tanpa fuzzy matching. Alamat wildcard, IPv6, 0.0.0.0 dan loopback 127/8 bukan bukti pencocokan IP.

Kandidat unik IP menunjukkan satu perangkat pemilik IP; kandidat nama saja hanya petunjuk lemah. Ambigu berarti lebih dari satu perangkat sesuai dengan salah satu bukti; konflik berarti kedua bukti mengarah ke himpunan perangkat berbeda tanpa irisan. Tidak ada kandidat otomatis pada konflik/ambigu. Unmapped berarti ada bukti pencarian tetapi tidak ditemukan perangkat; unknown berarti tidak ada bukti yang dapat dipakai. Agent 000 (Manager) tidak dipetakan. Jumlah kecocokan IP dan nama ditampilkan untuk tindak lanjut.

Rekonsiliasi dibatasi pada 50 agent halaman aktif dan dihitung ulang saat pemeriksaan/paginasi. Tidak ada jaminan keunikan lintas agent atau halaman, tidak ada identitas hardware yang terverifikasi, dan IP (termasuk IP pendaftaran Wazuh) atau nama dapat berubah. Tidak membuat relasi permanen, menyalin inventaris agent, mengubah status CMDB, melakukan aksi Wazuh, atau menambah scheduler/worker/dependensi. Validasi identitas oleh operator sebelum menggunakan kandidat untuk keputusan keamanan.
