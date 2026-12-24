<?php
require_once 'config/db.php';
require_once __DIR__ . '/lib/XlsxExporter.php';

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: login.php');
    exit;
}

$adminId = (int)$_SESSION['user_id'];
csrf_token();

$stmtAdminAktif = $pdo->prepare("SELECT nama, status_aktif FROM users WHERE id = :id AND role = 'admin' LIMIT 1");
$stmtAdminAktif->execute([':id' => $adminId]);
$adminRow = $stmtAdminAktif->fetch();
if (!$adminRow || (int)$adminRow['status_aktif'] !== 1) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php?status=nonaktif');
    exit;
}

$adminNama = $adminRow['nama'];
$_SESSION['nama'] = $adminNama;
$tanggalHariIni = date('Y-m-d');
$jamSekarangWib = date('H:i:s');

$allowedTabs = ['kehadiran', 'peserta', 'pengaturan', 'admin'];
$tab = $_GET['tab'] ?? ($_POST['tab'] ?? 'kehadiran');
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'kehadiran';
}

$pesanSukses = '';
$pesanError = '';
$aksiTerakhir = '';

function validasiTanggalYmd(?string $tgl, string $fallback): string {
    if (!$tgl) {
        return $fallback;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $tgl);
    if (!$dt || $dt->format('Y-m-d') !== $tgl) {
        return $fallback;
    }
    return $tgl;
}

function normalisasiJamHis(string $jam): ?string {
    $jam = trim($jam);
    if (preg_match('/^\d{2}:\d{2}$/', $jam)) {
        $jam .= ':00';
    }
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $jam)) {
        return null;
    }
    return $jam;
}

function buatUsernameDariNama(string $nama): string {
    $slug = strtolower(trim($nama));
    $slug = preg_replace('/[^a-z0-9]+/', '.', $slug);
    $slug = trim($slug, '.');
    return $slug !== '' ? substr($slug, 0, 42) : 'magang' . random_int(100, 999);
}

function pathFotoAman(?string $path): ?string {
    if (!$path) {
        return null;
    }
    $normalized = str_replace('\\', '/', trim($path));
    if (str_contains($normalized, '..')) {
        return null;
    }
    if (
        !str_starts_with($normalized, 'uploads/absen/') &&
        !str_starts_with($normalized, 'uploads/sakit/') &&
        !str_starts_with($normalized, 'uploads/izin/')
    ) {
        return null;
    }
    if (!is_file(__DIR__ . '/' . $normalized)) {
        return null;
    }
    return $normalized;
}

function amanUntukCsv($nilai): string {
    $str = (string)($nilai ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

function badgeClassStatusPulang(?string $status): string {
    if ($status === 'Tepat Target') {
        return 'success';
    }
    if ($status === 'Pulang Lebih Awal') {
        return 'warn';
    }
    return 'neutral';
}

function catatanPulangLebihAwal(array $row): ?string {
    if (($row['jenis_kehadiran'] ?? '') !== 'hadir' || ($row['status_pulang'] ?? '') !== 'Pulang Lebih Awal') {
        return null;
    }
    if (!empty($row['catatan_admin'])) {
        return (string)$row['catatan_admin'];
    }
    $tanggal = (string)($row['tanggal'] ?? date('Y-m-d'));
    $jamPulang = (string)($row['jam_pulang_wib'] ?? '');
    $targetPulang = (string)($row['target_jam_pulang_wib'] ?? '');
    $menitTelat = (int)($row['menit_telat'] ?? 0);
    $targetSingkat = $targetPulang !== '' ? substr($targetPulang, 0, 5) : '-';

    $selisihMenit = 0;
    if ($jamPulang !== '' && $targetPulang !== '') {
        $tsPulang = strtotime($tanggal . ' ' . $jamPulang);
        $tsTarget = strtotime($tanggal . ' ' . $targetPulang);
        if ($tsPulang !== false && $tsTarget !== false && $tsTarget > $tsPulang) {
            $selisihMenit = max(1, (int)ceil(($tsTarget - $tsPulang) / 60));
        }
    }

    if ($menitTelat > 0) {
        return $selisihMenit > 0
            ? "Pulang duluan (telat {$menitTelat} mnt, kurang {$selisihMenit} mnt dari target {$targetSingkat} WIB)"
            : "Pulang duluan (telat {$menitTelat} mnt, sebelum target {$targetSingkat} WIB)";
    }
    return $selisihMenit > 0
        ? "Pulang duluan (kurang {$selisihMenit} mnt dari jam pulang {$targetSingkat} WIB)"
        : "Pulang duluan sebelum jam pulang ({$targetSingkat} WIB)";
}

function formatTanggalGrupId(string $ymd): string {
    $ts = strtotime($ymd);
    if ($ts === false) {
        return $ymd;
    }
    $hariMap = [
        1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis',
        5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu',
    ];
    $bulanSingkatMap = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $hari = $hariMap[(int)date('N', $ts)] ?? '';
    $tgl = date('d', $ts);
    $bln = $bulanSingkatMap[(int)date('n', $ts)] ?? date('m', $ts);
    $thn = date('Y', $ts);
    return "{$hari}, {$tgl} {$bln} {$thn}";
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

function badgeClassLokasi(?string $statusLokasi): string {
    if ($statusLokasi === 'Dalam Radius') {
        return 'success';
    }
    if ($statusLokasi === 'Luar Radius') {
        return 'danger';
    }
    return 'neutral';
}

// Ambil pengaturan lokasi & jam kerja aktif
$stmtSetting = $pdo->query("SELECT * FROM settings ORDER BY id ASC LIMIT 1");
$setting = $stmtSetting->fetch();
if (!$setting) {
    die('Pengaturan lokasi dan jam kerja belum tersedia di tabel settings.');
}

// Tangani seluruh aksi POST admin
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfPost = $_POST['csrf_token'] ?? '';
    $aksi = $_POST['aksi'] ?? '';
    $aksiTerakhir = $aksi;

    if (!csrf_verify($csrfPost)) {
        $pesanError = 'Sesi formulir tidak valid atau sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } else {
        try {
            if ($aksi === 'tandai_izin') {
                $tab = 'kehadiran';
                $targetUserId = (int)($_POST['target_user_id'] ?? 0);
                $tanggalIzin = validasiTanggalYmd($_POST['tanggal_izin'] ?? null, '');
                $alasanIzin = mb_substr(trim($_POST['alasan_izin'] ?? ''), 0, 255);

                if ($targetUserId <= 0) {
                    $pesanError = 'Pilih peserta magang terlebih dahulu.';
                } elseif ($tanggalIzin === '') {
                    $pesanError = 'Format tanggal izin tidak valid.';
                } elseif ($alasanIzin === '') {
                    $pesanError = 'Alasan izin wajib diisi agar tercatat jelas di rekap kehadiran.';
                } else {
                    $stmtPeserta = $pdo->prepare("SELECT id, nama FROM users WHERE id = :id AND role = 'magang' LIMIT 1");
                    $stmtPeserta->execute([':id' => $targetUserId]);
                    $rowPeserta = $stmtPeserta->fetch();

                    if (!$rowPeserta) {
                        $pesanError = 'Peserta magang tidak ditemukan.';
                    } else {
                        $stmtAda = $pdo->prepare("SELECT id, jenis_kehadiran FROM attendance WHERE user_id = :uid AND tanggal = :tgl LIMIT 1");
                        $stmtAda->execute([':uid' => $targetUserId, ':tgl' => $tanggalIzin]);
                        $existing = $stmtAda->fetch();

                        if ($existing) {
                            $pesanError = 'Peserta "' . $rowPeserta['nama'] . '" sudah memiliki catatan ' . ucfirst($existing['jenis_kehadiran'])
                                . ' pada tanggal ' . $tanggalIzin . '.';
                        } else {
                            $insIzin = $pdo->prepare("
                                INSERT INTO attendance (user_id, tanggal, jenis_kehadiran, catatan_admin)
                                VALUES (:uid, :tgl, 'izin', :alasan)
                            ");
                            $insIzin->execute([
                                ':uid'    => $targetUserId,
                                ':tgl'    => $tanggalIzin,
                                ':alasan' => $alasanIzin
                            ]);
                            $pesanSukses = 'Status Izin untuk "' . $rowPeserta['nama'] . '" pada tanggal ' . $tanggalIzin . ' berhasil dicatat.';
                        }
                    }
                }
            } elseif ($aksi === 'tambah_user') {
                $tab = ($_POST['tab'] ?? 'peserta') === 'admin' ? 'admin' : 'peserta';
                $namaBaru = preg_replace('/\s+/', ' ', trim($_POST['nama'] ?? ''));
                $usernameBaru = preg_replace('/\s+/', ' ', trim($_POST['username'] ?? ''));
                $kampusBaru = trim($_POST['asal_kampus'] ?? '');
                $penempatanBaru = trim($_POST['penempatan'] ?? '') ?: 'BPKK Bekasi';
                $roleBaru = ($tab === 'admin' || ($_POST['role'] ?? 'magang') === 'admin') ? 'admin' : 'magang';
                $passBaru = $_POST['password'] ?? '';

                if ($usernameBaru === '' && $namaBaru !== '') {
                    $usernameBaru = buatUsernameDariNama($namaBaru);
                }

                if ($namaBaru === '') {
                    $pesanError = 'Nama lengkap wajib diisi.';
                } elseif (strlen($passBaru) < 6) {
                    $pesanError = 'Password awal minimal 6 karakter.';
                } elseif (!preg_match('/^[a-zA-Z0-9._ -]{3,50}$/', $usernameBaru)) {
                    $pesanError = 'Username harus 3 hingga 50 karakter (huruf, angka, spasi, titik, garis bawah, atau tanda hubung).';
                } else {
                    $cekUser = $pdo->prepare("SELECT id FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1");
                    $cekUser->execute([':u' => $usernameBaru]);
                    if ($cekUser->fetch()) {
                        $pesanError = 'Username "' . $usernameBaru . '" sudah digunakan. Pilih username lain.';
                    } else {
                        $insUser = $pdo->prepare("
                            INSERT INTO users (nama, username, password_hash, role, asal_kampus, penempatan, status_aktif)
                            VALUES (:nama, :username, :hash, :role, :kampus, :penempatan, 1)
                        ");
                        $insUser->execute([
                            ':nama'       => $namaBaru,
                            ':username'   => $usernameBaru,
                            ':hash'       => password_hash($passBaru, PASSWORD_DEFAULT),
                            ':role'       => $roleBaru,
                            ':kampus'     => $roleBaru === 'magang' && $kampusBaru !== '' ? $kampusBaru : null,
                            ':penempatan' => $penempatanBaru
                        ]);
                        $labelRole = $roleBaru === 'admin' ? 'Akun admin' : 'Akun peserta magang';
                        $pesanSukses = $labelRole . ' "' . $namaBaru . '" (' . $usernameBaru . ') berhasil ditambahkan.';
                    }
                }
            } elseif ($aksi === 'edit_user') {
                $tab = ($_POST['tab'] ?? 'peserta') === 'admin' ? 'admin' : 'peserta';
                $targetId = (int)($_POST['target_user_id'] ?? 0);
                $namaEdit = preg_replace('/\s+/', ' ', trim($_POST['nama'] ?? ''));
                $usernameEdit = preg_replace('/\s+/', ' ', trim($_POST['username'] ?? ''));
                $kampusEdit = trim($_POST['asal_kampus'] ?? '');
                $penempatanEdit = trim($_POST['penempatan'] ?? '') ?: 'BPKK Bekasi';

                if ($targetId <= 0 || $namaEdit === '') {
                    $pesanError = 'Nama lengkap tidak boleh kosong.';
                } elseif (!preg_match('/^[a-zA-Z0-9._ -]{3,50}$/', $usernameEdit)) {
                    $pesanError = 'Username harus 3 hingga 50 karakter (huruf, angka, spasi, titik, garis bawah, atau tanda hubung).';
                } else {
                    $cekDupUser = $pdo->prepare("SELECT id FROM users WHERE LOWER(username) = LOWER(:u) AND id <> :id LIMIT 1");
                    $cekDupUser->execute([':u' => $usernameEdit, ':id' => $targetId]);
                    if ($cekDupUser->fetch()) {
                        $pesanError = 'Username "' . $usernameEdit . '" sudah digunakan oleh akun lain.';
                    } else {
                        $updUser = $pdo->prepare("
                            UPDATE users
                            SET nama = :nama, username = :username, asal_kampus = :kampus, penempatan = :penempatan
                            WHERE id = :id
                        ");
                        $updUser->execute([
                            ':nama'       => $namaEdit,
                            ':username'   => $usernameEdit,
                            ':kampus'     => $tab === 'peserta' && $kampusEdit !== '' ? $kampusEdit : null,
                            ':penempatan' => $penempatanEdit,
                            ':id'         => $targetId
                        ]);
                        if ($targetId === $adminId) {
                            $_SESSION['nama'] = $namaEdit;
                            $adminNama = $namaEdit;
                        }
                        $pesanSukses = 'Profil "' . $namaEdit . '" (' . $usernameEdit . ') berhasil diperbarui.';
                    }
                }
            } elseif ($aksi === 'toggle_status_user') {
                $tab = ($_POST['tab'] ?? 'peserta') === 'admin' ? 'admin' : 'peserta';
                $targetId = (int)($_POST['target_user_id'] ?? 0);
                $statusBaru = (int)($_POST['status_baru'] ?? 0) === 1 ? 1 : 0;

                if ($targetId === $adminId && $statusBaru === 0) {
                    $pesanError = 'Akun admin yang sedang login tidak dapat dinonaktifkan.';
                } elseif ($targetId > 0) {
                    $updStatus = $pdo->prepare("UPDATE users SET status_aktif = :st WHERE id = :id");
                    $updStatus->execute([':st' => $statusBaru, ':id' => $targetId]);
                    $pesanSukses = $statusBaru === 1 ? 'Akun berhasil diaktifkan kembali.' : 'Akun berhasil dinonaktifkan.';
                }
            } elseif ($aksi === 'hapus_user') {
                $tab = ($_POST['tab'] ?? 'peserta') === 'admin' ? 'admin' : 'peserta';
                $targetId = (int)($_POST['target_user_id'] ?? 0);

                if ($targetId <= 0) {
                    $pesanError = 'Akun yang dipilih tidak valid.';
                } elseif ($targetId === $adminId) {
                    $pesanError = 'Akun admin yang sedang login tidak dapat dihapus.';
                } else {
                    $stmtTarget = $pdo->prepare("SELECT id, nama, username, role FROM users WHERE id = :id LIMIT 1");
                    $stmtTarget->execute([':id' => $targetId]);
                    $targetUser = $stmtTarget->fetch();

                    if (!$targetUser) {
                        $pesanError = 'Akun tidak ditemukan atau sudah dihapus.';
                    } elseif ($targetUser['role'] === 'admin') {
                        $pesanError = 'Akun admin tidak dapat dihapus melalui panel web. Nonaktifkan akun bila sudah tidak digunakan.';
                    } else {
                        $stmtFotos = $pdo->prepare("
                            SELECT foto_masuk_path, foto_pulang_path, foto_surat_sakit_path, foto_bukti_izin_path
                            FROM attendance
                            WHERE user_id = :uid
                        ");
                        $stmtFotos->execute([':uid' => $targetId]);
                        $fotoRows = $stmtFotos->fetchAll();

                        $daftarFotoHapus = [];
                        foreach ($fotoRows as $fr) {
                            foreach (['foto_masuk_path', 'foto_pulang_path', 'foto_surat_sakit_path', 'foto_bukti_izin_path'] as $kolomFoto) {
                                $safePath = pathFotoAman($fr[$kolomFoto] ?? null);
                                if ($safePath !== null) {
                                    $daftarFotoHapus[$safePath] = true;
                                }
                            }
                        }

                        $berhasilHapusDb = false;
                        $pdo->beginTransaction();
                        try {
                            $delUser = $pdo->prepare("DELETE FROM users WHERE id = :id AND role = 'magang'");
                            $delUser->execute([':id' => $targetId]);
                            $berhasilHapusDb = ($delUser->rowCount() > 0);
                            $pdo->commit();
                        } catch (PDOException $ex) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            throw $ex;
                        }

                        // Hanya hapus file fisik setelah transaksi DB benar-benar commit sukses
                        $jumlahFotoTerhapus = 0;
                        if ($berhasilHapusDb) {
                            $uploadsRootReal = realpath(__DIR__ . '/uploads');
                            $uploadsPrefix = $uploadsRootReal !== false
                                ? rtrim($uploadsRootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
                                : null;

                            foreach (array_keys($daftarFotoHapus) as $relPath) {
                                $fullFotoPath = realpath(__DIR__ . '/' . $relPath);
                                if (
                                    $uploadsPrefix !== null &&
                                    $fullFotoPath !== false &&
                                    str_starts_with($fullFotoPath, $uploadsPrefix) &&
                                    is_file($fullFotoPath) &&
                                    @unlink($fullFotoPath)
                                ) {
                                    $jumlahFotoTerhapus++;
                                }
                            }

                            $jumlahCatatan = count($fotoRows);
                            $pesanSukses = 'Akun "' . $targetUser['nama'] . '" (' . $targetUser['username'] . ') telah dihapus permanen beserta '
                                . $jumlahCatatan . ' data kehadiran dan ' . $jumlahFotoTerhapus . ' file foto.';
                        } else {
                            $pesanError = 'Akun gagal dihapus atau bukan akun peserta magang.';
                        }
                    }
                }
            } elseif ($aksi === 'reset_password_user') {
                $tab = ($_POST['tab'] ?? 'peserta') === 'admin' ? 'admin' : 'peserta';
                $targetId = (int)($_POST['target_user_id'] ?? 0);
                $passReset = $_POST['password_reset'] ?? '';

                if ($targetId <= 0) {
                    $pesanError = 'Pengguna tidak valid.';
                } elseif (strlen($passReset) < 6) {
                    $pesanError = 'Password baru minimal 6 karakter.';
                } else {
                    $updReset = $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :id");
                    $updReset->execute([
                        ':hash' => password_hash($passReset, PASSWORD_DEFAULT),
                        ':id'   => $targetId
                    ]);
                    $pesanSukses = 'Password berhasil diatur ulang.';
                }
            } elseif ($aksi === 'update_settings') {
                $tab = 'pengaturan';
                $radiusMeter = filter_input(INPUT_POST, 'radius_meter', FILTER_VALIDATE_INT);
                $jamMasuk = normalisasiJamHis($_POST['jam_masuk_batas'] ?? '');
                $jamPulang = normalisasiJamHis($_POST['jam_pulang_normal'] ?? '');
                $jamPulangJumat = normalisasiJamHis($_POST['jam_pulang_jumat'] ?? '16:30');

                if ($radiusMeter === false || $radiusMeter === null || $radiusMeter < 10 || $radiusMeter > 50000) {
                    $pesanError = 'Radius lokasi harus antara 10 hingga 50000 meter.';
                } elseif ($jamMasuk === null || $jamPulang === null || $jamPulangJumat === null) {
                    $pesanError = 'Format batas jam masuk, jam pulang normal, dan jam pulang Jumat harus valid (HH:MM).';
                } else {
                    $updSet = $pdo->prepare("
                        UPDATE settings
                        SET nama_lokasi = :lokasi,
                            lat_pusat = :lat,
                            lng_pusat = :lng,
                            radius_meter = :radius,
                            jam_masuk_batas = :masuk,
                            jam_pulang_normal = :pulang,
                            jam_pulang_jumat = :pulang_jumat
                        WHERE id = :id
                    ");
                    $updSet->execute([
                        ':lokasi'       => OFFICE_NAME,
                        ':lat'          => OFFICE_LAT,
                        ':lng'          => OFFICE_LNG,
                        ':radius'       => $radiusMeter,
                        ':masuk'        => $jamMasuk,
                        ':pulang'       => $jamPulang,
                        ':pulang_jumat' => $jamPulangJumat,
                        ':id'           => (int)$setting['id']
                    ]);

                    $stmtSetting = $pdo->query("SELECT * FROM settings ORDER BY id ASC LIMIT 1");
                    $setting = $stmtSetting->fetch();
                    $pesanSukses = 'Pengaturan radius dan jam kerja berhasil diperbarui.';
                }
            } elseif ($aksi === 'ganti_password_admin') {
                $tab = 'admin';
                $passLama = $_POST['password_lama'] ?? '';
                $passBaru = $_POST['password_baru'] ?? '';
                $passKonf = $_POST['password_konfirmasi'] ?? '';

                $stmtPw = $pdo->prepare("SELECT password_hash FROM users WHERE id = :id LIMIT 1");
                $stmtPw->execute([':id' => $adminId]);
                $rowPw = $stmtPw->fetch();

                if (!$rowPw || !password_verify($passLama, $rowPw['password_hash'])) {
                    $pesanError = 'Password saat ini tidak sesuai.';
                } elseif (strlen($passBaru) < 6) {
                    $pesanError = 'Password baru minimal 6 karakter.';
                } elseif ($passBaru !== $passKonf) {
                    $pesanError = 'Konfirmasi password baru tidak sama.';
                } else {
                    $updPw = $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :id");
                    $updPw->execute([
                        ':hash' => password_hash($passBaru, PASSWORD_DEFAULT),
                        ':id'   => $adminId
                    ]);
                    $pesanSukses = 'Password akun admin berhasil diperbarui.';
                }
            }
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                $pesanError = 'Data duplikat terdeteksi (catatan tanggal tersebut atau username sudah terdaftar). Muat ulang halaman lalu periksa kembali.';
            } else {
                $pesanError = 'Terjadi kendala saat menyimpan perubahan ke database. Periksa kembali isian lalu coba lagi.';
            }
        }
    }
}

// Parameter filter kehadiran per bulan (GET)
$daftarNamaBulan = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
];

$bulanIniYm = date('Y-m');
$bulanTerpilih = $bulanIniYm;
if (!empty($_GET['bulan']) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', (string)$_GET['bulan'])) {
    $bulanTerpilih = (string)$_GET['bulan'];
} elseif (!empty($_GET['bulan_num']) && !empty($_GET['tahun'])) {
    $bNum = (int)$_GET['bulan_num'];
    $tNum = (int)$_GET['tahun'];
    if ($bNum >= 1 && $bNum <= 12 && $tNum >= 2020 && $tNum <= 2100) {
        $bulanTerpilih = sprintf('%04d-%02d', $tNum, $bNum);
    }
}

$tahunTerpilih = (int)substr($bulanTerpilih, 0, 4);
$bulanNumTerpilih = (int)substr($bulanTerpilih, 5, 2);
$namaBulanTerpilih = $daftarNamaBulan[$bulanNumTerpilih] ?? 'Bulan';
$labelBulanAktif = $namaBulanTerpilih . ' ' . $tahunTerpilih;

$tanggalMulai = sprintf('%04d-%02d-01', $tahunTerpilih, $bulanNumTerpilih);
$tanggalSelesai = date('Y-m-t', strtotime($tanggalMulai));
$jumlahHariBulan = (int)date('t', strtotime($tanggalMulai));

$bulanLaluYm = date('Y-m', strtotime($bulanIniYm . '-01 -1 month'));
$tahunSekarang = (int)date('Y');
$daftarTahunPilihan = range(min($tahunSekarang - 1, $tahunTerpilih), max($tahunSekarang + 1, $tahunTerpilih));

$filterUserId = max(0, (int)($_GET['user_id'] ?? 0));
$filterJenis = in_array($_GET['jenis'] ?? '', ['hadir', 'sakit', 'izin'], true) ? $_GET['jenis'] : '';
$filterLokasi = in_array($_GET['lokasi'] ?? '', ['Dalam Radius', 'Luar Radius'], true) ? $_GET['lokasi'] : '';

// Daftar peserta magang (untuk dropdown filter & ringkasan belum absen)
$stmtPesertaAktif = $pdo->query("
    SELECT id, nama, asal_kampus, penempatan
    FROM users
    WHERE role = 'magang' AND status_aktif = 1
    ORDER BY nama ASC
");
$pesertaAktif = $stmtPesertaAktif->fetchAll();

$stmtSemuaPeserta = $pdo->query("
    SELECT
        u.id, u.nama, u.username, u.role, u.asal_kampus, u.penempatan, u.status_aktif, u.created_at,
        COUNT(a.id) AS total_kehadiran,
        COALESCE(SUM(
            (CASE WHEN a.foto_masuk_path IS NOT NULL AND a.foto_masuk_path <> '' THEN 1 ELSE 0 END) +
            (CASE WHEN a.foto_pulang_path IS NOT NULL AND a.foto_pulang_path <> '' THEN 1 ELSE 0 END) +
            (CASE WHEN a.foto_surat_sakit_path IS NOT NULL AND a.foto_surat_sakit_path <> '' THEN 1 ELSE 0 END) +
            (CASE WHEN a.foto_bukti_izin_path IS NOT NULL AND a.foto_bukti_izin_path <> '' THEN 1 ELSE 0 END)
        ), 0) AS total_foto
    FROM users u
    LEFT JOIN attendance a ON a.user_id = u.id
    GROUP BY u.id, u.nama, u.username, u.role, u.asal_kampus, u.penempatan, u.status_aktif, u.created_at
    ORDER BY u.role ASC, u.status_aktif DESC, u.nama ASC
");
$semuaPengguna = $stmtSemuaPeserta->fetchAll();

$daftarPesertaMagang = [];
$daftarAdmin = [];
foreach ($semuaPengguna as $uItem) {
    if ($uItem['role'] === 'admin') {
        $daftarAdmin[] = $uItem;
    } else {
        $daftarPesertaMagang[] = $uItem;
    }
}

// Query data kehadiran terfilter (1 bulan terpilih)
$whereParts = ['a.tanggal BETWEEN :tgl_mulai AND :tgl_selesai'];
$params = [
    ':tgl_mulai'   => $tanggalMulai,
    ':tgl_selesai' => $tanggalSelesai
];

if ($filterUserId > 0) {
    $whereParts[] = 'a.user_id = :uid';
    $params[':uid'] = $filterUserId;
}
if ($filterJenis !== '') {
    $whereParts[] = 'a.jenis_kehadiran = :jenis';
    $params[':jenis'] = $filterJenis;
}
if ($filterLokasi !== '') {
    $whereParts[] = '(a.status_lokasi_masuk = :lok_m OR a.status_lokasi_pulang = :lok_p)';
    $params[':lok_m'] = $filterLokasi;
    $params[':lok_p'] = $filterLokasi;
}

$sqlKehadiran = "
    SELECT a.*, u.nama, u.asal_kampus, u.penempatan
    FROM attendance a
    INNER JOIN users u ON u.id = a.user_id
    WHERE " . implode(' AND ', $whereParts) . "
    ORDER BY a.tanggal DESC, a.jam_masuk_wib DESC, u.nama ASC
";
$stmtKehadiran = $pdo->prepare($sqlKehadiran);
$stmtKehadiran->execute($params);
$daftarKehadiran = $stmtKehadiran->fetchAll();

// Ekspor Excel (.xlsx) format matriks bulanan (NO | NAMA | TANGGAL -> hari -> IN | OUT)
$exportFormat = $_GET['export'] ?? '';
if ($exportFormat === 'xlsx' || $exportFormat === 'csv') {
    $dataEkspor = $daftarKehadiran;
    usort($dataEkspor, static function (array $a, array $b): int {
        $cmpTgl = strcmp((string)$a['tanggal'], (string)$b['tanggal']);
        if ($cmpTgl !== 0) {
            return $cmpTgl;
        }
        return strcasecmp((string)$a['nama'], (string)$b['nama']);
    });

    if ($exportFormat === 'xlsx') {
        $tanggalAdaData = [];
        $absenPerUser = [];
        foreach ($dataEkspor as $row) {
            $ymd = (string)$row['tanggal'];
            $uid = (int)$row['user_id'];
            $tanggalAdaData[$ymd] = true;
            $absenPerUser[$uid][$ymd] = $row;
        }

        // Kolom tanggal: seluruh tanggal bulan terpilih (1 s/d akhir bulan), dengan Sabtu & Minggu ditandai kolom merah
        $datesMatrix = [];
        for ($d = 1; $d <= $jumlahHariBulan; $d++) {
            $ymd = sprintf('%04d-%02d-%02d', $tahunTerpilih, $bulanNumTerpilih, $d);
            $dow = (int)date('N', strtotime($ymd));
            $datesMatrix[] = [
                'day'   => $d,
                'date'  => $ymd,
                'isRed' => ($dow >= 6),
            ];
        }

        // Daftar baris peserta: peserta terpilih (jika difilter) atau seluruh peserta aktif / yang memiliki data pada bulan terpilih
        $pesertaEkspor = [];
        foreach ($daftarPesertaMagang as $pm) {
            $pmId = (int)$pm['id'];
            if ($filterUserId > 0) {
                if ($pmId !== $filterUserId) {
                    continue;
                }
                $pesertaEkspor[] = $pm;
            } elseif ((int)$pm['status_aktif'] === 1 || isset($absenPerUser[$pmId])) {
                $pesertaEkspor[] = $pm;
            }
        }
        usort($pesertaEkspor, static function (array $a, array $b): int {
            return strcasecmp((string)$a['nama'], (string)$b['nama']);
        });

        $participantsMatrix = [];
        foreach ($pesertaEkspor as $pm) {
            $pmId = (int)$pm['id'];
            $userMap = $absenPerUser[$pmId] ?? [];
            $cells = [];
            foreach ($datesMatrix as $dInfo) {
                $ymd = $dInfo['date'];
                if (!isset($userMap[$ymd])) {
                    continue;
                }
                $rec = $userMap[$ymd];
                $jenisRec = (string)($rec['jenis_kehadiran'] ?? 'hadir');
                if ($jenisRec === 'sakit') {
                    $cells[$ymd] = [
                        'in'       => 'Sakit',
                        'out'      => 'Sakit',
                        'inStyle'  => 9,
                        'outStyle' => 9,
                    ];
                } elseif ($jenisRec === 'izin') {
                    $cells[$ymd] = [
                        'in'       => 'Izin',
                        'out'      => 'Izin',
                        'inStyle'  => 10,
                        'outStyle' => 10,
                    ];
                } else {
                    $jamIn = !empty($rec['jam_masuk_wib']) ? substr((string)$rec['jam_masuk_wib'], 0, 5) : '-';
                    $jamOut = !empty($rec['jam_pulang_wib']) ? substr((string)$rec['jam_pulang_wib'], 0, 5) : '-';
                    $isPulangAwal = (($rec['status_pulang'] ?? '') === 'Pulang Lebih Awal');
                    $cells[$ymd] = [
                        'in'       => $jamIn,
                        'out'      => $jamOut,
                        'inStyle'  => 6,
                        'outStyle' => $isPulangAwal ? 8 : 6,
                    ];
                }
            }
            $participantsMatrix[] = [
                'nama'  => (string)$pm['nama'],
                'cells' => $cells,
            ];
        }

        $namaFileXlsx = 'rekap_absensi_magang_bekasi_' . strtolower($namaBulanTerpilih) . '_' . $tahunTerpilih . '.xlsx';
        $legendNote = 'Keterangan: Jam IN/OUT dalam WIB (HH:MM). Kolom merah menandakan hari Sabtu & Minggu. Sel OUT berwarna kuning menandakan Pulang Lebih Awal sebelum target kompensasi.';
        XlsxExporter::downloadMonthlyMatrix(
            $namaFileXlsx,
            $namaBulanTerpilih,
            'REKAP ABSENSI MAGANG BEKASI',
            strtoupper($namaBulanTerpilih . ' ' . $tahunTerpilih),
            $datesMatrix,
            $participantsMatrix,
            $legendNote
        );
    }

    $headersCsv = ['Tanggal', 'Nama', 'Status Kehadiran', 'Jam Masuk', 'Jam Pulang'];
    $namaFileCsv = 'rekap_absensi_magang_bekasi_' . strtolower($namaBulanTerpilih) . '_' . $tahunTerpilih . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $namaFileCsv . '"');
    echo "\xEF\xBB\xBF";

    $out = fopen('php://output', 'w');
    fputcsv($out, $headersCsv);
    foreach ($dataEkspor as $row) {
        $isHadir = ($row['jenis_kehadiran'] === 'hadir');
        $statusCsv = ucfirst((string)$row['jenis_kehadiran']);
        if ($isHadir && ($row['status_pulang'] ?? '') === 'Pulang Lebih Awal') {
            $statusCsv = 'Hadir (Pulang Duluan)';
        }
        fputcsv($out, [
            amanUntukCsv($row['tanggal']),
            amanUntukCsv($row['nama']),
            amanUntukCsv($statusCsv),
            amanUntukCsv(($isHadir && !empty($row['jam_masuk_wib'])) ? substr((string)$row['jam_masuk_wib'], 0, 5) : '-'),
            amanUntukCsv(($isHadir && !empty($row['jam_pulang_wib'])) ? substr((string)$row['jam_pulang_wib'], 0, 5) : '-')
        ]);
    }
    fclose($out);
    exit;
}

// Ringkasan angka operasional (berdasarkan bulan terpilih)
$isBulanIni = ($bulanTerpilih === $bulanIniYm);
$totalPesertaAktif = count($pesertaAktif);
$jumlahHadir = 0;
$jumlahSakit = 0;
$jumlahIzin = 0;
$jumlahTelat = 0;
$jumlahPulangAwal = 0;
$jumlahLuarRadius = 0;
$userIdsTercatatHariIni = [];

foreach ($daftarKehadiran as $r) {
    if ((string)$r['tanggal'] === $tanggalHariIni) {
        $userIdsTercatatHariIni[(int)$r['user_id']] = true;
    }
    if ($r['jenis_kehadiran'] === 'sakit') {
        $jumlahSakit++;
    } elseif ($r['jenis_kehadiran'] === 'izin') {
        $jumlahIzin++;
    } else {
        $jumlahHadir++;
        if ((int)$r['menit_telat'] > 0) {
            $jumlahTelat++;
        }
        if (($r['status_pulang'] ?? '') === 'Pulang Lebih Awal') {
            $jumlahPulangAwal++;
        }
        if ($r['status_lokasi_masuk'] === 'Luar Radius' || $r['status_lokasi_pulang'] === 'Luar Radius') {
            $jumlahLuarRadius++;
        }
    }
}

// Hitung peserta aktif yang belum absen hari ini saat melihat bulan berjalan tanpa filter sempit
$pesertaBelumAbsen = [];
if ($isBulanIni && $filterUserId === 0 && $filterJenis === '' && $filterLokasi === '') {
    foreach ($pesertaAktif as $p) {
        if (!isset($userIdsTercatatHariIni[(int)$p['id']])) {
            $pesertaBelumAbsen[] = $p;
        }
    }
}

$queryFilterSaatIni = http_build_query([
    'tab'     => 'kehadiran',
    'bulan'   => $bulanTerpilih,
    'user_id' => $filterUserId,
    'jenis'   => $filterJenis,
    'lokasi'  => $filterLokasi
]);
$urlEksporXlsx = 'admin_dashboard.php?' . $queryFilterSaatIni . '&export=xlsx';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Admin | Absensi Magang BPKK Bekasi</title>
    <link rel="stylesheet" href="assets/css/app.css?v=8">
</head>
<body>
    <a href="#main-content" class="skip-link">Langsung ke konten utama</a>

    <header class="topbar">
        <div class="topbar-inner admin-shell-width">
            <div class="brand-lockup">
                <img
                    src="assets/img/logo-kemnaker.png"
                    alt="Logo Kemnaker"
                    width="66"
                    height="44"
                    fetchpriority="high"
                >
                <div class="brand-meta">
                    <h1>Panel Admin Absensi Magang</h1>
                    <p><?= htmlspecialchars(OFFICE_NAME) ?> · Masuk sebagai <?= htmlspecialchars($adminNama) ?></p>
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

    <nav class="admin-nav-bar" aria-label="Menu utama admin">
        <div class="admin-nav-inner">
            <a
                href="admin_dashboard.php?tab=kehadiran"
                class="nav-tab <?= $tab === 'kehadiran' ? 'is-active' : '' ?>"
                <?= $tab === 'kehadiran' ? 'aria-current="page"' : '' ?>
            >
                <span>Rekap Kehadiran</span>
                <span class="nav-count tabular"><?= count($daftarKehadiran) ?></span>
            </a>
            <a
                href="admin_dashboard.php?tab=peserta"
                class="nav-tab <?= $tab === 'peserta' ? 'is-active' : '' ?>"
                <?= $tab === 'peserta' ? 'aria-current="page"' : '' ?>
            >
                <span>Kelola Peserta</span>
                <span class="nav-count tabular"><?= count($daftarPesertaMagang) ?></span>
            </a>
            <a
                href="admin_dashboard.php?tab=pengaturan"
                class="nav-tab <?= $tab === 'pengaturan' ? 'is-active' : '' ?>"
                <?= $tab === 'pengaturan' ? 'aria-current="page"' : '' ?>
            >
                <span>Jam Kerja &amp; Radius</span>
            </a>
            <a
                href="admin_dashboard.php?tab=admin"
                class="nav-tab <?= $tab === 'admin' ? 'is-active' : '' ?>"
                <?= $tab === 'admin' ? 'aria-current="page"' : '' ?>
            >
                <span>Akun Admin</span>
                <span class="nav-count tabular"><?= count($daftarAdmin) ?></span>
            </a>
        </div>
    </nav>

    <main id="main-content" class="app-main admin-shell-width">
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

        <?php if ($tab === 'kehadiran'): ?>
            <section class="today-band" aria-labelledby="ringkasan-heading">
                <div class="today-head">
                    <div>
                        <h2 id="ringkasan-heading">
                            Ringkasan Kehadiran (<?= htmlspecialchars($labelBulanAktif) ?>)
                        </h2>
                        <p class="today-meta">
                            Pantau kehadiran bulanan, ketepatan waktu, validasi radius GPS, dan bukti foto peserta magang.
                        </p>
                    </div>
                    <div class="schedule-pill-group tabular">
                        <span class="schedule-item">Batas Masuk: <strong><?= htmlspecialchars(substr($setting['jam_masuk_batas'], 0, 5)) ?> WIB</strong></span>
                        <span class="schedule-item">Radius: <strong><?= (int)$setting['radius_meter'] ?> m</strong></span>
                    </div>
                </div>

                <div class="summary-grid tabular">
                    <div class="summary-cell">
                        <span class="cell-label">Total Catatan Bulan Ini</span>
                        <span class="cell-value"><?= count($daftarKehadiran) ?></span>
                        <span class="cell-sub"><?= $totalPesertaAktif ?> peserta aktif · <?= htmlspecialchars($labelBulanAktif) ?></span>
                    </div>
                    <div class="summary-cell">
                        <span class="cell-label">Hadir</span>
                        <span class="cell-value"><?= $jumlahHadir ?></span>
                        <span class="cell-sub">
                            <?= $jumlahTelat ?> terlambat<?= $jumlahPulangAwal > 0 ? ' · ' . $jumlahPulangAwal . ' pulang duluan' : '' ?> · <?= $jumlahLuarRadius ?> luar radius
                        </span>
                    </div>
                    <div class="summary-cell">
                        <span class="cell-label">Sakit &amp; Izin</span>
                        <span class="cell-value"><?= $jumlahSakit + $jumlahIzin ?></span>
                        <span class="cell-sub"><?= $jumlahSakit ?> sakit · <?= $jumlahIzin ?> izin</span>
                    </div>
                    <div class="summary-cell">
                        <span class="cell-label"><?= $isBulanIni ? 'Belum Absen Hari Ini' : 'Di Luar Radius' ?></span>
                        <span class="cell-value"><?= $isBulanIni ? count($pesertaBelumAbsen) : $jumlahLuarRadius ?></span>
                        <span class="cell-sub"><?= $isBulanIni ? 'Peserta aktif pada ' . htmlspecialchars($tanggalHariIni) : 'Perlu tinjauan lokasi' ?></span>
                    </div>
                </div>
            </section>

            <?php if ($isBulanIni && count($pesertaBelumAbsen) > 0): ?>
                <section class="missing-strip" aria-labelledby="belum-absen-heading">
                    <h2 id="belum-absen-heading" class="missing-strip-title">
                        Peserta Aktif Belum Absen Hari Ini (<?= htmlspecialchars($tanggalHariIni) ?> · <?= count($pesertaBelumAbsen) ?> orang)
                    </h2>
                    <ul class="missing-list">
                        <?php foreach ($pesertaBelumAbsen as $p): ?>
                            <li>
                                <strong><?= htmlspecialchars($p['nama']) ?></strong>
                                <?php if (!empty($p['asal_kampus'])): ?>
                                    <span>(<?= htmlspecialchars($p['asal_kampus']) ?>)</span>
                                <?php endif; ?>
                                <button
                                    type="button"
                                    class="btn btn-secondary btn-xs btn-open-izin"
                                    data-user-id="<?= (int)$p['id'] ?>"
                                    data-tanggal="<?= htmlspecialchars($tanggalHariIni) ?>"
                                >Tandai Izin</button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <section class="panel section-block" aria-labelledby="filter-heading">
                <div class="panel-header-row">
                    <div>
                        <h2 id="filter-heading">Filter Data Kehadiran (Per Bulan)</h2>
                        <p>Pilih bulan, tahun, dan nama peserta untuk menampilkan data kehadiran serta mengunduh format Excel bulanan.</p>
                    </div>
                    <a href="<?= htmlspecialchars($urlEksporXlsx) ?>" class="btn btn-primary">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                            <polyline points="7 10 12 15 17 10"/>
                            <line x1="12" y1="15" x2="12" y2="3"/>
                        </svg>
                        <span>Unduh Rekap <?= htmlspecialchars($labelBulanAktif) ?> (.xlsx)</span>
                    </a>
                </div>

                <form method="GET" action="admin_dashboard.php">
                    <input type="hidden" name="tab" value="kehadiran">
                    <div class="filter-grid-compact">
                        <div class="field">
                            <label for="filter_bulan_num">Bulan</label>
                            <select id="filter_bulan_num" name="bulan_num">
                                <?php foreach ($daftarNamaBulan as $numBln => $namaBln): ?>
                                    <option value="<?= $numBln ?>" <?= $bulanNumTerpilih === $numBln ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($namaBln) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="filter_tahun">Tahun</label>
                            <select id="filter_tahun" name="tahun">
                                <?php foreach ($daftarTahunPilihan as $thn): ?>
                                    <option value="<?= (int)$thn ?>" <?= $tahunTerpilih === (int)$thn ? 'selected' : '' ?>>
                                        <?= (int)$thn ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="filter_user">Peserta</label>
                            <select id="filter_user" name="user_id">
                                <option value="0">Semua Peserta</option>
                                <?php foreach ($semuaPengguna as $u): ?>
                                    <?php if ($u['role'] === 'magang'): ?>
                                        <option value="<?= (int)$u['id'] ?>" <?= $filterUserId === (int)$u['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($u['nama']) ?>
                                        </option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="filter-actions">
                        <a href="admin_dashboard.php?tab=kehadiran" class="btn btn-secondary btn-sm">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="23 4 23 10 17 10"/>
                                <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>
                            </svg>
                            <span>Reset Filter</span>
                        </a>
                        <button type="submit" class="btn btn-primary">Terapkan Filter</button>
                    </div>
                </form>
            </section>

            <?php
                $kehadiranPerTanggal = [];
                foreach ($daftarKehadiran as $itemK) {
                    $tglKey = (string)$itemK['tanggal'];
                    $kehadiranPerTanggal[$tglKey][] = $itemK;
                }
            ?>
            <section class="panel panel-primary section-block" aria-labelledby="tabel-kehadiran-heading">
                <div class="panel-header-row">
                    <div>
                        <h2 id="tabel-kehadiran-heading">Daftar Kehadiran Peserta</h2>
                        <p class="tabular">Menampilkan <?= count($daftarKehadiran) ?> catatan sesuai filter aktif.</p>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="data-table tabular">
                        <thead>
                            <tr>
                                <th scope="col">Peserta</th>
                                <th scope="col">Kehadiran</th>
                                <th scope="col">Jam (WIB)</th>
                                <th scope="col">Bukti &amp; GPS</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$kehadiranPerTanggal): ?>
                            <tr>
                                <td colspan="4" class="empty-table">
                                    Belum ada data kehadiran pada bulan <?= htmlspecialchars($labelBulanAktif) ?> untuk filter yang dipilih. Ubah bulan atau klik Reset Filter untuk melihat data lain.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($kehadiranPerTanggal as $tglGrup => $barisGrup): ?>
                                <tr class="date-group-row">
                                    <td colspan="4">
                                        <?= htmlspecialchars(formatTanggalGrupId($tglGrup)) ?> (<?= count($barisGrup) ?> Catatan)
                                    </td>
                                </tr>
                                <?php foreach ($barisGrup as $row): ?>
                                    <?php
                                        $fotoMasuk = pathFotoAman($row['foto_masuk_path']);
                                        $fotoPulang = pathFotoAman($row['foto_pulang_path']);
                                        $fotoSurat = pathFotoAman($row['foto_surat_sakit_path']);
                                        $fotoIzin = pathFotoAman($row['foto_bukti_izin_path'] ?? null);
                                        $rowIdInt = (int)$row['id'];
                                        $fotoItems = [];
                                        if ($fotoMasuk) {
                                            $fotoItems[] = [
                                                'key'    => 'masuk',
                                                'label'  => 'Foto Masuk',
                                                'title'  => 'Bukti Foto Absen Masuk',
                                                'src'    => 'view_foto.php?id=' . $rowIdInt . '&tipe=masuk',
                                                'waktu'  => ($row['jam_masuk_wib'] ? $row['jam_masuk_wib'] . ' WIB' : '-'),
                                                'lokasi' => ($row['status_lokasi_masuk'] ?: '-') . ($row['jarak_masuk_meter'] !== null ? ' (' . formatJarakRingkas($row['jarak_masuk_meter']) . ')' : ''),
                                                'info'   => formatDurasiTelatRingkas((int)$row['menit_telat']),
                                            ];
                                        }
                                        if ($fotoPulang) {
                                            $fotoItems[] = [
                                                'key'    => 'pulang',
                                                'label'  => 'Foto Pulang',
                                                'title'  => 'Bukti Foto Absen Pulang',
                                                'src'    => 'view_foto.php?id=' . $rowIdInt . '&tipe=pulang',
                                                'waktu'  => ($row['jam_pulang_wib'] ? $row['jam_pulang_wib'] . ' WIB' : '-'),
                                                'lokasi' => ($row['status_lokasi_pulang'] ?: '-') . ($row['jarak_pulang_meter'] !== null ? ' (' . formatJarakRingkas($row['jarak_pulang_meter']) . ')' : ''),
                                                'info'   => (string)$row['status_pulang'] . (!empty($row['target_jam_pulang_wib']) ? ' (target ' . substr((string)$row['target_jam_pulang_wib'], 0, 5) . ' WIB)' : ''),
                                            ];
                                        }
                                        if ($fotoSurat) {
                                            $fotoItems[] = [
                                                'key'    => 'sakit',
                                                'label'  => 'Surat Dokter',
                                                'title'  => 'Bukti Surat Keterangan Sakit',
                                                'src'    => 'view_foto.php?id=' . $rowIdInt . '&tipe=sakit',
                                                'waktu'  => 'Pengajuan Sakit',
                                                'lokasi' => 'Lampiran Surat Dokter',
                                                'info'   => (string)($row['keterangan_sakit'] ?: '-'),
                                            ];
                                        }
                                        if ($fotoIzin) {
                                            $fotoItems[] = [
                                                'key'    => 'izin',
                                                'label'  => 'Bukti Chat',
                                                'title'  => 'Bukti Foto Chat Konfirmasi Izin',
                                                'src'    => 'view_foto.php?id=' . $rowIdInt . '&tipe=izin',
                                                'waktu'  => 'Pengajuan Izin',
                                                'lokasi' => 'Bukti Chat Konfirmasi ke Admin',
                                                'info'   => (string)($row['keterangan_izin'] ?: ($row['catatan_admin'] ?: '-')),
                                            ];
                                        }
                                        $fotoItemsJson = json_encode($fotoItems, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                                        $jenisTagClass = 'success';
                                        if ($row['jenis_kehadiran'] === 'sakit') {
                                            $jenisTagClass = 'warn';
                                        } elseif ($row['jenis_kehadiran'] === 'izin') {
                                            $jenisTagClass = 'info';
                                        }

                                        // Ringkasan 1 baris untuk kolom Jam (WIB)
                                        $jamMasukSingkat = !empty($row['jam_masuk_wib']) ? substr((string)$row['jam_masuk_wib'], 0, 5) : '-';
                                        $jamPulangSingkat = !empty($row['jam_pulang_wib']) ? substr((string)$row['jam_pulang_wib'], 0, 5) : 'Belum Pulang';
                                        $detailJamBagian = [];
                                        $adaPeringatanJam = false;

                                        if ($row['jenis_kehadiran'] === 'hadir') {
                                            $menitTelatRow = (int)$row['menit_telat'];
                                            if ($menitTelatRow > 0) {
                                                $detailJamBagian[] = formatDurasiTelatRingkas($menitTelatRow);
                                                $adaPeringatanJam = true;
                                            } else {
                                                $detailJamBagian[] = 'Tepat waktu';
                                            }

                                            if (($row['status_pulang'] ?? '') === 'Pulang Lebih Awal') {
                                                $detailJamBagian[] = 'Pulang Lebih Awal';
                                                $adaPeringatanJam = true;
                                            }

                                            if (($row['status_lokasi_masuk'] ?? '') === 'Luar Radius') {
                                                $jarakTxt = $row['jarak_masuk_meter'] !== null ? ' (' . formatJarakRingkas($row['jarak_masuk_meter']) . ')' : '';
                                                $detailJamBagian[] = 'Luar radius' . $jarakTxt;
                                                $adaPeringatanJam = true;
                                            } elseif (($row['status_lokasi_pulang'] ?? '') === 'Luar Radius') {
                                                $jarakTxt = $row['jarak_pulang_meter'] !== null ? ' (' . formatJarakRingkas($row['jarak_pulang_meter']) . ')' : '';
                                                $detailJamBagian[] = 'Pulang luar radius' . $jarakTxt;
                                                $adaPeringatanJam = true;
                                            } elseif (!$adaPeringatanJam && ($row['status_lokasi_masuk'] ?? '') === 'Dalam Radius') {
                                                $jarakTxt = $row['jarak_masuk_meter'] !== null ? ' (' . formatJarakRingkas($row['jarak_masuk_meter']) . ')' : '';
                                                $detailJamBagian[] = 'Dalam radius' . $jarakTxt;
                                            }
                                        }
                                    ?>
                                    <tr>
                                        <td data-label="Peserta">
                                            <div class="cell-stack">
                                                <strong><?= htmlspecialchars($row['nama']) ?></strong>
                                                <span class="cell-muted"><?= htmlspecialchars($row['asal_kampus'] ?: 'Kampus belum diisi') ?></span>
                                            </div>
                                        </td>
                                        <td data-label="Kehadiran">
                                            <div class="cell-stack">
                                                <span>
                                                    <span class="status-tag <?= $jenisTagClass ?>">
                                                        <?= htmlspecialchars(ucfirst($row['jenis_kehadiran'])) ?>
                                                    </span>
                                                </span>
                                                <?php if ($row['jenis_kehadiran'] === 'sakit' && !empty($row['keterangan_sakit'])): ?>
                                                    <span class="cell-muted"><?= htmlspecialchars($row['keterangan_sakit']) ?></span>
                                                <?php elseif ($row['jenis_kehadiran'] === 'izin'): ?>
                                                    <?php
                                                        $ketIzinAdmin = !empty($row['keterangan_izin'])
                                                            ? (string)$row['keterangan_izin']
                                                            : (string)($row['catatan_admin'] ?? '');
                                                        $sumberIzin = $fotoIzin ? '' : ' (ditandai admin)';
                                                        $teksIzinSub = $ketIzinAdmin !== ''
                                                            ? $ketIzinAdmin . $sumberIzin
                                                            : ($fotoIzin ? 'Pengajuan peserta' : 'Ditandai admin');
                                                    ?>
                                                    <span class="cell-muted"><?= htmlspecialchars($teksIzinSub) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td data-label="Jam (WIB)">
                                            <?php if ($row['jenis_kehadiran'] === 'sakit' || $row['jenis_kehadiran'] === 'izin'): ?>
                                                <span class="cell-muted">- / -</span>
                                            <?php else: ?>
                                                <div class="cell-stack">
                                                    <strong><?= htmlspecialchars($jamMasukSingkat . ' / ' . $jamPulangSingkat) ?></strong>
                                                    <?php if ($detailJamBagian): ?>
                                                        <span class="<?= $adaPeringatanJam ? 'cell-note-warn' : 'cell-note-ok' ?>">
                                                            <?= htmlspecialchars(implode(' · ', $detailJamBagian)) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="Bukti & GPS">
                                            <div class="evidence-group">
                                                <?php if ($row['jenis_kehadiran'] === 'sakit'): ?>
                                                    <?php if ($fotoSurat): ?>
                                                        <button
                                                            type="button"
                                                            class="btn btn-secondary btn-sm btn-preview-photo"
                                                            data-active-key="sakit"
                                                            data-peserta="<?= htmlspecialchars($row['nama']) ?>"
                                                            data-tanggal="<?= htmlspecialchars($row['tanggal']) ?>"
                                                            data-photos="<?= htmlspecialchars($fotoItemsJson) ?>"
                                                        >
                                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                                                <polyline points="14 2 14 8 20 8"/>
                                                                <line x1="16" y1="13" x2="8" y2="13"/>
                                                                <line x1="16" y1="17" x2="8" y2="17"/>
                                                            </svg>
                                                            <span>Surat Dokter</span>
                                                        </button>
                                                    <?php else: ?>
                                                        <span class="cell-muted">-</span>
                                                    <?php endif; ?>
                                                <?php elseif ($row['jenis_kehadiran'] === 'izin'): ?>
                                                    <?php if ($fotoIzin): ?>
                                                        <button
                                                            type="button"
                                                            class="btn btn-secondary btn-sm btn-preview-photo"
                                                            data-active-key="izin"
                                                            data-peserta="<?= htmlspecialchars($row['nama']) ?>"
                                                            data-tanggal="<?= htmlspecialchars($row['tanggal']) ?>"
                                                            data-photos="<?= htmlspecialchars($fotoItemsJson) ?>"
                                                        >
                                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                                                                <circle cx="12" cy="13" r="4"/>
                                                            </svg>
                                                            <span>Bukti Chat</span>
                                                        </button>
                                                    <?php else: ?>
                                                        <span class="cell-muted">-</span>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <?php if ($fotoMasuk): ?>
                                                        <button
                                                            type="button"
                                                            class="btn btn-secondary btn-sm btn-preview-photo"
                                                            data-active-key="masuk"
                                                            data-peserta="<?= htmlspecialchars($row['nama']) ?>"
                                                            data-tanggal="<?= htmlspecialchars($row['tanggal']) ?>"
                                                            data-photos="<?= htmlspecialchars($fotoItemsJson) ?>"
                                                        >
                                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                                                                <circle cx="12" cy="13" r="4"/>
                                                            </svg>
                                                            <span>Foto Masuk</span>
                                                        </button>
                                                    <?php endif; ?>
                                                    <?php if ($fotoPulang): ?>
                                                        <button
                                                            type="button"
                                                            class="btn btn-secondary btn-sm btn-preview-photo"
                                                            data-active-key="pulang"
                                                            data-peserta="<?= htmlspecialchars($row['nama']) ?>"
                                                            data-tanggal="<?= htmlspecialchars($row['tanggal']) ?>"
                                                            data-photos="<?= htmlspecialchars($fotoItemsJson) ?>"
                                                        >
                                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                                <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                                                                <circle cx="12" cy="13" r="4"/>
                                                            </svg>
                                                            <span>Foto Pulang</span>
                                                        </button>
                                                    <?php endif; ?>
                                                    <?php if (!$fotoMasuk && !$fotoPulang): ?>
                                                        <span class="cell-muted">-</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

        <?php elseif ($tab === 'peserta'): ?>
            <div class="user-work-grid">
                <section class="panel panel-primary" aria-labelledby="daftar-peserta-heading">
                    <div class="panel-header">
                        <h2 id="daftar-peserta-heading">Daftar Peserta Magang</h2>
                        <p>Kelola status aktif, data kampus/penempatan, atur ulang password, atau hapus akun peserta yang selesai magang.</p>
                    </div>

                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th scope="col">Nama &amp; Username</th>
                                    <th scope="col">Kampus &amp; Penempatan</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Tindakan</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$daftarPesertaMagang): ?>
                                <tr>
                                    <td colspan="4" class="empty-table">Belum ada akun peserta magang terdaftar.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($daftarPesertaMagang as $u): ?>
                                    <tr>
                                        <td data-label="Nama & Username">
                                            <div class="cell-stack">
                                                <strong><?= htmlspecialchars($u['nama']) ?></strong>
                                                <span class="cell-muted">@<?= htmlspecialchars($u['username']) ?></span>
                                            </div>
                                        </td>
                                        <td data-label="Kampus & Penempatan">
                                            <div class="cell-stack">
                                                <span><?= htmlspecialchars($u['asal_kampus'] ?: 'Belum diisi') ?></span>
                                                <span class="cell-muted"><?= htmlspecialchars($u['penempatan']) ?></span>
                                            </div>
                                        </td>
                                        <td data-label="Status">
                                            <span class="status-tag <?= (int)$u['status_aktif'] === 1 ? 'success' : 'danger' ?>">
                                                <?= (int)$u['status_aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?>
                                            </span>
                                        </td>
                                        <td data-label="Tindakan">
                                            <div class="row-actions">
                                                <div class="row-action-buttons">
                                                    <form method="POST" action="admin_dashboard.php?tab=peserta">
                                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                                        <input type="hidden" name="aksi" value="toggle_status_user">
                                                        <input type="hidden" name="tab" value="peserta">
                                                        <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">
                                                        <input type="hidden" name="status_baru" value="<?= (int)$u['status_aktif'] === 1 ? 0 : 1 ?>">
                                                        <button type="submit" class="btn btn-secondary btn-sm">
                                                            <?= (int)$u['status_aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?>
                                                        </button>
                                                    </form>
                                                    <button
                                                        type="button"
                                                        class="btn btn-danger-ghost btn-sm btn-open-delete-user"
                                                        data-user-id="<?= (int)$u['id'] ?>"
                                                        data-user-name="<?= htmlspecialchars($u['nama']) ?>"
                                                        data-user-username="<?= htmlspecialchars($u['username']) ?>"
                                                        data-attendance-count="<?= (int)$u['total_kehadiran'] ?>"
                                                        data-photo-count="<?= (int)$u['total_foto'] ?>"
                                                        data-return-tab="peserta"
                                                    >
                                                        Hapus Akun
                                                    </button>
                                                </div>

                                                <details class="row-disclosure">
                                                    <summary>Edit Profil</summary>
                                                    <div class="row-disclosure-body">
                                                        <form method="POST" action="admin_dashboard.php?tab=peserta">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                                            <input type="hidden" name="aksi" value="edit_user">
                                                            <input type="hidden" name="tab" value="peserta">
                                                            <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">

                                                            <div class="field">
                                                                <label for="edit_nama_<?= (int)$u['id'] ?>">Nama Lengkap</label>
                                                                <input type="text" id="edit_nama_<?= (int)$u['id'] ?>" name="nama" value="<?= htmlspecialchars($u['nama']) ?>" required>
                                                            </div>
                                                            <div class="field">
                                                                <label for="edit_username_<?= (int)$u['id'] ?>">Username</label>
                                                                <input type="text" id="edit_username_<?= (int)$u['id'] ?>" name="username" value="<?= htmlspecialchars($u['username']) ?>" required>
                                                            </div>
                                                            <div class="field">
                                                                <label for="edit_kampus_<?= (int)$u['id'] ?>">Asal Kampus</label>
                                                                <input type="text" id="edit_kampus_<?= (int)$u['id'] ?>" name="asal_kampus" value="<?= htmlspecialchars($u['asal_kampus'] ?? '') ?>">
                                                            </div>
                                                            <div class="field">
                                                                <label for="edit_penempatan_<?= (int)$u['id'] ?>">Penempatan</label>
                                                                <input type="text" id="edit_penempatan_<?= (int)$u['id'] ?>" name="penempatan" value="<?= htmlspecialchars($u['penempatan']) ?>" required>
                                                            </div>
                                                            <button type="submit" class="btn btn-primary btn-sm">Simpan Profil</button>
                                                        </form>
                                                    </div>
                                                </details>

                                                <details class="row-disclosure">
                                                    <summary>Reset Password</summary>
                                                    <div class="row-disclosure-body">
                                                        <form method="POST" action="admin_dashboard.php?tab=peserta">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                                            <input type="hidden" name="aksi" value="reset_password_user">
                                                            <input type="hidden" name="tab" value="peserta">
                                                            <input type="hidden" name="target_user_id" value="<?= (int)$u['id'] ?>">

                                                            <div class="field">
                                                                <label for="reset_pw_<?= (int)$u['id'] ?>">Password Baru (min. 6 karakter)</label>
                                                                <input type="password" id="reset_pw_<?= (int)$u['id'] ?>" name="password_reset" required minlength="6" autocomplete="new-password">
                                                            </div>
                                                            <button type="submit" class="btn btn-secondary btn-sm">Simpan Password</button>
                                                        </form>
                                                    </div>
                                                </details>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="panel" aria-labelledby="tambah-peserta-heading">
                    <div class="panel-header">
                        <h2 id="tambah-peserta-heading">Tambah Peserta Magang</h2>
                        <p>Daftarkan peserta magang baru agar dapat mencatat kehadiran melalui halaman login.</p>
                    </div>

                    <form method="POST" action="admin_dashboard.php?tab=peserta">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="aksi" value="tambah_user">
                        <input type="hidden" name="tab" value="peserta">
                        <input type="hidden" name="role" value="magang">

                        <div class="field">
                            <label for="nama_baru">Nama Lengkap</label>
                            <input type="text" id="nama_baru" name="nama" placeholder="Contoh: Rina Kartika" required>
                            <p class="field-hint">Nama ini digunakan peserta saat masuk pada halaman login.</p>
                        </div>

                        <div class="field">
                            <label for="username_baru">Username (opsional)</label>
                            <input type="text" id="username_baru" name="username" placeholder="Otomatis dari nama jika dikosongkan">
                        </div>

                        <div class="field">
                            <label for="kampus_baru">Asal Kampus</label>
                            <input type="text" id="kampus_baru" name="asal_kampus" placeholder="Contoh: Universitas Bhayangkara">
                        </div>

                        <div class="field">
                            <label for="penempatan_baru">Penempatan</label>
                            <input type="text" id="penempatan_baru" name="penempatan" value="BPKK Bekasi" required>
                        </div>

                        <div class="field">
                            <label for="password_baru_user">Password Awal</label>
                            <input type="password" id="password_baru_user" name="password" required minlength="6" autocomplete="new-password">
                            <p class="field-hint">Minimal 6 karakter. Peserta dapat mengubahnya sendiri setelah login.</p>
                        </div>

                        <button type="submit" class="btn btn-primary btn-block">Tambah Peserta</button>
                    </form>
                </section>
            </div>

        <?php elseif ($tab === 'pengaturan'): ?>
            <section class="panel panel-primary section-block" aria-labelledby="pengaturan-lokasi-heading">
                <div class="panel-header-row">
                    <div>
                        <h2 id="pengaturan-lokasi-heading">Pengaturan Jam Kerja &amp; Radius</h2>
                        <p>Titik lokasi kantor sudah dikunci tetap di BPKK Bekasi. Admin cukup mengatur radius dan batas jam kerja bila diperlukan.</p>
                    </div>
                    <a href="<?= htmlspecialchars(OFFICE_MAPS_URL) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                            <circle cx="12" cy="10" r="3"/>
                        </svg>
                        <span>Lihat Lokasi di Google Maps</span>
                    </a>
                </div>

                <div class="utility-well" style="margin-bottom: 16px;">
                    <div class="well-head">
                        <span class="well-title">Titik Lokasi Tetap (Terkunci)</span>
                    </div>
                    <div class="gps-readout tabular is-ok">
                        <?= htmlspecialchars(OFFICE_NAME) ?> · Koordinat <?= htmlspecialchars(number_format(OFFICE_LAT, 7, '.', '')) ?>, <?= htmlspecialchars(number_format(OFFICE_LNG, 7, '.', '')) ?>
                    </div>
                </div>

                <form method="POST" action="admin_dashboard.php?tab=pengaturan">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="aksi" value="update_settings">
                    <input type="hidden" name="tab" value="pengaturan">

                    <div class="settings-grid">
                        <div class="field">
                            <label for="radius_meter">Radius Diizinkan (meter)</label>
                            <input type="number" id="radius_meter" name="radius_meter" class="tabular" min="10" max="50000" value="<?= (int)$setting['radius_meter'] ?>" required>
                            <p class="field-hint">Peserta dengan jarak melebihi batas ini tetap tercatat sebagai "Luar Radius".</p>
                        </div>
                        <div class="field">
                            <label for="jam_masuk_batas">Batas Jam Masuk (WIB)</label>
                            <input type="time" id="jam_masuk_batas" name="jam_masuk_batas" class="tabular" value="<?= htmlspecialchars(substr($setting['jam_masuk_batas'], 0, 5)) ?>" required>
                        </div>
                        <div class="field">
                            <label for="jam_pulang_normal">Jam Pulang Senin - Kamis (WIB)</label>
                            <input type="time" id="jam_pulang_normal" name="jam_pulang_normal" class="tabular" value="<?= htmlspecialchars(substr($setting['jam_pulang_normal'], 0, 5)) ?>" required>
                            <p class="field-hint">Target jam pulang akan bergeser otomatis sesuai menit keterlambatan masuk.</p>
                        </div>
                        <div class="field">
                            <label for="jam_pulang_jumat">Jam Pulang Hari Jumat (WIB)</label>
                            <input type="time" id="jam_pulang_jumat" name="jam_pulang_jumat" class="tabular" value="<?= htmlspecialchars(substr($setting['jam_pulang_jumat'] ?? '16:30:00', 0, 5)) ?>" required>
                            <p class="field-hint">Otomatis digunakan setiap hari Jumat sebagai dasar perhitungan target jam pulang.</p>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary">Simpan Pengaturan</button>
                </form>
            </section>

        <?php elseif ($tab === 'admin'): ?>
            <div class="user-work-grid">
                <section class="panel panel-primary" aria-labelledby="daftar-admin-heading">
                    <div class="panel-header">
                        <h2 id="daftar-admin-heading">Daftar Akun Admin</h2>
                        <p>Akun penanggung jawab absensi terpisah dari daftar peserta magang.</p>
                    </div>

                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th scope="col">Nama &amp; Username</th>
                                    <th scope="col">Penempatan</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Tindakan</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($daftarAdmin as $adm): ?>
                                <?php $isSelf = ((int)$adm['id'] === $adminId); ?>
                                <tr>
                                    <td data-label="Nama & Username">
                                        <div class="cell-stack">
                                            <strong><?= htmlspecialchars($adm['nama']) ?></strong>
                                            <span class="cell-muted">@<?= htmlspecialchars($adm['username']) ?><?= $isSelf ? ' (Anda)' : '' ?></span>
                                        </div>
                                    </td>
                                    <td data-label="Penempatan"><?= htmlspecialchars($adm['penempatan']) ?></td>
                                    <td data-label="Status">
                                        <span class="status-tag <?= (int)$adm['status_aktif'] === 1 ? 'success' : 'danger' ?>">
                                            <?= (int)$adm['status_aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?>
                                        </span>
                                    </td>
                                    <td data-label="Tindakan">
                                        <div class="row-actions">
                                            <?php if (!$isSelf): ?>
                                                <div class="row-action-buttons">
                                                    <form method="POST" action="admin_dashboard.php?tab=admin">
                                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                                        <input type="hidden" name="aksi" value="toggle_status_user">
                                                        <input type="hidden" name="tab" value="admin">
                                                        <input type="hidden" name="target_user_id" value="<?= (int)$adm['id'] ?>">
                                                        <input type="hidden" name="status_baru" value="<?= (int)$adm['status_aktif'] === 1 ? 0 : 1 ?>">
                                                        <button type="submit" class="btn btn-secondary btn-sm">
                                                            <?= (int)$adm['status_aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?>
                                                        </button>
                                                    </form>
                                                </div>
                                            <?php endif; ?>

                                            <details class="row-disclosure">
                                                <summary>Edit Profil</summary>
                                                <div class="row-disclosure-body">
                                                    <form method="POST" action="admin_dashboard.php?tab=admin">
                                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                                        <input type="hidden" name="aksi" value="edit_user">
                                                        <input type="hidden" name="tab" value="admin">
                                                        <input type="hidden" name="target_user_id" value="<?= (int)$adm['id'] ?>">

                                                        <div class="field">
                                                            <label for="edit_adm_nama_<?= (int)$adm['id'] ?>">Nama Lengkap</label>
                                                            <input type="text" id="edit_adm_nama_<?= (int)$adm['id'] ?>" name="nama" value="<?= htmlspecialchars($adm['nama']) ?>" required>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_adm_username_<?= (int)$adm['id'] ?>">Username</label>
                                                            <input type="text" id="edit_adm_username_<?= (int)$adm['id'] ?>" name="username" value="<?= htmlspecialchars($adm['username']) ?>" required>
                                                        </div>
                                                        <div class="field">
                                                            <label for="edit_adm_penempatan_<?= (int)$adm['id'] ?>">Penempatan</label>
                                                            <input type="text" id="edit_adm_penempatan_<?= (int)$adm['id'] ?>" name="penempatan" value="<?= htmlspecialchars($adm['penempatan']) ?>" required>
                                                        </div>
                                                        <button type="submit" class="btn btn-primary btn-sm">Simpan Profil</button>
                                                    </form>
                                                </div>
                                            </details>

                                            <?php if (!$isSelf): ?>
                                                <details class="row-disclosure">
                                                    <summary>Reset Password</summary>
                                                    <div class="row-disclosure-body">
                                                        <form method="POST" action="admin_dashboard.php?tab=admin">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                                            <input type="hidden" name="aksi" value="reset_password_user">
                                                            <input type="hidden" name="tab" value="admin">
                                                            <input type="hidden" name="target_user_id" value="<?= (int)$adm['id'] ?>">

                                                            <div class="field">
                                                                <label for="reset_adm_pw_<?= (int)$adm['id'] ?>">Password Baru (min. 6 karakter)</label>
                                                                <input type="password" id="reset_adm_pw_<?= (int)$adm['id'] ?>" name="password_reset" required minlength="6" autocomplete="new-password">
                                                            </div>
                                                            <button type="submit" class="btn btn-secondary btn-sm">Simpan Password</button>
                                                        </form>
                                                    </div>
                                                </details>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <div class="cell-stack" style="gap: 16px;">
                    <section class="panel" aria-labelledby="ubah-pw-admin-heading">
                        <div class="panel-header">
                            <h2 id="ubah-pw-admin-heading">Ubah Password Akun Anda</h2>
                            <p>Perbarui password akun admin yang sedang login (<?= htmlspecialchars($adminNama) ?>).</p>
                        </div>

                        <form method="POST" action="admin_dashboard.php?tab=admin">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="aksi" value="ganti_password_admin">
                            <input type="hidden" name="tab" value="admin">

                            <div class="field">
                                <label for="admin_pw_lama">Password Saat Ini</label>
                                <input type="password" id="admin_pw_lama" name="password_lama" required autocomplete="current-password">
                            </div>
                            <div class="field">
                                <label for="admin_pw_baru">Password Baru (min. 6 karakter)</label>
                                <input type="password" id="admin_pw_baru" name="password_baru" required minlength="6" autocomplete="new-password">
                            </div>
                            <div class="field">
                                <label for="admin_pw_konf">Konfirmasi Password Baru</label>
                                <input type="password" id="admin_pw_konf" name="password_konfirmasi" required minlength="6" autocomplete="new-password">
                            </div>
                            <button type="submit" class="btn btn-primary btn-block">Simpan Password Admin</button>
                        </form>
                    </section>

                    <details class="disclosure-panel">
                        <summary>
                            <span>Tambah Akun Admin Baru</span>
                            <span class="summary-sub">Opsional jika ada penanggung jawab lain</span>
                        </summary>
                        <div class="disclosure-body">
                            <form method="POST" action="admin_dashboard.php?tab=admin" style="margin-top: 14px;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="aksi" value="tambah_user">
                                <input type="hidden" name="tab" value="admin">
                                <input type="hidden" name="role" value="admin">

                                <div class="field">
                                    <label for="adm_nama_baru">Nama Lengkap Admin</label>
                                    <input type="text" id="adm_nama_baru" name="nama" placeholder="Contoh: Hendra Wijaya" required>
                                </div>
                                <div class="field">
                                    <label for="adm_username_baru">Username (opsional)</label>
                                    <input type="text" id="adm_username_baru" name="username" placeholder="Otomatis dari nama jika dikosongkan">
                                </div>
                                <div class="field">
                                    <label for="adm_penempatan_baru">Penempatan</label>
                                    <input type="text" id="adm_penempatan_baru" name="penempatan" value="BPKK Bekasi" required>
                                </div>
                                <div class="field">
                                    <label for="adm_password_baru">Password Awal</label>
                                    <input type="password" id="adm_password_baru" name="password" required minlength="6" autocomplete="new-password">
                                </div>
                                <button type="submit" class="btn btn-secondary btn-block">Tambah Admin</button>
                            </form>
                        </div>
                    </details>
                </div>
            </div>
        <?php endif; ?>
    </main>

    <dialog id="photoDialog" class="photo-dialog" aria-labelledby="photoDialogTitle">
        <div class="photo-dialog-head">
            <h3 id="photoDialogTitle">Pratinjau Bukti Foto</h3>
            <button type="button" class="btn btn-secondary btn-sm" id="btnClosePhotoDialog">Tutup</button>
        </div>
        <div class="photo-dialog-body">
            <div id="photoDialogTabs" class="photo-dialog-tabs" role="tablist" aria-label="Pilih bukti foto"></div>
            <img id="photoDialogImg" src="" alt="Bukti foto kehadiran">
            <div id="photoDialogError" class="photo-dialog-error" role="alert">
                Foto tidak dapat dimuat. Pastikan sesi admin masih aktif dan file foto tersedia di server.
            </div>
            <dl class="photo-dialog-meta tabular">
                <div>
                    <dt>Peserta</dt>
                    <dd id="photoMetaPeserta">-</dd>
                </div>
                <div>
                    <dt>Tanggal</dt>
                    <dd id="photoMetaTanggal">-</dd>
                </div>
                <div>
                    <dt>Waktu</dt>
                    <dd id="photoMetaWaktu">-</dd>
                </div>
                <div>
                    <dt>Lokasi / Status</dt>
                    <dd id="photoMetaLokasi">-</dd>
                </div>
            </dl>
            <p id="photoDialogCaption" class="photo-dialog-caption"></p>
        </div>
    </dialog>

    <dialog id="izinDialog" class="photo-dialog" aria-labelledby="izinDialogTitle">
        <div class="photo-dialog-head">
            <h3 id="izinDialogTitle">Tandai Peserta Izin</h3>
            <button type="button" class="btn btn-secondary btn-sm" id="btnCloseIzinDialog">Tutup</button>
        </div>
        <div class="photo-dialog-body">
            <p class="confirm-dialog-note">
                Catat peserta magang yang telah mengonfirmasi izin tidak hadir kepada admin (misalnya acara keluarga, urusan kampus, atau keperluan lain).
            </p>
            <form method="POST" action="admin_dashboard.php?<?= htmlspecialchars($queryFilterSaatIni) ?>" id="formTandaiIzin">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="aksi" value="tandai_izin">
                <input type="hidden" name="tab" value="kehadiran">

                <div class="field">
                    <label for="izinUserId">Peserta Magang</label>
                    <select id="izinUserId" name="target_user_id" required>
                        <option value="">Pilih peserta magang...</option>
                        <?php foreach ($pesertaAktif as $pa): ?>
                            <option value="<?= (int)$pa['id'] ?>">
                                <?= htmlspecialchars($pa['nama']) ?><?= !empty($pa['asal_kampus']) ? ' (' . htmlspecialchars($pa['asal_kampus']) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="izinTanggal">Tanggal Izin</label>
                    <input type="date" id="izinTanggal" name="tanggal_izin" value="<?= htmlspecialchars($tanggalMulai) ?>" required>
                </div>

                <div class="field">
                    <label for="izinAlasan">Alasan / Keterangan Izin</label>
                    <textarea
                        id="izinAlasan"
                        name="alasan_izin"
                        rows="3"
                        maxlength="255"
                        placeholder="Contoh: Izin acara keluarga / bimbingan skripsi (konfirmasi via WA)"
                        required
                    ></textarea>
                </div>

                <div class="confirm-dialog-actions">
                    <button type="button" class="btn btn-secondary" id="btnCancelIzin">Batal</button>
                    <button type="submit" class="btn btn-primary" id="btnConfirmIzin">Simpan Status Izin</button>
                </div>
            </form>
        </div>
    </dialog>

    <dialog id="deleteUserDialog" class="photo-dialog" aria-labelledby="deleteDialogTitle">
        <div class="photo-dialog-head">
            <h3 id="deleteDialogTitle">Hapus Akun Permanen</h3>
            <button type="button" class="btn btn-secondary btn-sm" id="btnCloseDeleteDialog">Tutup</button>
        </div>
        <div class="photo-dialog-body">
            <div class="alert alert-error" role="alert">
                <span id="deleteDialogWarning">
                    Menghapus akun akan menghapus seluruh data kehadiran dan semua foto absensi yang tersimpan secara permanen.
                </span>
            </div>
            <p class="confirm-dialog-note">
                Gunakan fitur ini untuk peserta yang telah selesai masa magangnya. Disarankan mengunduh rekap <strong>.xlsx</strong> terlebih dahulu sebelum menghapus. Jika hanya ingin menghentikan akses login tanpa menghapus riwayat dan foto, pilih tombol <strong>Nonaktifkan</strong>.
            </p>
            <form method="POST" action="admin_dashboard.php?tab=peserta" id="formDeleteUser">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="aksi" value="hapus_user">
                <input type="hidden" name="tab" id="deleteReturnTab" value="peserta">
                <input type="hidden" name="target_user_id" id="deleteTargetUserId" value="">
                <div class="confirm-dialog-actions">
                    <button type="button" class="btn btn-secondary" id="btnCancelDeleteUser">Batal</button>
                    <button type="submit" class="btn btn-danger-solid" id="btnConfirmDeleteUser">Ya, Hapus Permanen</button>
                </div>
            </form>
        </div>
    </dialog>

    <script>
    (function () {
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

        const dialog = document.getElementById('photoDialog');
        const dialogImg = document.getElementById('photoDialogImg');
        const dialogErr = document.getElementById('photoDialogError');
        const dialogTitle = document.getElementById('photoDialogTitle');
        const dialogTabs = document.getElementById('photoDialogTabs');
        const dialogCaption = document.getElementById('photoDialogCaption');
        const metaPeserta = document.getElementById('photoMetaPeserta');
        const metaTanggal = document.getElementById('photoMetaTanggal');
        const metaWaktu = document.getElementById('photoMetaWaktu');
        const metaLokasi = document.getElementById('photoMetaLokasi');
        const btnCloseDialog = document.getElementById('btnClosePhotoDialog');

        function renderPhotoItem(item, peserta, tanggal) {
            if (!item || !dialogImg) return;
            dialogTitle.textContent = item.title || 'Pratinjau Bukti Foto';
            if (dialogErr) dialogErr.style.display = 'none';
            dialogImg.style.display = 'block';
            dialogImg.src = item.src || '';
            dialogImg.alt = (item.title || 'Bukti foto') + ' ' + peserta + ' (' + tanggal + ')';
            if (metaPeserta) metaPeserta.textContent = peserta || '-';
            if (metaTanggal) metaTanggal.textContent = tanggal || '-';
            if (metaWaktu) metaWaktu.textContent = item.waktu || '-';
            if (metaLokasi) metaLokasi.textContent = item.lokasi || '-';
            if (dialogCaption) dialogCaption.textContent = item.info ? 'Keterangan: ' + item.info : '';
        }

        if (dialogImg && dialogErr) {
            dialogImg.addEventListener('error', function () {
                dialogImg.style.display = 'none';
                dialogErr.style.display = 'block';
            });
            dialogImg.addEventListener('load', function () {
                dialogErr.style.display = 'none';
                dialogImg.style.display = 'block';
            });
        }

        document.querySelectorAll('.btn-preview-photo').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!dialog || !dialogImg) return;
                let items = [];
                try {
                    items = JSON.parse(btn.getAttribute('data-photos') || '[]');
                } catch (e) {
                    items = [];
                }
                if (!items.length) return;

                const activeKey = btn.getAttribute('data-active-key') || items[0].key;
                const peserta = btn.getAttribute('data-peserta') || '-';
                const tanggal = btn.getAttribute('data-tanggal') || '-';

                let currentItem = items.find(function (it) { return it.key === activeKey; }) || items[0];

                if (dialogTabs) {
                    dialogTabs.innerHTML = '';
                    if (items.length > 1) {
                        items.forEach(function (it) {
                            const tabBtn = document.createElement('button');
                            tabBtn.type = 'button';
                            tabBtn.className = 'btn btn-sm ' + (it.key === currentItem.key ? 'btn-primary' : 'btn-secondary');
                            tabBtn.setAttribute('role', 'tab');
                            tabBtn.setAttribute('aria-selected', it.key === currentItem.key ? 'true' : 'false');
                            tabBtn.textContent = it.label;
                            tabBtn.addEventListener('click', function () {
                                currentItem = it;
                                dialogTabs.querySelectorAll('button').forEach(function (b) {
                                    b.className = 'btn btn-sm btn-secondary';
                                    b.setAttribute('aria-selected', 'false');
                                });
                                tabBtn.className = 'btn btn-sm btn-primary';
                                tabBtn.setAttribute('aria-selected', 'true');
                                renderPhotoItem(it, peserta, tanggal);
                            });
                            dialogTabs.appendChild(tabBtn);
                        });
                    }
                }

                renderPhotoItem(currentItem, peserta, tanggal);

                if (typeof dialog.showModal === 'function') {
                    dialog.showModal();
                } else {
                    window.open(currentItem.src, '_blank', 'noopener');
                }
            });
        });

        if (btnCloseDialog && dialog) {
            btnCloseDialog.addEventListener('click', function () {
                dialog.close();
            });
            dialog.addEventListener('click', function (ev) {
                if (ev.target === dialog) {
                    dialog.close();
                }
            });
        }

        const deleteDialog = document.getElementById('deleteUserDialog');
        const deleteTargetInput = document.getElementById('deleteTargetUserId');
        const deleteReturnTabInput = document.getElementById('deleteReturnTab');
        const deleteWarningEl = document.getElementById('deleteDialogWarning');
        const btnCloseDelete = document.getElementById('btnCloseDeleteDialog');
        const btnCancelDelete = document.getElementById('btnCancelDeleteUser');
        const formDeleteUser = document.getElementById('formDeleteUser');
        const btnConfirmDelete = document.getElementById('btnConfirmDeleteUser');

        document.querySelectorAll('.btn-open-delete-user').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!deleteDialog || !deleteTargetInput || !deleteWarningEl) return;
                const uid = btn.getAttribute('data-user-id') || '';
                const nama = btn.getAttribute('data-user-name') || 'pengguna ini';
                const uname = btn.getAttribute('data-user-username') || '';
                const attCount = btn.getAttribute('data-attendance-count') || '0';
                const photoCount = btn.getAttribute('data-photo-count') || '0';
                const returnTab = btn.getAttribute('data-return-tab') === 'admin' ? 'admin' : 'peserta';

                deleteTargetInput.value = uid;
                if (deleteReturnTabInput) deleteReturnTabInput.value = returnTab;
                if (formDeleteUser) formDeleteUser.action = 'admin_dashboard.php?tab=' + returnTab;
                deleteWarningEl.textContent =
                    'Peringatan: Menghapus akun "' + nama + '" (@' + uname + ') bersifat permanen dan tidak dapat dibatalkan. ' +
                    'Seluruh data yang tersimpan (' + attCount + ' catatan kehadiran dan ' + photoCount + ' file foto absensi/surat dokter) akan ikut hilang.';

                if (typeof deleteDialog.showModal === 'function') {
                    deleteDialog.showModal();
                } else if (window.confirm(deleteWarningEl.textContent)) {
                    formDeleteUser.submit();
                }
            });
        });

        function closeDeleteDialog() {
            if (deleteDialog && deleteDialog.open) {
                deleteDialog.close();
            }
        }

        if (btnCloseDelete) btnCloseDelete.addEventListener('click', closeDeleteDialog);
        if (btnCancelDelete) btnCancelDelete.addEventListener('click', closeDeleteDialog);
        if (deleteDialog) {
            deleteDialog.addEventListener('click', function (ev) {
                if (ev.target === deleteDialog) {
                    closeDeleteDialog();
                }
            });
        }
        if (formDeleteUser && btnConfirmDelete) {
            formDeleteUser.addEventListener('submit', function () {
                btnConfirmDelete.disabled = true;
                btnConfirmDelete.textContent = 'Menghapus akun...';
            });
        }

        const izinDialog = document.getElementById('izinDialog');
        const izinUserSelect = document.getElementById('izinUserId');
        const izinTanggalInput = document.getElementById('izinTanggal');
        const izinAlasanInput = document.getElementById('izinAlasan');
        const btnCloseIzin = document.getElementById('btnCloseIzinDialog');
        const btnCancelIzin = document.getElementById('btnCancelIzin');
        const formTandaiIzin = document.getElementById('formTandaiIzin');
        const btnConfirmIzin = document.getElementById('btnConfirmIzin');

        document.querySelectorAll('.btn-open-izin').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!izinDialog) return;
                const uid = btn.getAttribute('data-user-id') || '';
                const tgl = btn.getAttribute('data-tanggal') || '';
                if (izinUserSelect) izinUserSelect.value = uid;
                if (izinTanggalInput && tgl) izinTanggalInput.value = tgl;
                if (izinAlasanInput) izinAlasanInput.value = '';
                if (typeof izinDialog.showModal === 'function') {
                    izinDialog.showModal();
                    if (uid && izinAlasanInput) {
                        izinAlasanInput.focus();
                    } else if (izinUserSelect) {
                        izinUserSelect.focus();
                    }
                }
            });
        });

        function closeIzinDialog() {
            if (izinDialog && izinDialog.open) {
                izinDialog.close();
            }
        }

        if (btnCloseIzin) btnCloseIzin.addEventListener('click', closeIzinDialog);
        if (btnCancelIzin) btnCancelIzin.addEventListener('click', closeIzinDialog);
        if (izinDialog) {
            izinDialog.addEventListener('click', function (ev) {
                if (ev.target === izinDialog) {
                    closeIzinDialog();
                }
            });
        }
        if (formTandaiIzin && btnConfirmIzin) {
            formTandaiIzin.addEventListener('submit', function () {
                btnConfirmIzin.disabled = true;
                btnConfirmIzin.textContent = 'Menyimpan izin...';
            });
        }

        window.addEventListener('pageshow', function () {
            if (btnConfirmIzin) {
                btnConfirmIzin.disabled = false;
                btnConfirmIzin.textContent = 'Simpan Status Izin';
            }
            if (btnConfirmDelete) {
                btnConfirmDelete.disabled = false;
                btnConfirmDelete.textContent = 'Ya, Hapus Permanen';
            }
        });
    })();
    </script>
</body>
</html>

