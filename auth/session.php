<?php
// auth/session.php
// Secure session helpers for MAU SDSS: session start, timeout, role enforcement, and CSRF.

declare(strict_types=1);
require_once __DIR__ . '/../config/db.php';

function startSecureSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $cookieParams = session_get_cookie_params();
        session_set_cookie_params([
            'lifetime' => $cookieParams['lifetime'],
            'path' => $cookieParams['path'],
            'domain' => $cookieParams['domain'],
            'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function ensureSessionStarted(): void
{
    startSecureSession();
}

function getRelativeBasePath(): string
{
    return '/mau_sdss/';
}

function normalizeRole(string $role): string
{
    $role = strtolower(trim($role));
    $role = str_replace([' ', '-'], '_', $role);

    return match ($role) {
        'student' => 'student',
        'admin' => 'admin',
        'department_head' => 'department_head',
        'department head' => 'department_head',
        'college_dean' => 'college_dean',
        'college dean' => 'college_dean',
        'dean' => 'college_dean',
        'placement_officer' => 'placement_officer',
        'placement officer' => 'placement_officer',
        'registrar_officer' => 'registrar_officer',
        'registrar officer' => 'registrar_officer',
        'registrar' => 'registrar_officer',
        default => 'unknown',
    };
}

function clearUserSession(): void
{
    ensureSessionStarted();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}

function requireLogin(): void
{
    ensureSessionStarted();

    if (empty($_SESSION['authenticated']) || empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
        http_response_code(401);
        header('Location: ' . getRelativeBasePath() . 'login.html');
        exit;
    }

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');

    $timeout = 1800;
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout)) {
        clearUserSession();
        http_response_code(401);
        header('Location: ' . getRelativeBasePath() . 'login.html?timeout=1');
        exit;
    }

    $_SESSION['last_activity'] = time();
}

function isMaintenanceModeEnabled(): bool
{
    try {
        $pdo = getPDO();
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode' LIMIT 1");
        $stmt->execute();
        $value = trim((string) ($stmt->fetchColumn() ?: '0'));
        return $value === '1' || strtolower($value) === 'true';
    } catch (Throwable $e) {
        error_log('Maintenance mode check failed: ' . $e->getMessage());
        return false;
    }
}

function requireRole(string $role): void
{
    requireLogin();
    $currentRole = normalizeRole((string) ($_SESSION['role'] ?? ''));
    $requestedRole = normalizeRole($role);

    if ($currentRole !== $requestedRole) {
        http_response_code(403);
        header('Location: ' . getRelativeBasePath() . 'auth/unauthorized.php');
        exit;
    }

    if ($requestedRole === 'student' && isMaintenanceModeEnabled()) {
        http_response_code(503);
        header('Location: ' . getRelativeBasePath() . 'maintenance.php');
        exit;
    }
}

function ensureRole(string $role): void
{
    requireRole($role);
}

function requireAnyRole(array $roles): void
{
    requireLogin();

    $normalizedCurrentRole = normalizeRole((string) ($_SESSION['role'] ?? ''));
    $normalizedRoles = array_map(static fn(string $role): string => normalizeRole($role), $roles);

    if (!in_array($normalizedCurrentRole, $normalizedRoles, true)) {
        http_response_code(403);
        header('Location: ' . getRelativeBasePath() . 'auth/unauthorized.php');
        exit;
    }
}

function setUserSession(array $user): void
{
    ensureSessionStarted();
    session_regenerate_id(true);
    $_SESSION['authenticated'] = true;
    $_SESSION['user_id'] = (int) ($user['user_id'] ?? $user['id'] ?? 0);
    $_SESSION['full_name'] = $user['full_name'] ?? '';
    $_SESSION['username'] = $user['username'] ?? '';
    $_SESSION['email'] = $user['email'] ?? '';
    $_SESSION['role'] = normalizeRole((string) ($user['role'] ?? ''));
    $_SESSION['status'] = strtolower(trim((string) ($user['status'] ?? '')));
    $_SESSION['profile_photo'] = trim((string) ($user['profile_photo'] ?? ''));
    $_SESSION['student_id'] = trim((string) ($user['student_id'] ?? ''));
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function getCurrentUser(): array
{
    requireLogin();
    return [
        'id' => $_SESSION['user_id'] ?? null,
        'full_name' => $_SESSION['full_name'] ?? null,
        'username' => $_SESSION['username'] ?? null,
        'email' => $_SESSION['email'] ?? null,
        'role' => $_SESSION['role'] ?? null,
        'profile_photo' => $_SESSION['profile_photo'] ?? null,
    ];
}

function getCsrfToken(): string
{
    ensureSessionStarted();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCsrfToken(?string $token): bool
{
    ensureSessionStarted();
    return !empty($token) && hash_equals($_SESSION['csrf_token'] ?? '', $token);
}
