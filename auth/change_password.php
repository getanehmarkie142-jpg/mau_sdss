<?php

declare(strict_types=1);

require_once __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

ensureSessionStarted();
if (empty($_SESSION['authenticated']) || empty($_SESSION['user_id'])) {
    http_response_code(401);
    header('Location: /mau_sdss/login.html?error=' . urlencode('Please login first to change your password.'));
    exit;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$pdo = getPDO();
$errorMessage = '';
$successMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'Invalid security token. Please try again.';
    } else {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if ($currentPassword === '') {
            $errorMessage = 'Current password is required.';
        } elseif ($newPassword === '' || $confirmPassword === '') {
            $errorMessage = 'New password and confirm password are required.';
        } elseif (strlen($newPassword) < 8) {
            $errorMessage = 'New password must be at least 8 characters long.';
        } elseif (!preg_match('/[A-Z]/', $newPassword) || !preg_match('/[a-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
            $errorMessage = 'New password must include uppercase, lowercase, and a number.';
        } elseif ($newPassword !== $confirmPassword) {
            $errorMessage = 'New password and confirmation do not match.';
        } else {
            $userRow = $pdo->prepare('SELECT id, password, full_name, role FROM users WHERE id = :id LIMIT 1');
            $userRow->execute([':id' => $userId]);
            $account = $userRow->fetch(PDO::FETCH_ASSOC);

            if (!$account || !is_string($account['password']) || !password_verify($currentPassword, $account['password'])) {
                $errorMessage = 'Current password is incorrect.';
            } elseif ($newPassword === $currentPassword) {
                $errorMessage = 'New password must be different from the current password.';
            } else {
                $stmt = $pdo->prepare('UPDATE users SET password = :password, updated_at = NOW() WHERE id = :id');
                $stmt->execute([
                    ':password' => password_hash($newPassword, PASSWORD_DEFAULT),
                    ':id' => $userId,
                ]);

                auditLog($pdo, 'password_changed', 'user', $userId, "User '{$_SESSION['full_name']}' changed their own password.");
                clearUserSession();
                $successMessage = 'Password changed successfully. Please login again using your new password.';
                header('Location: /mau_sdss/login.html?success=' . urlencode($successMessage));
                exit;
            }
        }
    }
}

$redirectRole = normalizeRole((string) ($_SESSION['role'] ?? ''));
$dashboard = $redirectRole !== 'unknown' ? getDashboardByRole($redirectRole) : 'login.html';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Change Password | MAU SDSS</title>
    <link rel="stylesheet" href="/mau_sdss/assets/css/dashboard.css" />
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css"
        crossorigin="anonymous" referrerpolicy="no-referrer" />
    <style>
        body {
            background: #f8fafc;
            margin: 0;
            font-family: Arial, sans-serif;
        }

        .pwd-page {
            max-width: 760px;
            margin: 48px auto;
            padding: 24px;
        }

        .pwd-card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 18px;
            padding: 28px;
            box-shadow: 0 15px 35px rgba(15, 23, 42, .08);
        }

        .pwd-title {
            margin: 0 0 18px;
            color: #0f172a;
        }

        .alert {
            border-radius: 12px;
            padding: 12px 14px;
            margin-bottom: 18px;
            font-weight: 600;
        }

        .alert.error {
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .alert.success {
            background: #ecfdf5;
            color: #166534;
            border: 1px solid #bbf7d0;
        }

        .form-grid {
            display: grid;
            gap: 18px;
        }

        .field {
            display: grid;
            gap: 8px;
        }

        label {
            font-weight: 700;
            color: #334155;
        }

        input {
            width: 100%;
            padding: 12px 14px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font-size: 1rem;
        }

        .actions {
            display: flex;
            gap: 12px;
            margin-top: 8px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: none;
            border-radius: 10px;
            padding: 12px 18px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .btn-primary {
            background: #2563eb;
            color: #fff;
        }

        .btn-secondary {
            background: #e2e8f0;
            color: #0f172a;
        }
    </style>
</head>

<body>
    <div class="pwd-page">
        <div class="pwd-card">
            <p class="eyebrow">Security</p>
            <h1 class="pwd-title">Change Password</h1>
            <?php if ($errorMessage !== ''): ?>
                <div class="alert error"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <form method="POST" action="/mau_sdss/auth/change_password.php" autocomplete="off">
                <input type="hidden" name="csrf_token"
                    value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>" />
                <div class="form-grid">
                    <div class="field">
                        <label for="current_password">Current Password</label>
                        <input id="current_password" name="current_password" type="password" required
                            autocomplete="current-password" />
                    </div>
                    <div class="field">
                        <label for="new_password">New Password</label>
                        <input id="new_password" name="new_password" type="password" minlength="8" required
                            autocomplete="new-password" />
                    </div>
                    <div class="field">
                        <label for="confirm_password">Confirm New Password</label>
                        <input id="confirm_password" name="confirm_password" type="password" minlength="8" required
                            autocomplete="new-password" />
                    </div>
                </div>
                <div class="actions">
                    <button class="btn btn-primary" type="submit">Save New Password</button>
                    <a class="btn btn-secondary" href="/mau_sdss/<?= ltrim($dashboard, '/'); ?>">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</body>

</html>