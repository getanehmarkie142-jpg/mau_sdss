<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/academic_results.php';

requireRole('student');
$user = getCurrentUser();
if (!$user || empty($user['id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!validateCsrfToken($_POST['csrf_token'] ?? null)) {
    http_response_code(419);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
    exit;
}

try {
    $pdo = getPDO();
    $studentProfile = getStudentProfile($pdo, $user['id']);
    if (!$studentProfile) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Student profile not found.']);
        exit;
    }

    $validation = validateAcademicResultInput($_POST);
    if (!empty($validation['errors'])) {
        http_response_code(422);
        echo json_encode(['success' => false, 'errors' => $validation['errors']]);
        exit;
    }

    $academicData = $validation['data'];
    $academicData['merit_score'] = calculateMeritScoreFromAcademicData($academicData);

    $pdo->beginTransaction();
    saveAcademicResult($pdo, $user['id'], $academicData);
    $eligibleDepartments = getEligibleDepartments($pdo, $academicData['merit_score']);
    $pdo->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Academic results saved successfully.',
        'merit_score' => $academicData['merit_score'],
        'data' => $academicData,
        'eligible_departments' => $eligibleDepartments,
    ]);
    exit;
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('save_academic_results error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to save your academic information. Please try again.']);
    exit;
}
