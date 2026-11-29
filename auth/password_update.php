<?php

declare(strict_types=1);

require_once __DIR__ . '/../auth/session.php';

ensureSessionStarted();
if (empty($_SESSION['authenticated']) || empty($_SESSION['user_id'])) {
    http_response_code(401);
    header('Location: /mau_sdss/login.html?error=' . urlencode('Please login first to change your password.'));
    exit;
}

header('Location: /mau_sdss/auth/change_password.php');
exit;
