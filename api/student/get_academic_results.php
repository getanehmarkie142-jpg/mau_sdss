<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/academic_results.php';

requireRole('student');
$user = getCurrentUser();
if (!$user || empty($user['id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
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

    $academicResult = getLatestAcademicResult($pdo, $user['id']);
    $eligibleDepartments = [];
    if ($academicResult && $academicResult['calculation_status'] === 'calculated') {
        $eligibleDepartments = getEligibleDepartments($pdo, (float) $academicResult['merit_score']);
    }

    echo json_encode([
        'success' => true,
        'academic_result' => $academicResult,
        'eligible_departments' => $eligibleDepartments,
    ]);
    exit;
} catch (Throwable $e) {
    error_log('get_academic_results error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to load academic results.']);
    exit;
}
