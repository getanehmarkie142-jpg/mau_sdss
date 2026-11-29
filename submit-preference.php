<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

ensureRole('student');
$user = getCurrentUser();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    getJsonResponse(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$choices = [
    trim((string) ($_POST['first_choice'] ?? '')),
    trim((string) ($_POST['second_choice'] ?? '')),
    trim((string) ($_POST['third_choice'] ?? '')),
];

if (count(array_filter($choices, static fn($value) => $value !== '')) !== 3) {
    getJsonResponse(['success' => false, 'message' => 'All three department preferences are required.'], 400);
}

if (count(array_unique($choices)) !== 3) {
    getJsonResponse(['success' => false, 'message' => 'You must choose three distinct departments.'], 400);
}

$pdo = getPDO();
$student = $pdo->prepare('SELECT user_id, eligibility_status FROM students WHERE user_id = :uid LIMIT 1');
$student->execute([':uid' => $user['id']]);
$studentRow = $student->fetch(PDO::FETCH_ASSOC);

if (!$studentRow) {
    getJsonResponse(['success' => false, 'message' => 'Student record not found. Please contact the administrator.'], 404);
}

$eligibilityStatus = strtolower((string) ($studentRow['eligibility_status'] ?? 'pending'));
if (!in_array($eligibilityStatus, ['pending', 'eligible', 'approved'], true)) {
    getJsonResponse(['success' => false, 'message' => 'You are not eligible to submit department choices.'], 403);
}

$selectedDepartmentIds = array_map('intval', $choices);
$placeholders = implode(',', array_fill(0, count($selectedDepartmentIds), '?'));
$validStmt = $pdo->prepare('SELECT id, status FROM departments WHERE id IN (' . $placeholders . ')');
$validStmt->execute($selectedDepartmentIds);
$validDepartments = $validStmt->fetchAll(PDO::FETCH_ASSOC);

if (count($validDepartments) !== 3) {
    getJsonResponse(['success' => false, 'message' => 'One or more selected departments do not exist.'], 400);
}

foreach ($validDepartments as $department) {
    if (strtolower((string) ($department['status'] ?? '')) !== 'active') {
        getJsonResponse(['success' => false, 'message' => 'One or more selected departments is not active.'], 400);
    }
}

$pdo->beginTransaction();
try {
    $pdo->prepare('DELETE FROM department_choices WHERE student_id = :sid')->execute([':sid' => $user['id']]);
    $insertStmt = $pdo->prepare('INSERT INTO department_choices (student_id, department_id, choice_order, status, submitted_at, created_at) VALUES (:sid, :department_id, :choice_order, :status, :submitted_at, :created_at)');
    $now = date('Y-m-d H:i:s');
    foreach ($choices as $order => $departmentId) {
        $insertStmt->execute([
            ':sid' => $user['id'],
            ':department_id' => (int) $departmentId,
            ':choice_order' => $order + 1,
            ':status' => 'submitted',
            ':submitted_at' => $now,
            ':created_at' => $now,
        ]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    $details = $e->getMessage();
    error_log('Preference submit error: ' . $details);
    getJsonResponse(['success' => false, 'message' => 'Failed to save your preferences. Database Error: ' . $details], 500);
}

getJsonResponse(['success' => true, 'message' => 'Your preferences have been saved successfully.']);
