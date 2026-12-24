-- 1. Tabel Pengguna (Hanya 2 peran: 'magang' dan 'admin')
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nama VARCHAR(100) NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('magang', 'admin') NOT NULL DEFAULT 'magang',
    asal_kampus VARCHAR(120) NULL,
    penempatan VARCHAR(100) NOT NULL DEFAULT 'BPKK Bekasi',
    status_aktif TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Tabel Pengaturan Lokasi & Jam Kerja (BPKK Bekasi)
CREATE TABLE settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nama_lokasi VARCHAR(120) NOT NULL,
    lat_pusat DECIMAL(10, 7) NOT NULL,
    lng_pusat DECIMAL(10, 7) NOT NULL,
    radius_meter INT NOT NULL DEFAULT 75,
    jam_masuk_batas TIME NOT NULL DEFAULT '07:30:00',
    jam_pulang_normal TIME NOT NULL DEFAULT '16:00:00',
    jam_pulang_jumat TIME NOT NULL DEFAULT '16:30:00',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Tabel Absensi & Pengajuan Sakit (1 baris per user per hari)
CREATE TABLE attendance (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    tanggal DATE NOT NULL,
    jenis_kehadiran ENUM('hadir', 'sakit', 'izin') NOT NULL DEFAULT 'hadir',

    -- Data Absen Masuk (WIB)
    jam_masuk_wib TIME NULL,
    menit_telat INT NOT NULL DEFAULT 0,
    target_jam_pulang_wib TIME NULL,
    lat_masuk DECIMAL(10, 7) NULL,
    lng_masuk DECIMAL(10, 7) NULL,
    jarak_masuk_meter DECIMAL(10, 2) NULL,
    status_lokasi_masuk ENUM('Dalam Radius', 'Luar Radius') NULL,
    foto_masuk_path VARCHAR(255) NULL,

    -- Data Absen Pulang (WIB)
    jam_pulang_wib TIME NULL,
    lat_pulang DECIMAL(10, 7) NULL,
    lng_pulang DECIMAL(10, 7) NULL,
    jarak_pulang_meter DECIMAL(10, 2) NULL,
    status_lokasi_pulang ENUM('Dalam Radius', 'Luar Radius') NULL,
    status_pulang ENUM('Belum Pulang', 'Tepat Target', 'Pulang Lebih Awal') NOT NULL DEFAULT 'Belum Pulang',
    foto_pulang_path VARCHAR(255) NULL,

    -- Data Sakit + Surat Dokter & Izin + Bukti Chat Konfirmasi
    keterangan_sakit TEXT NULL,
    foto_surat_sakit_path VARCHAR(255) NULL,
    keterangan_izin TEXT NULL,
    foto_bukti_izin_path VARCHAR(255) NULL,

    -- Review / Catatan Admin
    catatan_admin VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_attendance_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY unique_user_tanggal (user_id, tanggal),
    INDEX idx_attendance_tanggal (tanggal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Data Awal Pengaturan BPKK Bekasi (koordinat tetap dari https://maps.app.goo.gl/HdZ8wtPZ5nqcp9uc9)
INSERT INTO settings (nama_lokasi, lat_pusat, lng_pusat, radius_meter, jam_masuk_batas, jam_pulang_normal, jam_pulang_jumat)
VALUES ('Balai Perluasan Kesempatan Kerja (BPKK) Bekasi', -6.2343699, 106.9907621, 100, '07:30:00', '16:00:00', '16:30:00');