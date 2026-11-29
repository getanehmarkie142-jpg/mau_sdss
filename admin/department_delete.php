<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method not allowed.'); }
try {
    requireValidCsrf(); $departmentId = validId($_POST['department_id'] ?? $_POST['id'] ?? null); $pdo = getPDO();
    $dependency = $pdo->prepare(
        "SELECT
                (SELECT COUNT(*) FROM department_heads WHERE department_id = :head_id) AS heads,
                (SELECT COUNT(*) FROM department_choices WHERE department_id = :choice_id) AS choices,
                (SELECT COUNT(*) FROM placements WHERE department_id = :placement_id) AS placements"
    );
            $dependency->execute([':head_id' => $departmentId, ':choice_id' => $departmentId, ':placement_id' => $departmentId]);
    $counts = $dependency->fetch();
    if ((int)$counts['heads'] > 0 || (int)$counts['choices'] > 0 || (int)$counts['placements'] > 0) {
        redirectWithMessage('This department has related academic records and cannot be deleted. Deactivate it instead.', 'error');
    }
    $stmt = $pdo->prepare('DELETE FROM departments WHERE id = :id'); $stmt->execute([':id' => $departmentId]);
    if ($stmt->rowCount()) { auditLog($pdo, 'department_deleted', 'department', $departmentId, 'Department deleted.'); }
    redirectWithMessage($stmt->rowCount() ? 'Department deleted successfully.' : 'Department not found.', $stmt->rowCount() ? 'success' : 'error');
} catch (InvalidArgumentException $e) { redirectWithMessage($e->getMessage(), 'error');
} catch (PDOException $e) { error_log('Department delete error: ' . $e->getMessage()); redirectWithMessage('Unable to delete the department. Please try again.', 'error'); }
