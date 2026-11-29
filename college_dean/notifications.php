<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../auth.php';
ensureRole('college_dean');
$user = getCurrentUser();
$sidebarPhoto = trim((string) ($user['profile_photo'] ?? ''));
$sidebarPhotoFile = $sidebarPhoto !== '' ? __DIR__ . '/../' . ltrim($sidebarPhoto, '/\\') : '';
$sidebarMarkup = '<div class="brand">' . ($sidebarPhoto !== '' && is_file($sidebarPhotoFile) ? '<img src="../' . htmlspecialchars($sidebarPhoto, ENT_QUOTES, 'UTF-8') . '?v=' . (int) (@filemtime($sidebarPhotoFile) ?: time()) . '" alt="College Dean profile photo">' : '<img src="../image/logo.png" alt="MAU Logo">');
ob_start(static function (string $output) use ($sidebarMarkup): string {
    return str_replace('<div class="brand"><img src="../image/logo.png" alt="MAU Logo">', $sidebarMarkup, $output);
});
$pdo = getPDO();
$stmt = $pdo->prepare('SELECT id, title, message, status, created_at FROM notifications WHERE user_id = :user_id ORDER BY created_at DESC');
$stmt->execute([':user_id' => (int) $user['id']]);
$notifications = $stmt->fetchAll();
function notificationEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Notifications | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
</head>

<body class="college-dean-page">
    <div class="layout">
        <aside class="sidebar">
            <div class="brand"><img src="../image/logo.png" alt="MAU Logo">
                <div>
                    <h2>College Dean</h2>
                </div>
            </div>
            <nav><a href="dashboard.php" class="nav-link"><i class="fa-solid fa-chart-column"></i> Dashboard</a><a
                    href="departments.php" class="nav-link"><i class="fa-solid fa-building"></i> Departments</a><a
                    href="reports.php" class="nav-link"><i class="fa-solid fa-file-invoice"></i> Reports</a><a
                    href="analytics.php" class="nav-link"><i class="fa-solid fa-chart-line"></i> Analytics</a></nav>
        </aside>
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">College-level oversight</p>
                    <h1 class="page-title">Notifications</h1>
                </div>
                <div class="header-logout-section">
                    <div class="user-chip"><strong><?= notificationEscape($user['full_name']) ?></strong></div>
                    <a class="topbar-logout-btn" href="../logout.php" aria-label="Logout">
                        <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
                        <span>Logout</span>
                    </a>
                </div>
            </header>
            <section class="card table-card">
                <div class="section-header">
                    <h2>Your Notifications</h2><span><?= count($notifications) ?> notification(s)</span>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Message</th>
                                <th>Status</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody><?php foreach ($notifications as $notification): ?>
                                <tr>
                                    <td><strong><?= notificationEscape($notification['title']) ?></strong></td>
                                    <td><?= nl2br(notificationEscape($notification['message'])) ?></td>
                                    <td><?= notificationEscape(ucfirst((string) $notification['status'])) ?></td>
                                    <td><?= notificationEscape($notification['created_at']) ?></td>
                                </tr><?php endforeach; ?><?php if (!$notifications): ?>
                                <tr>
                                    <td colspan="4">No notifications found.</td>
                                </tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>
    <?php require __DIR__ . '/includes/footer.php'; ?>
</body>

</html>