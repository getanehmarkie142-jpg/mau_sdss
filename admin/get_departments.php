<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/db.php';

try {
    $pdo = getPDO();
    $collegeId = filter_input(INPUT_GET, 'college_id', FILTER_VALIDATE_INT);

    if ($collegeId === false || $collegeId <= 0) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Invalid college ID.',
            'data' => []
        ]);
        exit;
    }

    $stmt = $pdo->prepare(
        'SELECT id, department_name
         FROM departments
         WHERE college_id = :college_id
         ORDER BY department_name ASC'
    );

    $stmt->execute([':college_id' => $collegeId]);
    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'data' => array_map(static fn(array $department) => [
            'id' => (int) $department['id'],
            'department_name' => (string) $department['department_name'],
        ], $departments)
    ]);
    exit;
} catch (Throwable $e) {
    error_log('get_departments error: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Unable to load departments.',
        'data' => []
    ]);
    exit;
}
