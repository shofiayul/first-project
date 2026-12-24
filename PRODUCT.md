# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

- **Peserta Magang Bagian Arsip (`role: 'magang'`)** di gedung BPKK Bekasi (area lobi hingga lantai 3): mengakses situs dari ponsel atau komputer untuk absensi masuk dan pulang (foto kamera langsung + koordinat GPS + jam WIB), memantau target jam pulang otomatis saat terlambat, mengajukan sakit dengan foto surat dokter atau izin ketidakhadiran dengan bukti foto chat konfirmasi ke admin, melihat riwayat kehadiran pribadi, dan mengganti password akun.
- **Admin / Penanggung Jawab Absensi (`role: 'admin'`)**: memantau rekap kehadiran bulanan, melihat peserta aktif yang belum absen hari ini serta langsung menandai peserta yang **Izin**, memfilter data per bulan (bulan/tahun, peserta, jenis hadir/sakit/izin, radius), meninjau bukti foto masuk/pulang/surat dokter/bukti chat izin, mengunduh rekap `.xlsx` format matriks bulanan (IN/OUT per tanggal) otomatis langsung dari web, mengelola akun peserta, serta mengatur titik pusat GPS dan jam kerja.

## Product Purpose

Menyediakan website absensi internal non-resmi untuk memantau kehadiran peserta magang bagian Arsip di gedung BPKK Bekasi (lobi hingga lantai 3) secara real-time dengan rekap otomatis `.xlsx` bagi penanggung jawab, tanpa bergantung pada grup WhatsApp dan input manual Google Sheets.

## Operating Context

- **Pengembangan lokal:** XAMPP (Apache + MySQL/MariaDB) tanpa build step Node.js.
- **Target produksi:** Shared hosting ber-SSL (HTTPS, domain `.my.id`) agar izin kamera dan GPS berjalan lancar di perangkat seluler, aktif 24 jam, dan tidak membebani penyimpanan lokal laptop.
- **Batasan organisasi:** Layanan internal non-resmi; tidak terhubung ke sistem resmi instansi.
- **Aturan waktu & kompensasi:** Acuan waktu server WIB (`Asia/Jakarta`), batas masuk `07:30 WIB`, jam pulang Senin-Kamis `16:00 WIB`, dan jam pulang khusus hari Jumat `16:30 WIB`. Keterlambatan masuk menambahkan selisih menit telat ke target jam pulang hari itu (`16:00` atau `16:30` + menit telat), dan absen pulang menandai `Tepat Target` atau `Pulang Lebih Awal`.

## Capabilities and Constraints

- **Fitur aktif di codebase:**
  - `index.php` & `.htaccess` root: Pengalihan otomatis halaman utama ke `login.php` (atau dashboard sesuai sesi) serta proteksi akses publik terhadap file `.sql`, `.md`, file tersembunyi, dan folder `config/` serta `lib/`.
  - `login.php`: Autentikasi Nama Lengkap atau Username + Password (`password_verify`), proteksi CSRF, penolakan akun nonaktif dengan pesan eksplisit, auto-logout sesi idle 20 menit, dan redirect otomatis sesuai peran (`magang` ke `absen.php`, `admin` ke `admin_dashboard.php`).
  - `absen.php`: Ringkasan status hari ini, GPS browser + estimasi jarak real-time, kamera langsung (`getUserMedia`) dengan resize & kompresi JPEG otomatis, Absen Masuk & Pulang (terkunci hingga besok setelah selesai, sakit, atau ditandai izin oleh admin), Pengajuan Sakit + foto surat dokter (mempertahankan isian teks jika unggah gagal), riwayat 14 hari terakhir, dan ubah password (seluruh form POST dilindungi CSRF + auto-logout idle 20 menit).
  - `admin_dashboard.php`: 4 tab utama (`Rekap Kehadiran` dengan ringkasan bulanan, daftar peserta aktif yang belum absen hari ini beserta tombol cepat `Tandai Izin`, filter per bulan (`Bulan` & `Tahun`, `Bulan Ini`, `Bulan Lalu`), ekspor `.xlsx` format matriks bulanan `REKAP ABSENSI MAGANG BEKASI` (`NO | NAMA | TANGGAL -> hari -> IN | OUT`) via `lib/XlsxExporter.php`, serta pratinjau foto aman `<dialog>` dengan switcher foto + metadata melalui `view_foto.php` termasuk surat dokter dan bukti chat izin; `Kelola Peserta` khusus akun peserta magang untuk tambah/edit/aktifkan/nonaktifkan/reset password/hapus permanen beserta foto; `Lokasi & Jam Kerja` khusus pengaturan `settings` termasuk jam pulang Jumat `16:30 WIB` + ambil GPS otomatis; serta `Akun Admin` khusus daftar akun admin, ubah password akun admin, dan tambah admin baru; dilengkapi auto-logout idle 20 menit).
  - `view_foto.php` & `uploads/.htaccess`: Proteksi direktori `uploads/` dari akses HTTP langsung serta penayangan bukti foto berbasis autentikasi sesi.
  - `lib/XlsxExporter.php`: Generator OpenXML `.xlsx` multi-sheet murni PHP (`ZipArchive`) tanpa Composer.
  - `logout.php`, `config/db.php`, `database.sql`, `DOKUMENTASI_SISTEM.md`: Manajemen sesi, sinkronisasi zona waktu WIB (`+07:00`) PHP & MySQL, skema PDO MySQL (`db_absensi_magang`), dan dokumentasi teknis untuk laporan akhir.
- **Batasan teknis:**
  - Murni PHP 8 + PDO MySQL + HTML5/CSS3/Vanilla JS agar langsung siap deploy ke shared hosting murah.
  - Kamera real-time mensyaratkan `localhost` atau HTTPS.
  - Penyimpanan foto terpisah (`uploads/absen/` dan `uploads/sakit/`) dengan validasi MIME (`JPG`, `PNG`, `WEBP`), batas 6 MB, serta kompresi otomatis di browser (dan di server jika GD aktif).

## Brand Commitments

- Nama layanan: **Absensi Magang Arsip** (internal non-resmi bagian Arsip, BPKK Bekasi).
- Bahasa antarmuka: **Bahasa Indonesia** yang lugas, tenang, dan langsung pada tindakan.
- Aset merek yang tersedia: `assets/img/logo-kemnaker.png` (biru slate-navy `#1F435D`).

## Evidence on Hand

- `assets/img/logo-kemnaker.png`: Logo Kemnaker yang sudah tersedia di proyek.
- Seluruh angka kehadiran, keterlambatan, jarak GPS, dan riwayat berasal langsung dari tabel `users`, `settings`, dan `attendance`. Tidak ada statistik fiktif, testimoni, atau klaim integrasi instansi resmi.

## Product Principles

1. **Cepat dan tahan kondisi lapangan:** Di dalam gedung (lobi hingga lantai 3) sinyal GPS bisa goyah; tampilkan pesan pemulihan yang jelas dan pertahankan inputan pengguna agar mudah diulang.
2. **Transparan atas aturan waktu dan radius:** Peserta langsung melihat jam WIB, estimasi jarak terhadap kantor, dan target jam pulang.
3. **Rekap siap pakai untuk pengelola:** Admin dapat memverifikasi bukti foto, mengoreksi status bila perlu, dan mengunduh file `.xlsx` valid dalam satu klik tanpa menyentuh database.
4. **Ringan untuk shared hosting:** Kompresi foto otomatis dan nol dependensi berat (tanpa Composer/Node).

## Accessibility & Inclusion

- Kontras teks minimal WCAG AA (4.5:1 untuk teks isi, 3:1 untuk teks besar).
- Navigasi keyboard penuh (`:focus-visible`, `<dialog>` dengan `Escape`), label eksplisit untuk setiap field, target sentuh minimal 44px di ponsel, dan dukungan `prefers-reduced-motion`.
