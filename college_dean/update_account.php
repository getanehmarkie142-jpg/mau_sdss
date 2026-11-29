<?php

declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/username-validation.php';

ensureRole('college_dean');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: profile.php');
    exit;
}

$pdo = getPDO();
$deanId = (int) ($_SESSION['user_id'] ?? 0);

$redirectToForm = static function (string $message) use ($deanId, $pdo): void {
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $username = trim((string) ($_POST['username'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));

    $_SESSION['account_change_error'] = $message;
    $_SESSION['account_change_form'] = [
        'full_name' => $fullName,
        'username' => $username,
        'email' => $email,
    ];

    header('Location: change_account.php?error=' . urlencode($message));
    exit;
};

if (!verifyCsrfToken()) {
    $redirectToForm('Invalid security token.');
}

$storedUser = $pdo->prepare('SELECT id, full_name, username, email, password, role FROM users WHERE id = :id AND role = :role LIMIT 1');
$storedUser->execute([':id' => $deanId, ':role' => 'college_dean']);
$currentAccount = $storedUser->fetch(PDO::FETCH_ASSOC);

if (!$currentAccount) {
    $_SESSION['account_change_error'] = 'Your account could not be found.';
    header('Location: profile.php');
    exit;
}

$fullName = trim((string) ($_POST['full_name'] ?? ''));
$username = trim((string) ($_POST['username'] ?? ''));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$currentPassword = (string) ($_POST['current_password'] ?? '');
$newPassword = (string) ($_POST['new_password'] ?? '');
$confirmPassword = (string) ($_POST['confirm_password'] ?? '');

if ($fullName === '' || mb_strlen($fullName) > 150) {
    $redirectToForm('Please enter a valid full name.');
}

if (!isValidUsername($username)) {
    $redirectToForm('Username must be 3-50 characters, include at least one letter and one number, and may use @, period, underscore, or hyphen.');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $redirectToForm('Please enter a valid email address.');
}

$duplicateUser = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:username) AND id != :id AND role = :role LIMIT 1');
$duplicateUser->execute([':username' => $username, ':id' => $deanId, ':role' => 'college_dean']);
if ($duplicateUser->fetchColumn()) {
    $redirectToForm('Username is already in use.');
}

$duplicateEmail = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(:email) AND id != :id AND role = :role LIMIT 1');
$duplicateEmail->execute([':email' => $email, ':id' => $deanId, ':role' => 'college_dean']);
if ($duplicateEmail->fetchColumn()) {
    $redirectToForm('Email address is already registered.');
}

$passwordChangeRequested = $currentPassword !== '' || $newPassword !== '' || $confirmPassword !== '';
if ($passwordChangeRequested) {
    if ($currentPassword === '') {
        $redirectToForm('Current password is required when changing your password.');
    }

    if ($newPassword === '' || $confirmPassword === '') {
        $redirectToForm('New password and confirmation are required.');
    }

    if (strlen($newPassword) < 8) {
        $redirectToForm('New password must be at least 8 characters long.');
    }

    if ($newPassword !== $confirmPassword) {
        $redirectToForm('New password and confirmation do not match.');
    }

    if (!is_string($currentAccount['password']) || !password_verify($currentPassword, $currentAccount['password'])) {
        $redirectToForm('Current password is incorrect.');
    }
}

try {
    $pdo->beginTransaction();

    $setClauses = [
        'full_name = :full_name',
        'username = :username',
        'email = :email',
    ];
    $params = [
        ':full_name' => $fullName,
        ':username' => $username,
        ':email' => $email,
        ':id' => $deanId,
        ':role' => 'college_dean',
    ];

    if ($passwordChangeRequested) {
        $setClauses[] = 'password = :password';
        $params[':password'] = password_hash($newPassword, PASSWORD_DEFAULT);
    }

    $sql = 'UPDATE users SET ' . implode(', ', $setClauses) . ' WHERE id = :id AND role = :role';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('College dean account update failed: ' . $e->getMessage());
    $_SESSION['account_change_error'] = 'Unable to update account information. Please try again.';
    header('Location: change_account.php');
    exit;
}

$_SESSION['full_name'] = $fullName;
$_SESSION['username'] = $username;
$_SESSION['email'] = $email;

header('Location: profile.php?account_updated=1');
exit;
