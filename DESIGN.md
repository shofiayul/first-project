---
name: Absensi Magang BPKK Bekasi
description: Sistem kehadiran peserta magang Kemnaker BPKK Bekasi berbasis foto real-time dan radius GPS
colors:
  kemnaker-navy: "#1F435D"
  kemnaker-navy-hover: "#163246"
  kemnaker-navy-tint: "#EBF1F6"
  ink-primary: "#102130"
  ink-secondary: "#4A5B6B"
  surface-ground: "#F4F6F8"
  surface-card: "#FFFFFF"
  surface-subtle: "#EEF2F6"
  border-default: "#D5DEE7"
  border-strong: "#B8C6D4"
  status-success-bg: "#ECF7F1"
  status-success-fg: "#166534"
  status-success-border: "#B7E1C8"
  status-warn-bg: "#FEF7E6"
  status-warn-fg: "#92400E"
  status-warn-border: "#F5D79A"
  status-danger-bg: "#FEF2F2"
  status-danger-fg: "#B42318"
  status-danger-border: "#F7C5C2"
typography:
  headline:
    fontFamily: "\"Segoe UI\", system-ui, -apple-system, BlinkMacSystemFont, \"Helvetica Neue\", Arial, sans-serif"
    fontSize: "1.3125rem"
    fontWeight: 700
    lineHeight: 1.25
    letterSpacing: "-0.02em"
  title:
    fontFamily: "\"Segoe UI\", system-ui, -apple-system, BlinkMacSystemFont, \"Helvetica Neue\", Arial, sans-serif"
    fontSize: "1.0625rem"
    fontWeight: 700
    lineHeight: 1.35
    letterSpacing: "-0.01em"
  body:
    fontFamily: "\"Segoe UI\", system-ui, -apple-system, BlinkMacSystemFont, \"Helvetica Neue\", Arial, sans-serif"
    fontSize: "0.9375rem"
    fontWeight: 400
    lineHeight: 1.55
  label:
    fontFamily: "\"Segoe UI\", system-ui, -apple-system, BlinkMacSystemFont, \"Helvetica Neue\", Arial, sans-serif"
    fontSize: "0.8125rem"
    fontWeight: 600
    lineHeight: 1.35
  data:
    fontFamily: "\"Segoe UI\", system-ui, -apple-system, BlinkMacSystemFont, \"Helvetica Neue\", Arial, sans-serif"
    fontSize: "0.875rem"
    fontWeight: 600
    lineHeight: 1.4
    fontFeature: "\"tnum\" 1"
rounded:
  sm: "6px"
  md: "10px"
  lg: "14px"
spacing:
  xs: "6px"
  sm: "12px"
  md: "18px"
  lg: "24px"
  xl: "32px"
components:
  button-primary:
    backgroundColor: "{colors.kemnaker-navy}"
    textColor: "{colors.surface-card}"
    rounded: "{rounded.sm}"
    padding: "11px 16px"
  button-primary-hover:
    backgroundColor: "{colors.kemnaker-navy-hover}"
    textColor: "{colors.surface-card}"
  button-secondary:
    backgroundColor: "{colors.surface-card}"
    textColor: "{colors.kemnaker-navy}"
    rounded: "{rounded.sm}"
    padding: "10px 15px"
  button-danger:
    backgroundColor: "{colors.status-danger-bg}"
    textColor: "{colors.status-danger-fg}"
    rounded: "{rounded.sm}"
    padding: "9px 14px"
---

# Design System: Absensi Magang BPKK Bekasi

## Overview

**Creative North Star: "Buku Hadir Digital Kemnaker"**

Dial: ENERGY 1 / RHYTHM 2 / MOTION 1

Permukaan ini berada pada mode **Operate**: tenang, terstruktur, dan berwibawa seperti instrumen administrasi layanan publik yang rapi. Setiap warna dan elemen visual diturunkan langsung dari warna biru slate-navy resmi pada logo Kemnaker (`#1F435D`), dipadukan dengan latar abu-batu muda yang sejuk agar nyaman dibaca di layar ponsel maupun monitor kantor.

Identitas sistem ini dibangun lewat kedisiplinan tipografi tabular untuk data waktu WIB dan jarak meter, pemisahan jelas antara aksi harian utama (Absen Masuk / Pulang) dengan tugas sekunder (Pengajuan Sakit, Riwayat, Ubah Password), serta penandaan status semantik yang lugas tanpa hiasan atau gradasi dekoratif.

**Key Characteristics:**
- Satu warna aksen institusional (`#1F435D`) yang selaras dengan logo resmi Kemnaker; warna semantik hanya muncul pada status kehadiran, radius GPS, dan validasi.
- Permukaan berlapis halus (ground `#F4F6F8`, sheet `#FFFFFF`, well `#EEF2F6`) dengan garis batas tipis, bukan bayangan mengambang di setiap kotak.
- Angka jam WIB, keterlambatan, dan jarak GPS selalu menggunakan `font-variant-numeric: tabular-nums` agar sejajar saat berubah tiap detik atau dibaca pada tabel.
- Bahasa antarmuka operasional dalam Bahasa Indonesia: tombol menyebut tindakan nyata, pesan kesalahan menyebut masalah dan langkah pemulihan.

## Colors

Palet bersifat **Restrained**: dua warna netral dasar, satu warna institusional Kemnaker sebagai aksen primer, dan tiga pasangan status semantik dengan kontras minimal WCAG AA (4.5:1).

### Primary
- **Kemnaker Slate Navy** (`#1F435D`): Tombol aksi utama (Masuk, Submit Absen Masuk, Kirim Pengajuan Sakit), border fokus, dan penanda elemen aktif. Dipilih langsung dari warna emblem `logo-kemnaker.png`.
- **Kemnaker Navy Hover** (`#163246`): Keadaan hover dan active untuk tombol primer.
- **Kemnaker Navy Tint** (`#EBF1F6`): Permukaan ringan untuk kotak status GPS, header tabel, dan highlight aktif ringan.

### Neutral
- **Ink Primary** (`#102130`): Judul, teks utama, angka waktu WIB, dan label input.
- **Ink Secondary** (`#4A5B6B`): Subjudul, metadata kampus/penempatan, teks bantuan, dan placeholder dengan kontras ≥ 5.8:1 di atas putih.
- **Surface Ground** (`#F4F6F8`): Latar utama halaman agar panel konten terpisah jelas tanpa kontras menyilaukan.
- **Surface Card** (`#FFFFFF`): Permukaan panel kerja utama, form, dan tabel.
- **Surface Subtle** (`#EEF2F6`): Permukaan utilitas sekunder (area kamera, bar informasi, dan bagian bacaan status).
- **Border Default** (`#D5DEE7`) & **Border Strong** (`#B8C6D4`): Pemisah struktural antar panel, baris tabel, dan batas input.

### Semantic
- **Success (`#166534` di atas `#ECF7F1`, border `#B7E1C8`)**: Absensi berhasil dicatat, status `Dalam Radius`, `Tepat Target`, dan konfirmasi foto siap kirim.
- **Warning (`#92400E` di atas `#FEF7E6`, border `#F5D79A`)**: Status `Sakit`, keterlambatan masuk, atau `Pulang Lebih Awal`.
- **Danger (`#B42318` di atas `#FEF2F2`, border `#F7C5C2`)**: Pesan error validasi, GPS/kamera gagal, status `Luar Radius`, dan aksi keluar (`Logout`).

## Typography

Satu keluarga sans-serif sistem (`Segoe UI, system-ui, -apple-system, sans-serif`) menangani seluruh antarmuka agar familiar, cepat dipindai, dan berjalan penuh secara offline di lingkungan XAMPP tanpa request font eksternal yang menghambat render.

- **Scale:** Tetap (`rem`), rasio rapat ~1.15-1.25 untuk mode Operate (`1.375rem` headline, `1.0625rem` section title, `0.9375rem` body, `0.8125rem` label/meta).
- **Tabular Numerals:** Semua jam WIB, tanggal, menit telat, koordinat, dan jarak meter wajib memakai `font-variant-numeric: tabular-nums`.
- **Measure & Rhythm:** Jarak di atas judul seksi lebih longgar daripada jarak ke kontennya; tidak ada eyebrow/kicker dekoratif di atas heading.

## Layout

- **Login (`login.php`):** Tata letak terpusat satu kolom (`max-width: 420px`) dengan ruang napas yang tenang dan identitas Kemnaker yang bersih di bagian atas.
- **Absensi (`absen.php`):** Kontainer `max-width: 1040px` dengan ritme bertingkat (RHYTHM 2):
  1. **Top utility bar** (identitas BPKK Bekasi + profil pengguna + jam WIB langsung + tombol Logout) terpisah dari kartu konten.
  2. **Status strip hari ini** (ringkas, empat blok informasi tabular: Masuk, Target Pulang, Pulang, Status/Lokasi) sebagai fokus status instan.
  3. **Area kerja utama asimetris** (`1.35fr` kolom Absen Masuk/Pulang GPS + Kamera di kiri sebagai focal point, `1fr` kolom Pengajuan Sakit di kanan). Pada layar `< 820px` bertumpuk vertikal dengan Absen di atas.
  4. **Tabel Riwayat Kehadiran** dengan wrapper gulir aman di layar kecil dan tata letak kartu responsif di mobile sempit (`< 640px`) agar tidak memotong kolom atau memicu horizontal overflow.
  5. **Pengaturan Password** ditempatkan di bagian bawah dalam `<details>` yang rapi (terbuka otomatis jika baru saja gagal/berhasil ubah password) sehingga tidak mengganggu fokus absensi harian.

## Elevation & Depth

- Pendekatan **tonal & hairline border**: pemisahan dilakukan lewat perbedaan warna permukaan (`#F4F6F8` vs `#FFFFFF`) dan border `1px solid #D5DEE7`.
- Bayangan hanya dipakai secara halus dan struktural pada panel utama (`0 1px 2px rgba(16, 33, 48, 0.05), 0 6px 18px rgba(16, 33, 48, 0.04)`) untuk menjaga keterbacaan tanpa efek mengambang atau glow.

## Shapes

- Variasi radius disengaja agar elemen tidak seragam pill-shaped:
  - Input & tombol: `6px` (presisi operasional).
  - Panel & kotak utilitas (GPS, kamera, alert): `10px`.
  - Kartu utama login: `14px`.
  - Lencana status: `6px` dengan padding rapat (bukan pill kapsul dengan titik atau glow).

## Components

- **Shared Stylesheet (`assets/css/app.css`):** Satu sumber token CSS (`:root`) dan komponen bersama untuk `login.php` dan `absen.php` agar tombol, input, focus ring, dan tipografi konsisten di seluruh aplikasi.
- **Tombol:** Minimal tinggi sentuh `44px`, `cursor: pointer`, transisi warna `160ms ease`, serta status jelas untuk `hover`, `active`, `focus-visible` (`outline: 2px solid #1F435D; outline-offset: 2px`), dan `disabled`.
- **Form Inputs:** Setiap input memiliki `<label for>` eksplisit, ukuran teks `15px-16px` (mencegah auto-zoom iOS), border jelas, dan caret bertema `#1F435D`.
- **Browser Surfaces:** `::selection`, `caret-color`, `:focus-visible`, dan `tabular-nums` ditata dari palet Kemnaker.

## Do's and Don'ts

### Do
- Gunakan warna biru slate-navy Kemnaker `#1F435D` sebagai satu-satunya aksen utama.
- Tampilkan status GPS dan kamera menggunakan `aria-live="polite"` serta panduan pemulihan yang jelas jika izin ditolak.
- Gunakan ikon SVG satu ketebalan stroke (`1.75px`) hanya bila membantu pengenalan tindakan (lokasi, kamera, keluar), atau cukup teks lugas.
- Pastikan semua elemen interaktif punya fungsi nyata dan tetap dapat dipakai penuh dengan keyboard.

### Don't
- Jangan gunakan garis tebal satu sisi (top/left colored stripe) pada kartu sebagai hiasan.
- Jangan gunakan em dash (`—`), buzzword pemasaran AI, badge kapsul dekoratif, atau eyebrow label di atas heading.
- Jangan gunakan gradasi latar biru-ungu/biru-muda generik atau bayangan glow.
- Jangan menumpuk kartu di dalam kartu dengan ukuran seragam; bedakan hierarki aksi utama dan tugas sekunder.
