<?php
declare(strict_types=1);

require_once __DIR__ . '/placement_algorithm_engine.php';

if (php_sapi_name() === 'cli' || (isset($_GET['test']) && $_GET['test'] === '1')) {
    $selectedStream = null;
    $createdBy = null;
    if (php_sapi_name() !== 'cli') {
        require_once __DIR__ . '/../auth.php';
        require_once __DIR__ . '/security.php';
        ensureRole('registrar_officer');
        header('Content-Type: application/json; charset=utf-8');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verifyCsrfToken()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'A valid CSRF-protected POST request is required.']);
            exit;
        }

        $selectedStream = $_SESSION['registrar_placement_stream'] ?? null;
        if (!in_array($selectedStream, ['Natural Science', 'Social Science'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid academic stream.']);
            exit;
        }
        $createdBy = (int) ($_SESSION['user_id'] ?? 0);
    }

    try {
        $pdo = getPDO();
        $currentYearId = getCurrentAcademicYearId($pdo);
        if (!$currentYearId) {
            throw new RuntimeException('No active academic year found.');
        }

        if ($selectedStream !== null) {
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
                throw new RuntimeException('Placement cannot run until all eligible active students submit department preferences.');
            }
        }

        $algorithm = new PlacementAlgorithm($pdo, $currentYearId, $createdBy, $selectedStream);
        $result = $algorithm->execute();
        if (php_sapi_name() === 'cli') {
            echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            exit($result['success'] ? 0 : 1);
        }

        header('Content-Type: application/json');
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        $error = ['success' => false, 'error' => $exception->getMessage()];
        if (php_sapi_name() === 'cli') {
            echo json_encode($error, JSON_PRETTY_PRINT) . PHP_EOL;
            exit(1);
        }
        header('Content-Type: application/json', true, 500);
        echo json_encode($error, JSON_PRETTY_PRINT);
    }
}
