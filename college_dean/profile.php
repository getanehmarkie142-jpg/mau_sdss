<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/csrf.php';
ensureRole('college_dean');
$pdo = getPDO();
$deanId = (int) ($_SESSION['user_id'] ?? 0);
$message = '';
$messageType = 'success';
$stmt = $pdo->prepare('SELECT u.full_name, u.username, u.email, u.profile_photo, c.college_name FROM users u LEFT JOIN colleges c ON LOWER(TRIM(COALESCE(c.dean_email, ""))) = LOWER(TRIM(COALESCE(u.email, ""))) OR LOWER(TRIM(COALESCE(c.dean_name, ""))) = LOWER(TRIM(COALESCE(u.full_name, ""))) WHERE u.id = :id AND u.role = :role LIMIT 1');
$stmt->execute([':id' => $deanId, ':role' => 'college_dean']);
$profile = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
$photo = trim((string) ($profile['profile_photo'] ?? ''));
$photoFile = $photo !== '' ? __DIR__ . '/../' . ltrim($photo, '/\\') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['profile_action'] ?? '') === 'update_profile_photo') {
    try {
        requireValidCsrf();
        $file = $_FILES['profile_photo'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK)
            throw new InvalidArgumentException('Unable to upload the image. Please try again.');
        if ((int) $file['size'] > 2 * 1024 * 1024)
            throw new InvalidArgumentException('Image size must not exceed 2 MB.');
        $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) ($file['tmp_name'] ?? ''));
        if (!is_uploaded_file((string) ($file['tmp_name'] ?? '')) || !isset($allowed[$extension]) || $mime !== $allowed[$extension] || @getimagesize((string) $file['tmp_name']) === false)
            throw new InvalidArgumentException('Please upload a JPG, JPEG, PNG, or WEBP image.');
        $directory = __DIR__ . '/../uploads/profile';
        if (!is_dir($directory) && !mkdir($directory, 0750, true))
            throw new RuntimeException('Unable to prepare the upload directory.');
        $filename = 'dean_' . $deanId . '_' . bin2hex(random_bytes(16)) . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file((string) $file['tmp_name'], $destination))
            throw new RuntimeException('Unable to save the profile photo.');
        $newPhoto = 'uploads/profile/' . $filename;
        $update = $pdo->prepare('UPDATE users SET profile_photo = :photo WHERE id = :id AND role = :role');
        $update->execute([':photo' => $newPhoto, ':id' => $deanId, ':role' => 'college_dean']);
        $oldFile = strpos($photo, 'uploads/profile/') === 0 ? realpath(__DIR__ . '/../' . $photo) : false;
        $root = realpath($directory);
        if ($root !== false && $oldFile !== false && strpos($oldFile, $root . DIRECTORY_SEPARATOR) === 0 && is_file($oldFile))
            @unlink($oldFile);
        $_SESSION['profile_photo'] = $newPhoto;
        header('Location: profile.php?photo=updated');
        exit;
    } catch (Throwable $exception) {
        $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to save the profile photo. Please try again.';
        $messageType = 'error';
    }
}
function deanProfileEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
$photo = trim((string) ($profile['profile_photo'] ?? ''));
$photoFile = $photo !== '' ? __DIR__ . '/../' . ltrim($photo, '/\\') : '';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Profile | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
</head>

<body class="college-dean-page">
    <div class="layout">
        <aside class="sidebar">
            <div class="brand"><?php if ($photo !== '' && is_file($photoFile)): ?><img
                        src="../<?= deanProfileEscape($photo) ?>?v=<?= (int) (@filemtime($photoFile) ?: time()) ?>"
                        alt="College Dean profile photo"><?php else: ?><img src="../image/logo.png"
                        alt="MAU Logo"><?php endif; ?>
                <div>
                    <h2>College Dean</h2>
                </div>
            </div>
            <nav><a href="dashboard.php" class="nav-link"><i class="fa-solid fa-chart-column"></i> Dashboard</a><a
                    href="departments.php" class="nav-link"><i class="fa-solid fa-building"></i> Departments</a><a
                    href="reports.php" class="nav-link"><i class="fa-solid fa-file-invoice"></i> Reports</a><a
                    href="analytics.php" class="nav-link"><i class="fa-solid fa-chart-line"></i> Analytics</a><a
                    href="profile.php" class="nav-link active"><i class="fa-solid fa-user"></i> Profile</a>
            </nav>
        </aside>
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">College-level oversight</p>
                    <h1 class="page-title">Profile</h1>
                </div>
                <div class="header-logout-section">
                    <div class="college-dean-header-profile"><?php if ($photo !== '' && is_file($photoFile)): ?><img
                                src="../<?= deanProfileEscape($photo) ?>?v=<?= (int) (@filemtime($photoFile) ?: time()) ?>"
                                alt="College Dean profile photo"><?php else: ?><img src="../image/logo.png"
                                alt="Default College Dean profile photo"><?php endif; ?></div>
                    <a class="topbar-logout-btn" href="../logout.php" aria-label="Logout">
                        <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
                        <span>Logout</span>
                    </a>
                </div>
            </header><?php if (($_GET['photo'] ?? '') === 'updated'): ?>
                <div class="profile-alert success">Profile photo updated successfully.</div>
            <?php endif; ?><?php if (($message !== '') || (($_GET['account_updated'] ?? '') === '1')): ?>
                <div class="profile-alert success">
                    <?= deanProfileEscape(($_GET['account_updated'] ?? '') === '1' ? 'Account information updated successfully.' : $message) ?>
                </div>
            <?php endif; ?>
            <section class="card college-dean-photo-card">
                <h2>Profile Photo</h2>
                <div class="college-dean-photo-layout"><img id="collegeDeanPhotoPreview"
                        class="college-dean-profile-photo"
                        src="<?= $photo !== '' && is_file($photoFile) ? '../' . deanProfileEscape($photo) : '../image/logo.png' ?>"
                        alt="College Dean profile photo">
                    <div class="college-dean-photo-controls">
                        <p>Upload a professional profile photo</p>
                        <form method="post" enctype="multipart/form-data" id="collegeDeanPhotoForm">
                            <?= csrfField() ?><input type="hidden" name="profile_action"
                                value="update_profile_photo"><label for="collegeDeanPhotoInput" class="btn secondary"><i
                                    class="fa-solid fa-folder-open"></i> Choose File</label><input
                                id="collegeDeanPhotoInput" name="profile_photo" type="file"
                                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" hidden required><span
                                id="collegeDeanPhotoName">No file chosen</span><button type="submit" class="btn primary"
                                id="collegeDeanPhotoSubmit"><i class="fa-solid fa-camera"></i> Change Photo</button>
                        </form><small>JPG, JPEG, PNG or WEBP. Maximum size: 2 MB.</small>
                    </div>
                </div>
            </section>
            <section class="card">
                <div
                    style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:16px;">
                    <h2 style="margin:0;">Account Information</h2>
                    <a href="change_account.php" class="btn primary-btn"
                        style="display:inline-flex; align-items:center; gap:8px; text-decoration:none; padding:10px 16px; border-radius:10px; background:#1d4ed8; color:#fff; font-weight:700;">
                        <i class="fa-solid fa-user-pen"></i> Change Account
                    </a>
                </div>
                <table>
                    <tbody>
                        <tr>
                            <th>Full Name</th>
                            <td><?= deanProfileEscape($profile['full_name'] ?? '') ?></td>
                        </tr>
                        <tr>
                            <th>Username</th>
                            <td><?= deanProfileEscape($profile['username'] ?? '') ?></td>
                        </tr>
                        <tr>
                            <th>Email</th>
                            <td><?= deanProfileEscape($profile['email'] ?? '') ?></td>
                        </tr>
                        <tr>
                            <th>Role</th>
                            <td>College Dean</td>
                        </tr>
                        <tr>
                            <th>College Name</th>
                            <td><?= deanProfileEscape($profile['college_name'] ?? 'Not Assigned') ?></td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </main>
    </div>
    <?php require __DIR__ . '/includes/footer.php'; ?>
    <script>(() => { const form = document.getElementById('collegeDeanPhotoForm'), input = document.getElementById('collegeDeanPhotoInput'), preview = document.getElementById('collegeDeanPhotoPreview'), name = document.getElementById('collegeDeanPhotoName'), submit = document.getElementById('collegeDeanPhotoSubmit'); if (!form || !input || !preview || !name || !submit) return; input.addEventListener('change', () => { const file = input.files[0]; if (!file) return; if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 2 * 1024 * 1024) { alert(file.size > 2 * 1024 * 1024 ? 'Image size must not exceed 2 MB.' : 'Please upload a JPG, JPEG, PNG, or WEBP image.'); input.value = ''; name.textContent = 'No file chosen'; return; } name.textContent = file.name; preview.src = URL.createObjectURL(file); }); form.addEventListener('submit', () => { submit.disabled = true; submit.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Uploading...'; }); })();</script>
</body>

</html>