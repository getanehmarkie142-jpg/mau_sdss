<?php
// api/password/verify_reset.php
// Verify password reset token validity

declare(strict_types=1);
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../auth/session.php';

header('Content-Type: application/json; charset=utf-8');

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

try {
    $input = json_decode(file_get_contents('php://input'), true);
    $token = trim((string) ($input['token'] ?? ''));
    $verificationCode = trim((string) ($input['code'] ?? ''));
    $identifier = trim((string) ($input['identifier'] ?? ''));
    $csrfToken = trim((string) ($input['csrf_token'] ?? ''));

    ensureSessionStarted();
    if (!validateCsrfToken($csrfToken)) {
        http_response_code(419);
        echo json_encode(['error' => 'Invalid request token. Please refresh the page and try again.']);
        exit;
    }

    if (empty($token) && empty($verificationCode)) {
        http_response_code(400);
        echo json_encode(['error' => 'Reset token or verification code is required']);
        exit;
    }

    if (!empty($verificationCode) && !preg_match('/^\d{6}$/', $verificationCode)) {
        http_response_code(400);
        echo json_encode(['error' => 'Verification code must be exactly 6 digits.']);
        exit;
    }

    $pdo = getPDO();
    $clientIp = getClientIp();
    $requestedUserId = null;

    if (!empty($identifier)) {
        $userStmt = $pdo->prepare(
            'SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1'
        );
        $userStmt->execute([$identifier, $identifier]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            http_response_code(400);
            echo json_encode(['error' => 'The email or username entered does not match an account.']);
            exit;
        }

        $requestedUserId = (int) $user['id'];
    }

    if (!empty($token)) {
        $tokenHash = hash('sha256', $token);
        $stmt = $pdo->prepare(
            'SELECT pr.id, pr.user_id, pr.expires_at, pr.used_at, pr.verified_at, pr.code_expires_at, u.username, u.email, u.full_name
             FROM password_resets pr
             JOIN users u ON pr.user_id = u.id
             WHERE pr.token_hash = ?
             LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        $reset = $stmt->fetch(PDO::FETCH_ASSOC);
    } else {
        $codeHash = hash('sha256', $verificationCode);
        $sql =
            'SELECT pr.id, pr.user_id, pr.expires_at, pr.used_at, pr.verified_at, pr.code_expires_at, u.username, u.email, u.full_name
             FROM password_resets pr
             JOIN users u ON pr.user_id = u.id
             WHERE pr.code_hash = ?';
        $params = [$codeHash];

        if ($requestedUserId !== null) {
            $sql .= ' AND pr.user_id = ?';
            $params[] = $requestedUserId;
        }

        $sql .= ' LIMIT 1';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $reset = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$reset) {
        http_response_code(400);
        echo json_encode(['error' => 'This reset link or verification code is invalid or has already been used']);
        exit;
    }

    $userId = (int) $reset['user_id'];

    if ($reset['used_at'] !== null) {
        logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_VERIFIED', $clientIp, false, 'Token already used');
        http_response_code(400);
        echo json_encode(['error' => 'This reset link or verification code has already been used']);
        exit;
    }

    $expiryField = (!empty($token)) ? $reset['expires_at'] : $reset['code_expires_at'];
    $expiresAt = strtotime((string) $expiryField);
    if ($expiresAt < time()) {
        logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_VERIFIED', $clientIp, false, 'Token expired');
        http_response_code(400);
        echo json_encode(['error' => 'This reset link or verification code has expired']);
        exit;
    }

    if (!empty($verificationCode)) {
        $attempts = (int) ($reset['attempts'] ?? 0);
        if ($attempts >= 5) {
            $invalidateStmt = $pdo->prepare('UPDATE password_resets SET used_at = NOW(), code_hash = NULL WHERE id = ? LIMIT 1');
            $invalidateStmt->execute([(int) $reset['id']]);
            http_response_code(400);
            echo json_encode(['error' => 'Too many incorrect attempts. Please request a new verification code.']);
            exit;
        }
    }

    $verifyStmt = $pdo->prepare('UPDATE password_resets SET verified_at = NOW() WHERE id = ? AND verified_at IS NULL LIMIT 1');
    $verifyStmt->execute([(int) $reset['id']]);

    ensureSessionStarted();
    $_SESSION['password_reset_id'] = (int) $reset['id'];
    $_SESSION['password_reset_verified'] = true;
    $_SESSION['password_reset_user_id'] = $userId;
    session_regenerate_id(true);

    logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_VERIFIED', $clientIp, true);

    http_response_code(200);
    echo json_encode([
        'valid' => true,
        'user_id' => $userId,
        'username' => $reset['username'],
        'email' => $reset['email'],
        'full_name' => $reset['full_name'],
        'reset_id' => (int) $reset['id'],
    ]);
    exit;

} catch (PDOException $e) {
    error_log('Token verification error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'An error occurred. Please try again later.']);
    exit;
} catch (Throwable $e) {
    error_log('Unexpected error in token verification: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'An error occurred. Please try again later.']);
    exit;
}

/**
 * Get client IP address safely
 */
function getClientIp(): string
{
    $ip = '';

    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($ips[0]);
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED'])) {
        $ip = $_SERVER['HTTP_X_FORWARDED'];
    } elseif (!empty($_SERVER['HTTP_FORWARDED_FOR'])) {
        $ip = $_SERVER['HTTP_FORWARDED_FOR'];
    } elseif (!empty($_SERVER['HTTP_FORWARDED'])) {
        $ip = $_SERVER['HTTP_FORWARDED'];
    } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
        $ip = $_SERVER['REMOTE_ADDR'];
    }

    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = '127.0.0.1';
    }

    return $ip;
}

/**
 * Log password-related events for audit trail
 */
function logPasswordAuditEvent(
    PDO $pdo,
    int $userId,
    string $eventType,
    string $ipAddress,
    bool $success = true,
    ?string $errorMessage = null
): void {
    try {
        $userAgent = isset($_SERVER['HTTP_USER_AGENT'])
            ? substr($_SERVER['HTTP_USER_AGENT'], 0, 500)
            : null;

        $stmt = $pdo->prepare(
            'INSERT INTO password_audit_log 
             (user_id, event_type, ip_address, user_agent, success, error_message)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $userId,
            $eventType,
            $ipAddress,
            $userAgent,
            $success ? 1 : 0,
            $errorMessage,
        ]);
    } catch (Throwable $e) {
        error_log('Error logging password audit event: ' . $e->getMessage());
    }
}
