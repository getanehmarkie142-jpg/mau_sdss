<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
ensureRole('department_head');
$user = getCurrentUser();
$pdo = getPDO();
$userId = (int) ($user['id'] ?? 0);
$profileStmt = $pdo->prepare('SELECT profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
$profileStmt->execute([':id' => $userId, ':role' => 'department_head']);
$profilePhoto = trim((string) ($profileStmt->fetchColumn() ?: ''));
$profilePhotoFile = $profilePhoto !== '' ? __DIR__ . '/../' . ltrim($profilePhoto, '/\\') : '';
$photoMessage = '';
$photoMessageType = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'update_department_head_photo') {
    try {
        requireValidCsrf();
        $file = $_FILES['profile_photo'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Unable to upload the profile photo. Please try again.');
        }
        if ((int) $file['size'] > 2 * 1024 * 1024) {
            throw new InvalidArgumentException('Image size must not exceed 2 MB.');
        }
        $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) ($file['tmp_name'] ?? ''));
        if (!is_uploaded_file((string) ($file['tmp_name'] ?? '')) || !isset($allowed[$extension]) || $mime !== $allowed[$extension] || @getimagesize((string) $file['tmp_name']) === false) {
            throw new InvalidArgumentException('Please select a valid JPG, JPEG, PNG, or WEBP image.');
        }
        $directory = __DIR__ . '/../uploads/profile';
        if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
            throw new RuntimeException('Unable to prepare the profile upload directory.');
        }
        $filename = 'department_head_' . $userId . '_' . bin2hex(random_bytes(16)) . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file((string) $file['tmp_name'], $destination)) {
            throw new RuntimeException('Unable to save the profile photo.');
        }
        $newPhoto = 'uploads/profile/' . $filename;
        try {
            $updateStmt = $pdo->prepare('UPDATE users SET profile_photo = :photo WHERE id = :id AND role = :role');
            $updateStmt->execute([':photo' => $newPhoto, ':id' => $userId, ':role' => 'department_head']);
        } catch (Throwable $exception) {
            @unlink($destination);
            throw $exception;
        }
        $oldFile = strpos($profilePhoto, 'uploads/profile/') === 0 ? realpath(__DIR__ . '/../' . $profilePhoto) : false;
        $uploadRoot = realpath($directory);
        if ($uploadRoot !== false && $oldFile !== false && strpos($oldFile, $uploadRoot . DIRECTORY_SEPARATOR) === 0 && is_file($oldFile)) {
            @unlink($oldFile);
        }
        $_SESSION['profile_photo'] = $newPhoto;
        header('Location: profile.php?photo=updated');
        exit;
    } catch (Throwable $exception) {
        $photoMessage = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to save the profile photo. Please try again.';
        $photoMessageType = 'error';
    }
}
$profilePhoto = trim((string) ($profilePhoto ?? ''));
$profilePhotoFile = $profilePhoto !== '' ? __DIR__ . '/../' . ltrim($profilePhoto, '/\\') : '';
$stmt = $pdo->prepare('SELECT d.id, d.department_name AS department_name, d.code, d.capacity, c.college_name FROM department_heads dh INNER JOIN departments d ON d.id = dh.department_id LEFT JOIN colleges c ON c.college_id = d.college_id WHERE dh.user_id = :user_id LIMIT 1');
$stmt->execute([':user_id' => (int) $user['id']]);
$department = $stmt->fetch();
function profileEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Department Profile | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260930-department-profile">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
</head>

<body class="department-head-page">
    <div class="layout">
        <?php require __DIR__ . '/includes/sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Department Profile';
            require __DIR__ . '/includes/header.php'; ?>
            <?php if (($_GET['photo'] ?? '') === 'updated'): ?>
                <div class="profile-photo-alert success">Profile photo updated successfully.</div><?php endif; ?>
            <?php if ($photoMessage !== ''): ?>
                <div class="profile-photo-alert <?= profileEscape($photoMessageType) ?>"><?= profileEscape($photoMessage) ?>
                </div><?php endif; ?>
            <section class="card department-profile-card">
                <div class="department-profile-layout">
                    <div class="department-profile-content">
                        <div class="department-profile-heading">
                            <span class="department-profile-eyebrow"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> Academic unit</span>
                            <h2>Assigned Department</h2>
                            <p>Department information and current placement capacity.</p>
                        </div>
                        <?php if ($department): ?>
                            <dl class="department-profile-details">
                                <div>
                                    <dt>Department</dt>
                                    <dd><?= profileEscape($department['department_name']) ?></dd>
                                </div>
                                <div>
                                    <dt>Department code</dt>
                                    <dd><?= profileEscape($department['code'] ?: 'Not assigned') ?></dd>
                                </div>
                                <div>
                                    <dt>College</dt>
                                    <dd><?= profileEscape($department['college_name'] ?: 'Not assigned') ?></dd>
                                </div>
                                <div class="department-profile-capacity">
                                    <dt>Placement capacity</dt>
                                    <dd><i class="fa-solid fa-users" aria-hidden="true"></i> <?= (int) $department['capacity'] ?> seats</dd>
                                </div>
                            </dl>
                        <?php else: ?>
                            <div class="department-profile-empty">
                                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                                <p>Your account has not been assigned to a department. Contact an administrator.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="department-head-photo-area">
                        <img id="departmentHeadPhotoPreview" class="department-head-photo"
                            src="<?= $profilePhoto !== '' && is_file($profilePhotoFile) ? '../' . profileEscape($profilePhoto) : '../image/logo.png' ?>"
                            alt="Department Head profile photo">
                        <form method="post" enctype="multipart/form-data" id="departmentHeadPhotoForm">
                            <?= csrfField() ?>
                            <input type="hidden" name="profile_action" value="update_department_head_photo">
                            <label for="departmentHeadPhotoInput" class="department-head-photo-button">
                                <i class="fa-solid fa-camera" aria-hidden="true"></i> Change Photo
                            </label>
                            <input id="departmentHeadPhotoInput" name="profile_photo" type="file"
                                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" hidden required>
                            <button type="submit" class="department-head-save-button" id="departmentHeadPhotoSubmit"
                                disabled>Save Photo</button>
                            <small id="departmentHeadPhotoName">JPG, JPEG, PNG or WEBP. Maximum size: 2 MB.</small>
                        </form>
                    </div>
                </div>
            </section>
        </main>
        <?php require __DIR__ . '/includes/footer.php'; ?>
    </div>
    <script>
        (() => { const form = document.getElementById('departmentHeadPhotoForm'), input = document.getElementById('departmentHeadPhotoInput'), preview = document.getElementById('departmentHeadPhotoPreview'), name = document.getElementById('departmentHeadPhotoName'), submit = document.getElementById('departmentHeadPhotoSubmit'); if (!form || !input || !preview || !name || !submit) return; input.addEventListener('change', () => { const file = input.files[0]; if (!file) return; if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 2 * 1024 * 1024) { alert(file.size > 2 * 1024 * 1024 ? 'Image size must not exceed 2 MB.' : 'Please select a valid JPG, JPEG, PNG, or WEBP image.'); input.value = ''; name.textContent = 'JPG, JPEG, PNG or WEBP. Maximum size: 2 MB.'; submit.disabled = true; return; } name.textContent = file.name; preview.src = URL.createObjectURL(file); submit.disabled = false; }); form.addEventListener('submit', () => { submit.disabled = true; submit.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Uploading...'; }); })();
    </script>
</body>

</html>