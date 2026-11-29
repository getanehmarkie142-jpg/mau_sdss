<?php
/** @var array $user */
$pageTitle = $pageTitle ?? 'Admin Panel';
$activePage = $activePage ?? '';
$pdo = $pdo ?? null;
$adminId = (int) ($user['id'] ?? $_SESSION['user_id'] ?? 0);
$adminRecord = $user;
if ($pdo instanceof PDO) {
  $adminStmt = $pdo->prepare('SELECT full_name, username, email, role, profile_photo FROM users WHERE id = :id AND role = "admin" LIMIT 1');
  $adminStmt->execute([':id' => $adminId]);
  $adminRecord = $adminStmt->fetch() ?: $user;
}
$adminProfilePhoto = trim((string) ($adminRecord['profile_photo'] ?? ''));
$adminProfileFile = $adminProfilePhoto !== '' ? dirname(__DIR__) . '/' . ltrim($adminProfilePhoto, '/\\') : '';
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($pageTitle) ?> | MAU SDSS</title>
  <link rel="stylesheet"
    href="../assets/css/admin.css?v=<?= (int) (@filemtime(__DIR__ . '/../assets/css/admin.css') ?: 0) ?>">
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css">
</head>

<body>
  <div class="admin-shell">
    <?php require __DIR__ . '/../admin/includes/admin_sidebar.php'; ?>
    <main class="admin-main">
      <header class="admin-global-header" data-role="admin">
        <div class="admin-global-identity">
          <?php if ($adminProfilePhoto !== '' && is_file($adminProfileFile)): ?>
            <img src="../<?= e($adminProfilePhoto) ?>?v=<?= (int) (@filemtime($adminProfileFile) ?: time()) ?>"
              alt="<?= e($adminRecord['full_name'] ?? 'Administrator') ?> profile photo" />
          <?php else: ?>
            <img src="../image/logo.png" alt="MAU logo" />
          <?php endif; ?>
          <span><small>Welcome
              Back</small><strong><?= e($adminRecord['full_name'] ?? 'Administrator') ?></strong></span>
        </div>
        <a class="admin-global-logout admin-logout-btn logout-btn" href="../logout.php" aria-label="Logout">
          <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
          <span><?= e($dashboardText['logout'] ?? 'Logout') ?></span>
        </a>
      </header>
      <header class="admin-topbar dashboard-header" data-role="admin">
        <button class="menu-toggle" type="button"
          aria-label="<?= e($dashboardText['open_navigation'] ?? 'Open navigation') ?>" aria-controls="admin-sidebar"
          aria-expanded="false"><i class="fa-solid fa-bars"></i></button>
        <div class="page-title-area">
          <span class="header-mark" aria-hidden="true"><i class="fa-solid fa-shield-halved"></i></span>
          <div class="page-title-text">
            <p class="eyebrow"><?= e($dashboardText['header_eyebrow'] ?? 'Administrator access') ?></p>
            <h1><?= e($pageTitle) ?></h1>
          </div>
        </div>
      </header>