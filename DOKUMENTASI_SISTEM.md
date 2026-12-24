# Dokumentasi Sistem: Absensi Magang Arsip BPKK Bekasi

Dokumen ini merangkum arsitektur, struktur berkas, rancangan basis data, logika bisnis, lapisan keamanan, dan panduan deployment aplikasi **Absensi Magang Arsip (BPKK Bekasi)** sebagai bahan penyusunan Bab Implementasi dan Pembahasan laporan akhir magang.

---

## 1. Gambaran Umum dan Batasan Sistem

- **Tujuan:** Menyediakan aplikasi web internal non-resmi untuk memantau kehadiran harian peserta magang bagian Arsip di gedung BPKK Bekasi (area lobi hingga lantai 3) secara real-time, lengkap dengan rekap bulanan otomatis berformat `.xlsx` bagi penanggung jawab absensi.
- **Aktor Pengguna:**
  1. **Peserta Magang (`magang`):** Melakukan absensi masuk dan pulang (foto kamera langsung kotak `1:1`, lokasi jaringan real-time saat pengambilan foto, waktu server WIB), mengajukan izin sakit (foto surat keterangan dokter) atau izin acara/keperluan lain (bukti foto chat konfirmasi ke admin perekap absen), memantau target jam pulang otomatis, melihat riwayat 14 hari terakhir, serta mengubah password akun (tersusun dalam 3 tab mobile-first: *Absen*, *Izin / Sakit*, dan *Riwayat 14 Hari*).
  2. **Admin / Penanggung Jawab Absensi (`admin`):** Memantau ringkasan kehadiran bulanan dan daftar peserta aktif yang belum absen hari ini, menyaring data per bulan (Bulan, Tahun, Peserta), meninjau daftar kehadiran yang dikelompokkan per tanggal beserta bukti foto masuk/pulang/surat dokter/bukti chat izin dalam modal pratinjau, menandai izin peserta, mengunduh rekap Excel `.xlsx` format matriks bulanan (`NO | NAMA | TANGGAL -> IN/OUT`, Sabtu & Minggu berwarna merah), mengelola akun peserta dan admin, serta mengatur radius dan jam kerja.
- **Batasan:**
  - Tidak terhubung ke sistem resmi instansi.
  - Dibangun murni dengan PHP 8 + PDO MySQL + HTML5/CSS3/Vanilla JS tanpa Node.js atau Composer agar ringan dijalankan di server lokal maupun di-deploy ke shared hosting ber-HTTPS (`.my.id`).

---

## 2. Struktur Direktori Proyek

```text
absensi_magang/
├── .htaccess                   # Blokir akses publik ke .sql, .md, .env, file tersembunyi, folder config/ & lib/, serta opsi redirect HTTPS
├── .gitignore                  # Mengecualikan config/db.local.php, .env, log, serta file foto unggahan pengguna
├── index.php                   # Pengalihan otomatis halaman utama ke login.php atau dashboard sesuai sesi
├── config/
│   ├── db.php                  # Koneksi PDO (env / db.local.php), konstanta lokasi BPKK Bekasi, WIB (+07:00), sesi HTTPS/proxy, CSRF
│   ├── db.local.example.php    # Contoh file konfigurasi kredensial database untuk server hosting
│   └── index.php               # Respons 403 Forbidden
├── lib/
│   ├── XlsxExporter.php        # Generator OpenXML .xlsx murni PHP (ZipArchive), mendukung matriks bulanan & multi-sheet
│   └── index.php               # Respons 403 Forbidden
├── assets/
│   ├── css/app.css             # Stylesheet sistem desain bersama (token palet Kemnaker #1F435D & responsif mobile-first)
│   └── img/logo-kemnaker.png
├── uploads/
│   ├── .htaccess               # Memblokir akses HTTP langsung & mencegah eksekusi skrip di folder uploads
│   ├── index.php               # Respons 403 Forbidden
│   ├── absen/                  # Penyimpanan foto absen masuk & pulang (dilindungi index.php)
│   ├── sakit/                  # Penyimpanan foto surat dokter (dilindungi index.php)
│   └── izin/                   # Penyimpanan bukti foto chat konfirmasi izin ke admin (dilindungi index.php)
├── login.php                   # Autentikasi Nama Lengkap atau Username + Password (CSRF + cek status aktif)
├── logout.php                  # Penghapusan sesi dan cookie login (redirect login.php?status=logout atau status=timeout)
├── absen.php                   # Halaman peserta magang 3 tab (Absen + Ubah Password, Izin / Sakit, Riwayat 14 Hari)
├── admin_dashboard.php         # Dashboard admin 4 tab (Rekap Kehadiran, Kelola Peserta, Jam Kerja & Radius, Akun Admin)
├── view_foto.php               # Endpoint terproteksi sesi & status_aktif untuk menayangkan bukti foto ke admin/pemilik
├── database.sql                # Skema tabel users, settings, attendance (ber-index tanggal), dan data awal settings
├── PRODUCT.md                  # Konteks produk dan prinsip pengguna
├── DESIGN.md                   # Spesifikasi token warna, tipografi, tata letak, dan komponen
└── DOKUMENTASI_SISTEM.md       # Ringkasan teknis dan panduan laporan akhir (dokumen ini)
```

---

## 3. Alur Kerja Sistem

```mermaid
flowchart TD
    A["Pengguna membuka login.php"] --> B{"Validasi CSRF, Password & status_aktif = 1"}
    B -- "Gagal / Nonaktif" --> A
    B -- "Role: magang" --> C["absen.php (3 Tab Mobile-First)"]
    B -- "Role: admin" --> D["admin_dashboard.php (4 Tab)"]

    C --> C1["Tab Absen: Kamera Real-Time + Lokasi Jaringan Saat Foto + Masuk/Pulang + Ubah Password"]
    C1 --> C2["Hitung Jarak Haversine ke BPKK Bekasi & Target Jam Pulang"]
    C2 --> C3["Absen Pulang Terbuka (Tepat Target / Pulang Lebih Awal) lalu Kunci Hingga Besok"]
    C --> C4["Tab Izin / Sakit: Surat Dokter (uploads/sakit) atau Bukti Chat Konfirmasi (uploads/izin)"]
    C --> C5["Tab Riwayat 14 Hari: Jam/Menit Telat, Status Pulang & Keterangan"]

    D --> D1["Tab Rekap Kehadiran: Filter Per Bulan, Tabel Grup Tanggal, Pratinjau Foto, Tandai Izin, Ekspor .xlsx Matriks Bulanan"]
    D --> D2["Tab Kelola Peserta: Tambah, Edit Profil & Username, Nonaktif/Aktif, Reset Password, Hapus Permanen + Foto"]
    D --> D3["Tab Jam Kerja & Radius: Titik Tetap BPKK Bekasi, Radius Meter, Batas Masuk, Pulang Senin-Kamis & Jumat"]
    D --> D4["Tab Akun Admin: Daftar Admin, Edit Profil & Username, Ubah Password, Tambah Admin"]
```

---

## 4. Rancangan Basis Data (`db_absensi_magang`)

```mermaid
erDiagram
    users ||--o{ attendance : "memiliki"

    users {
        int id PK
        varchar nama
        varchar username UK
        varchar password_hash
        enum role "magang | admin"
        varchar asal_kampus
        varchar penempatan
        tinyint status_aktif "1 aktif | 0 nonaktif"
        timestamp created_at
    }

    settings {
        int id PK
        varchar nama_lokasi
        decimal lat_pusat
        decimal lng_pusat
        int radius_meter
        time jam_masuk_batas
        time jam_pulang_normal
        time jam_pulang_jumat
        timestamp updated_at
    }

    attendance {
        int id PK
        int user_id FK
        date tanggal
        enum jenis_kehadiran "hadir | sakit | izin"
        time jam_masuk_wib
        int menit_telat
        time target_jam_pulang_wib
        decimal lat_masuk
        decimal lng_masuk
        decimal jarak_masuk_meter
        enum status_lokasi_masuk "Dalam Radius | Luar Radius"
        varchar foto_masuk_path
        time jam_pulang_wib
        decimal lat_pulang
        decimal lng_pulang
        decimal jarak_pulang_meter
        enum status_lokasi_pulang "Dalam Radius | Luar Radius"
        enum status_pulang "Belum Pulang | Tepat Target | Pulang Lebih Awal"
        varchar foto_pulang_path
        text keterangan_sakit
        varchar foto_surat_sakit_path
        text keterangan_izin
        varchar foto_bukti_izin_path
        varchar catatan_admin
        timestamp created_at
        timestamp updated_at
    }
```

**Catatan integritas data:**
- Indeks unik `unique_user_tanggal (user_id, tanggal)` memastikan setiap peserta hanya memiliki maksimal 1 catatan kehadiran per hari, sedangkan `idx_attendance_tanggal (tanggal)` mempercepat filter rekap bulanan admin.
- Relasi `fk_attendance_user` dengan `ON DELETE CASCADE` memastikan saat admin menghapus akun peserta magang yang telah selesai, seluruh baris kehadirannya ikut terhapus bersamaan dengan penghapusan file foto fisik di `uploads/absen/`, `uploads/sakit/`, dan `uploads/izin/`. Penghapusan akun berstatus `admin` diblokir di sisi server.
- Kolom `jarak_masuk_meter` dan `jarak_pulang_meter` bertipe `DECIMAL(10, 2)` sehingga aman menyimpan jarak jauh tanpa galat *numeric out of range*.

---

## 5. Logika Inti Aplikasi

1. **Sinkronisasi Zona Waktu WIB (`Asia/Jakarta` / `UTC+07:00`):**
   - `config/db.php` menetapkan `date_default_timezone_set('Asia/Jakarta')` untuk PHP serta menjalankan `SET time_zone = '+07:00'` pada koneksi PDO MySQL.
   - Seluruh pencatatan jam masuk, jam pulang, dan `created_at` bersumber dari waktu server agar tidak dapat dimanipulasi dari jam perangkat klien.
2. **Validasi Radius Lokasi Tetap BPKK Bekasi (Rumus Haversine):**
   - Titik pusat kantor dikunci tetap pada **Balai Perluasan Kesempatan Kerja (BPKK) Bekasi** (`-6.2343699, 106.9907621`, `https://maps.app.goo.gl/HdZ8wtPZ5nqcp9uc9`) melalui konstanta di `config/db.php` sehingga admin tidak perlu mengatur ulang koordinat.
   - Pada halaman `absen.php`, lokasi perangkat dibaca secara real-time melalui jaringan perangkat (Wi-Fi/seluler dengan fallback GPS) dengan `maximumAge: 0` dan diperbarui otomatis tepat saat tombol **Ambil Foto** ditekan.
   - Jarak antara koordinat perangkat peserta `(lat1, lon1)` dan titik pusat BPKK Bekasi `(lat2, lon2)` dihitung dengan jari-jari bumi `6.371.000` meter (disertai pembatasan nilai `a` pada rentang `[0, 1]` agar aman dari pembulatan floating-point).
   - Jika jarak <= `radius_meter`, status dicatat sebagai `Dalam Radius`; jika lebih besar, dicatat sebagai `Luar Radius`.
3. **Aturan Keterlambatan dan Kompensasi Jam Pulang:**
   - Batas masuk standar adalah `07:30 WIB`, jam pulang normal Senin-Kamis `16:00 WIB`, dan jam pulang khusus hari Jumat `16:30 WIB` (seluruhnya dapat diubah melalui tab *Jam Kerja & Radius*).
   - Apabila waktu masuk melewati `jam_masuk_batas`, selisih menit dibulatkan ke atas (`ceil`) menjadi `menit_telat`, lalu ditambahkan ke jam pulang yang berlaku pada hari tersebut (`jam_pulang_normal` atau `jam_pulang_jumat`) sebagai `target_jam_pulang_wib`.
   - Tombol Absen Pulang tetap terbuka untuk semua peserta yang sudah Absen Masuk (termasuk peserta terlambat). Jika peserta absen pulang sebelum `target_jam_pulang_wib`, sistem tetap menerima absennya namun otomatis menandainya sebagai `Pulang Lebih Awal` beserta catatan pulang duluan pada tabel admin dan sorotan warna kuning pada sel `OUT` di rekap Excel matriks bulanan.
4. **Ekspor Rekap Excel (`.xlsx`) Matriks Bulanan:**
   - Dihasilkan oleh `lib/XlsxExporter.php` dalam format OpenXML valid mengikuti format tabel rekap admin BPKK Bekasi:
     - **Nama Worksheet:** nama bulan terpilih (mis. `Desember`), dengan judul terpusat `REKAP ABSENSI MAGANG BEKASI` dan subjudul bulan-tahun (mis. `DESEMBER 2026`).
     - **Struktur Kolom Matriks:** `NO | NAMA | TANGGAL` (seluruh tanggal bulan terpilih `1` sampai akhir bulan terbagi menjadi 2 kolom `IN` dan `OUT`, dengan seluruh kolom hari **Sabtu & Minggu** diberi warna merah seperti contoh rekap), dilengkapi freeze pane (`xSplit=2, ySplit=6`) agar kolom `NO`/`NAMA` dan header tanggal tetap terlihat saat digulir.
     - **Isi Sel:** jam masuk/pulang dalam `HH:MM` (sel `OUT` berwarna kuning/amber untuk `Pulang Lebih Awal`), `Sakit | Sakit` untuk izin sakit, dan `Izin | Izin` untuk izin acara/keperluan lain.

---

## 6. Lapisan Keamanan Sisi Server & Kesiapan Hosting HTTPS

- **Pemisahan Kredensial & Deteksi HTTPS Proxy:** `config/db.php` membaca kredensial database dari environment variable (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`) atau file terpisah `config/db.local.php` (tidak masuk Git; contoh disediakan di `config/db.local.example.php`). Deteksi HTTPS memeriksa `$_SERVER['HTTPS']`, `SERVER_PORT`, `HTTP_X_FORWARDED_PROTO`, `HTTP_X_FORWARDED_SSL`, dan `HTTP_CF_VISITOR` agar atribut cookie sesi `Secure` tetap aktif di balik Cloudflare maupun proxy shared hosting.
- **Proteksi CSRF & Batas Sesi Idle 20 Menit:** Seluruh form `POST` pada `login.php`, `absen.php`, dan `admin_dashboard.php` menyertakan token CSRF sesi dan diverifikasi dengan `hash_equals()`. Token diregenerasi bersama ID sesi saat login berhasil. Sesi login otomatis berakhir setelah 20 menit tanpa aktivitas (diterapkan di sisi server pada `config/db.php` maupun timer klien yang mengarahkan ke `logout.php?status=timeout` -> `login.php?status=timeout`).
- **Prepared Statements PDO & Proteksi Akun Admin:** Seluruh kueri SQL berparameter menggunakan prepared statements. Penghapusan permanen (`hapus_user`) hanya diizinkan untuk `role = 'magang'` (akun `admin` tidak dapat dihapus dari panel web) dan hanya menghapus file fisik di dalam `uploads/` setelah transaksi database `DELETE` berhasil `commit`.
- **Hashing Password & Validasi Status Aktif:** Password disimpan memakai `password_hash(..., PASSWORD_DEFAULT)` dan diverifikasi dengan `password_verify()`. Akun dengan `status_aktif = 0` langsung ditolak login, dan sesi aktif yang baru dinonaktifkan otomatis dikeluarkan pada `absen.php`, `admin_dashboard.php`, maupun `view_foto.php`.
- **Pengamanan Folder `uploads/` dan `view_foto.php`:**
  - `uploads/.htaccess` memblokir akses HTTP langsung (`Require all denied` / `Deny from all`) serta mencegah eksekusi skrip di dalam seluruh subfolder (`uploads/absen/`, `uploads/sakit/`, `uploads/izin/`), diperkuat oleh `index.php` (HTTP 403) di setiap folder.
  - Penayangan bukti foto dilakukan melalui `view_foto.php` yang memverifikasi sesi login, `status_aktif = 1` di database, kepemilikan/peran admin, batas direktori `realpath()` dengan `DIRECTORY_SEPARATOR`, serta MIME type gambar (`image/jpeg`, `image/png`, `image/webp`).

---

## 7. Ringkasan Hasil Pengujian End-to-End

Pengujian dijalankan langsung pada lingkungan server PHP 8.0 + MariaDB 10.4 meliputi seluruh alur kritis:

| Kelompok Uji | Skenario yang Diverifikasi | Hasil |
| :--- | :--- | :--- |
| Konfigurasi & Zona Waktu | Kredensial via `config/db.local.php`, sinkronisasi MySQL `+07:00` & PHP `Asia/Jakarta`, deteksi HTTPS proxy | Lulus |
| Keamanan Akses | Akses langsung `/uploads/` & file foto ditolak (`HTTP 403`); `view_foto.php` menolak sesi nonaktif & tanpa login (`HTTP 403`) dengan batas `DIRECTORY_SEPARATOR`; POST tanpa CSRF ditolak; timeout redirect ke `login.php?status=timeout` | Lulus |
| Autentikasi | Login admin (`admin rekap`) & magang via Nama Lengkap maupun Username; akun nonaktif ditolak dengan pesan jelas | Lulus |
| Siklus Magang (3 Tab) | Absen masuk & pulang (kamera kotak `1:1`, lokasi jaringan real-time saat foto, pulang lebih awal terbuka & bertanda); pengajuan sakit (surat dokter) & izin acara (bukti foto chat ke `uploads/izin/`); riwayat 14 hari (jam/menit telat & km); ubah password di tab Absen | Lulus |
| Siklus Admin (4 Tab) | Filter per bulan 3 kolom & tabel terkelompok per tanggal; pratinjau foto aman (`Foto Masuk`, `Foto Pulang`, `Surat Dokter`, `Bukti Chat`); `Tandai Izin`; ekspor `.xlsx` matriks bulanan dengan kolom merah Sabtu & Minggu; edit username/profil; blokir hapus akun admin | Lulus |
| Hapus Peserta Permanen | Hapus akun `magang` menghapus baris `users`, seluruh `attendance` terkait, dan file fisik di `uploads/absen/`, `uploads/sakit/`, serta `uploads/izin/` hanya setelah commit transaksi berhasil | Lulus |

---

## 8. Daftar Tangkapan Layar yang Disarankan untuk Laporan Akhir

Untuk melengkapi Bab Implementasi pada laporan akhir magang, ambil tangkapan layar dari browser (simpan misalnya di folder `docs/screenshots/`) untuk 8 tampilan berikut:

1. `01_login.png` : Halaman `login.php` (tampilan desktop & responsif ponsel).
2. `02_absen_kamera.png` : Tab **Absen** di `absen.php` (kamera kotak `1:1`, pembacaan lokasi jaringan real-time, tombol masuk/pulang, dan panel lipat ubah password).
3. `03_izin_sakit.png` : Tab **Izin / Sakit** di `absen.php` (pilihan Izin Sakit / Izin Acara beserta pratinjau bukti foto).
4. `04_riwayat_magang.png` : Tab **Riwayat 14 Hari** di `absen.php` (format telat jam-menit & keterangan).
5. `05_admin_rekap.png` : Tab **Rekap Kehadiran** di `admin_dashboard.php` (filter per bulan 3 kolom, daftar kehadiran terkelompok per tanggal, dan tombol **Unduh Rekap (.xlsx)**).
6. `06_admin_pratinjau_foto.png` : Dialog pratinjau bukti foto di `admin_dashboard.php` melalui `view_foto.php`.
7. `07_admin_kelola_dan_pengaturan.png` : Tab **Kelola Peserta**, **Jam Kerja & Radius** (titik tetap BPKK Bekasi), dan **Akun Admin**.
8. `08_hasil_excel_xlsx.png` : File `.xlsx` matriks bulanan hasil unduhan yang dibuka di Microsoft Excel atau Google Sheets (memperlihatkan header `NO | NAMA | TANGGAL -> IN/OUT` serta kolom merah Sabtu & Minggu).
