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
    $academicResult = getLatestAcademicResult($pdo, $user['id']);
    if (!$academicResult || $academicResult['calculation_status'] !== 'calculated') {
        echo json_encode(['success' => true, 'eligible_departments' => [], 'merit_score' => null]);
        exit;
    }

    $eligibleDepartments = getEligibleDepartments($pdo, (float) $academicResult['merit_score']);
    echo json_encode([
        'success' => true,
        'merit_score' => (float) $academicResult['merit_score'],
        'eligible_departments' => $eligibleDepartments,
    ]);
    exit;
} catch (Throwable $e) {
    error_log('get_eligible_departments error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to load eligible departments.']);
    exit;
}
