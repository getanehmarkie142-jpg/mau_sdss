<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/merit.php';

requireRole('student');
$user = getCurrentUser();
if (!$user || !isset($user['id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

try {
    $pdo = getPDO();

    // Load trusted academic data for the authenticated student
    $stmt = $pdo->prepare('SELECT s.* FROM students s WHERE s.user_id = :uid LIMIT 1');
    $stmt->execute([':uid' => $user['id']]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$student) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Student record not found.']);
        exit;
    }

    // Merge into array expected by calculateMeritScore
    $studentData = [
        'student_type' => $student['student_type'] ?? 'full_first_year',
        'sgpa' => $student['sgpa'] ?? $student['cgpa'] ?? null,
        'cgpa' => $student['cgpa'] ?? null,
        'esslce_score' => $student['esslce_score'] ?? null,
        'remedial_score' => $student['remedial_score'] ?? null,
        'coc_score' => $student['coc_score'] ?? null,
    ];

    $merit = calculateMeritScore($studentData);

    // Departments: only active departments; join colleges for name
    $deptSql = <<<'SQL'
SELECT d.id, d.department_name AS department_name, d.code AS department_code, c.college_name, d.capacity, IFNULL(d.min_merit_score, 0.00) AS min_merit_score, d.status, d.college_id
FROM departments d
LEFT JOIN colleges c ON c.college_id = d.college_id
WHERE d.status = 'active'
ORDER BY d.department_name ASC
SQL;
    $rows = $pdo->query($deptSql)->fetchAll(PDO::FETCH_ASSOC);

    $eligible = [];
    foreach ($rows as $r) {
        $min = (float) ($r['min_merit_score'] ?? 0.0);
        if ($min < 0)
            $min = 0.0;
        if ($min > 100)
            $min = 100.0;
        if ($merit >= $min) {
            $eligible[] = [
                'id' => (int) $r['id'],
                'department_name' => $r['department_name'],
                'department_code' => $r['department_code'],
                'college_name' => $r['college_name'] ?? '',
                'capacity' => (int) ($r['capacity'] ?? 0),
                'min_merit_score' => (float) $min,
            ];
        }
    }

    echo json_encode(['success' => true, 'merit_score' => $merit, 'departments' => $eligible]);
    exit;
} catch (Throwable $e) {
    error_log('get_eligible_departments error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to load eligible departments.']);
    exit;
}
