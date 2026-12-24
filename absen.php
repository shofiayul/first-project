<?php
require_once 'config/db.php';

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'magang') {
    header('Location: login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$tanggalHariIni = date('Y-m-d');
$jamSekarangWib = date('H:i:s');

foreach (['uploads', 'uploads/absen', 'uploads/sakit', 'uploads/izin'] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

function hitungJarakMeter($lat1, $lon1, $lat2, $lon2) {
    $earthRadius = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    // Clamp floating-point rounding before sqrt to avoid NAN on antipodal inputs.
    $a = min(1.0, max(0.0, $a));
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return round($earthRadius * $c, 2);
}

function prosesUploadFoto($fileInput, $folderTujuan, $prefix) {
    if (!isset($fileInput) || $fileInput['error'] !== UPLOAD_ERR_OK) {
        return [null, 'Foto wajib diambil atau diunggah sebelum mengirim data.'];
    }
    if ($fileInput['size'] > 6 * 1024 * 1024) {
        return [null, 'Ukuran foto melebihi batas 6 MB. Kompres atau ambil ulang foto dengan ukuran lebih kecil.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($fileInput['tmp_name']);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp'
    ];
    if (!isset($allowed[$mime])) {
        return [null, 'Format foto harus JPG, PNG, atau WEBP.'];
    }

    $baseName = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    $folderClean = rtrim($folderTujuan, '/');

    // Kompresi & resize di sisi server bila ekstensi GD aktif (mis. di shared hosting)
    if (extension_loaded('gd')) {
        $srcImg = null;
        if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
            $srcImg = @imagecreatefromjpeg($fileInput['tmp_name']);
        } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
            $srcImg = @imagecreatefrompng($fileInput['tmp_name']);
        } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $srcImg = @imagecreatefromwebp($fileInput['tmp_name']);
        }

        if ($srcImg) {
            $w = imagesx($srcImg);
            $h = imagesy($srcImg);
            $maxDim = 1280;
            $scale = min(1.0, $maxDim / max($w, $h, 1));
            $newW = max(1, (int)round($w * $scale));
            $newH = max(1, (int)round($h * $scale));

            $dstImg = imagecreatetruecolor($newW, $newH);
            $white = imagecolorallocate($dstImg, 255, 255, 255);
            imagefill($dstImg, 0, 0, $white);
            imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $w, $h);

            $targetPath = $folderClean . '/' . $baseName . '.jpg';
            $saved = @imagejpeg($dstImg, $targetPath, 80);
            imagedestroy($srcImg);
            imagedestroy($dstImg);

            if ($saved) {
                return [$targetPath, null];
            }
        }
    }

    $ext = $allowed[$mime];
    $targetPath = $folderClean . '/' . $baseName . '.' . $ext;

    if (!move_uploaded_file($fileInput['tmp_name'], $targetPath)) {
        return [null, 'Gagal menyimpan file foto ke server. Periksa izin folder uploads lalu coba lagi.'];
    }

    return [$targetPath, null];
}

$stmtSetting = $pdo->query("SELECT * FROM settings ORDER BY id ASC LIMIT 1");
$setting = $stmtSetting->fetch();
if (!$setting) {
    die("Pengaturan lokasi/jam kerja belum tersedia di tabel settings.");
}

$namaLokasiKantor = OFFICE_NAME;
$latPusat = OFFICE_LAT;
$lngPusat = OFFICE_LNG;
$radiusMeter = (int)$setting['radius_meter'];
$jamMasukBatas = $setting['jam_masuk_batas'];
$jamPulangNormal = $setting['jam_pulang_normal'];
$jamPulangJumat = $setting['jam_pulang_jumat'] ?? '16:30:00';
$isJumat = ((int)date('N') === 5);
$jamPulangHariIni = $isJumat ? $jamPulangJumat : $jamPulangNormal;

$pesanSukses = '';
$pesanError = '';
$aksiTerakhir = '';
$jenisPengajuanInput = 'sakit';
$keteranganSakitInput = '';
$latTerakhirInput = '';
$lngTerakhirInput = '';

$tabRaw = $_GET['tab'] ?? ($_POST['tab'] ?? 'absen');
$tab = in_array($tabRaw, ['absen', 'izin', 'riwayat'], true) ? $tabRaw : 'absen';

$stmtUser = $pdo->prepare("SELECT id, nama, role, asal_kampus, penempatan, status_aktif FROM users WHERE id = :id LIMIT 1");
$stmtUser->execute([':id' => $userId]);
$profil = $stmtUser->fetch();

if (!$profil || $profil['role'] !== 'magang' || (int)$profil['status_aktif'] !== 1) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?status=nonaktif');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';
    $aksiTerakhir = $aksi;

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $pesanError = 'Sesi formulir tidak valid atau sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } else {
    $uploadedTempPath = null;
    try {
        if ($aksi === 'ganti_password') {
            $tab = 'absen';
            $passLama = $_POST['password_lama'] ?? '';
            $passBaru = $_POST['password_baru'] ?? '';
            $passKonf = $_POST['password_konfirmasi'] ?? '';

            $stmtPw = $pdo->prepare("SELECT password_hash FROM users WHERE id = :id LIMIT 1");
            $stmtPw->execute([':id' => $userId]);
            $rowPw = $stmtPw->fetch();

            if (!$rowPw || !password_verify($passLama, $rowPw['password_hash'])) {
                $pesanError = 'Password saat ini tidak sesuai. Periksa kembali lalu ulangi.';
            } elseif (strlen($passBaru) < 6) {
                $pesanError = 'Password baru minimal 6 karakter.';
            } elseif ($passBaru !== $passKonf) {
                $pesanError = 'Konfirmasi password baru tidak sama dengan password baru.';
            } else {
                $hashBaru = password_hash($passBaru, PASSWORD_DEFAULT);
                $updPw = $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :id");
                $updPw->execute([':hash' => $hashBaru, ':id' => $userId]);
                $pesanSukses = 'Password akun berhasil diperbarui.';
            }
        } elseif ($aksi === 'sakit' || $aksi === 'izin' || $aksi === 'ketidakhadiran') {
            $tab = 'izin';
            $jenisPengajuan = ($_POST['jenis_pengajuan'] ?? ($aksi === 'izin' ? 'izin' : 'sakit')) === 'izin' ? 'izin' : 'sakit';
            $jenisPengajuanInput = $jenisPengajuan;
            $keterangan = mb_substr(trim((string)($_POST['keterangan_sakit'] ?? '')), 0, 1000, 'UTF-8');
            $keteranganSakitInput = $keterangan;

            $stmtCek = $pdo->prepare("SELECT id FROM attendance WHERE user_id = :uid AND tanggal = :tgl LIMIT 1");
            $stmtCek->execute([':uid' => $userId, ':tgl' => $tanggalHariIni]);
            if ($stmtCek->fetch()) {
                $pesanError = 'Data kehadiran untuk hari ini (' . $tanggalHariIni . ') sudah tercatat.';
            } elseif ($keterangan === '') {
                $pesanError = $jenisPengajuan === 'izin'
                    ? 'Alasan atau keterangan izin wajib diisi sebelum mengirim pengajuan.'
                    : 'Keterangan sakit wajib diisi sebelum mengirim pengajuan.';
            } else {
                if ($jenisPengajuan === 'izin') {
                    [$fotoBukti, $errFoto] = prosesUploadFoto($_FILES['foto_surat'] ?? null, 'uploads/izin', 'izin_' . $userId);
                    if ($errFoto) {
                        $pesanError = $errFoto;
                    } else {
                        $uploadedTempPath = $fotoBukti;
                        $insIzin = $pdo->prepare("
                            INSERT INTO attendance (user_id, tanggal, jenis_kehadiran, keterangan_izin, foto_bukti_izin_path)
                            VALUES (:uid, :tgl, 'izin', :ket, :foto)
                        ");
                        $insIzin->execute([
                            ':uid'  => $userId,
                            ':tgl'  => $tanggalHariIni,
                            ':ket'  => $keterangan,
                            ':foto' => $fotoBukti
                        ]);
                        $uploadedTempPath = null;
                        $keteranganSakitInput = '';
                        $jenisPengajuanInput = 'sakit';
                        $pesanSukses = 'Pengajuan izin beserta bukti foto chat konfirmasi ke admin berhasil disimpan.';
                    }
                } else {
                    [$fotoSurat, $errFoto] = prosesUploadFoto($_FILES['foto_surat'] ?? null, 'uploads/sakit', 'sakit_' . $userId);
                    if ($errFoto) {
                        $pesanError = $errFoto;
                    } else {
                        $uploadedTempPath = $fotoSurat;
                        $insSakit = $pdo->prepare("
                            INSERT INTO attendance (user_id, tanggal, jenis_kehadiran, keterangan_sakit, foto_surat_sakit_path)
                            VALUES (:uid, :tgl, 'sakit', :ket, :foto)
                        ");
                        $insSakit->execute([
                            ':uid'  => $userId,
                            ':tgl'  => $tanggalHariIni,
                            ':ket'  => $keterangan,
                            ':foto' => $fotoSurat
                        ]);
                        $uploadedTempPath = null;
                        $keteranganSakitInput = '';
                        $pesanSukses = 'Pengajuan sakit beserta foto surat dokter berhasil disimpan.';
                    }
                }
            }
        } elseif ($aksi === 'absen_masuk' || $aksi === 'absen_pulang') {
            $tab = 'absen';
            $latInput = filter_input(INPUT_POST, 'latitude', FILTER_VALIDATE_FLOAT);
            $lngInput = filter_input(INPUT_POST, 'longitude', FILTER_VALIDATE_FLOAT);
            $waktuServer = date('H:i:s');
            $koordinatValid = (
                $latInput !== false && $latInput !== null &&
                $lngInput !== false && $lngInput !== null &&
                is_finite((float)$latInput) && is_finite((float)$lngInput) &&
                $latInput >= -90 && $latInput <= 90 &&
                $lngInput >= -180 && $lngInput <= 180
            );
            if ($koordinatValid) {
                $latTerakhirInput = number_format((float)$latInput, 7, '.', '');
                $lngTerakhirInput = number_format((float)$lngInput, 7, '.', '');
            }

            if (!$koordinatValid) {
                $pesanError = 'Koordinat lokasi belum terbaca atau tidak valid. Aktifkan izin lokasi di browser, klik Perbarui Lokasi, lalu coba lagi.';
            } else {
                $jarakMeter = hitungJarakMeter($latInput, $lngInput, $latPusat, $lngPusat);
                $statusLokasi = ($jarakMeter <= $radiusMeter) ? 'Dalam Radius' : 'Luar Radius';

                $stmtToday = $pdo->prepare("SELECT * FROM attendance WHERE user_id = :uid AND tanggal = :tgl LIMIT 1");
                $stmtToday->execute([':uid' => $userId, ':tgl' => $tanggalHariIni]);
                $absenHariIni = $stmtToday->fetch();

                if ($aksi === 'absen_masuk') {
                    if ($absenHariIni) {
                        if ($absenHariIni['jenis_kehadiran'] === 'sakit') {
                            $pesanError = 'Anda sudah mengajukan izin sakit hari ini (' . $tanggalHariIni . '), sehingga tidak dapat melakukan Absen Masuk.';
                        } elseif ($absenHariIni['jenis_kehadiran'] === 'izin') {
                            $pesanError = 'Status izin Anda hari ini (' . $tanggalHariIni . ') sudah dicatat, sehingga tidak perlu melakukan Absen Masuk.';
                        } elseif (!empty($absenHariIni['jam_pulang_wib'])) {
                            $pesanError = 'Anda sudah menyelesaikan Absen Masuk dan Absen Pulang hari ini (' . $tanggalHariIni . '). Absen Masuk baru dapat digunakan kembali besok.';
                        } else {
                            $pesanError = 'Anda sudah melakukan Absen Masuk hari ini pada pukul ' . ($absenHariIni['jam_masuk_wib'] ?: '-') . ' WIB.';
                        }
                    } else {
                        [$fotoMasuk, $errFoto] = prosesUploadFoto($_FILES['foto_absen'] ?? null, 'uploads/absen', 'masuk_' . $userId);
                        if ($errFoto) {
                            $pesanError = $errFoto;
                        } else {
                            $uploadedTempPath = $fotoMasuk;
                            $tsAktual = strtotime($tanggalHariIni . ' ' . $waktuServer);
                            $tsBatas = strtotime($tanggalHariIni . ' ' . $jamMasukBatas);
                            $tsPulangNormal = strtotime($tanggalHariIni . ' ' . $jamPulangHariIni);

                            if ($tsAktual > $tsBatas) {
                                $menitTelat = (int)ceil(($tsAktual - $tsBatas) / 60);
                                $targetPulang = date('H:i:s', $tsPulangNormal + ($menitTelat * 60));
                            } else {
                                $menitTelat = 0;
                                $targetPulang = date('H:i:s', $tsPulangNormal);
                            }

                            $insMasuk = $pdo->prepare("
                                INSERT INTO attendance (
                                    user_id, tanggal, jenis_kehadiran,
                                    jam_masuk_wib, menit_telat, target_jam_pulang_wib,
                                    lat_masuk, lng_masuk, jarak_masuk_meter, status_lokasi_masuk,
                                    foto_masuk_path, status_pulang
                                ) VALUES (
                                    :uid, :tgl, 'hadir',
                                    :jam_masuk, :menit_telat, :target_pulang,
                                    :lat, :lng, :jarak, :status_lok,
                                    :foto, 'Belum Pulang'
                                )
                            ");
                            $insMasuk->execute([
                                ':uid'           => $userId,
                                ':tgl'           => $tanggalHariIni,
                                ':jam_masuk'     => $waktuServer,
                                ':menit_telat'   => $menitTelat,
                                ':target_pulang' => $targetPulang,
                                ':lat'           => $latInput,
                                ':lng'           => $lngInput,
                                ':jarak'         => $jarakMeter,
                                ':status_lok'    => $statusLokasi,
                                ':foto'          => $fotoMasuk
                            ]);
                            $uploadedTempPath = null;

                            $pesanSukses = "Absen masuk tercatat pukul {$waktuServer} WIB ({$statusLokasi}, jarak {$jarakMeter} m). " .
                                           ($menitTelat > 0
                                               ? "Terlambat {$menitTelat} menit, sehingga target jam pulang menjadi {$targetPulang} WIB."
                                               : "Tepat waktu, target jam pulang {$targetPulang} WIB.");
                        }
                    }
                } elseif ($aksi === 'absen_pulang') {
                    if (!$absenHariIni || $absenHariIni['jenis_kehadiran'] !== 'hadir') {
                        $pesanError = 'Anda belum melakukan Absen Masuk hari ini.';
                    } elseif (!empty($absenHariIni['jam_pulang_wib'])) {
                        $pesanError = 'Absen Pulang hari ini sudah tercatat pada pukul ' . $absenHariIni['jam_pulang_wib'] . ' WIB.';
                    } else {
                        [$fotoPulang, $errFoto] = prosesUploadFoto($_FILES['foto_absen'] ?? null, 'uploads/absen', 'pulang_' . $userId);
                        if ($errFoto) {
                            $pesanError = $errFoto;
                        } else {
                            $uploadedTempPath = $fotoPulang;
                            $targetPulang = $absenHariIni['target_jam_pulang_wib'] ?: $jamPulangHariIni;
                            $tsPulangAktual = strtotime($tanggalHariIni . ' ' . $waktuServer);
                            $tsTargetPulang = strtotime($tanggalHariIni . ' ' . $targetPulang);

                            $statusPulang = ($tsPulangAktual >= $tsTargetPulang) ? 'Tepat Target' : 'Pulang Lebih Awal';
                            $menitTelatMasuk = (int)($absenHariIni['menit_telat'] ?? 0);
                            $catatanPulangOtomatis = $absenHariIni['catatan_admin'] ?? null;

                            if ($statusPulang === 'Pulang Lebih Awal') {
                                $menitLebihAwal = max(1, (int)ceil(($tsTargetPulang - $tsPulangAktual) / 60));
                                $targetSingkat = substr($targetPulang, 0, 5);
                                if ($menitTelatMasuk > 0) {
                                    $catatanPulangOtomatis = "Pulang duluan (telat {$menitTelatMasuk} mnt, kurang {$menitLebihAwal} mnt dari target {$targetSingkat} WIB)";
                                } else {
                                    $catatanPulangOtomatis = "Pulang duluan (kurang {$menitLebihAwal} mnt dari jam pulang {$targetSingkat} WIB)";
                                }
                            }

                            // Atomic guard: hanya update jika belum pernah absen pulang (anti race condition)
                            $updPulang = $pdo->prepare("
                                UPDATE attendance SET
                                    jam_pulang_wib = :jam_pulang,
                                    lat_pulang = :lat,
                                    lng_pulang = :lng,
                                    jarak_pulang_meter = :jarak,
                                    status_lokasi_pulang = :status_lok,
                                    status_pulang = :status_pulang,
                                    foto_pulang_path = :foto,
                                    catatan_admin = :catatan_admin
                                WHERE id = :id
                                  AND jenis_kehadiran = 'hadir'
                                  AND jam_pulang_wib IS NULL
                            ");
                            $updPulang->execute([
                                ':jam_pulang'    => $waktuServer,
                                ':lat'           => $latInput,
                                ':lng'           => $lngInput,
                                ':jarak'         => $jarakMeter,
                                ':status_lok'    => $statusLokasi,
                                ':status_pulang' => $statusPulang,
                                ':foto'          => $fotoPulang,
                                ':catatan_admin' => $catatanPulangOtomatis,
                                ':id'            => $absenHariIni['id']
                            ]);

                            if ($updPulang->rowCount() === 0) {
                                @unlink(__DIR__ . '/' . $fotoPulang);
                                $uploadedTempPath = null;
                                $pesanError = 'Absen Pulang hari ini sudah tercatat sebelumnya.';
                            } else {
                                $uploadedTempPath = null;
                                if ($statusPulang === 'Pulang Lebih Awal' && $menitTelatMasuk > 0) {
                                    $pesanSukses = "Absen pulang tercatat pukul {$waktuServer} WIB ({$statusLokasi}, jarak {$jarakMeter} m). Status: Pulang Lebih Awal (target kompensasi {$targetPulang} WIB) dan telah diberi catatan pulang duluan pada data admin.";
                                } else {
                                    $pesanSukses = "Absen pulang tercatat pukul {$waktuServer} WIB ({$statusLokasi}, jarak {$jarakMeter} m). Status pulang: {$statusPulang} (target {$targetPulang} WIB).";
                                }
                            }
                        }
                    }
                }
            }
        }
    } catch (PDOException $e) {
        if ($uploadedTempPath !== null && is_file(__DIR__ . '/' . $uploadedTempPath)) {
            @unlink(__DIR__ . '/' . $uploadedTempPath);
        }
        if ((string)$e->getCode() === '23000') {
            $pesanError = 'Data kehadiran untuk hari ini (' . $tanggalHariIni . ') sudah tercatat sebelumnya.';
        } else {
            $pesanError = 'Terjadi kendala saat menyimpan data ke database. Coba ulangi atau hubungi pengelola jika berlanjut.';
        }
    }
    }
}

$stmtHariIni = $pdo->prepare("SELECT * FROM attendance WHERE user_id = :uid AND tanggal = :tgl LIMIT 1");
$stmtHariIni->execute([':uid' => $userId, ':tgl' => $tanggalHariIni]);
$todayRecord = $stmtHariIni->fetch();

$stmtRiwayat = $pdo->prepare("SELECT * FROM attendance WHERE user_id = :uid ORDER BY tanggal DESC LIMIT 14");
$stmtRiwayat->execute([':uid' => $userId]);
$riwayat = $stmtRiwayat->fetchAll();

$bisaAbsenMasuk = !$todayRecord;
$bisaAbsenPulang = $todayRecord && $todayRecord['jenis_kehadiran'] === 'hadir' && empty($todayRecord['jam_pulang_wib']);
$bisaAjukanSakit = !$todayRecord;
$absenSelesaiHariIni = $todayRecord && (
    $todayRecord['jenis_kehadiran'] === 'sakit' ||
    $todayRecord['jenis_kehadiran'] === 'izin' ||
    !empty($todayRecord['jam_pulang_wib'])
);

function badgeClassStatusPulang($status) {
    if ($status === 'Tepat Target') {
        return 'success';
    }
    if ($status === 'Pulang Lebih Awal') {
        return 'warn';
    }
    return 'neutral';
}

function badgeClassLokasi($statusLokasi) {
    if ($statusLokasi === 'Dalam Radius') {
        return 'success';
    }
    if ($statusLokasi === 'Luar Radius') {
        return 'danger';
    }
    return 'neutral';
}

function formatDurasiTelatRingkas(int $menit): string {
    if ($menit <= 0) {
        return 'Tepat waktu';
    }
    if ($menit < 60) {
        return 'Telat ' . $menit . ' mnt';
    }
    $jam = intdiv($menit, 60);
    $sisa = $menit % 60;
    return $sisa > 0 ? "Telat {$jam} jam {$sisa} mnt" : "Telat {$jam} jam";
}

function formatJarakRingkas($meter): string {
    $val = (float)$meter;
    if ($val >= 1000) {
        return number_format($val / 1000, 1, '.', '') . ' km';
    }
    return (string)round($val) . ' m';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Absensi Magang | BPKK Bekasi</title>
    <link rel="stylesheet" href="assets/css/app.css?v=8">
</head>
<body>
    <a href="#main-content" class="skip-link">Langsung ke konten utama</a>

    <header class="topbar">
        <div class="topbar-inner">
            <div class="brand-lockup">
                <img
                    src="assets/img/logo-kemnaker.png"
                    alt="Logo Kemnaker"
                    width="66"
                    height="44"
                    fetchpriority="high"
                >
                <div class="brand-meta">
                    <h1>Absensi Magang Arsip BPKK Bekasi</h1>
                    <p><?= htmlspecialchars($namaLokasiKantor) ?> · Radius <?= (int)$radiusMeter ?> m</p>
                </div>
            </div>

            <div class="topbar-actions">
                <div class="clock-readout">
                    <span class="clock-label">Waktu Server WIB</span>
                    <span class="clock-value tabular" id="jamWibLive"><?= htmlspecialchars($tanggalHariIni . ' ' . $jamSekarangWib) ?> WIB</span>
                </div>
                <a href="logout.php" class="btn btn-danger-ghost">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                        <polyline points="16 17 21 12 16 7"/>
                        <line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                    <span>Keluar</span>
                </a>
            </div>
        </div>
    </header>

    <main id="main-content" class="app-main">
        <?php if ($pesanSukses !== ''): ?>
            <div class="alert alert-success" role="status">
                <span><?= htmlspecialchars($pesanSukses) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($pesanError !== ''): ?>
            <div class="alert alert-error" role="alert">
                <span><?= htmlspecialchars($pesanError) ?></span>
            </div>
        <?php endif; ?>

        <section class="today-band" aria-labelledby="today-heading">
            <div class="today-head">
                <div>
                    <h2 id="today-heading">Halo, <?= htmlspecialchars($profil['nama']) ?></h2>
                    <p class="today-meta">
                        <?= htmlspecialchars($profil['asal_kampus'] ?: 'Asal kampus belum diisi') ?> · <?= htmlspecialchars($profil['penempatan']) ?>
                    </p>
                </div>
                <div class="schedule-pill-group tabular">
                    <span class="schedule-item">Batas Masuk: <strong><?= htmlspecialchars(substr($jamMasukBatas, 0, 5)) ?> WIB</strong></span>
                    <span class="schedule-item">
                        <?= $isJumat ? 'Pulang Jumat:' : 'Pulang Normal:' ?>
                        <strong><?= htmlspecialchars(substr($jamPulangHariIni, 0, 5)) ?> WIB</strong>
                    </span>
                </div>
            </div>

            <?php if (!$todayRecord): ?>
                <div class="empty-today">
                    <span>Belum ada catatan kehadiran untuk <strong><?= htmlspecialchars($tanggalHariIni) ?></strong>. Silakan ambil foto dan kirim Absen Masuk, atau ajukan sakit/izin jika berhalangan.</span>
                    <span class="status-tag neutral">Belum Absen</span>
                </div>
            <?php elseif ($todayRecord['jenis_kehadiran'] === 'sakit'): ?>
                <div class="empty-today">
                    <span>Pengajuan sakit hari ini (<?= htmlspecialchars($tanggalHariIni) ?>) telah tercatat: <?= htmlspecialchars($todayRecord['keterangan_sakit']) ?></span>
                    <span class="status-tag warn">Sakit</span>
                </div>
            <?php elseif ($todayRecord['jenis_kehadiran'] === 'izin'): ?>
                <div class="empty-today">
                    <span>
                        <?php if (!empty($todayRecord['foto_bukti_izin_path'])): ?>
                            Pengajuan izin hari ini (<?= htmlspecialchars($tanggalHariIni) ?>) telah tercatat: <?= htmlspecialchars($todayRecord['keterangan_izin'] ?: ($todayRecord['catatan_admin'] ?: 'Dengan bukti chat konfirmasi')) ?>
                        <?php else: ?>
                            Status izin hari ini (<?= htmlspecialchars($tanggalHariIni) ?>) telah dicatat oleh admin<?= !empty($todayRecord['catatan_admin']) ? ': ' . htmlspecialchars($todayRecord['catatan_admin']) : '.' ?>
                        <?php endif; ?>
                    </span>
                    <span class="status-tag info">Izin</span>
                </div>
            <?php else: ?>
                <div class="summary-grid tabular">
                    <div class="summary-cell">
                        <span class="cell-label">Jam Masuk</span>
                        <span class="cell-value"><?= htmlspecialchars($todayRecord['jam_masuk_wib'] ?: '-') ?> WIB</span>
                        <span class="cell-sub">
                            <?= htmlspecialchars(formatDurasiTelatRingkas((int)$todayRecord['menit_telat'])) ?>
                        </span>
                    </div>
                    <div class="summary-cell">
                        <span class="cell-label">Target Jam Pulang</span>
                        <span class="cell-value"><?= htmlspecialchars($todayRecord['target_jam_pulang_wib'] ?: '-') ?> WIB</span>
                        <span class="cell-sub">Menyesuaikan keterlambatan</span>
                    </div>
                    <div class="summary-cell">
                        <span class="cell-label">Jam Pulang</span>
                        <span class="cell-value"><?= htmlspecialchars($todayRecord['jam_pulang_wib'] ? $todayRecord['jam_pulang_wib'] . ' WIB' : 'Belum Pulang') ?></span>
                        <span class="cell-sub">
                            <span class="status-tag <?= badgeClassStatusPulang($todayRecord['status_pulang']) ?>">
                                <?= htmlspecialchars($todayRecord['status_pulang']) ?>
                            </span>
                        </span>
                    </div>
                    <div class="summary-cell">
                        <span class="cell-label">Lokasi Masuk</span>
                        <span class="cell-value">
                            <span class="status-tag <?= badgeClassLokasi($todayRecord['status_lokasi_masuk']) ?>">
                                <?= htmlspecialchars($todayRecord['status_lokasi_masuk'] ?: '-') ?>
                            </span>
                        </span>
                        <span class="cell-sub">
                            <?= $todayRecord['jarak_masuk_meter'] !== null ? 'Jarak ' . htmlspecialchars(formatJarakRingkas($todayRecord['jarak_masuk_meter'])) : 'Koordinat tercatat' ?>
                        </span>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <nav class="intern-tab-bar" aria-label="Menu absensi peserta">
            <a
                href="absen.php?tab=absen"
                class="nav-tab <?= $tab === 'absen' ? 'is-active' : '' ?>"
                <?= $tab === 'absen' ? 'aria-current="page"' : '' ?>
            >
                <span>Absen</span>
            </a>
            <a
                href="absen.php?tab=izin"
                class="nav-tab <?= $tab === 'izin' ? 'is-active' : '' ?>"
                <?= $tab === 'izin' ? 'aria-current="page"' : '' ?>
            >
                <span>Izin / Sakit</span>
            </a>
            <a
                href="absen.php?tab=riwayat"
                class="nav-tab <?= $tab === 'riwayat' ? 'is-active' : '' ?>"
                <?= $tab === 'riwayat' ? 'aria-current="page"' : '' ?>
            >
                <span>Riwayat 14 Hari</span>
                <span class="nav-count tabular"><?= count($riwayat) ?></span>
            </a>
        </nav>

        <?php if ($tab === 'absen'): ?>
            <section class="panel panel-primary section-block" aria-labelledby="absen-heading">
                <div class="panel-header">
                    <h2 id="absen-heading">Absen Masuk dan Pulang</h2>
                    <p>Ambil foto langsung dari kamera; lokasi jaringan diperbarui otomatis secara real-time saat foto diambil.</p>
                </div>

                <form method="POST" action="absen.php?tab=absen" enctype="multipart/form-data" id="formAbsen">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="tab" value="absen">
                    <input type="hidden" name="aksi" id="aksiAbsenHidden" value="">
                    <input type="hidden" name="latitude" id="latitude" value="<?= htmlspecialchars($latTerakhirInput) ?>">
                    <input type="hidden" name="longitude" id="longitude" value="<?= htmlspecialchars($lngTerakhirInput) ?>">

                    <?php if ($absenSelesaiHariIni): ?>
                        <div class="alert alert-success" role="status">
                            <span>
                                <?php if ($todayRecord['jenis_kehadiran'] === 'sakit'): ?>
                                    Pengajuan sakit hari ini (<?= htmlspecialchars($tanggalHariIni) ?>) sudah tercatat. Fitur Absen Masuk dan Absen Pulang dikunci hingga besok.
                                <?php elseif ($todayRecord['jenis_kehadiran'] === 'izin'): ?>
                                    Status izin hari ini (<?= htmlspecialchars($tanggalHariIni) ?>) telah dicatat oleh admin. Fitur Absen Masuk dan Absen Pulang dikunci hingga besok.
                                <?php else: ?>
                                    Absensi hari ini sudah selesai (Masuk <?= htmlspecialchars(substr($todayRecord['jam_masuk_wib'] ?: '-', 0, 5)) ?> WIB, Pulang <?= htmlspecialchars(substr($todayRecord['jam_pulang_wib'] ?: '-', 0, 5)) ?> WIB). Tombol Absen Masuk dan Absen Pulang dikunci hingga besok.
                                <?php endif; ?>
                            </span>
                        </div>
                    <?php endif; ?>

                    <div class="utility-well">
                        <div class="well-head">
                            <span class="well-title">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                                    <circle cx="12" cy="10" r="3"/>
                                </svg>
                                <span>1. Lokasi Real-Time (Otomatis dari Jaringan)</span>
                            </span>
                            <button type="button" class="btn btn-secondary" id="btnSegarkanLokasi" <?= $absenSelesaiHariIni ? 'disabled' : '' ?>>Perbarui Lokasi</button>
                        </div>
                        <div class="gps-readout tabular" id="gpsStatus" aria-live="polite">
                            <?= $absenSelesaiHariIni ? 'Absensi hari ini sudah selesai. Pembacaan lokasi tidak diperlukan lagi hari ini.' : 'Mendeteksi lokasi jaringan secara real-time...' ?>
                        </div>
                    </div>

                    <div class="utility-well">
                        <div class="well-head">
                            <span class="well-title">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                                    <circle cx="12" cy="13" r="4"/>
                                </svg>
                                <span>2. Foto Kamera Langsung</span>
                            </span>
                        </div>

                        <div class="camera-stage" id="cameraStage">
                            <video id="videoKamera" autoplay playsinline muted style="display:none; transform:scaleX(-1); -webkit-transform:scaleX(-1);"></video>
                            <img id="prevAbsen" alt="Pratinjau hasil foto absensi" style="display:none;">
                        </div>
                        <canvas id="canvasFoto" style="display:none;"></canvas>

                        <div id="statusKamera" class="camera-status" aria-live="polite">
                            <?= $absenSelesaiHariIni ? 'Kamera dikunci karena catatan kehadiran hari ini sudah lengkap.' : 'Klik "Nyalakan Kamera" untuk mengambil foto kehadiran.' ?>
                        </div>

                        <div class="action-row">
                            <button type="button" class="btn btn-secondary" id="btnNyalakanKamera" <?= $absenSelesaiHariIni ? 'disabled' : '' ?>>
                                Nyalakan Kamera
                            </button>
                            <button type="button" class="btn btn-primary" id="btnJepret" style="display:none;">
                                Ambil Foto
                            </button>
                            <button type="button" class="btn btn-secondary" id="btnUlangFoto" style="display:none;">
                                Foto Ulang
                            </button>
                        </div>

                        <input type="file" name="foto_absen" id="foto_absen" accept="image/jpeg" style="display:none;">
                    </div>

                    <div class="submit-bar">
                        <button
                            type="submit"
                            name="aksi"
                            value="absen_masuk"
                            class="btn <?= $bisaAbsenMasuk ? 'btn-primary' : 'btn-secondary' ?>"
                            id="btnSubmitMasuk"
                            <?= $bisaAbsenMasuk ? '' : 'disabled' ?>
                        >
                            <?php if ($todayRecord && $todayRecord['jenis_kehadiran'] === 'sakit'): ?>
                                Absen Masuk Dikunci (Sakit)
                            <?php elseif ($todayRecord && $todayRecord['jenis_kehadiran'] === 'izin'): ?>
                                Absen Masuk Dikunci (Izin)
                            <?php elseif ($todayRecord): ?>
                                Sudah Absen Masuk
                            <?php else: ?>
                                Kirim Absen Masuk
                            <?php endif; ?>
                        </button>
                        <button
                            type="submit"
                            name="aksi"
                            value="absen_pulang"
                            class="btn <?= $bisaAbsenPulang ? 'btn-primary' : 'btn-secondary' ?>"
                            id="btnSubmitPulang"
                            <?= $bisaAbsenPulang ? '' : 'disabled' ?>
                        >
                            <?php if ($todayRecord && !empty($todayRecord['jam_pulang_wib'])): ?>
                                Sudah Absen Pulang
                            <?php elseif ($todayRecord && $todayRecord['jenis_kehadiran'] === 'sakit'): ?>
                                Absen Pulang Dikunci (Sakit)
                            <?php elseif ($todayRecord && $todayRecord['jenis_kehadiran'] === 'izin'): ?>
                                Absen Pulang Dikunci (Izin)
                            <?php else: ?>
                                Kirim Absen Pulang
                            <?php endif; ?>
                        </button>
                    </div>

                    <?php if ($bisaAbsenPulang): ?>
                        <?php if ((int)$todayRecord['menit_telat'] > 0): ?>
                            <p class="field-hint">Absen pulang terbuka untuk dikirim kapan saja. Karena Anda terlambat masuk, target pulang kompensasi pukul <?= htmlspecialchars(substr($todayRecord['target_jam_pulang_wib'] ?: $jamPulangHariIni, 0, 5)) ?> WIB; bila absen pulang lebih awal (mis. pukul <?= htmlspecialchars(substr($jamPulangHariIni, 0, 5)) ?> WIB), data akan otomatis ditandai Pulang Lebih Awal di rekap admin.</p>
                        <?php else: ?>
                            <p class="field-hint">Absen masuk sudah tercatat. Gunakan tombol Kirim Absen Pulang saat menyelesaikan jam magang (target pukul <?= htmlspecialchars(substr($todayRecord['target_jam_pulang_wib'] ?: $jamPulangHariIni, 0, 5)) ?> WIB).</p>
                        <?php endif; ?>
                    <?php endif; ?>
                </form>
            </section>

            <details class="disclosure-panel" <?= $aksiTerakhir === 'ganti_password' ? 'open' : '' ?>>
                <summary>
                    <span>Ubah Password Akun</span>
                    <span class="summary-sub">Klik untuk membuka atau menutup form</span>
                </summary>
                <div class="disclosure-body">
                    <form method="POST" action="absen.php?tab=absen" id="formPassword">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="tab" value="absen">
                        <input type="hidden" name="aksi" value="ganti_password">
                        <div class="password-grid">
                            <div class="field">
                                <label for="password_lama">Password Saat Ini</label>
                                <input type="password" name="password_lama" id="password_lama" required autocomplete="current-password">
                            </div>
                            <div class="field">
                                <label for="password_baru">Password Baru (min. 6 karakter)</label>
                                <input type="password" name="password_baru" id="password_baru" required minlength="6" autocomplete="new-password">
                            </div>
                            <div class="field">
                                <label for="password_konfirmasi">Konfirmasi Password Baru</label>
                                <input type="password" name="password_konfirmasi" id="password_konfirmasi" required minlength="6" autocomplete="new-password">
                            </div>
                        </div>
                        <button type="submit" class="btn btn-secondary">Simpan Password Baru</button>
                    </form>
                </div>
            </details>

        <?php elseif ($tab === 'izin'): ?>
            <section class="panel panel-primary section-block" aria-labelledby="sakit-heading">
                <div class="panel-header">
                    <h2 id="sakit-heading">Pengajuan Ketidakhadiran</h2>
                    <p>Pilih jenis pengajuan untuk izin sakit (surat dokter) atau izin acara/keperluan lain (bukti foto chat konfirmasi ke admin perekap absen).</p>
                </div>

                <form method="POST" action="absen.php?tab=izin" enctype="multipart/form-data" id="formSakit">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="tab" value="izin">
                    <input type="hidden" name="aksi" value="ketidakhadiran">

                    <div class="mode-choice-group" role="radiogroup" aria-label="Jenis pengajuan ketidakhadiran">
                        <label class="mode-choice-item">
                            <input
                                type="radio"
                                name="jenis_pengajuan"
                                value="sakit"
                                <?= $jenisPengajuanInput !== 'izin' ? 'checked' : '' ?>
                                <?= $bisaAjukanSakit ? '' : 'disabled' ?>
                            >
                            <span>Izin Sakit</span>
                        </label>
                        <label class="mode-choice-item">
                            <input
                                type="radio"
                                name="jenis_pengajuan"
                                value="izin"
                                <?= $jenisPengajuanInput === 'izin' ? 'checked' : '' ?>
                                <?= $bisaAjukanSakit ? '' : 'disabled' ?>
                            >
                            <span>Izin Acara / Lainnya</span>
                        </label>
                    </div>

                    <div class="field">
                        <label for="keterangan_sakit" id="labelKeteranganTidakHadir">
                            <?= $jenisPengajuanInput === 'izin' ? 'Alasan / Keterangan Izin' : 'Keterangan Sakit' ?>
                        </label>
                        <textarea
                            name="keterangan_sakit"
                            id="keterangan_sakit"
                            rows="3"
                            placeholder="<?= $jenisPengajuanInput === 'izin' ? 'Contoh: Menghadiri acara keluarga / keperluan bimbingan kampus' : 'Contoh: Demam dan pemeriksaan dokter di klinik' ?>"
                            <?= $bisaAjukanSakit ? '' : 'disabled' ?>
                        ><?= htmlspecialchars($keteranganSakitInput) ?></textarea>
                    </div>

                    <div class="field">
                        <label for="foto_surat" id="labelFotoTidakHadir">
                            <?= $jenisPengajuanInput === 'izin' ? 'Bukti Foto Chat Konfirmasi ke Admin Perekap Absen' : 'Foto Surat Keterangan Dokter' ?>
                        </label>
                        <input
                            type="file"
                            name="foto_surat"
                            id="foto_surat"
                            accept="image/jpeg,image/png,image/webp"
                            <?= $bisaAjukanSakit ? '' : 'disabled' ?>
                        >
                        <p class="field-hint" id="hintFotoTidakHadir">
                            <?= $jenisPengajuanInput === 'izin'
                                ? 'Unggah tangkapan layar (screenshot) atau foto chat konfirmasi izin ke admin perekap absen (JPG, PNG, WEBP, maks 6 MB).'
                                : 'Format JPG, PNG, atau WEBP dengan ukuran maksimal 6 MB.' ?>
                        </p>
                        <img id="prevSurat" class="preview-surat" alt="Pratinjau foto bukti pengajuan ketidakhadiran">
                    </div>

                    <button
                        type="submit"
                        class="btn btn-secondary btn-block"
                        id="btnSubmitSakit"
                        <?= $bisaAjukanSakit ? '' : 'disabled' ?>
                    >
                        <?= $jenisPengajuanInput === 'izin' ? 'Kirim Pengajuan Izin' : 'Kirim Pengajuan Sakit' ?>
                    </button>

                    <?php if (!$bisaAjukanSakit): ?>
                        <p class="field-hint">Pengajuan ketidakhadiran tidak tersedia karena kehadiran hari ini sudah tercatat.</p>
                    <?php endif; ?>
                </form>
            </section>

        <?php elseif ($tab === 'riwayat'): ?>
            <section class="panel panel-primary section-block" aria-labelledby="riwayat-heading">
            <div class="panel-header">
                <h2 id="riwayat-heading">Riwayat Kehadiran (14 Hari Terakhir)</h2>
                <p>Catatan jam masuk, keterlambatan, target pulang, dan keterangan kehadiran Anda.</p>
            </div>

            <div class="table-wrap">
                <table class="data-table tabular">
                    <thead>
                        <tr>
                            <th scope="col">Tanggal</th>
                            <th scope="col">Jenis</th>
                            <th scope="col">Masuk (WIB)</th>
                            <th scope="col">Telat</th>
                            <th scope="col">Target Pulang</th>
                            <th scope="col">Pulang (WIB)</th>
                            <th scope="col">Status Pulang</th>
                            <th scope="col">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$riwayat): ?>
                        <tr>
                            <td colspan="8" class="empty-table">Belum ada riwayat kehadiran yang tercatat.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($riwayat as $r): ?>
                            <tr>
                                <td data-label="Tanggal"><strong><?= htmlspecialchars($r['tanggal']) ?></strong></td>
                                <td data-label="Jenis">
                                    <?php
                                        $rTagClass = 'success';
                                        if ($r['jenis_kehadiran'] === 'sakit') {
                                            $rTagClass = 'warn';
                                        } elseif ($r['jenis_kehadiran'] === 'izin') {
                                            $rTagClass = 'info';
                                        }
                                    ?>
                                    <span class="status-tag <?= $rTagClass ?>">
                                        <?= htmlspecialchars(ucfirst($r['jenis_kehadiran'])) ?>
                                    </span>
                                </td>
                                <td data-label="Masuk (WIB)"><?= htmlspecialchars($r['jam_masuk_wib'] ?: '-') ?></td>
                                <td data-label="Telat">
                                    <?= $r['jenis_kehadiran'] === 'hadir' ? htmlspecialchars(formatDurasiTelatRingkas((int)$r['menit_telat'])) : '-' ?>
                                </td>
                                <td data-label="Target Pulang"><?= htmlspecialchars($r['target_jam_pulang_wib'] ?: '-') ?></td>
                                <td data-label="Pulang (WIB)"><?= htmlspecialchars($r['jam_pulang_wib'] ?: '-') ?></td>
                                <td data-label="Status Pulang">
                                    <?php if ($r['jenis_kehadiran'] === 'sakit'): ?>
                                        <span class="status-tag warn">Izin Sakit</span>
                                    <?php elseif ($r['jenis_kehadiran'] === 'izin'): ?>
                                        <span class="status-tag info"><?= !empty($r['foto_bukti_izin_path']) ? 'Izin (Bukti Chat)' : 'Izin (Admin)' ?></span>
                                    <?php else: ?>
                                        <span class="status-tag <?= badgeClassStatusPulang($r['status_pulang']) ?>">
                                            <?= htmlspecialchars($r['status_pulang']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Keterangan">
                                    <?php if ($r['jenis_kehadiran'] === 'sakit'): ?>
                                        <?= !empty($r['keterangan_sakit']) ? 'Surat Dokter: ' . htmlspecialchars($r['keterangan_sakit']) : 'Surat Dokter' ?>
                                    <?php elseif ($r['jenis_kehadiran'] === 'izin'): ?>
                                        <?php
                                            $ketIzinRiwayat = !empty($r['keterangan_izin'])
                                                ? $r['keterangan_izin']
                                                : (!empty($r['catatan_admin']) ? $r['catatan_admin'] : 'Dicatat Admin');
                                        ?>
                                        <?= htmlspecialchars($ketIzinRiwayat) ?>
                                    <?php else: ?>
                                        M: <?= htmlspecialchars($r['status_lokasi_masuk'] ?: '-') ?>
                                        <?= $r['jarak_masuk_meter'] !== null ? '(' . htmlspecialchars(formatJarakRingkas($r['jarak_masuk_meter'])) . ')' : '' ?>
                                        <?php if (!empty($r['status_lokasi_pulang'])): ?>
                                            <br>P: <?= htmlspecialchars($r['status_lokasi_pulang']) ?> (<?= htmlspecialchars(formatJarakRingkas($r['jarak_pulang_meter'])) ?>)
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>
    </main>

    <script>
    (function () {
        const OFFICE_LAT = <?= json_encode($latPusat) ?>;
        const OFFICE_LNG = <?= json_encode($lngPusat) ?>;
        const OFFICE_RADIUS = <?= json_encode($radiusMeter) ?>;
        const ABSEN_SELESAI_HARI_INI = <?= json_encode($absenSelesaiHariIni) ?>;
        const IS_TAB_ABSEN = <?= json_encode($tab === 'absen') ?>;

        let streamKamera = null;
        let activeObjectUrlAbsen = null;
        let activeObjectUrlSurat = null;

        function hitungJarakClient(lat1, lon1, lat2, lon2) {
            const R = 6371000;
            const toRad = (deg) => (deg * Math.PI) / 180;
            const dLat = toRad(lat2 - lat1);
            const dLon = toRad(lon2 - lon1);
            const aRaw =
                Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) *
                Math.sin(dLon / 2) * Math.sin(dLon / 2);
            const a = Math.min(1, Math.max(0, aRaw));
            const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
            return Math.round(R * c * 100) / 100;
        }

        function updateJamWib() {
            const el = document.getElementById('jamWibLive');
            if (!el) return;
            const now = new Date();
            const formatter = new Intl.DateTimeFormat('id-ID', {
                timeZone: 'Asia/Jakarta',
                year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', second: '2-digit',
                hour12: false
            });
            el.textContent = formatter.format(now).replace(',', '') + ' WIB';
        }
        setInterval(updateJamWib, 1000);
        updateJamWib();

        // Auto-logout otomatis setelah 20 menit tanpa aktivitas
        (function initIdleLogout() {
            const IDLE_LIMIT_MS = <?= SESSION_IDLE_TIMEOUT * 1000 ?>;
            let idleTimer = null;
            let lastReset = 0;

            function resetTimer() {
                const now = Date.now();
                if (now - lastReset < 1000) return;
                lastReset = now;
                if (idleTimer) clearTimeout(idleTimer);
                idleTimer = setTimeout(function () {
                    window.location.href = 'logout.php?status=timeout';
                }, IDLE_LIMIT_MS);
            }

            ['click', 'keydown', 'touchstart', 'scroll', 'mousemove'].forEach(function (evName) {
                window.addEventListener(evName, resetTimer, { passive: true });
            });
            resetTimer();
        })();

        function bacaPosisiBrowser(useHighAccuracy) {
            return new Promise(function (resolve, reject) {
                navigator.geolocation.getCurrentPosition(resolve, reject, {
                    enableHighAccuracy: useHighAccuracy,
                    timeout: 8000,
                    maximumAge: 0
                });
            });
        }

        let lokasiReqSeq = 0;
        let kameraReqSeq = 0;

        async function ambilLokasi(dariFoto) {
            const box = document.getElementById('gpsStatus');
            const latEl = document.getElementById('latitude');
            const lngEl = document.getElementById('longitude');
            if (!box || !latEl || !lngEl) return false;

            const reqId = ++lokasiReqSeq;
            box.className = 'gps-readout tabular';

            if (!navigator.geolocation) {
                box.classList.add('is-error');
                box.textContent = 'Browser ini tidak mendukung pembacaan lokasi otomatis.';
                return false;
            }

            box.textContent = dariFoto
                ? 'Mengambil lokasi jaringan real-time saat foto diambil...'
                : 'Mendeteksi lokasi jaringan secara real-time...';

            let pos = null;
            try {
                // Prioritaskan lokasi berbasis jaringan (Wi-Fi/seluler) agar cepat & stabil di dalam gedung
                pos = await bacaPosisiBrowser(false);
            } catch (errNet) {
                if (reqId !== lokasiReqSeq) return false;
                // Jika ditolak pengguna, jangan coba ulang; jika timeout/unavailable, coba mode GPS akurasi tinggi
                if (errNet && errNet.code === 1) {
                    box.className = 'gps-readout tabular is-error';
                    box.textContent = 'Izin lokasi ditolak di browser. Aktifkan izin lokasi lalu klik Perbarui Lokasi.';
                    return false;
                }
                try {
                    pos = await bacaPosisiBrowser(true);
                } catch (errGps) {
                    if (reqId !== lokasiReqSeq) return false;
                    box.className = 'gps-readout tabular is-error';
                    box.textContent = 'Gagal membaca lokasi (' + (errGps && errGps.message ? errGps.message : 'timeout') + '). Aktifkan lokasi perangkat lalu klik Perbarui Lokasi.';
                    return false;
                }
            }

            if (reqId !== lokasiReqSeq) return false;

            const latNum = pos.coords.latitude;
            const lngNum = pos.coords.longitude;
            const lat = latNum.toFixed(7);
            const lng = lngNum.toFixed(7);
            const acc = Math.round(pos.coords.accuracy);
            const jarak = hitungJarakClient(latNum, lngNum, OFFICE_LAT, OFFICE_LNG);
            const dalamRadius = jarak <= OFFICE_RADIUS;

            latEl.value = lat;
            lngEl.value = lng;

            const jamBaca = new Intl.DateTimeFormat('id-ID', {
                timeZone: 'Asia/Jakarta',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false
            }).format(new Date());

            const jarakLabel = jarak >= 1000
                ? (jarak / 1000).toFixed(1) + ' km'
                : Math.round(jarak) + ' m';

            box.className = 'gps-readout tabular ' + (dalamRadius ? 'is-ok' : 'is-error');
            box.textContent =
                (dariFoto ? 'Lokasi real-time saat foto (' + jamBaca + ' WIB): ' : 'Lokasi terbaca (' + jamBaca + ' WIB): ') +
                (dalamRadius ? 'Dalam radius BPKK Bekasi' : 'Di luar radius BPKK Bekasi') +
                ' (jarak ' + jarakLabel + ' dari batas ' + OFFICE_RADIUS + ' m) · ' +
                lat + ', ' + lng + ' (±' + acc + ' m)';
            return true;
        }

        function stopKamera() {
            kameraReqSeq++;
            if (streamKamera) {
                streamKamera.getTracks().forEach(function (track) { track.stop(); });
                streamKamera = null;
            }
        }

        async function nyalakanKamera() {
            const stage = document.getElementById('cameraStage');
            const video = document.getElementById('videoKamera');
            const status = document.getElementById('statusKamera');
            const btnJepret = document.getElementById('btnJepret');
            const btnUlang = document.getElementById('btnUlangFoto');
            const prev = document.getElementById('prevAbsen');

            status.className = 'camera-status';

            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                status.classList.add('is-error');
                status.textContent = 'Kamera real-time tidak didukung pada browser atau koneksi ini. Pastikan website dibuka melalui koneksi aman HTTPS.';
                return;
            }

            try {
                stopKamera();
                const camReqId = ++kameraReqSeq;
                const newStream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: 'user' },
                    audio: false
                });
                if (camReqId !== kameraReqSeq) {
                    newStream.getTracks().forEach(function (track) { track.stop(); });
                    return;
                }
                streamKamera = newStream;
                video.srcObject = streamKamera;
                stage.classList.add('is-active');
                video.style.display = 'block';
                prev.style.display = 'none';
                btnJepret.style.display = 'inline-flex';
                btnUlang.style.display = 'none';
                status.textContent = 'Kamera aktif. Posisikan wajah lalu klik "Ambil Foto".';
            } catch (err) {
                status.classList.add('is-error');
                status.textContent = 'Gagal mengakses kamera (' + err.message + '). Izinkan akses kamera di pengaturan browser lalu coba lagi.';
            }
        }

        function jepretFoto() {
            const video = document.getElementById('videoKamera');
            const canvas = document.getElementById('canvasFoto');
            const prev = document.getElementById('prevAbsen');
            const inputFile = document.getElementById('foto_absen');
            const status = document.getElementById('statusKamera');

            status.className = 'camera-status';

            if (!streamKamera || !video.videoWidth) {
                status.classList.add('is-error');
                status.textContent = 'Kamera belum siap. Klik "Nyalakan Kamera" terlebih dahulu.';
                return;
            }

            // Resize proporsional maks 1280px + kompresi JPEG 0.82, arah selaras dengan pratinjau live
            const maxDim = 1280;
            const scale = Math.min(1, maxDim / Math.max(video.videoWidth, video.videoHeight, 1));
            canvas.width = Math.max(1, Math.round(video.videoWidth * scale));
            canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
            const ctx = canvas.getContext('2d');
            ctx.setTransform(1, 0, 0, 1, 0, 0);
            ctx.translate(canvas.width, 0);
            ctx.scale(-1, 1);
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

            canvas.toBlob(function (blob) {
                if (!blob) return;
                const file = new File([blob], 'absen_' + Date.now() + '.jpg', { type: 'image/jpeg' });
                const dt = new DataTransfer();
                dt.items.add(file);
                inputFile.files = dt.files;

                if (activeObjectUrlAbsen) {
                    URL.revokeObjectURL(activeObjectUrlAbsen);
                }
                activeObjectUrlAbsen = URL.createObjectURL(blob);
                prev.src = activeObjectUrlAbsen;
                prev.style.display = 'block';
                video.style.display = 'none';

                stopKamera();

                document.getElementById('btnJepret').style.display = 'none';
                document.getElementById('btnUlangFoto').style.display = 'inline-flex';
                const kb = Math.max(1, Math.round(blob.size / 1024));
                status.classList.add('is-ready');
                status.textContent = 'Foto real-time berhasil diambil (' + kb + ' KB). Memperbarui lokasi jaringan saat foto...';

                ambilLokasi(true).then(function (ok) {
                    if (ok) {
                        status.textContent = 'Foto real-time (' + kb + ' KB) dan lokasi jaringan siap dikirim.';
                    }
                });
            }, 'image/jpeg', 0.82);
        }

        function ulangFoto() {
            const inputFile = document.getElementById('foto_absen');
            const prev = document.getElementById('prevAbsen');
            inputFile.value = '';
            prev.style.display = 'none';
            nyalakanKamera();
        }

        function previewSurat(input) {
            const img = document.getElementById('prevSurat');
            if (!img) return;
            if (activeObjectUrlSurat) {
                URL.revokeObjectURL(activeObjectUrlSurat);
                activeObjectUrlSurat = null;
            }
            if (!input.files || !input.files[0]) {
                img.style.display = 'none';
                return;
            }

            const fileAsli = input.files[0];
            activeObjectUrlSurat = URL.createObjectURL(fileAsli);
            img.src = activeObjectUrlSurat;
            img.style.display = 'block';

            // Kompresi otomatis di browser bila ukuran surat dokter > 1 MB
            if (fileAsli.size > 1024 * 1024 && typeof DataTransfer !== 'undefined') {
                const tempImg = new Image();
                tempImg.onload = function () {
                    const maxDim = 1600;
                    const scale = Math.min(1, maxDim / Math.max(tempImg.naturalWidth, tempImg.naturalHeight, 1));
                    const c = document.createElement('canvas');
                    c.width = Math.max(1, Math.round(tempImg.naturalWidth * scale));
                    c.height = Math.max(1, Math.round(tempImg.naturalHeight * scale));
                    const ctx = c.getContext('2d');
                    ctx.fillStyle = '#FFFFFF';
                    ctx.fillRect(0, 0, c.width, c.height);
                    ctx.drawImage(tempImg, 0, 0, c.width, c.height);
                    c.toBlob(function (blob) {
                        if (!blob || blob.size >= fileAsli.size) return;
                        const compressed = new File([blob], 'surat_' + Date.now() + '.jpg', { type: 'image/jpeg' });
                        const dt = new DataTransfer();
                        dt.items.add(compressed);
                        input.files = dt.files;
                    }, 'image/jpeg', 0.84);
                };
                tempImg.src = activeObjectUrlSurat;
            }
        }

        const btnSegarkan = document.getElementById('btnSegarkanLokasi');
        const btnNyalakan = document.getElementById('btnNyalakanKamera');
        const btnJepret = document.getElementById('btnJepret');
        const btnUlang = document.getElementById('btnUlangFoto');
        const inputSurat = document.getElementById('foto_surat');

        if (btnSegarkan) {
            btnSegarkan.addEventListener('click', function () {
                ambilLokasi(false);
            });
        }
        if (btnNyalakan) btnNyalakan.addEventListener('click', nyalakanKamera);
        if (btnJepret) btnJepret.addEventListener('click', jepretFoto);
        if (btnUlang) btnUlang.addEventListener('click', ulangFoto);
        if (inputSurat) {
            inputSurat.addEventListener('change', function () {
                previewSurat(inputSurat);
            });
        }

        const radioJenisTidakHadir = document.querySelectorAll('input[name="jenis_pengajuan"]');
        const labelKetTidakHadir = document.getElementById('labelKeteranganTidakHadir');
        const inputKetTidakHadir = document.getElementById('keterangan_sakit');
        const labelFotoTidakHadir = document.getElementById('labelFotoTidakHadir');
        const hintFotoTidakHadir = document.getElementById('hintFotoTidakHadir');
        const btnSubmitSakit = document.getElementById('btnSubmitSakit');

        function sinkronFormTidakHadir() {
            const terpilih = document.querySelector('input[name="jenis_pengajuan"]:checked');
            const isIzin = terpilih && terpilih.value === 'izin';
            if (labelKetTidakHadir) {
                labelKetTidakHadir.textContent = isIzin ? 'Alasan / Keterangan Izin' : 'Keterangan Sakit';
            }
            if (inputKetTidakHadir) {
                inputKetTidakHadir.placeholder = isIzin
                    ? 'Contoh: Menghadiri acara keluarga / keperluan bimbingan kampus'
                    : 'Contoh: Demam dan pemeriksaan dokter di klinik';
            }
            if (labelFotoTidakHadir) {
                labelFotoTidakHadir.textContent = isIzin
                    ? 'Bukti Foto Chat Konfirmasi ke Admin Perekap Absen'
                    : 'Foto Surat Keterangan Dokter';
            }
            if (hintFotoTidakHadir) {
                hintFotoTidakHadir.textContent = isIzin
                    ? 'Unggah tangkapan layar (screenshot) atau foto chat konfirmasi izin ke admin perekap absen (JPG, PNG, WEBP, maks 6 MB).'
                    : 'Format JPG, PNG, atau WEBP dengan ukuran maksimal 6 MB.';
            }
            if (btnSubmitSakit) {
                btnSubmitSakit.textContent = isIzin ? 'Kirim Pengajuan Izin' : 'Kirim Pengajuan Sakit';
            }
        }

        radioJenisTidakHadir.forEach(function (radio) {
            radio.addEventListener('change', sinkronFormTidakHadir);
        });
        sinkronFormTidakHadir();

        const formAbsen = document.getElementById('formAbsen');
        const aksiAbsenHidden = document.getElementById('aksiAbsenHidden');
        const btnSubmitMasuk = document.getElementById('btnSubmitMasuk');
        const btnSubmitPulang = document.getElementById('btnSubmitPulang');
        let absenSubmitting = false;

        if (formAbsen) {
            formAbsen.addEventListener('submit', function (ev) {
                if (ABSEN_SELESAI_HARI_INI || absenSubmitting) {
                    ev.preventDefault();
                    return;
                }
                const submitter = ev.submitter || null;
                if (submitter && submitter.value && aksiAbsenHidden) {
                    aksiAbsenHidden.value = submitter.value;
                }
                const fotoInput = document.getElementById('foto_absen');
                const camStatus = document.getElementById('statusKamera');
                if (fotoInput && (!fotoInput.files || fotoInput.files.length === 0)) {
                    ev.preventDefault();
                    if (camStatus) {
                        camStatus.className = 'camera-status is-error';
                        camStatus.textContent = 'Ambil foto kamera langsung terlebih dahulu sebelum mengirim absensi.';
                    }
                    return;
                }
                absenSubmitting = true;
                if (submitter) {
                    submitter.dataset.origText = submitter.textContent;
                    submitter.textContent = 'Mengirim...';
                }
                if (btnSubmitMasuk) btnSubmitMasuk.disabled = true;
                if (btnSubmitPulang) btnSubmitPulang.disabled = true;
            });
        }

        const formSakit = document.getElementById('formSakit');
        let sakitSubmitting = false;
        if (formSakit && btnSubmitSakit) {
            formSakit.addEventListener('submit', function (ev) {
                if (sakitSubmitting) {
                    ev.preventDefault();
                    return;
                }
                sakitSubmitting = true;
                btnSubmitSakit.disabled = true;
                btnSubmitSakit.textContent = 'Mengirim pengajuan...';
            });
        }

        window.addEventListener('pageshow', function () {
            absenSubmitting = false;
            sakitSubmitting = false;
            if (btnSubmitMasuk && btnSubmitMasuk.dataset.origText) {
                btnSubmitMasuk.textContent = btnSubmitMasuk.dataset.origText;
                btnSubmitMasuk.disabled = <?= $bisaAbsenMasuk ? 'false' : 'true' ?>;
            }
            if (btnSubmitPulang && btnSubmitPulang.dataset.origText) {
                btnSubmitPulang.textContent = btnSubmitPulang.dataset.origText;
                btnSubmitPulang.disabled = <?= $bisaAbsenPulang ? 'false' : 'true' ?>;
            }
            if (btnSubmitSakit) {
                btnSubmitSakit.disabled = <?= $bisaAjukanSakit ? 'false' : 'true' ?>;
                sinkronFormTidakHadir();
            }
        });

        window.addEventListener('pagehide', stopKamera);
        if (IS_TAB_ABSEN && !ABSEN_SELESAI_HARI_INI) {
            ambilLokasi(false);
        }
    })();
    </script>
</body>
</html>
