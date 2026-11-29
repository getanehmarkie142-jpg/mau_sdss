<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

ensureRole('registrar_officer');
$user = getCurrentUser();
$pdo = getPDO();

$choices = [];
$message = '';
$activePlacementRule = null;
$choiceReportQuery = <<<'SQL'
SELECT
    u.id AS user_id,
    u.full_name,
    u.username,
    s.student_id,
    COALESCE(placed_department.department_name, '-') AS department,
    s.sgpa,
    s.cgpa,
    s.esslce_score,
    s.remedial_score,
    s.coc_score,
    ar.merit_score AS total_score,
    s.gender,
    CASE WHEN s.disability = 'yes' OR ar.disability = 'yes' THEN 'yes' ELSE 'no' END AS disability,
    CASE WHEN s.minority = 'yes' OR ar.minority = 'yes' THEN 'yes' ELSE 'no' END AS minority,
    rr.merit_score AS run_base_score,
    rr.female_points AS run_female_points,
    rr.disability_points AS run_disability_points,
    rr.minority_points AS run_minority_points,
    rr.total_affirmative_action AS run_affirmative_action_score,
    rr.final_merit AS run_final_score,
    GROUP_CONCAT(CONCAT(dc.choice_order, ':', d.department_name) ORDER BY dc.choice_order ASC SEPARATOR ' | ') AS choices,
    MIN(dc.status) AS choice_status,
    MAX(dc.submitted_at) AS last_submitted
FROM department_choices dc
JOIN users u ON u.id = dc.student_id
LEFT JOIN students s ON s.user_id = u.id
LEFT JOIN student_academic_results ar ON ar.student_id = u.id
LEFT JOIN placement_run_results rr ON rr.id = (
    SELECT latest.id
    FROM placement_run_results latest
    WHERE latest.student_id = u.id
    ORDER BY latest.placement_run_id DESC, latest.id DESC
    LIMIT 1
)
LEFT JOIN placements p ON p.student_id = u.id AND p.status = 'assigned'
LEFT JOIN departments placed_department ON placed_department.id = p.department_id
LEFT JOIN departments d ON d.id = dc.department_id
GROUP BY u.id, u.full_name, u.username, s.student_id, placed_department.department_name,
    s.sgpa, s.cgpa, s.esslce_score, s.remedial_score, s.coc_score, ar.merit_score,
    s.gender, s.disability, ar.disability, s.minority, ar.minority,
    rr.merit_score, rr.female_points, rr.disability_points, rr.minority_points,
    rr.total_affirmative_action, rr.final_merit
ORDER BY last_submitted DESC, u.full_name ASC
SQL;

try {
    $affirmativeActionScores = getAffirmativeActionScores($pdo);
    $academicYearId = getCurrentAcademicYearId($pdo);
    if ($academicYearId !== null) {
        $activePlacementRule = getActivePlacementRule($pdo, $academicYearId);
    }
    $choices = $pdo->query($choiceReportQuery)->fetchAll(PDO::FETCH_ASSOC);

    foreach ($choices as &$choice) {
        $baseScore = $choice['run_base_score'] ?? $choice['total_score'];
        $choice['base_score'] = $baseScore !== null ? (float) $baseScore : null;
        $choice['female_points'] = $choice['run_female_points'] !== null
            ? (float) $choice['run_female_points']
            : (strtolower((string) $choice['gender']) === 'female' ? (float) $affirmativeActionScores['female'] : 0.0);
        $choice['disability_points'] = $choice['run_disability_points'] !== null
            ? (float) $choice['run_disability_points']
            : (strtolower((string) $choice['disability']) === 'yes' ? (float) $affirmativeActionScores['disability'] : 0.0);
        $choice['minority_points'] = $choice['run_minority_points'] !== null
            ? (float) $choice['run_minority_points']
            : (strtolower((string) $choice['minority']) === 'yes' ? (float) $affirmativeActionScores['minority'] : 0.0);
        $choice['affirmative_action_score'] = $choice['run_affirmative_action_score'] !== null
            ? (float) $choice['run_affirmative_action_score']
            : $choice['female_points'] + $choice['disability_points'] + $choice['minority_points'];
        $choice['final_score'] = $choice['run_final_score'] !== null
            ? (float) $choice['run_final_score']
            : ($choice['base_score'] !== null ? $choice['base_score'] + $choice['affirmative_action_score'] : null);
        $choice['affirmative_action_basis'] = $choice['run_affirmative_action_score'] !== null
            ? 'Awarded'
            : ($activePlacementRule ? 'Current rule estimate' : 'No active rule');
    }
    unset($choice);

    $search = trim((string) ($_GET['search'] ?? ''));
    $statusFilter = strtolower(trim((string) ($_GET['status'] ?? '')));
    if ($search !== '') {
        $needle = strtolower($search);
        $choices = array_values(array_filter($choices, static function (array $choice) use ($needle): bool {
            return str_contains(strtolower((string) ($choice['full_name'] ?? '')), $needle)
                || str_contains(strtolower((string) ($choice['username'] ?? '')), $needle)
                || str_contains(strtolower((string) ($choice['student_id'] ?? '')), $needle)
                || str_contains(strtolower((string) ($choice['department'] ?? '')), $needle);
        }));
    }
    if (in_array($statusFilter, ['draft', 'submitted'], true)) {
        $choices = array_values(array_filter($choices, static fn(array $choice): bool => strtolower((string) $choice['choice_status']) === $statusFilter));
    }
} catch (Throwable $exception) {
    error_log('Registrar student choices error: ' . $exception->getMessage());
    $message = 'Unable to load student choices at this time.';
}

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=student_choices_report_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    $columns = ['student_id', 'full_name', 'username', 'department', 'sgpa', 'cgpa', 'esslce_score', 'remedial_score', 'coc_score', 'base_score', 'disability', 'disability_points', 'minority', 'minority_points', 'female_points', 'affirmative_action_score', 'final_score', 'affirmative_action_basis', 'choices', 'choice_status', 'last_submitted'];
    fputcsv($output, $columns);
    foreach ($choices as $choice) {
        fputcsv($output, array_map(static fn(string $column): string => (string) ($choice[$column] ?? ''), $columns));
    }
    fclose($output);
    exit;
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Student Choices | Registrar | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
    <style>
        .choices-actions {
            display: flex;
            gap: .65rem;
            margin-left: auto;
        }

        .choices-action {
            display: inline-flex;
            align-items: center;
            gap: .45rem;
            padding: .7rem .9rem;
            border-radius: 6px;
            border: 1px solid #2563eb;
            background: #2563eb;
            color: #fff;
            text-decoration: none;
            font-weight: 700;
        }

        .choices-action.excel {
            border-color: #15803d;
            background: #15803d;
        }

        .choices-filter {
            display: grid;
            grid-template-columns: minmax(220px, 1fr) 180px auto;
            gap: .65rem;
            align-items: end;
            margin-bottom: 1rem;
        }

        .choices-filter label {
            display: grid;
            gap: .35rem;
        }

        .choices-filter input,
        .choices-filter select {
            width: 100%;
            min-height: 42px;
            padding: .65rem;
            border: 1px solid #d1d9e2;
            border-radius: 6px;
        }

        .table-wrap {
            max-width: 100%;
            overflow-x: auto;
            border: 1px solid #e3eaf1;
            border-radius: 8px;
        }

        .choices-table {
            width: 100%;
            min-width: 1700px;
            border-collapse: collapse;
        }

        .choices-table th,
        .choices-table td {
            padding: .72rem;
            border-bottom: 1px solid #edf1f5;
            text-align: left;
            white-space: nowrap;
        }

        .choices-table th {
            background: #f4f7fa;
            color: #53677b;
            font-size: .76rem;
            text-transform: uppercase;
        }

        .affirmative-status,
        .choice-status-badge {
            display: inline-block;
            padding: .28rem .55rem;
            border-radius: 999px;
            font-size: .76rem;
            font-weight: 700;
        }

        .affirmative-status.is-yes,
        .choice-status-badge.is-submitted {
            background: #e8f7ef;
            color: #187447;
        }

        .affirmative-status.is-no,
        .choice-status-badge.is-pending {
            background: #f1f5f9;
            color: #64748b;
        }

        .final-merit-cell strong {
            color: #087f83;
        }

        .final-merit-cell small {
            display: block;
            color: #64748b;
        }

        @media(max-width:900px) {
            .choices-filter {
                grid-template-columns: 1fr;
            }

            .choices-actions {
                width: 100%;
                margin-left: 0;
            }
        }

        @media print {

            .sidebar,
            .choices-actions,
            .choices-filter {
                display: none !important;
            }

            .main-area {
                margin: 0 !important;
            }

            .choices-table {
                min-width: 0;
                font-size: 9px;
            }
        }
    </style>
</head>

<body class="registrar-dashboard-page student-choices-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Student Choices';
            $pageEyebrow = 'Student choice tracking';
            $registrarHeaderIcon = 'fa-list-check';
            include __DIR__ . '/includes/header.php'; ?>
            <div class="section-header" style="display:flex; align-items:center;">
                <div>
                    <h2>Submitted Student Selections</h2>
                    <p>Review preference order and placement merit information.</p>
                </div>
                <div class="choices-actions"><button class="choices-action" type="button" onclick="window.print()"><i
                            class="fa-solid fa-file-pdf"></i> Print / Save PDF</button><a class="choices-action excel"
                        href="choices.php?export=csv&search=<?= urlencode((string) ($_GET['search'] ?? '')) ?>&status=<?= urlencode((string) ($_GET['status'] ?? '')) ?>"><i
                            class="fa-solid fa-file-excel"></i> CSV Export</a></div>
            </div>

            <?php if ($message): ?>
                <div class="alert error"><?= e($message) ?></div><?php endif; ?>

            <section class="card">
                <form method="get" class="choices-filter">
                    <label>Search<input type="search" name="search" value="<?= e((string) ($_GET['search'] ?? '')) ?>"
                            placeholder="Name, username, student ID, or department"></label>
                    <label>Status<select name="status">
                            <option value="">All statuses</option>
                            <option value="submitted" <?= (($_GET['status'] ?? '') === 'submitted') ? 'selected' : '' ?>>
                                Submitted</option>
                            <option value="draft" <?= (($_GET['status'] ?? '') === 'draft') ? 'selected' : '' ?>>Draft
                            </option>
                        </select></label>
                    <button class="button primary" type="submit">Filter</button>
                </form>

                <div class="table-wrap" role="region" aria-label="Student choices report" tabindex="0">
                    <table class="choices-table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Username</th>
                                <th>Student ID</th>
                                <th>Department</th>
                                <th>SGPA</th>
                                <th>CGPA</th>
                                <th>ESSLCE</th>
                                <th>Remedial</th>
                                <th>COC</th>
                                <th>Base Merit</th>
                                <th>Disability</th>
                                <th>Disability Points</th>
                                <th>Minority</th>
                                <th>Minority Points</th>
                                <th>Female Points</th>
                                <th>Affirmative Action</th>
                                <th>Final Merit</th>
                                <th>Choice Order</th>
                                <th>Status</th>
                                <th>Last Submitted</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($choices as $choice): ?>
                                <tr>
                                    <td><?= e((string) $choice['full_name']) ?></td>
                                    <td><?= e((string) $choice['username']) ?></td>
                                    <td><?= e((string) ($choice['student_id'] ?? '-')) ?></td>
                                    <td><?= e((string) ($choice['department'] ?? '-')) ?></td>
                                    <td><?= e((string) ($choice['sgpa'] ?? '-')) ?></td>
                                    <td><?= e((string) ($choice['cgpa'] ?? '-')) ?></td>
                                    <td><?= e((string) ($choice['esslce_score'] ?? '-')) ?></td>
                                    <td><?= e((string) ($choice['remedial_score'] ?? '-')) ?></td>
                                    <td><?= e((string) ($choice['coc_score'] ?? '-')) ?></td>
                                    <td><?= $choice['base_score'] === null ? '-' : e(number_format($choice['base_score'], 2)) ?>
                                    </td>
                                    <td><span
                                            class="affirmative-status <?= $choice['disability'] === 'yes' ? 'is-yes' : 'is-no' ?>"><?= $choice['disability'] === 'yes' ? 'Yes' : 'No' ?></span>
                                    </td>
                                    <td><?= e(number_format($choice['disability_points'], 2)) ?></td>
                                    <td><span
                                            class="affirmative-status <?= $choice['minority'] === 'yes' ? 'is-yes' : 'is-no' ?>"><?= $choice['minority'] === 'yes' ? 'Yes' : 'No' ?></span>
                                    </td>
                                    <td><?= e(number_format($choice['minority_points'], 2)) ?></td>
                                    <td><?= e(number_format($choice['female_points'], 2)) ?></td>
                                    <td><?= e(number_format($choice['affirmative_action_score'], 2)) ?><br><small><?= e((string) $choice['affirmative_action_basis']) ?></small>
                                    </td>
                                    <td class="final-merit-cell">
                                        <strong><?= $choice['final_score'] === null ? '-' : e(number_format($choice['final_score'], 2)) ?></strong><small><?= $choice['base_score'] === null ? 'Base unavailable' : e(number_format($choice['base_score'], 2) . ' + ' . number_format($choice['affirmative_action_score'], 2)) ?></small>
                                    </td>
                                    <td><?= e((string) ($choice['choices'] ?? '-')) ?></td>
                                    <td><span
                                            class="choice-status-badge <?= strtolower((string) $choice['choice_status']) === 'submitted' ? 'is-submitted' : 'is-pending' ?>"><?= e(ucfirst((string) $choice['choice_status'])) ?></span>
                                    </td>
                                    <td><?= e((string) ($choice['last_submitted'] ?? '-')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$choices): ?>
                                <tr>
                                    <td colspan="20">No student choices match the current view.</td>
                                </tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
</body>

</html>