<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';

header('Cache-Control: no-store');

function showResult(string $message, bool $success = false): void
{
    $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Password update</title><body><main><p>' . $safeMessage . '</p>';
    if ($success) {
        echo '<a href="../login.html">Sign in</a>';
    } else {
        echo '<a href="forgot-password.html">Request another reset link</a>';
    }
    echo '</main></body></html>';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    showResult('Submit the password reset form to update your password.');
    exit;
}

$token = (string) ($_POST['token'] ?? '');
$password = (string) ($_POST['password'] ?? '');
$confirmation = (string) ($_POST['password_confirmation'] ?? '');

if (!preg_match('/\A[a-f0-9]{64}\z/i', $token)) {
    http_response_code(400);
    showResult('This reset link is invalid or expired.');
    exit;
}
if (strlen($password) < 12 || strlen($password) > 72) {
    http_response_code(400);
    showResult('Use a password between 12 and 72 bytes.');
    exit;
}
if (!hash_equals($password, $confirmation)) {
    http_response_code(400);
    showResult('The password confirmation does not match.');
    exit;
}

try {
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $statement = getResetPDO()->prepare(
        'UPDATE users
         SET password = :password, reset_token = NULL, reset_token_expires_at = NULL
         WHERE reset_token = :token AND reset_token_expires_at > UTC_TIMESTAMP()'
    );
    $statement->execute([
        ':password' => $passwordHash,
        ':token' => hash('sha256', $token),
    ]);

    if ($statement->rowCount() !== 1) {
        http_response_code(400);
        showResult('This reset link is invalid, expired, or has already been used.');
        exit;
    }

    showResult('Your password has been updated. You can now sign in.', true);
} catch (Throwable $exception) {
    error_log('Password update failed: ' . $exception->getMessage());
    http_response_code(500);
    showResult('The password could not be updated right now. Please try again later.');
}