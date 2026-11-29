<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../auth.php';
ensureRole('college_dean');
$user = getCurrentUser();
$sidebarPhoto = trim((string) ($user['profile_photo'] ?? ''));
$sidebarPhotoFile = $sidebarPhoto !== '' ? __DIR__ . '/../' . ltrim($sidebarPhoto, '/\\') : '';
$pdo = getPDO();
$search = trim((string) ($_GET['search'] ?? ''));
$searchValue = '%' . $search . '%';
$stmt = $pdo->prepare('SELECT d.id, d.department_name AS department_name, COALESCE(d.department_code, d.code) AS department_code, d.status, d.capacity, c.college_name FROM departments d INNER JOIN colleges c ON c.college_id = d.college_id WHERE d.department_name LIKE :department_name OR d.department_name LIKE :legacy_name OR d.department_code LIKE :department_code OR d.code LIKE :legacy_code ORDER BY c.college_name, department_name');
$stmt->execute([':department_name' => $searchValue, ':legacy_name' => $searchValue, ':department_code' => $searchValue, ':legacy_code' => $searchValue]);
$departments = $stmt->fetchAll();

if (($_GET['export'] ?? '') === 'excel') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-sdss-departments.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['College', 'Department', 'Code', 'Status', 'Capacity']);
    foreach ($departments as $department) {
        fputcsv($output, [
            $department['college_name'],
            $department['department_name'],
            $department['department_code'],
            ucfirst((string) $department['status']),
            $department['capacity'],
        ]);
    }
    fclose($output);
    exit;
}

function deanEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Departments | MAU SDSS</title>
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
            <div class="brand"><?php if ($sidebarPhoto !== '' && is_file($sidebarPhotoFile)): ?><img
                        src="../<?= deanEscape($sidebarPhoto) ?>?v=<?= (int) (@filemtime($sidebarPhotoFile) ?: time()) ?>"
                        alt="College Dean profile photo"><?php else: ?><img src="../image/logo.png"
                        alt="MAU Logo"><?php endif; ?>
                <div>
                    <h2>College Dean</h2>
                </div>
            </div>
            <nav>
                <a href="dashboard.php" class="nav-link"><i class="fa-solid fa-chart-column"></i> Dashboard</a>
                <a href="profile.php" class="nav-link"><i class="fa-solid fa-user"></i> Profile</a>
                <a href="departments.php" class="nav-link active"><i class="fa-solid fa-building"></i> Departments</a>
                <a href="reports.php" class="nav-link"><i class="fa-solid fa-file-invoice"></i> Reports</a>
                <a href="analytics.php" class="nav-link"><i class="fa-solid fa-chart-line"></i> Analytics</a>
            </nav>
        </aside>
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">College-level oversight</p>
                    <h1 class="page-title">Departments</h1>
                </div>
                <div class="header-logout-section">
                    <a class="topbar-logout-btn" href="../logout.php" aria-label="Logout">
                        <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
                        <span>Logout</span>
                    </a>
                </div>
            </header>
            <section class="card">
                <h2>Department Directory</h2>
                <p>Current departments and capacity information from the university database.</p>
                <form method="get" class="print-hidden"><label for="search">Search department<input id="search"
                            name="search" type="search" value="<?= deanEscape($search) ?>"
                            placeholder="Name or code"></label><button class="button primary"
                        type="submit">Search</button>
                    <a class="button secondary"
                        href="?<?= http_build_query(['search' => $search, 'export' => 'excel']) ?>">
                        <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Export Excel
                    </a>
                    <button class="button secondary" type="button" onclick="window.print()">
                        <i class="fa-solid fa-print" aria-hidden="true"></i> Print / PDF
                    </button>
                </form>
            </section>
            <section class="card table-card">
                <div class="section-header">
                    <h2>Departments</h2><span><?= count($departments) ?> result(s)</span>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>College</th>
                                <th>Department</th>
                                <th>Code</th>
                                <th>Status</th>
                                <th>Capacity</th>
                            </tr>
                        </thead>
                        <tbody><?php foreach ($departments as $department): ?>
                                <tr>
                                    <td><?= deanEscape($department['college_name']) ?></td>
                                    <td><?= deanEscape($department['department_name']) ?></td>
                                    <td><?= deanEscape($department['department_code']) ?></td>
                                    <td><?= deanEscape(ucfirst($department['status'])) ?></td>
                                    <td><?= (int) $department['capacity'] ?></td>
                                </tr><?php endforeach; ?><?php if (!$departments): ?>
                                <tr>
                                    <td colspan="5">No departments found.</td>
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