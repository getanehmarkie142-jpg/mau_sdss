<?php
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/auth/session.php';

function getDashboardByRole(string $role): string
{
    return match ($role) {
        'student' => 'student/dashboard.php',
        'admin' => 'admin/dashboard.php',
        'department_head' => 'department_head/dashboard.php',
        'college_dean' => 'college_dean/dashboard.php',
        'registrar_officer' => 'registrar/dashboard.php',
        'placement_officer' => 'registrar/dashboard.php',
        default => 'auth/unauthorized.php',
    };
}

function authenticateUser(string $username, string $password): array
{
    $pdo = getPDO();
    $stmt = $pdo->prepare(
        'SELECT u.id, u.full_name, u.username, u.email, u.password, u.role, u.status,
            s.student_id
         FROM users u
         LEFT JOIN students s ON s.user_id = u.id
         WHERE (u.role <> \'student\' OR s.account_source = \'freshman_upload\')
           AND u.username = ?
         LIMIT 1'
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        return ['success' => false, 'message' => 'Invalid username or password.'];
    }

    $normalizedRole = normalizeRole((string) ($user['role'] ?? ''));
    if ($normalizedRole === 'unknown') {
        return ['success' => false, 'message' => 'Account has an unsupported role.'];
    }

    if (strtolower((string) ($user['status'] ?? '')) !== 'active') {
        return ['success' => false, 'message' => 'Your account is currently inactive. Please contact support.'];
    }

    if (!password_verify($password, $user['password'])) {
        return ['success' => false, 'message' => 'Invalid username or password.'];
    }

    unset($user['password']);
    return ['success' => true, 'user' => $user];
}

function redirectToDashboardByRole(string $role): void
{
    header('Location: ' . getDashboardByRole($role));
    exit;
}
