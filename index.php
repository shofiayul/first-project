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

header('Location: login.php');
exit;

