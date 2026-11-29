<?php
// Reusable student sidebar
require_once __DIR__ . '/../includes/dashboard-navigation.php';
$current = basename($_SERVER['SCRIPT_NAME']);
$studentId = (int) ($_SESSION['user_id'] ?? 0);
$studentPhoto = '';
$studentPhotoFile = '';
$unreadNotifications = 0;
if (!empty($studentSidebarDataLoaded)) {
  $studentPhoto = trim((string) ($profilePhoto ?? ''));
  $studentPhotoFile = $studentPhoto !== '' ? __DIR__ . '/../' . ltrim($studentPhoto, '/\\') : '';
  $unreadNotifications = (int) ($unreadNotifications ?? 0);
} else {
  try {
    $photoStmt = getPDO()->prepare('SELECT profile_photo FROM students WHERE user_id = :user_id LIMIT 1');
    $photoStmt->execute([':user_id' => $studentId]);
    $studentPhoto = trim((string) ($photoStmt->fetchColumn() ?: ''));
    $studentPhotoFile = $studentPhoto !== '' ? __DIR__ . '/../' . ltrim($studentPhoto, '/\\') : '';
    $notificationStmt = getPDO()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND (status = "unread" OR is_read = 0)');
    $notificationStmt->execute([':user_id' => $studentId]);
    $unreadNotifications = (int) $notificationStmt->fetchColumn();
  } catch (Throwable $exception) {
    error_log('Student sidebar profile photo error: ' . $exception->getMessage());
  }
}
?>
<header class="student-portal-header" data-role="student">
  <div class="student-brand-lockup">
    <?php if ($studentPhoto !== '' && is_file($studentPhotoFile)): ?>
      <img
        src="../<?= htmlspecialchars($studentPhoto, ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) (@filemtime($studentPhotoFile) ?: time()) ?>"
        alt="Student profile" class="student-header-logo" />
    <?php else: ?>
      <img src="../image/logo.png" alt="MAU logo" class="student-header-logo" />
    <?php endif; ?>
    <div class="student-brand-copy">
      <strong>MAU Student Hub</strong>
      <span>Mekdela Amba University</span>
    </div>
  </div>
  <div class="student-global-actions">
    <a class="student-notification-link" href="notifications.php" aria-label="Notifications">
      <i class="fa-solid fa-bell" aria-hidden="true"></i>
      <?php if ($unreadNotifications > 0): ?><span
          class="student-notification-badge"><?= $unreadNotifications ?></span><?php endif; ?>
    </a>
    <span class="student-header-separator" aria-hidden="true"></span>
    <div class="student-header-identity">
      <span class="student-header-avatar student-header-avatar-fallback" aria-hidden="true"><i
          class="fa-solid fa-user"></i></span>
      <span class="student-header-identity-copy">
        <small>Welcome Back</small>
        <strong>Student</strong>
      </span>
    </div>
    <a class="topbar-logout-btn logout-btn student-header-logout" href="../logout.php" aria-label="Logout">
      <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
      <span>Logout</span>
    </a>
  </div>
</header>
<aside class="sidebar">
  <nav class="nav-links">
    <?php foreach (getDashboardNavigation(getPDO(), 'student') as [$href, $label, $icon]): ?>
      <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>"
        class="nav-link <?= $current === basename($href) ? 'active' : '' ?>">
        <i class="fa-solid <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>"></i>
        <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
      </a>
    <?php endforeach; ?>
  </nav>
</aside>
<script>
  try {
    localStorage.setItem('mau_selected_language', 'en');
    document.documentElement.lang = 'en';
  } catch (error) {
    console.warn('Language override failed:', error);
  }
</script>
<script src="/mau_sdss/js/dashboard-content.js"></script>
<script src="/mau_sdss/lang-switch.js"></script>