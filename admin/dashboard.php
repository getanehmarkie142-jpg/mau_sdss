<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
$user = getCurrentUser();
$pdo = null;
$adminProfile = ['full_name' => '', 'username' => '', 'email' => '', 'phone' => '', 'password' => '', 'profile_photo' => ''];
$profileMessage = '';
$profileMessageType = 'success';
$adminId = (int) ($_SESSION['user_id'] ?? 0);
$activeUsers = 0;
$totalStudents = 0;
$pendingRequests = 0;
$totalDepartments = 0;
$totalColleges = 0;
$systemOperational = true;
$dashboardText = [
  'brand' => 'MAU Admin Panel',
  'page_title' => 'Admin Dashboard',
  'header_eyebrow' => 'Administrator access',
  'title' => 'University administration at a glance',
  'edit_text' => 'Edit Dashboard Text',
  'logout' => 'Logout',
  'summary_aria' => 'Dashboard summary',
  'navigation_aria' => 'Admin navigation',
  'open_navigation' => 'Open navigation',
  'active_users_label' => 'Active Users',
  'active_users_text' => 'Accounts currently enabled in the system.',
  'total_students_label' => 'Total Students',
  'total_students_text' => 'Registered student accounts in the system.',
  'pending_requests_label' => 'Pending Requests',
  'pending_requests_text' => 'Department selection requests awaiting review.',
  'total_departments_label' => 'Total Departments',
  'total_departments_text' => 'Academic departments currently active in the registry.',
  'total_colleges_label' => 'Total Colleges',
  'total_colleges_text' => 'Academic colleges managed by the university.',
  'system_status_label' => 'System Status',
  'operational_text' => 'Operational',
  'system_healthy_text' => 'Database connection is healthy.',
  'system_unavailable_text' => 'The system is not currently able to reach the database.',
];
$registrarPhone = '+251 91 234 5678';
if ($pdo instanceof PDO) {
  $registrarPhoneSetting = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contact_office_1_phone' LIMIT 1")->fetchColumn();
  if (is_string($registrarPhoneSetting) && trim($registrarPhoneSetting) !== '') {
    $registrarPhone = trim($registrarPhoneSetting);
  }
}
$registrarPhoneHref = 'tel:' . preg_replace('/[^0-9+]/', '', $registrarPhone);

try {
  $pdo = getPDO();
  $dashboardTextStmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'admin_dashboard_%'");
  foreach ($dashboardTextStmt->fetchAll(PDO::FETCH_ASSOC) as $setting) {
    $textKey = preg_replace('/^admin_dashboard_/', '', (string) $setting['setting_key']);
    if (is_string($textKey) && array_key_exists($textKey, $dashboardText))
      $dashboardText[$textKey] = (string) $setting['setting_value'];
  }
  $adminStmt = $pdo->prepare('SELECT full_name, username, email, phone, password, profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
  $adminStmt->execute([':id' => $adminId, ':role' => 'admin']);
  $adminProfile = array_merge($adminProfile, $adminStmt->fetch(PDO::FETCH_ASSOC) ?: []);

  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save_account') {
      $fullName = trim((string) ($_POST['full_name'] ?? ''));
      $email = trim((string) ($_POST['email'] ?? ''));
      $phone = trim((string) ($_POST['phone'] ?? ''));
      if ($fullName === '' || mb_strlen($fullName) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($phone) > 50) {
        throw new InvalidArgumentException('Please enter a valid name, email, and phone number.');
      }
      $currentPassword = (string) ($_POST['current_password'] ?? '');
      $newPassword = (string) ($_POST['new_password'] ?? '');
      $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
      $passwordSql = '';
      $passwordParams = [];
      $passwordChanged = false;
      if ($currentPassword !== '' || $newPassword !== '' || $confirmPassword !== '') {
        if (!password_verify($currentPassword, (string) $adminProfile['password']) || strlen($newPassword) < 8 || $newPassword !== $confirmPassword) {
          throw new InvalidArgumentException('Enter the correct current password and matching new password of at least 8 characters.');
        }
        $passwordChanged = true;
        $passwordSql = ', password = :password';
        $passwordParams[':password'] = password_hash($newPassword, PASSWORD_DEFAULT);
      }
      $accountStmt = $pdo->prepare("UPDATE users SET full_name = :full_name, email = :email, phone = :phone$passwordSql WHERE id = :id AND role = :role");
      $accountStmt->execute(array_merge([':full_name' => $fullName, ':email' => $email, ':phone' => $phone !== '' ? $phone : null, ':id' => $adminId, ':role' => 'admin'], $passwordParams));
      $_SESSION['full_name'] = $fullName;
      $_SESSION['email'] = $email;
      if ($passwordChanged) {
        clearUserSession();
        header('Location: /mau_sdss/login.html?success=' . urlencode('Password changed successfully. Please login again using your new password.'));
        exit;
      }
      $profileMessage = 'Account settings saved successfully.';
    } elseif ($action === 'upload_photo') {
      $photo = $_FILES['profile_photo'] ?? null;
      if (!is_array($photo) || ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int) $photo['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Please choose an image up to 2MB.');
      }
      $extension = strtolower(pathinfo((string) ($photo['name'] ?? ''), PATHINFO_EXTENSION));
      $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
      $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $photo['tmp_name']);
      if (!is_uploaded_file((string) $photo['tmp_name']) || !isset($allowed[$extension]) || $mime !== $allowed[$extension] || @getimagesize((string) $photo['tmp_name']) === false) {
        throw new InvalidArgumentException('Only valid JPG, PNG, and WEBP images are allowed.');
      }
      $directory = __DIR__ . '/../uploads/profile';
      if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
        throw new RuntimeException('Unable to prepare the profile photo directory.');
      }
      $filename = 'admin_' . $adminId . '_' . bin2hex(random_bytes(16)) . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
      $destination = $directory . DIRECTORY_SEPARATOR . $filename;
      if (!move_uploaded_file((string) $photo['tmp_name'], $destination)) {
        throw new RuntimeException('Unable to save the profile photo.');
      }
      $newPhoto = 'uploads/profile/' . $filename;
      $photoStmt = $pdo->prepare('UPDATE users SET profile_photo = :photo WHERE id = :id AND role = :role');
      $photoStmt->execute([':photo' => $newPhoto, ':id' => $adminId, ':role' => 'admin']);
      if ($adminProfile['profile_photo'] !== '' && is_file(__DIR__ . '/../' . ltrim((string) $adminProfile['profile_photo'], '/\\'))) {
        @unlink(__DIR__ . '/../' . ltrim((string) $adminProfile['profile_photo'], '/\\'));
      }
      $adminProfile['profile_photo'] = $newPhoto;
      $_SESSION['profile_photo'] = $newPhoto;
      $profileMessage = 'Profile photo updated successfully.';
    } elseif ($action === 'remove_photo') {
      $photoStmt = $pdo->prepare('UPDATE users SET profile_photo = NULL WHERE id = :id AND role = :role');
      $photoStmt->execute([':id' => $adminId, ':role' => 'admin']);
      if ($adminProfile['profile_photo'] !== '' && is_file(__DIR__ . '/../' . ltrim((string) $adminProfile['profile_photo'], '/\\'))) {
        @unlink(__DIR__ . '/../' . ltrim((string) $adminProfile['profile_photo'], '/\\'));
      }
      $adminProfile['profile_photo'] = '';
      $_SESSION['profile_photo'] = '';
      $profileMessage = 'Profile photo removed successfully.';
    }
  }
  $statsStmt = $pdo->query(
    "SELECT
       (SELECT COUNT(*) FROM users WHERE status = 'ACTIVE') AS active_users,
       (SELECT COUNT(*) FROM users WHERE role = 'student') AS total_students,
       (SELECT COUNT(*) FROM placements WHERE status = 'pending') AS pending_requests,
       (SELECT COUNT(*) FROM departments) AS total_departments,
       (SELECT COUNT(*) FROM colleges) AS total_colleges"
  );
  $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
  $activeUsers = (int) ($stats['active_users'] ?? 0);
  $totalStudents = (int) ($stats['total_students'] ?? 0);
  $pendingRequests = (int) ($stats['pending_requests'] ?? 0);
  $totalDepartments = (int) ($stats['total_departments'] ?? 0);
  $totalColleges = (int) ($stats['total_colleges'] ?? 0);
  $systemOperational = true;
} catch (PDOException $exception) {
  error_log('Dashboard health check failed: ' . $exception->getMessage());
  $systemOperational = false;
} catch (InvalidArgumentException $exception) {
  $profileMessage = $exception->getMessage();
  $profileMessageType = 'error';
} catch (Throwable $exception) {
  error_log('Admin dashboard profile error: ' . $exception->getMessage());
  $profileMessage = 'Unable to save your profile changes.';
  $profileMessageType = 'error';
}

$pageTitle = $dashboardText['page_title'];
$activePage = 'Dashboard';
require __DIR__ . '/../includes/header.php';
?>
<section class="page-actions">
  <div>
    <p class="eyebrow"><?= e($dashboardText['header_eyebrow']) ?></p>
    <h2><?= e($dashboardText['title']) ?></h2>
  </div>
  <a class="button secondary" href="settings.php#admin-dashboard-text">
    <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i> <?= e($dashboardText['edit_text']) ?>
  </a>
</section>

<section class="stats-grid" aria-label="<?= e($dashboardText['summary_aria']) ?>">
  <article class="stat-card">
    <div class="stat-icon"><i class="fa-solid fa-users"></i></div>
    <span><?= e($dashboardText['active_users_label']) ?></span>
    <strong><?= $activeUsers ?></strong>
    <p><?= e($dashboardText['active_users_text']) ?></p>
  </article>

  <article class="stat-card">
    <div class="stat-icon"><i class="fa-solid fa-user-graduate"></i></div>
    <span><?= e($dashboardText['total_students_label']) ?></span>
    <strong><?= $totalStudents ?></strong>
    <p><?= e($dashboardText['total_students_text']) ?></p>
  </article>

  <article class="stat-card">
    <div class="stat-icon"><i class="fa-solid fa-clock"></i></div>
    <span><?= e($dashboardText['pending_requests_label']) ?></span>
    <strong><?= $pendingRequests ?></strong>
    <p><?= e($dashboardText['pending_requests_text']) ?></p>
  </article>

  <article class="stat-card">
    <div class="stat-icon"><i class="fa-solid fa-building-columns"></i></div>
    <span><?= e($dashboardText['total_departments_label']) ?></span>
    <strong><?= $totalDepartments ?></strong>
    <p><?= e($dashboardText['total_departments_text']) ?></p>
  </article>

  <a class="stat-card stat-card-link" href="colleges.php">
    <div class="stat-icon"><i class="fa-solid fa-school"></i></div>
    <span><?= e($dashboardText['total_colleges_label']) ?></span>
    <strong><?= $totalColleges ?></strong>
    <p><?= e($dashboardText['total_colleges_text']) ?></p>
  </a>

  <article class="stat-card status-card">
    <div class="stat-icon"><i class="fa-solid fa-circle-check"></i></div>
    <span><?= e($dashboardText['system_status_label']) ?></span>
    <strong class="status-value <?= $systemOperational ? 'status-operational' : 'status-error' ?>">
      <?= $systemOperational ? e($dashboardText['operational_text']) : e($dashboardText['system_unavailable_text']) ?>
    </strong>
    <p>
      <?php if ($systemOperational): ?>
        <span class="status-dot"></span> <?= e($dashboardText['system_healthy_text']) ?>
      <?php else: ?>
        <?= e($dashboardText['system_unavailable_text']) ?>
      <?php endif; ?>
    </p>
  </article>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>