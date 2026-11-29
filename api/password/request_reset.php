<?php
// api/password/request_reset.php
// Secure endpoint for requesting password reset
// Generates secure token, stores it, sends email, implements rate limiting

declare(strict_types=1);
use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../auth/session.php';

header('Content-Type: application/json; charset=utf-8');

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

try {
    // Get JSON input
    $input = json_decode(file_get_contents('php://input'), true);
    $identifier = trim((string) ($input['identifier'] ?? ''));
    $csrfToken = trim((string) ($input['csrf_token'] ?? ''));

    ensureSessionStarted();
    if (!validateCsrfToken($csrfToken)) {
        http_response_code(419);
        echo json_encode(['error' => 'Invalid request token. Please refresh the page and try again.']);
        exit;
    }

    // Validate input
    if (empty($identifier)) {
        http_response_code(400);
        echo json_encode(['error' => 'Username or email is required']);
        exit;
    }

    $pdo = getPDO();

    // Find user by username, email, or phone number.
    $clientIp = getClientIp();
    $userStmt = $pdo->prepare(
        'SELECT id, email, phone, username, full_name
         FROM users
         WHERE (username = ? OR email = ? OR phone = ?)
         LIMIT 1'
    );
    $userStmt->execute([$identifier, $identifier, $identifier]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);

    // Keep account lookup details private outside localhost development.
    $genericMessage = 'If an account matches the information provided, a verification code will be sent to the registered email address. Check your inbox and spam folder.';

    // If user doesn't exist, return generic message
    if (!$user) {
        if (isLocalDevelopment()) {
            http_response_code(404);
            echo json_encode(['error' => 'No account matches that username or email. Enter the email address registered on this site.']);
            exit;
        }
        http_response_code(200);
        echo json_encode(['message' => $genericMessage]);
        exit;
    }

    $userId = (int) $user['id'];
    $userEmail = trim((string) $user['email']);
    if (!filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
        logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_REQUESTED', $clientIp, false, 'Registered email is invalid');
        if (isLocalDevelopment()) {
            http_response_code(400);
            echo json_encode(['error' => 'This account does not have a valid registered email address. Update the email on the account first.']);
            exit;
        }
        http_response_code(200);
        echo json_encode(['message' => $genericMessage]);
        exit;
    }
    $userName = (string) $user['username'];

    // Check rate limiting (max 3 requests per 15 minutes per user+IP combination)
    if (!checkPasswordResetRateLimit($pdo, $userId, $clientIp)) {
        logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_REQUESTED', $clientIp, false, 'Rate limit exceeded');
        if (isLocalDevelopment()) {
            http_response_code(429);
            echo json_encode(['error' => 'Too many code requests. Wait 15 minutes before requesting another code.']);
            exit;
        }
        http_response_code(200);
        echo json_encode(['message' => $genericMessage]);
        exit;
    }

    $mailConfig = require __DIR__ . '/../../config/mail.php';

    // Invalidate any earlier reset attempts for this user before issuing a new one.
    $invalidateStmt = $pdo->prepare(
        'UPDATE password_resets
         SET used_at = COALESCE(used_at, NOW()), verified_at = COALESCE(verified_at, NOW())
         WHERE user_id = ? AND used_at IS NULL AND verified_at IS NULL'
    );
    $invalidateStmt->execute([$userId]);

    // Generate secure random token (32 bytes = 64 hex characters)
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);

    // Generate a 6-digit email verification code.
    $verificationCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $codeHash = hash('sha256', $verificationCode);

    // Token / code expires in 15 minutes.
    $expiresAt = date('Y-m-d H:i:s', time() + (15 * 60));
    $codeExpiresAt = $expiresAt;

    // Store the reset token and verification code in the database.
    $resetStmt = $pdo->prepare(
        'INSERT INTO password_resets (user_id, token_hash, code_hash, expires_at, code_expires_at, ip_address, attempts)
         VALUES (?, ?, ?, ?, ?, ?, 0)'
    );
    $resetStmt->execute([$userId, $tokenHash, $codeHash, $expiresAt, $codeExpiresAt, $clientIp]);
    $resetId = (int) $pdo->lastInsertId();

    // Use a configured origin instead of the untrusted Host request header.
    $baseUrl = rtrim((string) ($_ENV['APP_BASE_URL'] ?? 'http://localhost/mau_sdss'), '/');
    $resetUrl = $baseUrl . '/auth/reset_password.php?token=' . rawurlencode($token);

    // Send the verification code to the registered email inbox.
    $emailDeliveryError = null;
    $emailSent = sendPasswordResetEmail(
        $userEmail,
        $user['full_name'],
        $verificationCode,
        $resetUrl,
        $mailConfig,
        $emailDeliveryError
    );
    if (!$emailSent) {
        $deleteResetStmt = $pdo->prepare('DELETE FROM password_resets WHERE id = ? AND user_id = ?');
        $deleteResetStmt->execute([$resetId, $userId]);
        logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_REQUESTED', $clientIp, false, 'Email delivery failed');
        http_response_code(500);
        $errorMessage = 'The verification email could not be delivered. Please check the SMTP configuration and try again.';
        if (isLocalDevelopment() && $emailDeliveryError === 'smtp_authentication') {
            $errorMessage = 'SMTP authentication failed. Verify SMTP_USER and replace SMTP_PASS with a current Google App Password for that account.';
        }
        echo json_encode(['error' => $errorMessage]);
        exit;
    }

    // Log the reset request only after the verification email was accepted by SMTP.
    logPasswordAuditEvent($pdo, $userId, 'PASSWORD_RESET_REQUESTED', $clientIp, true);

    // Never include the verification code in the API response.
    $response = [
        'message' => isLocalDevelopment()
            ? 'Verification code sent to the registered email address. Check your inbox and spam folder. The code expires in 15 minutes.'
            : $genericMessage,
    ];
    http_response_code(200);
    echo json_encode($response);
    exit;

} catch (PDOException $e) {
    error_log('Password reset request error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'An error occurred. Please try again later.']);
    exit;
} catch (Throwable $e) {
    error_log('Unexpected error in password reset: ' . $e->getMessage());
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
        // Cloudflare
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        // Load balancer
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

    // Validate IP
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = '127.0.0.1';
    }

    return $ip;
}

/**
 * Check rate limiting for password reset requests
 * Maximum 3 requests per 15 minutes per user+IP combination
 */
function checkPasswordResetRateLimit(PDO $pdo, int $userId, string $ip): bool
{
    // Cleanup old rate limit records (older than 1 hour)
    $pdo->exec('DELETE FROM password_reset_rate_limits 
               WHERE TIMESTAMPDIFF(MINUTE, first_request_at, NOW()) > 60');

    try {
        $insertStmt = $pdo->prepare(
            'INSERT INTO password_reset_rate_limits (user_id, ip_address, request_count, first_request_at, last_request_at)
             VALUES (?, ?, 1, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                request_count = CASE
                    WHEN TIMESTAMPDIFF(MINUTE, first_request_at, NOW()) >= 15 THEN 1
                    ELSE request_count + 1
                END,
                first_request_at = CASE
                    WHEN TIMESTAMPDIFF(MINUTE, first_request_at, NOW()) >= 15 THEN NOW()
                    ELSE first_request_at
                END,
                last_request_at = NOW()'
        );
        $insertStmt->execute([$userId, $ip]);

        $checkStmt = $pdo->prepare(
            'SELECT request_count, first_request_at
             FROM password_reset_rate_limits
             WHERE user_id = ? AND ip_address = ?
             LIMIT 1'
        );
        $checkStmt->execute([$userId, $ip]);
        $result = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$result) {
            return true;
        }

        $requestCount = (int) ($result['request_count'] ?? 0);
        $firstRequestAt = (string) ($result['first_request_at'] ?? '');
        $minutesSinceFirstRequest = $firstRequestAt !== '' ? (int) ((time() - strtotime($firstRequestAt)) / 60) : 0;

        if ($minutesSinceFirstRequest >= 15) {
            $resetStmt = $pdo->prepare(
                'UPDATE password_reset_rate_limits
                 SET request_count = 1,
                     first_request_at = NOW(),
                     last_request_at = NOW()
                 WHERE user_id = ? AND ip_address = ?'
            );
            $resetStmt->execute([$userId, $ip]);
            return true;
        }

        return $requestCount < 3;
    } catch (Throwable $e) {
        error_log('Password reset rate limit error: ' . $e->getMessage());
        throw $e;
    }
}

/**
 * Send password reset email
 */
function sendPasswordResetEmail(
    string $email,
    string $fullName,
    string $verificationCode,
    string $resetUrl,
    array $config,
    ?string &$deliveryError = null
): bool
{
    $deliveryError = null;

    try {
        $smtp = $config['smtp'] ?? [];
        $host = trim((string) ($smtp['host'] ?? ''));
        $port = (int) ($smtp['port'] ?? 587);
        $username = trim((string) ($smtp['username'] ?? ''));
        $password = preg_replace('/\s+/', '', (string) ($smtp['password'] ?? '')) ?? '';
        $encryption = strtolower(trim((string) ($smtp['encryption'] ?? 'tls')));

        if ($host === '' || $port <= 0 || $username === '' || $password === '') {
            throw new RuntimeException('SMTP_HOST, SMTP_PORT, SMTP_USER, and SMTP_PASS must be configured.');
        }

        $secureModes = [
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
        ];
        if (!isset($secureModes[$encryption])) {
            throw new RuntimeException('SMTP encryption must be configured as tls or ssl.');
        }

        $safeName = htmlspecialchars($fullName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCode = htmlspecialchars($verificationCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeResetUrl = htmlspecialchars($resetUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $host;
        $mail->SMTPAuth = true;
        $mail->AuthType = 'LOGIN';
        $mail->Username = $username;
        $mail->Password = $password;
        $mail->SMTPSecure = $secureModes[$encryption];
        $mail->Port = $port;
        $mail->Timeout = 15;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($username, 'Mekdela Amba University SDSS');
        $mail->addAddress($email, $fullName);
        $mail->isHTML(true);
        $mail->Subject = 'Password Reset Request - Mekdela Amba University SDSS';
        $mail->Body = '<p>Dear ' . $safeName . ',</p>'
            . '<p>Your 6-digit password reset code is <strong>' . $safeCode . '</strong>.</p>'
            . '<p>It expires in 15 minutes. Enter this code on the password reset page.</p>'
            . '<p><a href="' . $safeResetUrl . '">Continue to password reset</a></p>'
            . '<p>If you did not request this, you can ignore this email.</p>';
        $mail->AltBody = "Your password reset code is {$verificationCode}. It expires in 15 minutes.\n\nReset page: {$resetUrl}";
        $mail->send();
        return true;
    } catch (Throwable $exception) {
        error_log('Password reset email failed: ' . $exception->getMessage());
        if (stripos($exception->getMessage(), 'authenticate') !== false) {
            $deliveryError = 'smtp_authentication';
        } else {
            $deliveryError = 'smtp_delivery';
        }
        return false;
    }
}

function isLocalDevelopment(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $host === 'localhost' || str_contains($host, 'localhost') || $host === '127.0.0.1' || $remoteAddr === '127.0.0.1' || $remoteAddr === '::1';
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
