<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';

requireAdmin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: settings.php');
    exit;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
try {
    requireValidCsrf();
    $photo = $_FILES['profile_photo'] ?? null;
    if (!is_array($photo) || ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Please select a profile photo.');
    }
    if ((int) $photo['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Image size must not exceed 2MB.');
    }

    $extension = strtolower(pathinfo((string) ($photo['name'] ?? ''), PATHINFO_EXTENSION));
    $allowedTypes = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) ($photo['tmp_name'] ?? ''));
    if (!is_uploaded_file((string) ($photo['tmp_name'] ?? '')) || !isset($allowedTypes[$extension]) || $mime !== $allowedTypes[$extension] || @getimagesize((string) $photo['tmp_name']) === false) {
        throw new InvalidArgumentException('Only valid JPG, PNG, and WEBP images are allowed.');
    }

    $pdo = getPDO();
    $currentStmt = $pdo->prepare('SELECT profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
    $currentStmt->execute([':id' => $userId, ':role' => 'admin']);
    $oldPhoto = trim((string) ($currentStmt->fetchColumn() ?: ''));

    $directory = __DIR__ . '/../uploads/profile';
    if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
        throw new RuntimeException('Unable to prepare the upload directory.');
    }
    $storedExtension = $extension === 'jpeg' ? 'jpg' : $extension;
    $filename = 'admin_' . $userId . '_' . bin2hex(random_bytes(16)) . '.' . $storedExtension;
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file((string) $photo['tmp_name'], $destination)) {
        throw new RuntimeException('Unable to save the profile photo.');
    }

    $newPhoto = 'uploads/profile/' . $filename;
    try {
        $updateStmt = $pdo->prepare('UPDATE users SET profile_photo = :photo WHERE id = :id AND role = :role');
        $updateStmt->execute([':photo' => $newPhoto, ':id' => $userId, ':role' => 'admin']);
    } catch (Throwable $exception) {
        @unlink($destination);
        throw $exception;
    }

    $_SESSION['profile_photo'] = $newPhoto;
    if ($oldPhoto !== '' && is_file(__DIR__ . '/../' . ltrim($oldPhoto, '/\\'))) {
        @unlink(__DIR__ . '/../' . ltrim($oldPhoto, '/\\'));
    }
    header('Location: settings.php?photo=updated');
    exit;
} catch (Throwable $exception) {
    error_log('Admin header profile photo error: ' . $exception->getMessage());
    $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to upload the profile photo. Please try again later.';
    header('Location: settings.php?photo_error=' . rawurlencode($message));
    exit;
}
