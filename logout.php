<?php
require_once 'config/db.php';

$statusParam = $_GET['status'] ?? ($_GET['reason'] ?? '');
$statusTujuan = ($statusParam === 'timeout') ? 'timeout' : 'logout';

$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();

header('Location: login.php?status=' . $statusTujuan);
exit;
