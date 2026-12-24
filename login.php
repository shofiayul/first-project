<?php
require_once 'config/db.php';

if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    if ($_SESSION['role'] === 'admin') {
        header('Location: admin_dashboard.php');
        exit;
    }
    header('Location: absen.php');
    exit;
}

$error = '';
$info = '';
$namaInput = '';

if (isset($_GET['status']) && $_GET['status'] === 'logout') {
    $info = 'Anda telah keluar dari sesi. Silakan masuk kembali untuk mencatat kehadiran.';
} elseif (isset($_GET['status']) && $_GET['status'] === 'timeout') {
    $info = 'Sesi Anda berakhir otomatis karena tidak ada aktivitas selama 20 menit. Silakan masuk kembali.';
} elseif (isset($_GET['status']) && $_GET['status'] === 'nonaktif') {
    $error = 'Akun Anda sedang dinonaktifkan oleh admin. Hubungi penanggung jawab absensi BPKK Bekasi jika Anda masih aktif magang.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $namaInput = preg_replace('/\s+/', ' ', trim($_POST['nama_lengkap'] ?? ''));
    $passInput = $_POST['password'] ?? '';

    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        $error = 'Sesi formulir tidak valid atau sudah kedaluwarsa. Muat ulang halaman lalu coba masuk kembali.';
    } elseif ($namaInput === '' || $passInput === '') {
        $error = 'Nama lengkap/username dan password wajib diisi.';
    } else {
        $stmt = $pdo->prepare("
            SELECT id, nama, username, password_hash, role, asal_kampus, penempatan, status_aktif
            FROM users
            WHERE LOWER(TRIM(nama)) = LOWER(:identitas_nama)
               OR LOWER(TRIM(username)) = LOWER(:identitas_user)
            LIMIT 1
        ");
        $stmt->execute([
            ':identitas_nama' => $namaInput,
            ':identitas_user' => $namaInput
        ]);
        $user = $stmt->fetch();

        if ($user && password_verify($passInput, $user['password_hash'])) {
            if ((int)$user['status_aktif'] !== 1) {
                $error = 'Akun Anda sedang dinonaktifkan oleh admin. Hubungi penanggung jawab absensi BPKK Bekasi jika Anda masih aktif magang.';
            } else {
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
                $_SESSION['last_activity'] = time();
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['nama'] = $user['nama'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['asal_kampus'] = $user['asal_kampus'];
                $_SESSION['penempatan'] = $user['penempatan'];

                if ($user['role'] === 'admin') {
                    header('Location: admin_dashboard.php');
                    exit;
                }
                header('Location: absen.php');
                exit;
            }
        } else {
            $error = 'Nama lengkap/username atau password tidak sesuai. Periksa kembali lalu coba lagi.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk | Absensi Magang BPKK Bekasi</title>
    <link rel="stylesheet" href="assets/css/app.css?v=8">
</head>
<body>
    <main class="auth-page">
        <section class="auth-panel" aria-labelledby="login-heading">
            <header class="auth-brand">
                <img
                    src="assets/img/logo-kemnaker.png"
                    alt="Logo Kementerian Ketenagakerjaan Republik Indonesia"
                    width="96"
                    height="64"
                    fetchpriority="high"
                >
                <h1 id="login-heading">Absensi Magang Arsip</h1>
                <p>BPKK Bekasi</p>
            </header>

            <?php if ($info !== ''): ?>
                <div class="alert alert-info" role="status">
                    <span><?= htmlspecialchars($info) ?></span>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="alert alert-error" role="alert">
                    <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="" id="formLogin">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <div class="field">
                    <label for="nama_lengkap">Nama Lengkap atau Username</label>
                    <input
                        type="text"
                        id="nama_lengkap"
                        name="nama_lengkap"
                        value="<?= htmlspecialchars($namaInput) ?>"
                        placeholder="Contoh: Budi Santoso atau admin rekap"
                        required
                        autocomplete="username"
                    >
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="input-password-wrap">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            required
                            autocomplete="current-password"
                        >
                        <button
                            type="button"
                            class="toggle-password"
                            id="btnTogglePassword"
                            aria-controls="password"
                            aria-pressed="false"
                        >Tampilkan</button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block" id="btnSubmitLogin">
                    Masuk
                </button>
            </form>

            <p class="auth-footnote">Gunakan akun peserta magang atau admin yang terdaftar di website.</p>
        </section>
    </main>

    <script>
    (function () {
        const inputPw = document.getElementById('password');
        const btnToggle = document.getElementById('btnTogglePassword');
        const formLogin = document.getElementById('formLogin');
        const btnSubmit = document.getElementById('btnSubmitLogin');

        if (btnToggle && inputPw) {
            btnToggle.addEventListener('click', function () {
                const isHidden = inputPw.type === 'password';
                inputPw.type = isHidden ? 'text' : 'password';
                btnToggle.textContent = isHidden ? 'Sembunyikan' : 'Tampilkan';
                btnToggle.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
            });
        }

        if (formLogin && btnSubmit) {
            formLogin.addEventListener('submit', function () {
                btnSubmit.disabled = true;
                btnSubmit.textContent = 'Memeriksa akun...';
            });
            window.addEventListener('pageshow', function () {
                btnSubmit.disabled = false;
                btnSubmit.textContent = 'Masuk';
            });
        }
    })();
    </script>
</body>
</html>
