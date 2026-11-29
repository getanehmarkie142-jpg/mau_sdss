<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/username-validation.php';

ensureRole('department_head');
$user = getCurrentUser();
$pdo = getPDO();
$userId = (int) ($user['id'] ?? 0);
$message = '';
$messageType = 'success';
$profile = ['full_name' => $user['full_name'] ?? '', 'username' => $user['username'] ?? '', 'email' => $user['email'] ?? '', 'phone' => '', 'password' => '', 'profile_photo' => $user['profile_photo'] ?? ''];

$profileStmt = $pdo->prepare('SELECT full_name, username, email, phone, password, profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
$profileStmt->execute([':id' => $userId, ':role' => 'department_head']);
$profile = array_merge($profile, $profileStmt->fetch(PDO::FETCH_ASSOC) ?: []);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'update_department_head_account') {
    try {
        requireValidCsrf();
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));

        $isProfileEdit = array_key_exists('username', $_POST);
        $username = $isProfileEdit
            ? strtolower(trim((string) $_POST['username']))
            : (string) ($profile['username'] ?? '');

        if ($isProfileEdit && !isValidUsername($username)) {
            throw new InvalidArgumentException('Username must be 3-50 characters, include at least one letter and one number, and may use @, period, underscore, or hyphen.');
        }
        if ($isProfileEdit && ($fullName === '' || mb_strlen($fullName) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150 || mb_strlen($phone) > 50)) {
            throw new InvalidArgumentException('Enter a valid full name, email address, and phone number.');
        }
        $duplicateStmt = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:username) AND id <> :id LIMIT 1');
        $duplicateStmt->execute([':username' => $username, ':id' => $userId]);
        if ($duplicateStmt->fetchColumn() !== false) {
            throw new InvalidArgumentException('That username is already in use.');
        }
        $oldUsername = (string) ($profile['username'] ?? '');

        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
        $passwordSql = '';
        $params = [];
        $passwordChanged = false;
        if ($currentPassword !== '' || $newPassword !== '' || $confirmPassword !== '') {
            if (!password_verify($currentPassword, (string) $profile['password'])) {
                throw new InvalidArgumentException('Current password is incorrect.');
            }
            if ($newPassword === '' || $newPassword !== $confirmPassword) {
                throw new InvalidArgumentException('New passwords do not match.');
            }
            if (strlen($newPassword) < 8 || !preg_match('/[A-Z]/', $newPassword) || !preg_match('/[a-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
                throw new InvalidArgumentException('New password must be at least 8 characters and include uppercase, lowercase, and a number.');
            }
            $passwordChanged = true;
            $passwordSql = ', password = :password';
            $params[':password'] = password_hash($newPassword, PASSWORD_DEFAULT);
        } elseif (!$isProfileEdit) {
            throw new InvalidArgumentException('Enter your current password and a new password.');
        }

        if ($isProfileEdit) {
            $update = $pdo->prepare("UPDATE users SET username = :username, full_name = :full_name, email = :email, phone = :phone$passwordSql, updated_at = NOW() WHERE id = :id AND role = :role");
            $update->execute(array_merge([':username' => $username, ':full_name' => $fullName, ':email' => $email, ':phone' => $phone !== '' ? $phone : null, ':id' => $userId, ':role' => 'department_head'], $params));
            $_SESSION['full_name'] = $fullName;
            $_SESSION['username'] = $username;
            $_SESSION['email'] = $email;
            if (strcasecmp((string) $oldUsername, $username) !== 0) {
                auditLog($pdo, 'username_changed', 'user', $userId, "Username changed from '{$oldUsername}' to '{$username}'.");
            }
        } else {
            $update = $pdo->prepare("UPDATE users SET password = :password, updated_at = NOW() WHERE id = :id AND role = :role");
            $update->execute([':password' => $params[':password'], ':id' => $userId, ':role' => 'department_head']);
        }
        if ($passwordChanged) {
            clearUserSession();
            header('Location: /mau_sdss/login.html?success=' . urlencode('Password changed successfully. Please login again using your new password.'));
            exit;
        }
        header('Location: settings.php?account=updated');
        exit;
    } catch (Throwable $exception) {
        $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to update your account right now.';
        $messageType = 'error';
    }
}

$profilePhoto = trim((string) ($profile['profile_photo'] ?? ''));
$profilePhotoFile = $profilePhoto !== '' ? __DIR__ . '/../' . ltrim($profilePhoto, '/\\') : '';
function departmentSettingsEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Account Settings | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css">
    <style>
        .settings-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .settings-panel {
            padding: 26px;
        }

        .settings-panel h2 {
            margin-top: 0;
        }

        .settings-panel p {
            color: var(--muted);
        }

        .settings-form {
            display: grid;
            gap: 15px;
        }

        .settings-form label {
            display: grid;
            gap: 7px;
            font-weight: 700;
        }

        .settings-form input {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid var(--border);
            border-radius: 9px;
            font: inherit;
            color: var(--text);
            background: #fff;
        }

        .settings-form input:focus {
            outline: 3px solid rgba(37, 99, 235, .16);
            border-color: var(--primary);
        }

        .settings-button {
            border: 0;
            border-radius: 9px;
            padding: 12px 16px;
            color: #fff;
            background: var(--primary);
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        .settings-alert {
            margin-bottom: 18px;
            padding: 12px 14px;
            border-radius: 9px;
        }

        .settings-alert.success {
            color: #15803d;
            background: #edf9f2;
        }

        .settings-alert.error {
            color: #b91c1c;
            background: #fff2f2;
        }

        .settings-note {
            font-size: .88rem;
        }

        .settings-photo {
            display: flex;
            align-items: center;
            gap: 18px;
            margin-bottom: 24px;
            padding-bottom: 20px;
            border-bottom: 1px solid var(--border);
        }

        .settings-photo img {
            width: 82px;
            height: 82px;
            border: 3px solid #dbeafe;
            border-radius: 50%;
            object-fit: cover;
        }

        @media (max-width: 760px) {
            .settings-grid {
                grid-template-columns: 1fr;
            }

            .settings-panel {
                padding: 20px;
            }
        }
    </style>
</head>

<body class="department-head-page">
    <div class="layout">
        <?php require __DIR__ . '/includes/sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Account Settings';
            require __DIR__ . '/includes/header.php'; ?>
            <?php if (($_GET['account'] ?? '') === 'updated'): ?>
                <div class="settings-alert success">Account settings updated successfully.</div><?php endif; ?>
            <?php if ($message !== ''): ?>
                <div class="settings-alert <?= departmentSettingsEscape($messageType) ?>">
                    <?= departmentSettingsEscape($message) ?>
                </div><?php endif; ?>
            <div class="settings-grid">
                <section class="card settings-panel">
                    <div class="settings-photo"><img
                            src="<?= $profilePhoto !== '' && is_file($profilePhotoFile) ? '../' . departmentSettingsEscape($profilePhoto) : '../image/logo.png' ?>"
                            alt="Your profile photo">
                        <div>
                            <h2>Profile</h2>
                            <p>Keep your contact information current.</p>
                        </div>
                    </div>
                    <form method="post" class="settings-form">
                        <?= csrfField() ?><input type="hidden" name="profile_action"
                            value="update_department_head_account">
                        <label for="full_name">Full name<input id="full_name" name="full_name" maxlength="150" required
                                value="<?= departmentSettingsEscape($profile['full_name']) ?>"></label>
                        <label for="username">Username<input class="profile-username-field" id="username"
                                name="username" type="text" minlength="3" maxlength="50" autocomplete="username"
                                pattern="(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9@._\-]{3,50}"
                                title="Use 3-50 characters with at least one letter and one number. Optional special characters: @ . _ -."
                                required value="<?= departmentSettingsEscape($profile['username']) ?>"></label>
                        <label for="email">Email address<input id="email" name="email" type="email" maxlength="150"
                                required value="<?= departmentSettingsEscape($profile['email']) ?>"></label>
                        <label for="phone">Phone number<input id="phone" name="phone" type="tel" maxlength="50"
                                value="<?= departmentSettingsEscape($profile['phone']) ?>"></label>
                        <button class="settings-button" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save
                            profile</button>
                    </form>
                </section>
                <section class="card settings-panel">
                    <h2>Change password</h2>
                    <p>Use your current password to create a new secure password.</p>
                    <form method="post" class="settings-form">
                        <?= csrfField() ?><input type="hidden" name="profile_action"
                            value="update_department_head_account">
                        <label for="current_password">Current password<input id="current_password"
                                name="current_password" type="password" autocomplete="current-password"
                                required></label>
                        <label for="new_password">New password<input id="new_password" name="new_password"
                                type="password" minlength="8" autocomplete="new-password" required></label>
                        <label for="confirm_password">Confirm new password<input id="confirm_password"
                                name="confirm_password" type="password" minlength="8" autocomplete="new-password"
                                required></label>
                        <p class="settings-note">Minimum 8 characters with uppercase, lowercase, and a number.</p>
                        <button class="settings-button" type="submit"><i class="fa-solid fa-key"></i> Change
                            password</button>
                    </form>
                </section>
            </div>
        </main>
        <?php require __DIR__ . '/includes/footer.php'; ?>
    </div>
</body>

</html>