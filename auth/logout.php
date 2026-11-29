<?php
// auth/logout.php
// Destroys session and redirects to login page.

declare(strict_types=1);
require_once __DIR__ . '/session.php';

clearUserSession();
header('Location: /mau_sdss/login.html');
exit;
