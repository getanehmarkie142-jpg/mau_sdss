<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/dashboard-navigation.php';

$currentPage = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$departmentHeadNavItems = array_map(static fn(array $item): array => [$item[0], $item[1], 'fa-solid ' . $item[2], $item[3]], getDashboardNavigation(getPDO(), 'department_head'));

$sidebarPhoto = trim((string) ($user['profile_photo'] ?? ''));
$sidebarPhotoFile = $sidebarPhoto !== '' ? __DIR__ . '/../../' . ltrim($sidebarPhoto, '/\\') : '';
?>
<aside class="sidebar">
  <div class="brand">
    <?php if ($sidebarPhoto !== '' && is_file($sidebarPhotoFile)): ?>
      <img src="../<?= e($sidebarPhoto) ?>?v=<?= (int) (@filemtime($sidebarPhotoFile) ?: time()) ?>"
        alt="Department Head profile photo" />
    <?php else: ?>
      <img src="../image/logo.png" alt="MAU Logo" />
    <?php endif; ?>
    <div>
      <h2>MAU Department Head</h2>
    </div>
  </div>

  <nav>
    <?php foreach ($departmentHeadNavItems as [$href, $label, $icon]): ?>
      <a href="<?= e($href) ?>" class="nav-link <?= $currentPage === $href ? 'active' : '' ?>">
        <i class="<?= e($icon) ?>"></i>
        <span><?= e($label) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>
</aside>
<script src="/mau_sdss/js/dashboard-content.js"></script>