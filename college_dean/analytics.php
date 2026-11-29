<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../auth.php';
ensureRole('college_dean');
$user = getCurrentUser();
$sidebarPhoto = trim((string) ($user['profile_photo'] ?? ''));
$sidebarPhotoFile = $sidebarPhoto !== '' ? __DIR__ . '/../' . ltrim($sidebarPhoto, '/\\') : '';
$pdo = getPDO();
$totals = [
    'departments' => (int) $pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn(),
    'capacity' => (int) $pdo->query('SELECT COALESCE(SUM(capacity), 0) FROM departments')->fetchColumn(),
    'assigned' => (int) $pdo->query("SELECT COUNT(*) FROM placements WHERE status = 'assigned'")->fetchColumn(),
    'pending' => (int) $pdo->query("SELECT COUNT(*) FROM placements WHERE status = 'pending'")->fetchColumn(),
];
$stmt = $pdo->query("SELECT c.college_name, d.department_name AS department_name, d.capacity, COUNT(CASE WHEN p.status = 'assigned' THEN 1 END) AS assigned_count, COUNT(p.id) AS placement_count FROM departments d INNER JOIN colleges c ON c.college_id = d.college_id LEFT JOIN placements p ON p.department_id = d.id GROUP BY d.id, c.college_name, department_name, d.capacity ORDER BY c.college_name, department_name");
$rows = $stmt->fetchAll();

if (($_GET['export'] ?? '') === 'excel') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-sdss-department-analytics.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['College', 'Department', 'Capacity', 'Assigned', 'All Placements', 'Utilization']);
    foreach ($rows as $row) {
        $capacity = (int) $row['capacity'];
        $assigned = (int) $row['assigned_count'];
        $utilization = $capacity > 0 ? round(($assigned / $capacity) * 100, 1) : 0;
        fputcsv($output, [
            $row['college_name'],
            $row['department_name'],
            $capacity,
            $assigned,
            (int) $row['placement_count'],
            $utilization . '%',
        ]);
    }
    fclose($output);
    exit;
}

function analyticsEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Analytics | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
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
            <div class="brand"><?php if ($sidebarPhoto !== '' && is_file($sidebarPhotoFile)): ?><img
                        src="../<?= analyticsEscape($sidebarPhoto) ?>?v=<?= (int) (@filemtime($sidebarPhotoFile) ?: time()) ?>"
                        alt="College Dean profile photo"><?php else: ?><img src="../image/logo.png"
                        alt="MAU Logo"><?php endif; ?>
                <div>
                    <h2>College Dean</h2>
                </div>
            </div>
            <nav>
                <a href="dashboard.php" class="nav-link"><i class="fa-solid fa-chart-column"></i> Dashboard</a>
                <a href="profile.php" class="nav-link"><i class="fa-solid fa-user"></i> Profile</a>
                <a href="departments.php" class="nav-link"><i class="fa-solid fa-building"></i> Departments</a>
                <a href="reports.php" class="nav-link"><i class="fa-solid fa-file-invoice"></i> Reports</a>
                <a href="analytics.php" class="nav-link active"><i class="fa-solid fa-chart-line"></i> Analytics</a>
            </nav>
        </aside>
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">College-level oversight</p>
                    <h1 class="page-title">Analytics</h1>
                </div>
                <div class="header-logout-section">
                    <a class="topbar-logout-btn" href="../logout.php" aria-label="Logout">
                        <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
                        <span>Logout</span>
                    </a>
                </div>
            </header>
            <section class="stats-grid">
                <article class="card">
                    <h3>Departments</h3>
                    <div class="card-value"><?= $totals['departments'] ?></div>
                </article>
                <article class="card">
                    <h3>Total Capacity</h3>
                    <div class="card-value"><?= $totals['capacity'] ?></div>
                </article>
                <article class="card">
                    <h3>Assigned</h3>
                    <div class="card-value status-success"><?= $totals['assigned'] ?></div>
                </article>
                <article class="card">
                    <h3>Pending</h3>
                    <div class="card-value status-warning"><?= $totals['pending'] ?></div>
                </article>
            </section>
            <section class="card table-card">
                <div class="section-header">
                    <h2>Department Capacity Analytics</h2>
                    <div class="print-hidden" style="display: flex; gap: 8px; align-items: center;">
                        <span><?= count($rows) ?> department(s)</span>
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
                                <th>Department</th>
                                <th>Capacity</th>
                                <th>Assigned</th>
                                <th>All Placements</th>
                                <th>Utilization</th>
                            </tr>

                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>     <?php $capacity = (int) $row['capacity'];
                                      $assigned = (int) $row['assigned_count'];
                                      $utilization = $capacity > 0 ? round(($assigned / $capacity) * 100, 1) : 0; ?>
                                <tr>
                                    <td><?= analyticsEscape($row['college_name']) ?></td>
                                    <td><?= analyticsEscape($row['department_name']) ?></td>
                                    <td><?= $capacity ?></td>
                                    <td><?= $assigned ?></td>
                                    <td><?= (int) $row['placement_count'] ?></td>
                                    <td><?= $utilization ?>%</td>
                                </tr><?php endforeach; ?><?php if (!$rows): ?>
                                <tr>
                                    <td colspan="6">No analytics data found.</td>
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