<?php
require_once 'config/db.php';

if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
    http_response_code(403);
    exit('Akses ditolak. Silakan masuk terlebih dahulu.');
}

// Pastikan akun sesi masih aktif di database (tolak bila sudah dinonaktifkan admin)
$stmtSesiAktif = $pdo->prepare("SELECT role, status_aktif FROM users WHERE id = :id LIMIT 1");
$stmtSesiAktif->execute([':id' => (int)$_SESSION['user_id']]);
$sesiUser = $stmtSesiAktif->fetch();
if (!$sesiUser || (int)$sesiUser['status_aktif'] !== 1) {
    $_SESSION = [];
    session_destroy();
    http_response_code(403);
    exit('Akses ditolak. Akun Anda sudah tidak aktif.');
}

$attendanceId = (int)($_GET['id'] ?? 0);
$tipe = $_GET['tipe'] ?? '';
$kolomMap = [
    'masuk'  => 'foto_masuk_path',
    'pulang' => 'foto_pulang_path',
    'sakit'  => 'foto_surat_sakit_path',
    'izin'   => 'foto_bukti_izin_path',
];

if ($attendanceId <= 0 || !isset($kolomMap[$tipe])) {
    http_response_code(400);
    exit('Parameter bukti foto tidak valid.');
}

$stmt = $pdo->prepare("
    SELECT user_id, foto_masuk_path, foto_pulang_path, foto_surat_sakit_path, foto_bukti_izin_path
    FROM attendance
    WHERE id = :id
    LIMIT 1
");
$stmt->execute([':id' => $attendanceId]);
$row = $stmt->fetch();

if (!$row) {
    http_response_code(404);
    exit('Data kehadiran tidak ditemukan.');
}

$isAdmin = ($sesiUser['role'] === 'admin');
$isOwner = ((int)$row['user_id'] === (int)$_SESSION['user_id']);
if (!$isAdmin && !$isOwner) {
    http_response_code(403);
    exit('Anda tidak memiliki izin mengakses bukti foto ini.');
}

$relPath = str_replace('\\', '/', trim((string)($row[$kolomMap[$tipe]] ?? '')));
if (
    $relPath === '' ||
    str_contains($relPath, '..') ||
    (
        !str_starts_with($relPath, 'uploads/absen/') &&
        !str_starts_with($relPath, 'uploads/sakit/') &&
        !str_starts_with($relPath, 'uploads/izin/')
    )
) {
    http_response_code(404);
    exit('Path foto tidak valid.');
}

$fullPath = realpath(__DIR__ . '/' . $relPath);
$uploadsRoot = realpath(__DIR__ . '/uploads');
if (
    $fullPath === false ||
    $uploadsRoot === false ||
    !str_starts_with($fullPath, rtrim($uploadsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) ||
    !is_file($fullPath)
) {
    http_response_code(404);
    exit('File foto tidak ditemukan di server.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($fullPath);
$allowedMime = ['image/jpeg', 'image/png', 'image/webp'];
if (!in_array($mime, $allowedMime, true)) {
    http_response_code(415);
    exit('Tipe file tidak diizinkan.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fullPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($fullPath);
exit;

