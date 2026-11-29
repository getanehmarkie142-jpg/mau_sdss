<?php
// Shared Registrar top header. The photo is refreshed from the authenticated account.
$registrarUser = $user ?? getCurrentUser();
$registrarProfilePhoto = trim((string) ($registrarUser['profile_photo'] ?? ''));
if ($registrarProfilePhoto === '') {
    try {
        $registrarPdo = getPDO();
        $registrarPhotoStmt = $registrarPdo->prepare('SELECT profile_photo FROM users WHERE id = :id AND role = :role LIMIT 1');
        $registrarPhotoStmt->execute([':id' => (int) $registrarUser['id'], ':role' => 'registrar_officer']);
        $registrarProfilePhoto = trim((string) ($registrarPhotoStmt->fetchColumn() ?: ''));
        if ($registrarProfilePhoto !== '') {
            $_SESSION['profile_photo'] = $registrarProfilePhoto;
        }
    } catch (Throwable $exception) {
        error_log('Registrar profile photo lookup error: ' . $exception->getMessage());
    }
}
$registrarProfileFile = $registrarProfilePhoto !== '' ? dirname(__DIR__, 2) . '/' . ltrim($registrarProfilePhoto, '/\\') : '';
$registrarPageTitle = $pageTitle ?? 'Registrar Dashboard';
$registrarPageEyebrow = $pageEyebrow ?? 'Registrar portal';
$registrarHeaderIcon = $registrarHeaderIcon ?? 'fa-file-signature';
$registrarDisplayName = trim((string) ($registrarUser['full_name'] ?? 'Registrar Officer'));
$registrarUsername = trim((string) ($registrarUser['username'] ?? 'registrar_officer'));
$registrarPhotoUrl = $registrarProfilePhoto !== '' && $registrarProfileFile !== '' && is_file($registrarProfileFile)
    ? '../' . ltrim($registrarProfilePhoto, '/\\')
    : '../image/logo.png';
$registrarHeaderMode = $registrarHeaderMode ?? 'default';
?>
<link rel="stylesheet" href="../assets/css/dashboard.css?v=registrar-shell-20260923-v2" />
<header class="registrar-global-header" data-role="registrar">
    <div class="registrar-global-actions">
        <div class="registrar-global-identity">
            <img src="<?= htmlspecialchars($registrarPhotoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="">
            <span><small>Welcome Back</small><strong>Registrar</strong></span>
        </div>
        <a class="registrar-logout-btn logout-btn" href="../logout.php" aria-label="Logout">
            <i class="fa-solid fa-right-from-bracket"></i>
            <span>Logout</span>
        </a>
    </div>
</header>
<header class="topbar dashboard-header registrar-page-title" data-role="registrar">
    <div class="page-title-area">
        <span class="header-mark" aria-hidden="true"><i
                class="fa-solid <?= htmlspecialchars($registrarHeaderIcon, ENT_QUOTES, 'UTF-8') ?>"></i></span>
        <div class="page-title-text">
            <p class="helper-text"><?= htmlspecialchars($registrarPageEyebrow, ENT_QUOTES, 'UTF-8') ?></p>
            <h1 class="page-title"><?= htmlspecialchars($registrarPageTitle, ENT_QUOTES, 'UTF-8') ?></h1>
        </div>
    </div>
</header>