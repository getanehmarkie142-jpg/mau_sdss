<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/placement_algorithm.php';
ensureRole('registrar_officer');
$user = getCurrentUser();
$pdo = getPDO();
$affirmativeActionScores = getAffirmativeActionScores($pdo);
$validStreams = ['Natural Science', 'Social Science'];
$streamSelectionError = '';
$streamSelectionSubmitted = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'select_stream';
$errors = [];
$summary = null;
$configurationMessage = '';
$placementRule = null;
$placementResults = [];
$displayRunId = null;
$affirmativeActionSummary = [
    'female_students_receiving_points' => 0,
    'students_with_disability_receiving_points' => 0,
    'minority_students_receiving_points' => 0,
    'students_receiving_points' => 0,
    'total_points_awarded' => 0,
];
$stats = [
    'all_eligible' => 0,
    'eligible' => 0,
    'verified' => 0,
    'results' => 0,
    'preferences' => 0,
    'without_preferences' => 0,
    'complete_placed' => 0,
    'ready' => 0,
    'placed' => 0,
    'departments' => 0,
    'capacity' => 0,
];

if (isset($_SESSION['registrar_placement_flash'])) {
    $placementFlash = $_SESSION['registrar_placement_flash'];
    unset($_SESSION['registrar_placement_flash']);
    $summary = $placementFlash['summary'] ?? null;
    $errors = $placementFlash['errors'] ?? [];
    $configurationMessage = (string) ($placementFlash['configuration_message'] ?? '');
}
if (isset($_SESSION['affirmative_scores_flash'])) {
    $affirmativeScoresFlash = $_SESSION['affirmative_scores_flash'];
    unset($_SESSION['affirmative_scores_flash']);
    if (($affirmativeScoresFlash['type'] ?? '') === 'success') {
        $configurationMessage = (string) ($affirmativeScoresFlash['message'] ?? '');
    } else {
        $errors[] = (string) ($affirmativeScoresFlash['message'] ?? 'Affirmative action scores could not be saved.');
    }
}

$sessionStream = $_SESSION['registrar_placement_stream'] ?? null;
$selectedStream = is_string($sessionStream) && in_array($sessionStream, $validStreams, true)
    ? $sessionStream
    : '';
if ($sessionStream !== null && $selectedStream === '') {
    unset($_SESSION['registrar_placement_stream']);
    $streamSelectionError = 'Invalid academic stream.';
}

if ($streamSelectionSubmitted) {
    if (!verifyCsrfToken()) {
        $streamSelectionError = 'Invalid request token. Please refresh the page and try again.';
    } elseif (!isset($_POST['stream']) || $_POST['stream'] === '') {
        $streamSelectionError = 'Please select a stream.';
    } else {
        $submittedStream = $_POST['stream'];
        if (!is_string($submittedStream) || !in_array($submittedStream, $validStreams, true)) {
            $streamSelectionError = 'Invalid academic stream.';
        } else {
            $_SESSION['registrar_placement_stream'] = $submittedStream;
            header('Location: run_placement.php');
            exit;
        }
    }
}

$showStreamSelection = $selectedStream === '' || isset($_GET['select_stream']) || $streamSelectionError !== '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$streamSelectionSubmitted) {
    $postErrors = [];
    $postSummary = null;
    if (!verifyCsrfToken()) {
        $postErrors[] = 'Invalid request token. Please refresh the page and try again.';
    } else {
        try {
            if (!in_array($selectedStream, $validStreams, true)) {
                throw new RuntimeException('Invalid academic stream.');
            }
            if (($_POST['action'] ?? 'run') !== 'run') {
                throw new RuntimeException('Invalid placement action.');
            }
            $academicYearId = getCurrentAcademicYearId($pdo);
            $activeRule = $academicYearId === null ? null : getActivePlacementRule($pdo, $academicYearId);
            if ($academicYearId === null || !$activeRule) {
                throw new RuntimeException('No active placement rule is configured for the current academic year.');
            } else {
                $preferenceGateStmt = $pdo->query(
                    "SELECT COUNT(*) AS eligible,
                            COALESCE(SUM(NOT EXISTS (
                                SELECT 1 FROM department_choices dc
                                WHERE dc.student_id = s.user_id AND dc.status = 'submitted'
                            )), 0) AS without_preferences
                     FROM students s
                     INNER JOIN users u ON u.id = s.user_id
                        AND u.role = 'student' AND u.status = 'ACTIVE'
                     WHERE s.eligibility_status IN ('eligible', 'approved')"
                );
                $preferenceGate = $preferenceGateStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $eligibleStudents = (int) ($preferenceGate['eligible'] ?? 0);
                $studentsWithoutPreferences = (int) ($preferenceGate['without_preferences'] ?? 0);
                if ($eligibleStudents === 0) {
                    throw new RuntimeException('No eligible students were found for the selected stream.');
                }
                if ($studentsWithoutPreferences > 0) {
                    throw new RuntimeException(
                        'Placement cannot run until all eligible active students submit department preferences. '
                        . $studentsWithoutPreferences . ' student(s) are still missing preferences.'
                    );
                }

                $algorithm = new PlacementAlgorithm($pdo, $academicYearId, (int) $user['id'], $selectedStream);
                $runResult = $algorithm->execute();
                if (!$runResult['success']) {
                    throw new RuntimeException((string) ($runResult['message'] ?? 'Placement could not be completed.'));
                }

                $statistics = $runResult['statistics'];
                $postSummary = [
                    'academic_stream' => $selectedStream,
                    'eligible' => (int) $statistics['total_students'],
                    'assigned' => (int) $statistics['total_placed'],
                    'unplaced' => (int) $statistics['unplaced_count'],
                    'notifications' => (int) ($statistics['notifications_sent'] ?? 0),
                    'run_id' => (int) $statistics['run_id'],
                    'cutoff_merit_scores' => $statistics['cutoff_merit_scores'] ?? [],
                    'affirmative_action_summary' => $statistics['affirmative_action_summary'] ?? [],
                ];
            }
        } catch (Throwable $exception) {
            error_log('Registrar placement execution failed: ' . $exception->getMessage());
            $postErrors[] = $exception->getMessage();
        }
    }

    $_SESSION['registrar_placement_flash'] = [
        'summary' => $postSummary,
        'errors' => $postErrors,
        'configuration_message' => $configurationMessage,
    ];
    header('Location: run_placement.php');
    exit;
}

if (!$showStreamSelection) {
    try {
        $currentAcademicYearId = getCurrentAcademicYearId($pdo);
        $placementRule = $currentAcademicYearId === null ? null : getActivePlacementRule($pdo, $currentAcademicYearId);
        $studentScope = "FROM students s INNER JOIN users u ON u.id = s.user_id AND u.role = 'student' AND u.status = 'ACTIVE'";
        $eligibleWhere = " WHERE s.eligibility_status IN ('eligible', 'approved')";
        $streamPreferenceExists = static function (string $scope): string {
            $choice = 'stream_choice_' . $scope;
            $department = 'stream_department_' . $scope;
            $college = 'stream_college_' . $scope;
            return "EXISTS (
                SELECT 1 FROM department_choices {$choice}
                INNER JOIN departments {$department} ON {$department}.id = {$choice}.department_id
                INNER JOIN colleges {$college} ON {$college}.college_id = {$department}.college_id
                WHERE {$choice}.student_id = s.user_id
                  AND {$choice}.status = 'submitted'
                  AND {$department}.status = 'active'
                  AND {$college}.status = 'active'
                  AND {$college}.stream = :stream_{$scope}
            )";
        };
        $eligibleStreamPreference = $streamPreferenceExists('eligible');
        $resultsStreamPreference = $streamPreferenceExists('results');
        $preferencesStreamPreference = $streamPreferenceExists('preferences');
        $completePlacedStreamPreference = $streamPreferenceExists('complete_placed');
        $readyStreamPreference = $streamPreferenceExists('ready');
        $statsStmt = $pdo->prepare(
            "SELECT
               (SELECT COUNT(*) {$studentScope}{$eligibleWhere}) AS all_eligible,
               (SELECT COUNT(DISTINCT s.user_id) {$studentScope}{$eligibleWhere} AND {$eligibleStreamPreference}) AS eligible,
               (SELECT COUNT(DISTINCT s.user_id) {$studentScope}
                INNER JOIN student_academic_results ar ON ar.student_id = s.user_id AND ar.calculation_status = 'calculated'
                {$eligibleWhere} AND {$resultsStreamPreference}) AS results,
               (SELECT COUNT(DISTINCT s.user_id) {$studentScope}{$eligibleWhere} AND {$preferencesStreamPreference}) AS preferences,
               (SELECT COUNT(*) {$studentScope}{$eligibleWhere} AND NOT EXISTS (SELECT 1 FROM department_choices dc WHERE dc.student_id = s.user_id AND dc.status = 'submitted')) AS without_preferences,
               (SELECT COUNT(DISTINCT p.student_id)
                FROM placements p
                INNER JOIN departments d ON d.id = p.department_id AND d.status = 'active'
                INNER JOIN colleges c ON c.college_id = d.college_id AND c.status = 'active'
                WHERE p.status = 'assigned' AND c.stream = :stream_placed) AS placed,
               (SELECT COUNT(*)
                FROM departments d
                INNER JOIN colleges c ON c.college_id = d.college_id
                WHERE d.status = 'active' AND c.status = 'active' AND c.stream = :stream_departments) AS departments,
               (SELECT COALESCE(SUM(GREATEST(LEAST(d.capacity, COALESCE(d.registrar_capacity_limit, d.capacity)) - COALESCE(assigned.total_assigned, 0), 0)), 0)
                FROM departments d
                INNER JOIN colleges c ON c.college_id = d.college_id
                LEFT JOIN (SELECT department_id, COUNT(*) AS total_assigned FROM placements WHERE status = 'assigned' GROUP BY department_id) assigned ON assigned.department_id = d.id
                WHERE d.status = 'active' AND c.status = 'active' AND c.stream = :stream_capacity) AS capacity,
               (SELECT COUNT(DISTINCT s.user_id) {$studentScope}
                INNER JOIN student_academic_results ar ON ar.student_id = s.user_id AND ar.calculation_status = 'calculated'
                INNER JOIN placements p ON p.student_id = s.user_id AND p.status = 'assigned'
                INNER JOIN departments placed_department ON placed_department.id = p.department_id AND placed_department.status = 'active'
                INNER JOIN colleges placed_college ON placed_college.college_id = placed_department.college_id AND placed_college.status = 'active' AND placed_college.stream = :stream_placement_result
                {$eligibleWhere} AND {$completePlacedStreamPreference}) AS complete_placed,
               (SELECT COUNT(DISTINCT s.user_id) {$studentScope}
                INNER JOIN student_academic_results ar ON ar.student_id = s.user_id AND ar.calculation_status = 'calculated'
                {$eligibleWhere} AND {$readyStreamPreference}
                  AND NOT EXISTS (SELECT 1 FROM placements p WHERE p.student_id = s.user_id AND p.status = 'assigned')) AS ready"
        );
        $statsParams = [
            ':stream_eligible' => $selectedStream,
            ':stream_results' => $selectedStream,
            ':stream_preferences' => $selectedStream,
            ':stream_placed' => $selectedStream,
            ':stream_departments' => $selectedStream,
            ':stream_capacity' => $selectedStream,
            ':stream_complete_placed' => $selectedStream,
            ':stream_placement_result' => $selectedStream,
            ':stream_ready' => $selectedStream,
        ];
        $statsStmt->execute($statsParams);
        $stats = array_merge($stats, $statsStmt->fetch(PDO::FETCH_ASSOC) ?: []);
        foreach ($stats as &$metric) {
            $metric = (int) $metric;
        }
        unset($metric);
        $stats['verified'] = $stats['all_eligible'];

        $viewAcademicYearId = $currentAcademicYearId;
        if ($viewAcademicYearId !== null) {
            $displayRunId = (int) ($summary['run_id'] ?? 0);
            if ($displayRunId < 1) {
                $latestRunStmt = $pdo->prepare(
                    'SELECT placement_run_id FROM placement_run_results
                     WHERE academic_year_id = :academic_year_id AND academic_stream = :academic_stream
                     ORDER BY placement_run_id DESC LIMIT 1'
                );
                $latestRunStmt->execute([
                    ':academic_year_id' => $viewAcademicYearId,
                    ':academic_stream' => $selectedStream,
                ]);
                $displayRunId = (int) ($latestRunStmt->fetchColumn() ?: 0);
            }

            if ($displayRunId > 0) {
                $resultsStmt = $pdo->prepare(
                    'SELECT rr.student_number, u.full_name AS student_name,
                            COALESCE(NULLIF(rr.gender, ""), s.gender) AS gender,
                            COALESCE(NULLIF(rr.disability, ""), s.disability) AS disability,
                            COALESCE(NULLIF(rr.minority, ""), s.minority) AS minority,
                            rr.merit_score AS base_merit, rr.female_points, rr.disability_points,
                            rr.minority_points, rr.total_affirmative_action, rr.final_merit,
                            rr.department_name, rr.preference_rank, rr.allocation_status, rr.unassigned_reason
                     FROM placement_run_results rr
                     LEFT JOIN users u ON u.id = rr.student_id
                     LEFT JOIN students s ON s.user_id = rr.student_id
                     WHERE rr.placement_run_id = :placement_run_id AND rr.academic_stream = :academic_stream
                     ORDER BY rr.id ASC'
                );
                $resultsStmt->execute([
                    ':placement_run_id' => $displayRunId,
                    ':academic_stream' => $selectedStream,
                ]);
                $placementResults = $resultsStmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($placementResults as $placementResult) {
                    $affirmativeActionSummary['female_students_receiving_points'] += (int) $placementResult['female_points'] > 0 ? 1 : 0;
                    $affirmativeActionSummary['students_with_disability_receiving_points'] += (int) $placementResult['disability_points'] > 0 ? 1 : 0;
                    $affirmativeActionSummary['minority_students_receiving_points'] += (int) $placementResult['minority_points'] > 0 ? 1 : 0;
                    $affirmativeActionSummary['students_receiving_points'] += (int) $placementResult['total_affirmative_action'] > 0 ? 1 : 0;
                    $affirmativeActionSummary['total_points_awarded'] += (float) $placementResult['total_affirmative_action'];
                }
            }
        }
    } catch (Throwable $exception) {
        error_log('Registrar placement statistics failed: ' . $exception->getMessage());
        $errors[] = 'Placement information is temporarily unavailable.';
    }
}

$allEligibleStudentsSubmitted = $stats['all_eligible'] > 0 && $stats['without_preferences'] === 0;
$placementRunBlocked = !$allEligibleStudentsSubmitted
    || $stats['eligible'] === 0
    || $stats['results'] === 0
    || $stats['departments'] === 0
    || $stats['capacity'] === 0
    || $stats['complete_placed'] > 0
    || $stats['ready'] === 0;

if (($_GET['export'] ?? '') === 'excel' && $placementResults) {
    $exportColumns = [
        'student_number' => 'Student ID',
        'student_name' => 'Student Name',
        'gender' => 'Gender',
        'base_merit' => 'Base Merit',
        'female_points' => 'Female Points',
        'disability' => 'Disability',
        'disability_points' => 'Disability Points',
        'minority' => 'Minority',
        'minority_points' => 'Minority Points',
        'total_affirmative_action' => 'Total Affirmative Action',
        'final_merit' => 'Final Merit',
        'department_name' => 'Assigned Department',
        'preference_rank' => 'Preference Rank',
        'allocation_status' => 'Placement Status',
        'unassigned_reason' => 'Unassigned Reason',
    ];
    $textColumns = array_flip([
        'student_number',
        'student_name',
        'gender',
        'disability',
        'minority',
        'department_name',
        'allocation_status',
        'unassigned_reason',
    ]);
    $spreadsheetValue = static function (mixed $value, bool $isText): string {
        $value = (string) ($value ?? '');
        if ($isText && preg_match('/^[\t\r\n ]*[=+\-@]/', $value) === 1) {
            return "'" . $value;
        }
        return $value;
    };

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="placement_results_run_' . (int) $displayRunId . '_' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, array_values($exportColumns));
    foreach ($placementResults as $placementResult) {
        $row = [];
        foreach ($exportColumns as $column => $label) {
            $row[] = $spreadsheetValue($placementResult[$column] ?? '', isset($textColumns[$column]));
        }
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Run Placement | Registrar Dashboard | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=8">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous">
    <style>
        .placement-results-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
            padding-bottom: 12px;
            border-bottom: 1px solid #dfe7f1;
        }

        .placement-results-heading h2 {
            margin: 0;
            color: #1f2937;
            font-size: clamp(2rem, 2.4vw, 2.8rem);
            font-weight: 800;
            letter-spacing: -0.04em;
        }

        .placement-export-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .placement-export-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 40px;
            padding: 9px 14px;
            border: 1px solid #cbdde8;
            border-radius: 10px;
            background: linear-gradient(180deg, #ffffff 0%, #f4fbff 100%);
            color: #075985;
            font: inherit;
            font-size: .88rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: background .18s ease, border-color .18s ease, transform .18s ease, box-shadow .18s ease;
            box-shadow: 0 6px 12px rgba(15, 23, 42, 0.04);
        }

        .placement-export-button:hover {
            transform: translateY(-1px);
            border-color: #70b8cb;
            background: linear-gradient(180deg, #f8fdff 0%, #ebf9ff 100%);
            color: #064e67;
        }

        .placement-results-table-wrap {
            overflow-x: auto;
            border: 1px solid #d6e2ef;
            border-radius: 12px;
            background: #fff;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.7);
        }

        .placement-page .main-area {
            background: linear-gradient(180deg, rgba(241, 245, 249, 0.9) 0%, rgba(248, 250, 252, 0.94) 100%);
        }

        .stream-selection-options {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
            gap: 14px;
            margin: 18px 0;
        }

        .stream-selection-option {
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 64px;
            padding: 16px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            background: #fff;
            color: #173a5e;
            font-weight: 700;
            cursor: pointer;
        }

        .stream-selection-option input {
            width: 18px;
            height: 18px;
            accent-color: #0f827f;
        }

        .placement-stream-indicator {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
            padding: 14px 18px;
            border-left: 4px solid #0f827f;
            border-radius: 8px;
            background: #eaf7f5;
            color: #173a5e;
        }

        #latestPlacementResults {
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.98) 0%, rgba(248, 250, 252, 0.97) 100%);
            border: 1px solid #dfe7f1;
            border-radius: 16px;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.05);
            padding: 20px 18px 18px;
        }

        #latestPlacementResults .upload-stats {
            display: grid;
            grid-template-columns: repeat(5, minmax(160px, 1fr));
            gap: 12px;
            margin-bottom: 18px;
        }

        #latestPlacementResults .upload-stats strong {
            display: flex;
            flex-direction: column;
            justify-content: center;
            min-height: 86px;
            padding: 12px 14px;
            border: 1px solid #dfeaf3;
            border-radius: 12px;
            background: linear-gradient(180deg, #f8fbff 0%, #edf5ff 100%);
            color: #475569;
            font-size: 0.78rem;
            font-weight: 700;
            line-height: 1.5;
            letter-spacing: 0.02em;
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.7);
        }

        #latestPlacementResults .upload-stats strong span {
            display: block;
            margin-top: 6px;
            color: #0f172a;
            font-size: clamp(1.5rem, 2vw, 2.1rem);
            font-weight: 800;
            letter-spacing: -0.03em;
        }

        #latestPlacementResults table {
            width: 100%;
            min-width: 1300px;
            border-collapse: separate;
            border-spacing: 0;
            border: 1px solid #d5e1ef;
            border-radius: 12px;
            overflow: hidden;
            background: #ffffff;
            font-family: "Segoe UI", Tahoma, Arial, sans-serif;
        }

        #latestPlacementResults thead th {
            padding: 12px 10px;
            border-right: 1px solid #d5e1ef;
            border-bottom: 1px solid #d5e1ef;
            background: linear-gradient(180deg, #dfeefb 0%, #d7e9f9 100%);
            color: #1e3a5f;
            font-size: 0.8rem;
            font-weight: 800;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            text-align: center;
            vertical-align: middle;
        }

        #latestPlacementResults thead th:last-child {
            border-right: none;
        }

        #latestPlacementResults tbody td {
            padding: 10px 10px;
            border-right: 1px solid #e3ebf3;
            border-bottom: 1px solid #edf2f7;
            background: #ffffff;
            color: #1f2937;
            font-size: 0.92rem;
            text-align: center;
            vertical-align: middle;
        }

        #latestPlacementResults tbody td:last-child {
            border-right: none;
        }

        #latestPlacementResults tbody tr:nth-child(even) td {
            background: #f9fbff;
        }

        #latestPlacementResults tbody tr:hover td {
            background: #eef8ff;
        }

        #latestPlacementResults tbody td:first-child,
        #latestPlacementResults tbody td:nth-child(2),
        #latestPlacementResults tbody td:nth-child(12) {
            text-align: left;
        }

        #latestPlacementResults tbody td small {
            color: #64748b;
            font-size: 0.75rem;
        }

        .placement-page .section-header {
            margin-top: 12px;
            margin-bottom: 18px;
        }

        .placement-page .section-header h2 {
            margin: 0;
            font-size: clamp(1.6rem, 2vw, 2.2rem);
            color: #0f172a;
            letter-spacing: -0.03em;
        }

        .placement-page .section-header p {
            margin: 8px 0 0;
            color: #475569;
            font-size: 1rem;
        }

        @page {
            size: landscape;
            margin: 10mm;
        }

        @media print {
            body.placement-page {
                background: #fff !important;
                color: #111827 !important;
            }

            .placement-page .sidebar,
            .placement-page .registrar-global-header,
            .placement-page .registrar-dashboard-footer,
            .placement-page .confirm-modal,
            .placement-page .placement-export-actions {
                display: none !important;
            }

            .placement-page .layout {
                display: block !important;
                min-height: 0 !important;
            }

            .placement-page .main-area {
                width: 100% !important;
                max-width: none !important;
                min-height: 0 !important;
                margin: 0 !important;
                padding: 0 !important;
            }

            .placement-page .main-area>*:not(#latestPlacementResults) {
                display: none !important;
            }

            .placement-page #latestPlacementResults {
                display: block !important;
                margin: 0 !important;
                padding: 0 !important;
                border: 0 !important;
                box-shadow: none !important;
                break-inside: auto;
            }

            .placement-page .placement-results-heading {
                margin: 0 0 8mm;
                padding-bottom: 4mm;
                border-bottom: 1px solid #94a3b8;
            }

            .placement-page #latestPlacementResults .upload-stats {
                grid-template-columns: repeat(5, minmax(0, 1fr)) !important;
                gap: 4mm !important;
                margin-bottom: 6mm !important;
            }

            .placement-page .placement-results-table-wrap {
                overflow: visible !important;
            }

            .placement-page #latestPlacementResults table {
                width: 100% !important;
                min-width: 0 !important;
                table-layout: fixed;
                font-size: 7.5pt;
            }

            .placement-page #latestPlacementResults th,
            .placement-page #latestPlacementResults td {
                padding: 3pt 4pt !important;
                border-bottom: 1px solid #cbd5e1 !important;
                color: #111827 !important;
                line-height: 1.2;
                overflow-wrap: anywhere;
                vertical-align: top;
            }

            .placement-page #latestPlacementResults thead {
                display: table-header-group;
            }

            .placement-page #latestPlacementResults tr {
                break-inside: avoid;
            }

            .placement-page #latestPlacementResults th:nth-child(1) {
                width: 8%;
            }

            .placement-page #latestPlacementResults th:nth-child(2) {
                width: 11%;
            }

            .placement-page #latestPlacementResults th:nth-child(3) {
                width: 5%;
            }

            .placement-page #latestPlacementResults th:nth-child(4),
            .placement-page #latestPlacementResults th:nth-child(5),
            .placement-page #latestPlacementResults th:nth-child(6),
            .placement-page #latestPlacementResults th:nth-child(7),
            .placement-page #latestPlacementResults th:nth-child(8),
            .placement-page #latestPlacementResults th:nth-child(9) {
                width: 6%;
            }

            .placement-page #latestPlacementResults th:nth-child(10) {
                width: 7%;
            }

            .placement-page #latestPlacementResults th:nth-child(11) {
                width: 6%;
            }

            .placement-page #latestPlacementResults th:nth-child(12) {
                width: 14%;
            }

            .placement-page #latestPlacementResults th:nth-child(13) {
                width: 5%;
            }

            .placement-page #latestPlacementResults th:nth-child(14) {
                width: 8%;
            }
        }
    </style>
</head>

<body class="registrar-dashboard-page placement-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Run Placement';
            $pageEyebrow = 'Placement engine';
            include __DIR__ . '/includes/header.php'; ?>
            <?php if ($showStreamSelection): ?>
                <section class="section-header">
                    <div>
                        <h2>Select Stream</h2>
                    </div>
                </section>
                <section class="card">
                    <?php if ($streamSelectionError !== ''): ?>
                        <div class="alert" role="alert"><?= e($streamSelectionError) ?></div>
                    <?php endif; ?>
                    <form method="post" class="stream-selection-form">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="select_stream">
                        <div class="stream-selection-options">
                            <label class="stream-selection-option">
                                <input type="radio" name="stream" value="Natural Science"
                                    <?= (($_POST['stream'] ?? '') === 'Natural Science') ? 'checked' : '' ?>>
                                <span>Natural Science</span>
                            </label>
                            <label class="stream-selection-option">
                                <input type="radio" name="stream" value="Social Science"
                                    <?= (($_POST['stream'] ?? '') === 'Social Science') ? 'checked' : '' ?>>
                                <span>Social Science</span>
                            </label>
                        </div>
                        <button class="btn btn-primary" type="submit">Continue</button>
                    </form>
                </section>
            <?php else: ?>
                <section class="placement-stream-indicator" aria-label="Selected placement stream">
                    <strong>Selected Stream: <?= e($selectedStream) ?></strong>
                    <a class="btn btn-secondary" href="run_placement.php?select_stream=1">Change Stream</a>
                </section>
                <?php foreach ($errors as $error): ?>
                <div class="alert"><?= e($error) ?></div><?php endforeach; ?><?php if ($summary): ?>
                <section class="card">
                    <h2>PLACEMENT COMPLETED SUCCESSFULLY</h2>
                    <div class="upload-stats"><strong>Total Eligible Students
                            <span><?= (int) $summary['eligible'] ?></span></strong><strong>Successfully Placed <span
                                class="success-text"><?= (int) $summary['assigned'] ?></span></strong><strong>Not Placed
                            <span><?= (int) $summary['unplaced'] ?></span></strong><strong>Notifications Sent <span
                                class="success-text"><?= (int) ($summary['notifications'] ?? 0) ?></span></strong></div>
                    <?php if (!empty($summary['run_id'])): ?>
                        <p><strong>Allocation run:</strong> #<?= (int) $summary['run_id'] ?></p>
                    <?php endif; ?>
                    <?php if (!empty($summary['cutoff_merit_scores'])): ?>
                        <h3>Department cutoff merit scores</h3>
                        <ul>
                            <?php foreach ($summary['cutoff_merit_scores'] as $departmentId => $cutoff): ?>
                                <li>Department #<?= (int) $departmentId ?>: <?= number_format((float) $cutoff, 2) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <p><a class="btn btn-primary" href="#latestPlacementResults">View placement results</a></p>
                    <p><a class="btn btn-primary" href="reports.php"><i class="fa-solid fa-chart-column"></i> Generate
                            Report</a> <a class="btn btn-secondary" href="dashboard.php"><i
                                class="fa-solid fa-arrow-left"></i> Back to Dashboard</a></p>
                </section><?php endif; ?>
            <?php if ($configurationMessage): ?>
                <div class="readiness-message readiness-pass"><?= e($configurationMessage) ?></div>
            <?php endif; ?>
            <section class="section-header">
                <div>
                    <h2>Placement execution</h2>
                    <p>Allocate eligible students by merit and configured tie-breaker across their complete ranked
                        preferences.</p>
                </div>
            </section>
            <div class="upload-stats">
                <section class="card"><strong>Total Eligible Students</strong><span><?= $stats['eligible'] ?></span>
                </section>
                <section class="card"><strong>Students Ready for Placement</strong><span><?= $stats['ready'] ?></span>
                </section>
                <section class="card"><strong>Already Placed Students</strong><span><?= $stats['placed'] ?></span>
                </section>
                <section class="card"><strong>Available Departments</strong><span><?= $stats['departments'] ?></span>
                </section>
            </div>
            <?php
            $studentsWithPreferences = max(0, $stats['all_eligible'] - $stats['without_preferences']);
            $readinessChecks = [
                ['Verified Students', $stats['all_eligible'] > 0, $stats['all_eligible'] . ' eligible and active student(s).'],
                ['Eligible Students', $stats['eligible'] > 0, $stats['eligible'] . ' eligible student(s) have valid preferences for ' . $selectedStream . '.'],
                ['Required Results', $stats['results'] > 0, $stats['results'] . ' student(s) in this stream have calculated results.'],
                ['Department Preferences', $allEligibleStudentsSubmitted, $studentsWithPreferences . ' of ' . $stats['all_eligible'] . ' eligible active student(s) have submitted choices.'],
                ['Available Departments', $stats['departments'] > 0, $stats['departments'] . ' active ' . $selectedStream . ' department(s).'],
                ['Department Capacity', $stats['capacity'] > 0, $stats['capacity'] . ' total open seat(s).'],
                ['No Existing Placement', $stats['ready'] > 0, $stats['placed'] . ' assigned placement(s) already exist.'],
            ];
            $blockingReasons = [];
            if ($stats['all_eligible'] === 0)
                $blockingReasons[] = 'no eligible active students exist';
            elseif ($stats['eligible'] === 0)
                $blockingReasons[] = 'No eligible students were found for the selected stream.';
            if ($stats['results'] === 0)
                $blockingReasons[] = 'no eligible student in this stream has calculated results';
            if ($stats['without_preferences'] > 0)
                $blockingReasons[] = $stats['without_preferences'] . ' eligible active student(s) have not submitted department choices';
            if ($stats['departments'] === 0)
                $blockingReasons[] = 'No active departments were found for the selected stream.';
            elseif ($stats['capacity'] === 0)
                $blockingReasons[] = 'no active department in this stream has available capacity';
            if ($stats['complete_placed'] > 0)
                $blockingReasons[] = $stats['complete_placed'] . ' eligible student(s) in this stream are already placed';
            if ($stats['ready'] === 0 && $stats['complete_placed'] === 0 && $stats['eligible'] > 0)
                $blockingReasons[] = 'no eligible unassigned students are ready for placement in this stream';
            ?>
            <section class="card readiness-panel" aria-labelledby="readiness-title">
                <h2 id="readiness-title">Placement Readiness</h2>
                <div class="readiness-grid">
                    <?php foreach ($readinessChecks as [$label, $passed, $detail]): ?>
                        <div class="readiness-check <?= $passed ? 'readiness-pass' : 'readiness-fail' ?>">
                            <strong><i class="fa-solid <?= $passed ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i>
                                <?= e($label) ?></strong>
                            <span><?= e($detail) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if ($placementRunBlocked): ?>
                    <div class="readiness-message readiness-fail">
                        <strong><i class="fa-solid fa-triangle-exclamation"></i> Placement Not Ready</strong>
                        <p>Placement is blocked because
                            <?= e(implode('; ', $blockingReasons) ?: 'no student currently satisfies all placement requirements') ?>.
                        </p>
                        <p class="readiness-next-step"><strong>Next step:</strong> complete the missing verification,
                            preference, or result requirements for this stream before running placement. Students with
                            no eligible preference or available seat will be recorded as unassigned.</p>
                        <p><a class="btn btn-secondary" href="verify_students.php"><i class="fa-solid fa-user-check"></i>
                                Verify Students</a></p>
                    </div>
                <?php else: ?>
                    <div class="readiness-message readiness-pass">
                        <strong><i class="fa-solid fa-circle-check"></i> Placement Ready</strong>
                        <p><?= (int) $stats['ready'] ?> student(s) satisfy all placement requirements.</p>
                    </div>
                <?php endif; ?>
            </section>
            <section class="card placement-action-card affirmative-action-card">
                <div class="affirmative-action-heading">
                    <h2>Affirmative Action Scores</h2>
                    <p>Set the bonus merit points applied automatically to students based on their gender, disability,
                        and minority information.</p>
                </div>
                    <?php if ($configurationMessage): ?>
                        <div class="readiness-message readiness-pass" role="status" aria-live="polite"><?= e($configurationMessage) ?></div>
                    <?php endif; ?>
                    <form method="post" action="save_affirmative_scores.php" class="affirmative-action-form">
                        <?= csrfField() ?>
                        <div class="affirmative-action-fields">
                            <label>
                                <span>Female students</span>
                                <input type="number" name="female_points" min="0" max="100" step="0.01"
                                    value="<?= e(number_format($affirmativeActionScores['female'], 2, '.', '')) ?>"
                                    required>
                            </label>
                            <label>
                                <span>Students with a disability</span>
                                <input type="number" name="disability_points" min="0" max="100" step="0.01"
                                    value="<?= e(number_format($affirmativeActionScores['disability'], 2, '.', '')) ?>"
                                    required>
                            </label>
                            <label>
                                <span>Minority students</span>
                                <input type="number" name="minority_points" min="0" max="100" step="0.01"
                                    value="<?= e(number_format($affirmativeActionScores['minority'], 2, '.', '')) ?>"
                                    required>
                            </label>
                        </div>
                        <button class="btn btn-secondary" type="submit"><i class="fa-solid fa-save"></i> Save
                            Scores</button>
                    </form>
            </section>
            <section class="card placement-action-card">
                <form method="post" id="placementForm"><?= csrfField() ?>
                    <input type="hidden" name="action" value="run">
                    <p>Students are ranked by final merit, including applicable affirmative-action points, and assigned
                        to their highest
                        available submitted preference.</p><button class="btn btn-primary" id="openPlacementModal"
                        type="button" <?= $placementRunBlocked ? 'disabled' : '' ?>><i class="fa-solid fa-play"></i> Run
                        Placement</button>
                </form>
            </section>
            <?php if ($placementResults): ?>
                <section class="card" id="latestPlacementResults">
                    <div class="placement-results-heading">
                        <h2>Placement Results | Selected Stream: <?= e($selectedStream) ?><?= $displayRunId ? ' | Run #' . (int) $displayRunId : '' ?></h2>
                        <div class="placement-export-actions">
                            <a class="placement-export-button" href="?export=excel" title="Download results for Excel">
                                <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Excel
                            </a>
                            <button class="placement-export-button" type="button" onclick="window.print()"
                                title="Print or save results as PDF">
                                <i class="fa-solid fa-file-pdf" aria-hidden="true"></i> Print / PDF
                            </button>
                        </div>
                    </div>
                    <div class="upload-stats">
                        <strong>Total Female Students Receiving Points
                            <span><?= $affirmativeActionSummary['female_students_receiving_points'] ?></span></strong>
                        <strong>Total Students with Disability Receiving Points
                            <span><?= $affirmativeActionSummary['students_with_disability_receiving_points'] ?></span></strong>
                        <strong>Total Minority Students Receiving Points
                            <span><?= $affirmativeActionSummary['minority_students_receiving_points'] ?></span></strong>
                        <strong>Total Students Receiving Affirmative Action
                            <span><?= $affirmativeActionSummary['students_receiving_points'] ?></span></strong>
                        <strong>Total Affirmative Action Points Awarded
                            <span><?= number_format((float) $affirmativeActionSummary['total_points_awarded'], 2) ?></span></strong>
                    </div>
                    <div class="placement-results-table-wrap" style="overflow-x:auto;">
                        <table style="width:100%; min-width:1300px; border-collapse:collapse;">
                            <thead>
                                <tr>
                                    <th>Student ID</th>
                                    <th>Student Name</th>
                                    <th>Gender</th>
                                    <th>Base Merit</th>
                                    <th>Female Points</th>
                                    <th>Disability</th>
                                    <th>Disability Points</th>
                                    <th>Minority</th>
                                    <th>Minority Points</th>
                                    <th>Total Affirmative Action</th>
                                    <th>Final Merit</th>
                                    <th>Assigned Department</th>
                                    <th>Preference Rank</th>
                                    <th>Placement Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($placementResults as $placementResult): ?>
                                    <tr>
                                        <td><?= e((string) ($placementResult['student_number'] ?? '')) ?></td>
                                        <td><?= e((string) ($placementResult['student_name'] ?? 'Unknown')) ?></td>
                                        <td><?= e(ucfirst(strtolower(trim((string) ($placementResult['gender'] ?? 'Not specified'))))) ?>
                                        </td>
                                        <td><?= number_format((float) $placementResult['base_merit'], 2) ?></td>
                                        <td><?= number_format((float) $placementResult['female_points'], 2) ?></td>
                                        <td><?= e(ucfirst(strtolower((string) ($placementResult['disability'] ?? 'no')))) ?>
                                        </td>
                                        <td><?= number_format((float) $placementResult['disability_points'], 2) ?></td>
                                        <td><?= e(ucfirst(strtolower((string) ($placementResult['minority'] ?? 'no')))) ?></td>
                                        <td><?= number_format((float) $placementResult['minority_points'], 2) ?></td>
                                        <td><?= number_format((float) $placementResult['total_affirmative_action'], 2) ?></td>
                                        <td><?= number_format((float) $placementResult['final_merit'], 2) ?></td>
                                        <td><?= e((string) ($placementResult['department_name'] ?? 'Not assigned')) ?></td>
                                        <td><?= $placementResult['preference_rank'] !== null ? (int) $placementResult['preference_rank'] : 'N/A' ?>
                                        </td>
                                        <td>
                                            <?= e(ucfirst((string) $placementResult['allocation_status'])) ?>
                                            <?php if (!empty($placementResult['unassigned_reason'])): ?>
                                                <br><small><?= e((string) $placementResult['unassigned_reason']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
            <?php endif; ?>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
    <div class="confirm-modal" id="placementModal" hidden aria-hidden="true">
        <div class="confirm-dialog" role="dialog" aria-modal="true" aria-labelledby="confirmTitle">
            <button class="modal-close" id="closePlacementModal" type="button"
                aria-label="Close confirmation dialog">&times;</button>
            <h2 id="confirmTitle">Confirm Placement Execution</h2>
            <p>Are you sure you want to run the placement algorithm?</p>
            <p class="helper-text">This process will automatically assign eligible students according to the configured
                placement rules.</p>
            <div class="action-row">
                <button class="btn btn-secondary" id="cancelPlacement" type="button">Cancel</button>
                <button class="btn btn-primary" id="confirmPlacement" type="submit" form="placementForm" <?= $placementRunBlocked ? 'disabled' : '' ?>><i
                        class="fa-solid fa-play"></i> Confirm &amp; Run Placement</button>
            </div>
        </div>
    </div>
    <script src="../assets/js/run-placement.js?v=5"></script>
</body>

</html>