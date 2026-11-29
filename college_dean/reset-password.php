<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$token = (string) ($_GET['token'] ?? '');
if (!preg_match('/\A[a-f0-9]{64}\z/i', $token)) {
    http_response_code(400);
    $validToken = false;
} else {
    $tokenHash = hash('sha256', $token);
    $statement = getResetPDO()->prepare(
        'SELECT id FROM users WHERE reset_token = :token AND reset_token_expires_at > UTC_TIMESTAMP() LIMIT 1'
    );
    $statement->execute([':token' => $tokenHash]);
    $validToken = (bool) $statement->fetch();
    if (!$validToken) {
        http_response_code(400);
    }
}

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Choose a new password</title>
</head>

<body>
    <main>
        <?php if ($validToken): ?>
            <h1>Choose a new password</h1>
            <form action="update-password.php" method="post">
                <input type="hidden" name="token" value="<?= escapeHtml($token) ?>">
                <label for="password">New password</label>
                <input id="password" name="password" type="password" autocomplete="new-password" minlength="12"
                    maxlength="72" required>
                <label for="password_confirmation">Confirm new password</label>
                <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password"
                    minlength="12" maxlength="72" required>
                <p>Use at least 12 characters. Passwords are limited to 72 bytes.</p>
                <button type="submit">Update password</button>
            </form>
        <?php else: ?>
            <h1>Reset link unavailable</h1>
            <p>This link is invalid, expired, or has already been used. Request a new link to continue.</p>
            <a href="forgot-password.html">Request a new reset link</a>
        <?php endif; ?>
    </main>
</body>

</html>