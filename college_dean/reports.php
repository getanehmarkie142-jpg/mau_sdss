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
$summary = ['departments' => 0, 'placements' => 0, 'assigned' => 0, 'pending' => 0];
$summary['departments'] = (int) $pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn();
$summary['placements'] = (int) $pdo->query('SELECT COUNT(*) FROM placements')->fetchColumn();
$summary['assigned'] = (int) $pdo->query("SELECT COUNT(*) FROM placements WHERE status = 'assigned'")->fetchColumn();
$summary['pending'] = (int) $pdo->query("SELECT COUNT(*) FROM placements WHERE status = 'pending'")->fetchColumn();
$collegeStmt = $pdo->query("SELECT c.college_name, c.college_code, COUNT(DISTINCT d.id) AS department_count, COUNT(DISTINCT p.id) AS placement_count, SUM(p.status = 'assigned') AS assigned_count, SUM(p.status = 'pending') AS pending_count FROM colleges c LEFT JOIN departments d ON d.college_id = c.college_id LEFT JOIN placements p ON p.department_id = d.id GROUP BY c.college_id, c.college_name, c.college_code ORDER BY c.college_name");
$colleges = $collegeStmt->fetchAll();

if (($_GET['export'] ?? '') === 'excel') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-sdss-college-report.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['College', 'Code', 'Departments', 'Placements', 'Assigned', 'Pending']);
    foreach ($colleges as $college) {
        fputcsv($output, [
            $college['college_name'],
            $college['college_code'],
            $college['department_count'],
            $college['placement_count'],
            $college['assigned_count'] ?? 0,
            $college['pending_count'] ?? 0,
        ]);
    }
    fclose($output);
    exit;
}

function collegeReportEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>College Reports | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
    <style>
        @media print {

            .print-hidden,
            aside,
            nav,
            footer {
                display: none !important;
            }

            .main-area {
                margin: 0 !important;
                width: 100% !important;
            }
        }
    </style>
</head>

<body class="college-dean-page">
    <div class="layout">
        <aside class="sidebar">
            <div class="brand"><img src="../image/logo.png" alt="MAU Logo">
                <div>
                    <h2>College Dean</h2>
                </div>
            </div>
            <nav>
                <a href="dashboard.php" class="nav-link"><i class="fa-solid fa-chart-column"></i> Dashboard</a>
                <a href="profile.php" class="nav-link"><i class="fa-solid fa-user"></i> Profile</a>
                <a href="departments.php" class="nav-link"><i class="fa-solid fa-building"></i> Departments</a>
                <a href="reports.php" class="nav-link active"><i class="fa-solid fa-file-invoice"></i> Reports</a>
                <a href="analytics.php" class="nav-link"><i class="fa-solid fa-chart-line"></i> Analytics</a>
            </nav>
        </aside>
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">College-level oversight</p>
                    <h1 class="page-title">College Reports</h1>
                </div>
                <div class="header-logout-section">
                    <div class="user-chip"><strong><?= collegeReportEscape($user['full_name']) ?></strong></div>
                    <a class="topbar-logout-btn" href="../logout.php" aria-label="Logout">
                        <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
                        <span>Logout</span>
                    </a>
                </div>
            </header>
            <section class="stats-grid">
                <article class="card">
                    <h3>Total Departments</h3>
                    <div class="card-value"><?= $summary['departments'] ?></div>
                </article>
                <article class="card">
                    <h3>Total Placements</h3>
                    <div class="card-value"><?= $summary['placements'] ?></div>
                </article>
                <article class="card">
                    <h3>Assigned Placements</h3>
                    <div class="card-value status-success"><?= $summary['assigned'] ?></div>
                </article>
                <article class="card">
                    <h3>Pending Placements</h3>
                    <div class="card-value status-warning"><?= $summary['pending'] ?></div>
                </article>
            </section>
            <section class="card table-card">
                <div class="section-header">
                    <h2>College Placement Summary</h2>
                    <div class="print-hidden" style="display: flex; gap: 8px; align-items: center;">
                        <span><?= count($colleges) ?> college(s)</span>
                        <a class="button secondary" href="?export=excel">
                            <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Export Excel
                        </a>
                        <button class="button secondary" type="button" onclick="window.print()">
                            <i class="fa-solid fa-print" aria-hidden="true"></i> Print / PDF
                        </button>
                    </div>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>College</th>
                                <th>Code</th>
                                <th>Departments</th>
                                <th>Placements</th>
                                <th>Assigned</th>
                                <th>Pending</th>
                            </tr>
                        </thead>
                        <tbody><?php foreach ($colleges as $college): ?>
                                <tr>
                                    <td><?= collegeReportEscape($college['college_name']) ?></td>
                                    <td><?= collegeReportEscape($college['college_code']) ?></td>
                                    <td><?= (int) $college['department_count'] ?></td>
                                    <td><?= (int) $college['placement_count'] ?></td>
                                    <td><?= (int) ($college['assigned_count'] ?? 0) ?></td>
                                    <td><?= (int) ($college['pending_count'] ?? 0) ?></td>
                                </tr><?php endforeach; ?><?php if (!$colleges): ?>
                                <tr>
                                    <td colspan="6">No college report data found.</td>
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