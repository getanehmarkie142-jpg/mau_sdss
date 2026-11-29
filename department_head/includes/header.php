<?php
declare(strict_types=1);

$headerPhoto = trim((string) ($user['profile_photo'] ?? ''));
$headerPhotoFile = $headerPhoto !== '' ? __DIR__ . '/../../' . ltrim($headerPhoto, '/\\') : '';
$headerName = trim((string) ($user['full_name'] ?? 'Department Head'));
?>
<header class="department-head-global-header" data-role="department-head">
  <div class="department-head-global-identity">
    <?php if ($headerPhoto !== '' && is_file($headerPhotoFile)): ?>
      <img src="../<?= e($headerPhoto) ?>?v=<?= (int) (@filemtime($headerPhotoFile) ?: time()) ?>"
        alt="<?= e($headerName) ?> profile photo" />
    <?php else: ?>
      <img src="../image/logo.png" alt="MAU logo" />
    <?php endif; ?>
    <span><small>Welcome Back</small><strong><?= e($headerName) ?></strong></span>
  </div>
  <a class="topbar-logout-btn logout-btn department-head-header-logout" href="../logout.php" aria-label="Logout">
    <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
    <span>Logout</span>
  </a>
</header>
<header class="topbar dashboard-header" data-role="department-head">
  <div class="page-title-area">
    <span class="header-mark" aria-hidden="true"><i class="fa-solid fa-sitemap"></i></span>
    <div class="page-title-text">
      <p class="helper-text">Department head workspace</p>
      <h1 class="page-title"><?= isset($pageTitle) ? e($pageTitle) : 'Department Head' ?></h1>
    </div>
  </div>
</header>