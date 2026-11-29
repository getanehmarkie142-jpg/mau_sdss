<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/includes/db.php';

header('Cache-Control: no-store');

function renderMessage(string $message): void
{
    $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Password reset</title><body><main><p>' . $safeMessage . '</p><a href="forgot-password.html">Back</a></main></body></html>';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    renderMessage('Use the password reset form to request a link.');
    exit;
}

$email = trim((string) ($_POST['email'] ?? ''));
if (strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    http_response_code(400);
    renderMessage('Enter a valid email address.');
    exit;
}

$genericMessage = 'If an account matches that email address, a password reset link will be sent shortly.';
$resetTokenHash = null;

try {
    $pdo = getResetPDO();
    $userQuery = $pdo->prepare('SELECT id, email FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1');
    $userQuery->execute([':email' => $email]);
    $user = $userQuery->fetch();

    if ($user) {
        $token = bin2hex(random_bytes(32));
        $resetTokenHash = hash('sha256', $token);
        $saveToken = $pdo->prepare(
            'UPDATE users
             SET reset_token = :token, reset_token_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)
             WHERE id = :id'
        );
        $saveToken->execute([':token' => $resetTokenHash, ':id' => $user['id']]);

        $baseUrl = rtrim((string) ($_ENV['APP_BASE_URL'] ?? 'http://localhost/mau_sdss/college_dean'), '/');
        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false || !in_array(parse_url($baseUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new RuntimeException('APP_BASE_URL must be an absolute HTTP or HTTPS URL.');
        }
        $resetUrl = $baseUrl . '/reset-password.php?token=' . rawurlencode($token);

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $_ENV['SMTP_HOST'] ?? '';
        $mail->SMTPAuth = true;
        $mail->Username = $_ENV['SMTP_USER'] ?? '';
        $mail->Password = $_ENV['SMTP_PASS'] ?? '';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int) ($_ENV['SMTP_PORT'] ?? 587);
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($mail->Username, 'MAU SDSS');
        $mail->addAddress((string) $user['email']);
        $mail->isHTML(true);
        $mail->Subject = 'Password reset request';
        $mail->Body = '<p>A password reset was requested for your account.</p><p><a href="' . htmlspecialchars($resetUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">Reset your password</a></p><p>This link expires in 30 minutes. If you did not request it, you can ignore this email.</p>';
        $mail->AltBody = "Reset your password using this link (expires in 30 minutes):\n" . $resetUrl;
        $mail->send();
    }

    renderMessage($genericMessage);
} catch (Throwable $exception) {
    if ($resetTokenHash !== null) {
        try {
            $clearToken = getResetPDO()->prepare(
                'UPDATE users SET reset_token = NULL, reset_token_expires_at = NULL WHERE reset_token = :token'
            );
            $clearToken->execute([':token' => $resetTokenHash]);
        } catch (Throwable $cleanupException) {
            error_log('Password reset token cleanup failed: ' . $cleanupException->getMessage());
        }
    }
    error_log('Password reset request failed: ' . $exception->getMessage());
    renderMessage('The reset request could not be processed right now. Please try again later.');
}