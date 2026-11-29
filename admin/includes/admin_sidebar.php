<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/dashboard-navigation.php';

$adminNavigation = getDashboardNavigation(getPDO(), 'admin');
$adminBrand = 'MAU Admin Panel';
$adminNavigationAria = 'Admin navigation';
try {
  $adminBrandStmt = getPDO()->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('admin_dashboard_brand', 'admin_dashboard_navigation_aria')");
  $adminBrandStmt->execute();
  foreach ($adminBrandStmt->fetchAll(PDO::FETCH_ASSOC) as $setting) {
    if ($setting['setting_key'] === 'admin_dashboard_brand')
      $adminBrand = trim((string) $setting['setting_value']);
    if ($setting['setting_key'] === 'admin_dashboard_navigation_aria')
      $adminNavigationAria = trim((string) $setting['setting_value']);
  }
} catch (Throwable $exception) {
}

$currentSidebarFile = basename((string) ($_SERVER['PHP_SELF'] ?? ''));
$sidebarActivePage = trim((string) ($activePage ?? ''));

$sidebarIsSectionActive = static function (string $href, string $label) use ($currentSidebarFile, $sidebarActivePage): bool {
  $normalizedHref = strtolower(basename($href));
  $normalizedCurrent = strtolower($currentSidebarFile);
  $normalizedLabel = strtolower($label);
  $normalizedActivePage = strtolower($sidebarActivePage);

  if ($normalizedCurrent === $normalizedHref) {
    return true;
  }

  $departmentSubpages = ['department_add.php', 'department_edit.php'];
  $userSubpages = ['view_user.php'];
  $studentSubpages = ['student_edit.php'];

  if ($normalizedLabel === 'departments' && in_array($normalizedCurrent, $departmentSubpages, true)) {
    return true;
  }

  if ($normalizedLabel === 'users' && in_array($normalizedCurrent, $userSubpages, true)) {
    return true;
  }

  if ($normalizedLabel === 'manage students' && in_array($normalizedCurrent, $studentSubpages, true)) {
    return true;
  }

  return $normalizedActivePage !== '' && $normalizedActivePage === $normalizedLabel;
};

$sidebarAdminId = (int) ($_SESSION['user_id'] ?? 0);
$sidebarPhoto = trim((string) ($_SESSION['profile_photo'] ?? ''));

if ($sidebarAdminId > 0 && $sidebarPhoto === '') {
  try {
    $sidebarPdo = getPDO();
    $sidebarStmt = $sidebarPdo->prepare('SELECT profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
    $sidebarStmt->execute([':id' => $sidebarAdminId, ':role' => 'admin']);
    $sidebarPhoto = trim((string) ($sidebarStmt->fetchColumn() ?: ''));
    if ($sidebarPhoto !== '') {
      $_SESSION['profile_photo'] = $sidebarPhoto;
    }
  } catch (Throwable $e) {
    $sidebarPhoto = '';
  }
}

$sidebarPhotoPath = $sidebarPhoto !== '' ? dirname(__DIR__, 2) . '/' . ltrim($sidebarPhoto, '/\\') : '';
$sidebarPhotoSrc = ($sidebarPhoto !== '' && is_file($sidebarPhotoPath)) ? '../' . ltrim($sidebarPhoto, '/\\') : '../image/logo.png';
?>
<aside class="admin-sidebar" id="admin-sidebar">
  <a class="admin-brand" href="dashboard.php">
    <img src="<?= e($sidebarPhotoSrc) ?>" alt="Admin profile photo" class="admin-brand-avatar">
    <span><?= e($adminBrand) ?></span>
  </a>
  <nav aria-label="<?= e($adminNavigationAria) ?>">
    <?php foreach ($adminNavigation as [$href, $label, $icon]): ?>
      <a class="admin-nav-link <?= $sidebarIsSectionActive($href, $label) ? 'active' : '' ?>" href="<?= e($href) ?>"><i
          class="fa-solid <?= e($icon) ?>" aria-hidden="true"></i><span><?= e($label) ?></span></a>
    <?php endforeach; ?>
  </nav>
</aside>
<script src="/mau_sdss/js/dashboard-content.js"></script>