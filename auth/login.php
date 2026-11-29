<?php
// auth/login.php
// Secure login endpoint for MAU SDSS.

declare(strict_types=1);
require_once __DIR__ . '/../auth.php';

ensureSessionStarted();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
        header('Location: /mau_sdss/' . ltrim(getDashboardByRole($_SESSION['role']), '/'));
        exit;
    }
    header('Location: /mau_sdss/login.html');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /mau_sdss/login.html');
    exit;
}

$identifier = trim((string) ($_POST['login_identifier'] ?? $_POST['username'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

if ($identifier === '' || $password === '') {
    header('Location: /mau_sdss/login.html?error=' . urlencode('Username or student ID and password are required.'));
    exit;
}

try {
    $pdo = getPDO();
    $stmt = $pdo->prepare(
        'SELECT
            u.id AS user_id,
            u.full_name,
            u.username,
            u.email,
            u.password,
            u.role,
            u.status,
            u.profile_photo,
            s.student_id AS student_id,
            s.account_source
         FROM users u
         LEFT JOIN students s ON s.user_id = u.id
               WHERE (u.role <> "student" OR s.account_source = "freshman_upload")
                 AND (u.username = ? OR s.student_id = ?)
         LIMIT 1'
    );
    $stmt->execute([$identifier, $identifier]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || !password_verify($password, $user['password'])) {
        header('Location: /mau_sdss/login.html?error=' . urlencode('Invalid username or password.'));
        exit;
    }

    $normalizedRole = normalizeRole((string) ($user['role'] ?? ''));
    if ($normalizedRole === 'unknown') {
        header('Location: /mau_sdss/login.html?error=' . urlencode('Your account role is not supported. Please contact the administrator.'));
        exit;
    }

    if (strtolower((string) ($user['status'] ?? '')) !== 'active') {
        header('Location: /mau_sdss/login.html?error=' . urlencode('Your account is currently inactive. Please contact support.'));
        exit;
    }

    $loginUpdate = $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = :id');
    $loginUpdate->execute([':id' => (int) $user['user_id']]);
    setUserSession($user);

    $redirectUrl = '/mau_sdss/' . ltrim(getDashboardByRole($normalizedRole), '/');
    header('Location: ' . $redirectUrl);
    exit;
} catch (\Throwable $e) {
    error_log('Login error: ' . $e->getMessage());
    header('Location: /mau_sdss/login.html?error=' . urlencode('A server error occurred. Please try again later.'));
    exit;
}
