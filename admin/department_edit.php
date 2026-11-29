<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
$user = getCurrentUser();
$pdo = getPDO();
$errors = [];
$rawDepartmentId = $_GET['id'] ?? $_POST['id'] ?? null;
try {
    $departmentId = validId($rawDepartmentId);
} catch (InvalidArgumentException $e) {
    redirectWithMessage('Invalid department ID.', 'error');
}
$colleges = $pdo->query('SELECT college_id, college_name FROM colleges ORDER BY college_name')->fetchAll();
$stmt = $pdo->prepare('SELECT id, college_id, COALESCE(department_name, name) AS department_name FROM departments WHERE id = :id');
$stmt->execute([':id' => $departmentId]);
$department = $stmt->fetch();
if (!$department)
    redirectWithMessage('Department not found.', 'error');
$name = (string) $department['department_name'];
$collegeId = (int) $department['college_id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        requireValidCsrf();
        $name = validateDepartmentName((string) ($_POST['department_name'] ?? ''));
        $collegeId = validId($_POST['college_id'] ?? null);
        $collegeStmt = $pdo->prepare('SELECT college_name FROM colleges WHERE college_id = :id');
        $collegeStmt->execute([':id' => $collegeId]);
        $collegeName = $collegeStmt->fetchColumn();
        if ($collegeName === false)
            throw new InvalidArgumentException('Please select a valid college.');
        $duplicate = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE college_id = :college_id AND id <> :id AND LOWER(COALESCE(department_name, name)) = LOWER(:name)');
        $duplicate->execute([':college_id' => $collegeId, ':id' => $departmentId, ':name' => $name]);
        if ((int) $duplicate->fetchColumn() > 0)
            throw new InvalidArgumentException('That department already exists in this college.');
        $update = $pdo->prepare('UPDATE departments SET name = :name, department_name = :department_name, college = :college, college_id = :college_id WHERE id = :id');
        $update->execute([':name' => $name, ':department_name' => $name, ':college' => $collegeName, ':college_id' => $collegeId, ':id' => $departmentId]);
        auditLog($pdo, 'department_edited', 'department', $departmentId, 'Department edited.');
        redirectWithMessage('Department updated successfully.');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (PDOException $e) {
        error_log('Department edit error: ' . $e->getMessage());
        $errors[] = 'Database Error: ' . $e->getMessage();
    }
}
$pageTitle = 'Edit Department';
$activePage = 'Departments';
require __DIR__ . '/../includes/header.php';
?>
<section class="page-actions">
    <div>
        <p class="eyebrow">Department Management</p>
        <h2>Edit Department</h2>
    </div><a class="button subtle" href="departments.php">Back to Departments</a>
</section>
<?php if ($errors): ?>
    <div class="alert error">
        <ul><?php foreach ($errors as $error): ?>
                <li><?= e($error) ?></li><?php endforeach; ?>
        </ul>
    </div><?php endif; ?>
<section class="panel form-panel">
    <form method="post" action="department_edit.php?id=<?= $departmentId ?>" data-validate-department>
        <?= csrfField() ?><label for="college_id">College<select id="college_id" name="college_id" required>
                <option value="">Select a college</option><?php foreach ($colleges as $college): ?>
                    <option value="<?= (int) $college['college_id'] ?>" <?= $collegeId === (int) $college['college_id'] ? 'selected' : '' ?>><?= e($college['college_name']) ?></option><?php endforeach; ?>
            </select></label><label for="department_name">Department Name<input id="department_name"
                name="department_name" type="text" maxlength="150" value="<?= e($name) ?>" required></label>
        <div class="form-actions"><button class="button primary" type="submit">Save Changes</button><a
                class="button subtle" href="departments.php">Cancel</a></div>
    </form>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>