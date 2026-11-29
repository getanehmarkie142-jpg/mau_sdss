<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

ensureSessionStarted();

if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    header('Location: ' . getDashboardByRole($_SESSION['role']));
    exit;
}

$homePath = __DIR__ . '/home.php';
if (is_file($homePath)) {
    require $homePath;
    exit;
}

header('Location: /mau_sdss/login.html');
exit;
