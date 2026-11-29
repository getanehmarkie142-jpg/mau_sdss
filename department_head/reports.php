<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/merit.php';
ensureRole('department_head');
$user = getCurrentUser();
$pdo = getPDO();
$sidebarPhoto = trim((string) ($user['profile_photo'] ?? ''));
$sidebarPhotoFile = $sidebarPhoto !== '' ? __DIR__ . '/../' . ltrim($sidebarPhoto, '/\\') : '';
$departmentStmt = $pdo->prepare('SELECT d.id, d.department_name AS department_name FROM department_heads dh INNER JOIN departments d ON d.id = dh.department_id WHERE dh.user_id = :user_id LIMIT 1');
$departmentStmt->execute([':user_id' => (int) $user['id']]);
$department = $departmentStmt->fetch();
$summary = ['total' => 0, 'pending' => 0, 'approved' => 0, 'assigned' => 0, 'rejected' => 0];
$placements = [];
$reportRows = [];
if ($department) {
    $summaryStmt = $pdo->prepare("SELECT COUNT(*) AS total, SUM(status = 'pending') AS pending, SUM(status = 'approved') AS approved, SUM(status = 'assigned') AS assigned, SUM(status = 'rejected') AS rejected FROM placements WHERE department_id = :department_id");
    $summaryStmt->execute([':department_id' => (int) $department['id']]);
    $summary = array_merge($summary, $summaryStmt->fetch() ?: []);
    $placementStmt = $pdo->prepare('SELECT u.full_name, u.username, u.email, d.department_name, p.status, p.assigned_at, p.created_at,
            ar.student_type, ar.entrance_type, ar.first_semester_sgpa, ar.other_first_year_gpa,
            ar.esslce_result, ar.remedial_result, ar.coc_result, ar.merit_score,
            s.disability, s.minority, rr.disability_points, rr.minority_points,
            rr.merit_score AS run_base_merit, rr.total_affirmative_action AS affirmative_action_score,
            rr.final_merit AS run_final_merit
        FROM placements p
        INNER JOIN users u ON u.id = p.student_id
        INNER JOIN departments d ON d.id = p.department_id
        LEFT JOIN students s ON s.user_id = p.student_id
        LEFT JOIN student_academic_results ar ON ar.student_id = p.student_id
        LEFT JOIN placement_run_results rr ON rr.placement_run_id = p.placement_run_id AND rr.student_id = p.student_id
        WHERE p.department_id = :department_id
        ORDER BY p.created_at DESC, u.full_name ASC');
    $placementStmt->execute([':department_id' => (int) $department['id']]);
    $placements = $placementStmt->fetchAll();
    foreach ($placements as $placement) {
        $placement['base_score'] = null;
        $placement['total_score'] = null;
        if ($placement['student_type'] !== null) {
            try {
                $placement['base_score'] = calculateMeritScore([
                    'student_type' => $placement['student_type'],
                    'sgpa' => $placement['first_semester_sgpa'],
                    'cgpa' => $placement['other_first_year_gpa'],
                    'esslce_score' => $placement['entrance_type'] === 'esslce' ? $placement['esslce_result'] : null,
                    'remedial_score' => $placement['entrance_type'] === 'remedial' ? $placement['remedial_result'] : null,
                    'coc_score' => $placement['coc_result'],
                ]);
            } catch (InvalidArgumentException $e) {
                $placement['total_score'] = null;
            }
        }
        if ($placement['run_base_merit'] !== null) {
            $placement['base_score'] = (float) $placement['run_base_merit'];
        }
        if ($placement['run_final_merit'] !== null) {
            $placement['total_score'] = (float) $placement['run_final_merit'];
        } elseif ($placement['base_score'] !== null) {
            $placement['total_score'] = $placement['base_score'] + (float) ($placement['affirmative_action_score'] ?? 0);
        }
        $reportRows[] = $placement;
    }
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="department-academic-results.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['No.', 'Student', 'Username', 'Department', 'Student Type', 'Entrance', 'SGPA', 'GPA', 'ESSLCE', 'Remedial', 'CoC', 'Disability Status', 'Disability Points', 'Minority Status', 'Minority Points', 'Base Merit Score', 'Affirmative Action Score', 'Total Merit Score', 'Status', 'Assigned']);
    foreach ($reportRows as $index => $row) {
        fputcsv($output, [
            $index + 1,
            $row['full_name'],
            $row['username'],
            $row['department_name'],
            $row['student_type'] ?: 'Not available',
            strtoupper((string) ($row['entrance_type'] ?: '')),
            $row['first_semester_sgpa'],
            $row['other_first_year_gpa'],
            $row['esslce_result'],
            $row['remedial_result'],
            $row['coc_result'],
            ucfirst((string) ($row['disability'] ?: 'no')),
            $row['disability_points'] ?? 'Not recorded',
            ucfirst((string) ($row['minority'] ?: 'no')),
            $row['minority_points'] ?? 'Not recorded',
            $row['base_score'] ?? 'Not calculated',
            $row['affirmative_action_score'] ?? 'Not recorded',
            $row['total_score'] ?? 'Not calculated',
            ucfirst((string) $row['status']),
            $row['assigned_at'] ?: 'Not assigned',
        ]);
    }
    fclose($output);
    exit;
}
function reportEscape(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Placement Reports | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
    <style>
        .main-area {
            background: linear-gradient(145deg, rgba(255, 255, 255, 0.32), rgba(226, 232, 240, 0.2));
        }

        .main-area>.card:first-of-type {
            position: relative;
            overflow: hidden;
            border: 1px solid rgba(147, 197, 253, 0.55);
            background: linear-gradient(120deg, #ffffff 0%, #eff6ff 70%, #e0f2fe 100%);
        }

        .main-area>.card:first-of-type::after {
            content: "";
            position: absolute;
            right: -48px;
            top: -64px;
            width: 180px;
            height: 180px;
            border: 24px solid rgba(14, 165, 233, 0.1);
            border-radius: 50%;
        }

        .main-area>.card:first-of-type h2 {
            position: relative;
            z-index: 1;
            margin-bottom: 8px;
            color: #0f3b72;
            font-size: 1.45rem;
        }

        .main-area>.card:first-of-type p {
            position: relative;
            z-index: 1;
            color: #52657d;
        }

        .stats-grid .card {
            border-top: 4px solid #38bdf8;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .stats-grid .card:hover {
            transform: translateY(-3px);
            box-shadow: 0 18px 32px rgba(30, 64, 175, 0.12);
        }

        .stats-grid .card h3 {
            color: #64748b;
            font-size: 0.78rem;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .stats-grid .card-value {
            color: #123a70;
        }

        .table-card {
            border: 1px solid #dbe5f1;
            box-shadow: 0 20px 44px rgba(30, 64, 175, 0.1);
        }

        .table-card .section-header {
            align-items: center;
            gap: 18px;
            flex-wrap: wrap;
            padding-bottom: 18px;
            border-bottom: 1px solid #e7eef7;
        }

        .table-card .section-header h2 {
            color: #132f55;
            margin-right: auto;
        }

        .table-card>p {
            color: #6b7b91;
            margin: 16px 0 18px;
        }

        .report-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 9px;
            flex-wrap: wrap;
        }

        .report-actions .button {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            min-height: 38px;
            padding: 9px 14px;
            border: 1px solid #bfdbfe;
            border-radius: 9px;
            background: #eff6ff;
            color: #1d4ed8;
            font-weight: 700;
            text-decoration: none;
            transition: background 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
        }

        .report-actions .button:hover,
        .report-actions .button:focus-visible {
            background: #dbeafe;
            box-shadow: 0 8px 18px rgba(37, 99, 235, 0.16);
            transform: translateY(-1px);
        }

        .report-actions .button:first-child {
            background: #1d4ed8;
            border-color: #1d4ed8;
            color: #ffffff;
        }

        .table-wrap {
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            background: #ffffff;
        }

        .table-card table {
            width: 100%;
            min-width: 1160px;
            border-collapse: separate;
            border-spacing: 0;
        }

        .table-card thead th {
            background: #f1f5f9;
            color: #475569;
            font-size: 0.74rem;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .table-card tbody tr:nth-child(even) {
            background: #f8fbff;
        }

        .table-card tbody tr:hover {
            background: #eaf3ff;
        }

        .table-card tbody td {
            color: #334155;
            vertical-align: middle;
        }

        .table-card tbody td:nth-child(10) {
            color: #0f4c81;
            font-size: 1.02rem;
        }

        .merit-score-cell {
            min-width: 180px;
            white-space: nowrap;
        }

        .merit-score-cell strong {
            color: #0f4c81;
            font-size: 1.02rem;
        }

        .merit-score-breakdown {
            display: block;
            margin-top: 5px;
            color: #64748b;
            font-size: .76rem;
        }

        .affirmative-result {
            min-width: 112px;
            white-space: nowrap;
        }

        .affirmative-result-status {
            display: inline-flex;
            align-items: center;
            padding: 4px 8px;
            border-radius: 999px;
            font-size: .76rem;
            font-weight: 800;
        }

        .affirmative-result-status.is-yes {
            background: #e8f7ef;
            color: #187447;
        }

        .affirmative-result-status.is-no {
            background: #f1f5f9;
            color: #64748b;
        }

        .affirmative-result-points {
            display: block;
            margin-top: 5px;
            color: #52657d;
            font-size: .8rem;
            font-weight: 650;
        }

        .row-number {
            width: 44px;
            color: #64748b !important;
            font-weight: 800;
            text-align: center;
        }

        @media (max-width: 760px) {
            .table-card .section-header {
                align-items: flex-start;
            }

            .report-actions {
                justify-content: flex-start;
                width: 100%;
            }

            .report-actions span {
                width: 100%;
            }
        }

        @media print {

            .sidebar,
            .topbar,
            .report-actions,
            nav,
            button,
            a,
            .main-area>.card:first-of-type,
            .stats-grid {
                display: none !important;
            }

            .layout,
            .main-area {
                display: block !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
            }

            .card {
                box-shadow: none !important;
                border: 1px solid #d9dee8 !important;
            }

            .table-wrap {
                overflow: visible !important;
            }

            table {
                min-width: 0 !important;
                font-size: 10px;
            }
        }
    </style>
</head>

<body class="department-head-page">
    <div class="layout">
        <?php require __DIR__ . '/includes/sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Placement Reports';
            require __DIR__ . '/includes/header.php'; ?>
            <section class="card">
                <h2><?= reportEscape($department['department_name'] ?? 'Department not assigned') ?></h2>
                <p>Live placement statistics for your assigned department.</p>
            </section>
            <section class="stats-grid">
                <article class="card">
                    <h3>Total</h3>
                    <div class="card-value"><?= (int) $summary['total'] ?></div>
                </article>
                <article class="card">
                    <h3>Pending</h3>
                    <div class="card-value status-warning"><?= (int) $summary['pending'] ?></div>
                </article>
                <article class="card">
                    <h3>Approved</h3>
                    <div class="card-value status-success"><?= (int) $summary['approved'] ?></div>
                </article>
                <article class="card">
                    <h3>Assigned</h3>
                    <div class="card-value status-success"><?= (int) $summary['assigned'] ?></div>
                </article>
            </section>
            <section class="card table-card">
                <div class="section-header">
                    <h2>Academic Results & Placement</h2>
                    <div class="report-actions">
                        <button type="button" class="button secondary" onclick="window.print()"><i
                                class="fa-solid fa-print"></i> Print / PDF</button>
                        <a class="button secondary" href="reports.php?export=csv"><i class="fa-solid fa-file-excel"></i>
                            Excel</a>
                    </div>
                </div>
                <p>Final merit combines the base academic score and affirmative-action points for <?= count($placements) ?> placement record(s).
                </p>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>No.</th>
                                <th>Student</th>
                                <th>Username</th>
                                <th>Department</th>
                                <th>SGPA / GPA</th>
                                <th>Entrance</th>
                                <th>CoC</th>
                                <th>Disability / Score</th>
                                <th>Minority / Score</th>
                                <th>Total Merit</th>
                                <th>Status</th>
                                <th>Assigned</th>
                            </tr>
                        </thead>
                        <tbody><?php foreach ($reportRows as $index => $placement): ?>
                                <tr>
                                    <td class="row-number"><?= $index + 1 ?></td>
                                    <td><?= reportEscape($placement['full_name']) ?></td>
                                    <td><?= reportEscape($placement['username']) ?></td>
                                    <td><?= reportEscape($placement['department_name']) ?></td>
                                    <td><?= reportEscape($placement['student_type'] === 'first_semester' ? $placement['first_semester_sgpa'] : $placement['other_first_year_gpa']) ?>
                                    </td>
                                    <td><?= reportEscape(strtoupper((string) ($placement['entrance_type'] ?: 'Not available'))) ?>:
                                        <?= reportEscape($placement['entrance_type'] === 'esslce' ? $placement['esslce_result'] : ($placement['entrance_type'] === 'remedial' ? $placement['remedial_result'] : 'Not available')) ?>
                                    </td>
                                    <td><?= $placement['coc_result'] === null ? 'Not available' : reportEscape($placement['coc_result']) . ' / 30' ?>
                                    </td>
                                    <td class="affirmative-result">
                                        <span class="affirmative-result-status <?= strtolower((string) $placement['disability']) === 'yes' ? 'is-yes' : 'is-no' ?>"><?= strtolower((string) $placement['disability']) === 'yes' ? 'Yes' : 'No' ?></span>
                                        <span class="affirmative-result-points"><?= $placement['disability_points'] === null ? 'Score unavailable' : reportEscape(number_format((float) $placement['disability_points'], 2)) . ' pts' ?></span>
                                    </td>
                                    <td class="affirmative-result">
                                        <span class="affirmative-result-status <?= strtolower((string) $placement['minority']) === 'yes' ? 'is-yes' : 'is-no' ?>"><?= strtolower((string) $placement['minority']) === 'yes' ? 'Yes' : 'No' ?></span>
                                        <span class="affirmative-result-points"><?= $placement['minority_points'] === null ? 'Score unavailable' : reportEscape(number_format((float) $placement['minority_points'], 2)) . ' pts' ?></span>
                                    </td>
                                    <td class="merit-score-cell">
                                        <strong><?= $placement['total_score'] === null ? 'Not calculated' : reportEscape(number_format((float) $placement['total_score'], 2)) ?></strong>
                                        <span class="merit-score-breakdown">
                                            <?= $placement['base_score'] === null ? 'Base unavailable' : reportEscape(number_format((float) $placement['base_score'], 2)) . ' base' ?>
                                            + <?= $placement['affirmative_action_score'] === null ? 'action not recorded' : reportEscape(number_format((float) $placement['affirmative_action_score'], 2)) . ' action' ?>
                                        </span>
                                    </td>
                                    <td><?= reportEscape(ucfirst($placement['status'])) ?></td>
                                    <td><?= reportEscape($placement['assigned_at'] ?: 'Not assigned') ?></td>
                                </tr><?php endforeach; ?><?php if (!$placements): ?>
                                <tr>
                                    <td colspan="12">No placement records found.</td>
                                </tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
        <?php require __DIR__ . '/includes/footer.php'; ?>
    </div>
</body>

</html>