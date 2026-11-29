<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/username-validation.php';
require_once __DIR__ . '/../config/db.php';

ensureRole('registrar_officer');
$user = getCurrentUser();

$pdo = getPDO();
$message = '';
$error = '';
$profileImage = '';

// CSRF Protection
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Fetch Full User Details from DB
$userId = (int) ($user['id'] ?? 0);
$userDetails = [];

if ($userId) {
    try {
        $stmt = $pdo->prepare("SELECT id, full_name, username, email, role, status, created_at, profile_photo FROM users WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $userDetails = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $profileImage = trim((string) ($userDetails['profile_photo'] ?? ''));
    } catch (PDOException $e) {
        error_log('Profile Fetch Error: ' . $e->getMessage());
    }
}

// Handle Profile Updates & Password Change
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!validateCsrfToken($token)) {
        $error = 'Invalid security token. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'update_profile') {
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $username = strtolower(trim((string) ($_POST['username'] ?? '')));
            $email = trim((string) ($_POST['email'] ?? ''));

            if (!isValidUsername($username)) {
                $error = 'Username must be 3-50 characters, include at least one letter and one number, and may use @, period, underscore, or hyphen.';
            } elseif (!empty($fullName) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                try {
                    $duplicateStmt = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:username) AND id <> :id LIMIT 1');
                    $duplicateStmt->execute([':username' => $username, ':id' => $userId]);
                    if ($duplicateStmt->fetchColumn() !== false) {
                        throw new InvalidArgumentException('That username is already in use.');
                    }
                    $stmt = $pdo->prepare("UPDATE users SET username = :username, full_name = :name, email = :email WHERE id = :id AND role = :role");
                    $stmt->execute([':username' => $username, ':name' => $fullName, ':email' => $email, ':id' => $userId, ':role' => 'registrar_officer']);
                    $message = 'Profile details updated successfully!';
                    $_SESSION['user']['full_name'] = $fullName;
                    $_SESSION['user']['username'] = $username;
                    $_SESSION['user']['email'] = $email;
                    $userDetails['full_name'] = $fullName;
                    $userDetails['username'] = $username;
                    $userDetails['email'] = $email;
                } catch (InvalidArgumentException $e) {
                    $error = $e->getMessage();
                } catch (PDOException $e) {
                    error_log('Profile Update Error: ' . $e->getMessage());
                    $error = 'Failed to update profile details.';
                }
            } else {
                $error = 'Please provide a valid full name and email address.';
            }
        } elseif ($action === 'change_password') {
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

            if ($userId <= 0) {
                $error = 'Unable to identify your account. Please sign in again.';
            } elseif ($currentPassword === '') {
                $error = 'Please enter your current password.';
            } elseif (strlen($newPassword) < 8) {
                $error = 'New password must be at least 8 characters long.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'New password and confirmation do not match.';
            } else {
                // Verify Current Password
                $stmt = $pdo->prepare('SELECT password FROM users WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $userId]);
                $hash = $stmt->fetchColumn();

                if (is_string($hash) && password_verify($currentPassword, $hash)) {
                    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                    $updateStmt = $pdo->prepare('UPDATE users SET password = :pass WHERE id = :id');
                    $updateStmt->execute([':pass' => $newHash, ':id' => $userId]);
                    clearUserSession();
                    header('Location: /mau_sdss/login.html?success=' . urlencode('Password changed successfully. Please login again using your new password.'));
                    exit;
                } else {
                    $error = 'Incorrect current password.';
                }
            }
        } elseif ($action === 'upload_photo' || $action === 'remove_photo') {
            try {
                $oldPhoto = trim((string) ($userDetails['profile_photo'] ?? ''));
                if ($action === 'remove_photo') {
                    $photoStmt = $pdo->prepare('UPDATE users SET profile_photo = NULL WHERE id = :id AND role = :role');
                    $photoStmt->execute([':id' => $userId, ':role' => 'registrar_officer']);
                    $profileImage = '';
                    $userDetails['profile_photo'] = null;
                    $_SESSION['profile_photo'] = '';
                    if ($oldPhoto !== '' && is_file(__DIR__ . '/../' . ltrim($oldPhoto, '/\\'))) {
                        @unlink(__DIR__ . '/../' . ltrim($oldPhoto, '/\\'));
                    }
                    $message = 'Profile photo removed successfully.';
                } elseif (empty($_FILES['profile_photo']) || $_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
                    throw new InvalidArgumentException('Please choose a valid profile photo.');
                } else {
                    $photo = $_FILES['profile_photo'];
                    if ((int) $photo['size'] > 2 * 1024 * 1024) {
                        throw new InvalidArgumentException('Profile photo must be 2 MB or smaller.');
                    }
                    $extension = strtolower(pathinfo((string) $photo['name'], PATHINFO_EXTENSION));
                    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $photo['tmp_name']);
                    $imageInfo = @getimagesize((string) $photo['tmp_name']);
                    $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
                    if (!isset($allowed[$extension]) || $mime !== $allowed[$extension] || $imageInfo === false || (int) $imageInfo[0] < 50 || (int) $imageInfo[1] < 50) {
                        throw new InvalidArgumentException('Only valid JPG, JPEG, PNG, or WEBP images are allowed.');
                    }
                    $uploadDirectory = __DIR__ . '/../uploads/profile';
                    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0750, true)) {
                        throw new RuntimeException('Unable to prepare the profile photo directory.');
                    }
                    $filename = 'registrar_' . bin2hex(random_bytes(12)) . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
                    $destination = $uploadDirectory . DIRECTORY_SEPARATOR . $filename;
                    if (!is_uploaded_file((string) $photo['tmp_name']) || !move_uploaded_file((string) $photo['tmp_name'], $destination)) {
                        throw new RuntimeException('Unable to save the profile photo.');
                    }
                    $newPhoto = 'uploads/profile/' . $filename;
                    try {
                        $photoStmt = $pdo->prepare('UPDATE users SET profile_photo = :photo WHERE id = :id AND role = :role');
                        $photoStmt->execute([':photo' => $newPhoto, ':id' => $userId, ':role' => 'registrar_officer']);
                    } catch (Throwable $photoError) {
                        @unlink($destination);
                        throw $photoError;
                    }
                    $profileImage = $newPhoto;
                    $userDetails['profile_photo'] = $newPhoto;
                    $_SESSION['profile_photo'] = $newPhoto;
                    if ($oldPhoto !== '' && is_file(__DIR__ . '/../' . ltrim($oldPhoto, '/\\'))) {
                        @unlink(__DIR__ . '/../' . ltrim($oldPhoto, '/\\'));
                    }
                    $message = 'Profile photo updated successfully.';
                }
            } catch (Throwable $photoException) {
                error_log('Registrar profile photo error: ' . $photoException->getMessage());
                $error = $photoException instanceof InvalidArgumentException ? $photoException->getMessage() : 'Unable to update the profile photo.';
            }
        }
    }
}

// Fallback values
$displayFullName = $userDetails['full_name'] ?? $user['full_name'] ?? 'Registrar Officer';
$displayUsername = $userDetails['username'] ?? $user['username'] ?? 'registrar01';
$displayEmail = $userDetails['email'] ?? $user['email'] ?? 'registrar01@mauniversity.edu';
$displayRole = $userDetails['role'] ?? $user['role'] ?? 'registrar_officer';
$displayMemberSince = !empty($userDetails['created_at']) ? date('M d, Y', strtotime($userDetails['created_at'])) : 'August 2026';
$profileImageFile = $profileImage !== '' ? __DIR__ . '/../' . ltrim($profileImage, '/\\') : '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Profile | Registrar Dashboard | MAU SDSS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
        crossorigin="anonymous">
    <link rel="stylesheet" href="../assets/css/dashboard.css" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
</head>

<body class="registrar-dashboard-page registrar-profile-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <!-- Main Workspace -->
        <main class="main-area">
            <?php $pageTitle = 'Profile';
            $pageEyebrow = 'Registrar profile';
            $hideRegistrarHeaderPhoto = false;
            $registrarHeaderMode = 'logout-only';
            include __DIR__ . '/includes/header.php'; ?>

            <!-- Alerts -->
            <?php if (!empty($message)): ?>
                <div class="alert alert-success alert-dismissible fade show ms-4 me-4" role="alert">
                    <i
                        class="fa-solid fa-circle-check me-2"></i><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show ms-4 me-4" role="alert">
                    <i
                        class="fa-solid fa-triangle-exclamation me-2"></i><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <section class="card registrar-photo-card">
                <div class="registrar-current-photo">
                    <?php if ($profileImage !== '' && is_file($profileImageFile)): ?>
                        <img id="registrarProfilePreview" class="registrar-profile-image"
                            src="../<?php echo htmlspecialchars($profileImage, ENT_QUOTES, 'UTF-8'); ?>"
                            alt="Current Registrar profile photo">
                    <?php else: ?>
                        <img id="registrarProfilePreview" class="registrar-profile-image" src="../image/logo.png"
                            alt="Default Registrar profile photo">
                    <?php endif; ?>
                </div>
                <div>
                    <h3>Change Profile Photo</h3>
                    <form method="post" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token"
                            value="<?php echo htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="upload_photo">
                        <input type="file" name="profile_photo"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required>
                        <small>JPG, JPEG, PNG, or WEBP. Maximum size: 2 MB.</small>
                        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-upload"></i> Upload
                            Photo</button>
                    </form>
                    <?php if ($profileImage !== ''): ?>
                        <form method="post" class="registrar-remove-photo-form">
                            <input type="hidden" name="csrf_token"
                                value="<?php echo htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="remove_photo">
                            <button type="submit" class="btn btn-outline-danger"><i class="fa-solid fa-trash"></i> Remove
                                Photo</button>
                        </form>
                    <?php endif; ?>
                </div>
            </section>

            <div class="row g-4 ms-4 me-4 mb-4" id="account-settings">
                <!-- Account Details Card -->
                <div class="col-md-6">
                    <div class="card p-4 border-0 shadow-sm h-100">
                        <h4 class="mb-3"><i class="fa-solid fa-id-card me-2 text-primary"></i>Account Details</h4>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="action" value="update_profile">

                            <div class="mb-3">
                                <label class="form-label text-muted">Full Name</label>
                                <input type="text" name="full_name" class="form-control"
                                    value="<?php echo htmlspecialchars($displayFullName, ENT_QUOTES, 'UTF-8'); ?>"
                                    required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-muted">Username</label>
                                <input type="text" name="username" class="form-control" minlength="3" maxlength="50"
                                    pattern="(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9@._\-]{3,50}"
                                    title="Use 3-50 characters with at least one letter and one number. Optional special characters: @ . _ -."
                                    value="<?php echo htmlspecialchars($displayUsername, ENT_QUOTES, 'UTF-8'); ?>"
                                    autocomplete="username" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-muted">Email</label>
                                <input type="email" name="email" class="form-control"
                                    value="<?php echo htmlspecialchars($displayEmail, ENT_QUOTES, 'UTF-8'); ?>"
                                    required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-muted">Role</label>
                                <input type="text" class="form-control bg-light text-capitalize"
                                    value="<?php echo htmlspecialchars($displayRole, ENT_QUOTES, 'UTF-8'); ?>" readonly>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-muted">Member Since</label>
                                <input type="text" class="form-control bg-light"
                                    value="<?php echo htmlspecialchars($displayMemberSince, ENT_QUOTES, 'UTF-8'); ?>"
                                    readonly>
                            </div>
                            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>
                                Save Changes</button>
                        </form>
                    </div>
                </div>

                <!-- Password Change Card -->
                <div class="col-md-6">
                    <div class="card p-4 border-0 shadow-sm h-100">
                        <h4 class="mb-3"><i class="fa-solid fa-lock me-2 text-warning"></i>Change Password</h4>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="action" value="change_password">

                            <div class="mb-3">
                                <label class="form-label text-muted">Current Password</label>
                                <input type="password" name="current_password" class="form-control"
                                    autocomplete="current-password" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-muted">New Password</label>
                                <input type="password" name="new_password" class="form-control" minlength="8"
                                    autocomplete="new-password" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-muted">Confirm New Password</label>
                                <input type="password" name="confirm_password" class="form-control" minlength="8"
                                    autocomplete="new-password" required>
                            </div>
                            <button type="submit" class="btn btn-warning"><i class="fa-solid fa-key me-1"></i> Update
                                Password</button>
                        </form>
                    </div>
                </div>
            </div>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/dashboard.js"></script>
</body>

</html>