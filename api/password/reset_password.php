<?php
// api/password/reset_password.php
// Handle password reset after token verification

declare(strict_types=1);
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../auth/session.php';

header('Content-Type: application/json; charset=utf-8');

$resetStage = 'request';

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

try {
    $resetStage = 'parse_request';
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid request body.']);
        exit;
    }

    $token = trim((string) ($input['token'] ?? ''));
    $verificationCode = trim((string) ($input['code'] ?? ''));
    $newPassword = (string) ($input['password'] ?? '');
    $confirmPassword = (string) ($input['confirm_password'] ?? '');
    $csrfToken = trim((string) ($input['csrf_token'] ?? ''));

    ensureSessionStarted();
    $resetStage = 'validate_csrf';
    if (!validateCsrfToken($csrfToken)) {
        http_response_code(419);
        echo json_encode(['error' => 'Invalid request token. Please refresh the page and try again.']);
        exit;
    }

    // Validate inputs
    if (empty($token) && empty($verificationCode)) {
        http_response_code(400);
        echo json_encode(['error' => 'Reset token or verification code is required']);
        exit;
    }

    if (empty($token) && !preg_match('/^\d{6}$/', $verificationCode)) {
        http_response_code(400);
        echo json_encode(['error' => 'Verification code must be exactly 6 digits.']);
        exit;
    }

    if (empty($newPassword) || empty($confirmPassword)) {
        http_response_code(400);
        echo json_encode(['error' => 'Password fields are required']);
        exit;
    }

    if ($newPassword !== $confirmPassword) {
        http_response_code(400);
        echo json_encode(['error' => 'Passwords do not match']);
        exit;
    }

    // Validate password strength
    $validation = validatePassword($newPassword);
    if ($validation['valid'] === false) {
        http_response_code(400);
        echo json_encode(['error' => $validation['message']]);
        exit;
    }

    $resetStage = 'connect_database';
    $pdo = getPDO();

    $verifiedSessionResetId = isset($_SESSION['password_reset_id'])
        ? (int) $_SESSION['password_reset_id']
        : 0;
    $verifiedSessionUserId = isset($_SESSION['password_reset_user_id'])
        ? (int) $_SESSION['password_reset_user_id']
        : 0;
    $isResetVerified = !empty($_SESSION['password_reset_verified'])
        && $verifiedSessionResetId > 0
        && $verifiedSessionUserId > 0;

    if (!$isResetVerified) {
        http_response_code(400);
        echo json_encode(['error' => 'Please verify the reset code before creating a new password.']);
        exit;
    }

    $resetStage = 'begin_transaction';
    $pdo->beginTransaction();

    try {
        $resetStage = 'load_verified_reset';
        $clientIp = getClientIp();

        if (!empty($token)) {
            $tokenHash = hash('sha256', $token);
            $stmt = $pdo->prepare(
                'SELECT pr.id, pr.user_id, pr.expires_at, pr.used_at, pr.verified_at, pr.code_expires_at
                 FROM password_resets pr
                 WHERE pr.token_hash = ? AND pr.id = ? AND pr.user_id = ?
                 LIMIT 1'
            );
            $stmt->execute([$tokenHash, $verifiedSessionResetId, $verifiedSessionUserId]);
            $reset = $stmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $stmt = $pdo->prepare(
                'SELECT pr.id, pr.user_id, pr.expires_at, pr.used_at, pr.verified_at, pr.code_expires_at
                 FROM password_resets pr
                 WHERE pr.id = ? AND pr.user_id = ?
                 LIMIT 1'
            );
            $stmt->execute([$verifiedSessionResetId, $verifiedSessionUserId]);
            $reset = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$reset) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['error' => 'Invalid reset token or verification code']);
            exit;
        }

        $userId = (int) $reset['user_id'];
        $resetId = (int) $reset['id'];

        if ($reset['used_at'] !== null) {
            $pdo->rollBack();
            logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_COMPLETED', $clientIp, false, 'Token already used');
            http_response_code(400);
            echo json_encode(['error' => 'This reset link or verification code has already been used']);
            exit;
        }

        $expiryField = (!empty($token)) ? $reset['expires_at'] : $reset['code_expires_at'];
        $expiresAt = strtotime((string) $expiryField);
        if ($expiresAt < time()) {
            $pdo->rollBack();
            logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_COMPLETED', $clientIp, false, 'Token expired');
            http_response_code(400);
            echo json_encode(['error' => 'This reset link or verification code has expired']);
            exit;
        }

        if (($reset['verified_at'] ?? null) === null) {
            $pdo->rollBack();
            logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_COMPLETED', $clientIp, false, 'Code not verified');
            http_response_code(400);
            echo json_encode(['error' => 'Please verify your email code before setting a new password.']);
            exit;
        }

        $resetStage = 'update_password';
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);

        // Update user password
        $updateStmt = $pdo->prepare(
            'UPDATE users
             SET password = ?
             WHERE id = ?
             LIMIT 1'
        );
        $updateStmt->execute([$passwordHash, $userId]);

        $resetStage = 'mark_reset_used';
        $retiredTokenHash = hash('sha256', random_bytes(32));
        $retiredCodeHash = hash('sha256', random_bytes(32));
        $useStmt = $pdo->prepare(
            'UPDATE password_resets
             SET used_at = NOW(),
                 verified_at = COALESCE(verified_at, NOW()),
                 token_hash = ?,
                 code_hash = ?
             WHERE id = ?
             LIMIT 1'
        );
        $useStmt->execute([$retiredTokenHash, $retiredCodeHash, $resetId]);

        $resetStage = 'commit_transaction';
        $pdo->commit();
        unset($_SESSION['password_reset_id'], $_SESSION['password_reset_verified'], $_SESSION['password_reset_user_id']);

        // Log successful password reset
        logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_COMPLETED', $clientIp, true);

        // Invalidate any active sessions for this user to enforce re-login.
        // This is a security requirement: PASSWORD CHANGED → FORCE LOGOUT → LOGIN AGAIN
        ensureSessionStarted();
        if (isset($_SESSION['user_id']) && (int) $_SESSION['user_id'] === $userId) {
            clearUserSession();
        }

        http_response_code(200);
        echo json_encode([
            'message' => 'Your password has been reset successfully. You can now log in with your new password.',
            'redirect' => '/mau_sdss/login.html'
        ]);
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

} catch (PDOException $e) {
    error_log('Password reset failed during ' . $resetStage . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => localResetError($resetStage, $e)]);
    exit;
} catch (Throwable $e) {
    error_log('Unexpected password reset failure during ' . $resetStage . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => localResetError($resetStage, $e)]);
    exit;
}

function localResetError(string $stage, Throwable $error): string
{
    $host = strtolower(trim(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0], '[]'));
    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        return 'Reset failed during ' . $stage . ': ' . $error->getMessage();
    }

    return 'An error occurred. Please try again later.';
}

/**
 * Validate password strength
 */
function validatePassword(string $password): array
{
    if (strlen($password) < 8) {
        return [
            'valid' => false,
            'message' => 'Password must be at least 8 characters long.'
        ];
    }

    if (!preg_match('/[A-Z]/', $password)) {
        return [
            'valid' => false,
            'message' => 'Password must contain at least one uppercase letter.'
        ];
    }

    if (!preg_match('/[a-z]/', $password)) {
        return [
            'valid' => false,
            'message' => 'Password must contain at least one lowercase letter.'
        ];
    }

    if (!preg_match('/[0-9]/', $password)) {
        return [
            'valid' => false,
            'message' => 'Password must contain at least one number.'
        ];
    }

    return ['valid' => true];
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
