<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
$user = getCurrentUser();
$pdo = getPDO();
$colleges = $pdo->query('SELECT college_id, college_name FROM colleges ORDER BY college_name')->fetchAll();
$errors = [];
$name = '';
$collegeId = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        requireValidCsrf();
        $action = (string) ($_POST['action'] ?? '');
        if ($action !== 'add_department') {
            throw new InvalidArgumentException('Invalid action.');
        }

        $name = validateDepartmentName((string) ($_POST['department_name'] ?? ''));
        $collegeId = validId($_POST['college_id'] ?? null);
        $collegeStmt = $pdo->prepare('SELECT college_name FROM colleges WHERE college_id = :id');
        $collegeStmt->execute([':id' => $collegeId]);
        $collegeName = $collegeStmt->fetchColumn();
        if ($collegeName === false)
            throw new InvalidArgumentException('Please select a valid college.');
        $duplicate = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE college_id = :college_id AND LOWER(COALESCE(department_name, name)) = LOWER(:name)');
        $duplicate->execute([':college_id' => $collegeId, ':name' => $name]);
        if ((int) $duplicate->fetchColumn() > 0)
            throw new InvalidArgumentException('That department already exists in this college.');
        $codeBase = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 12)) ?: 'DEPT';
        $code = $codeBase;
        $suffix = 2;
        while (true) {
            $check = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE code = :code');
            $check->execute([':code' => $code]);
            if ((int) $check->fetchColumn() === 0)
                break;
            $code = $codeBase . $suffix++;
        }
        $insert = $pdo->prepare('INSERT INTO departments (code, name, department_name, college, college_id, capacity, status) VALUES (:code, :name, :department_name, :college, :college_id, 0, "active")');
        $insert->execute([':code' => $code, ':name' => $name, ':department_name' => $name, ':college' => $collegeName, ':college_id' => $collegeId]);
        auditLog($pdo, 'department_added', 'department', (int) $pdo->lastInsertId(), 'Department added.');
        redirectWithMessage('Department added successfully.');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (PDOException $e) {
        error_log('Department add error: ' . $e->getMessage());
        $errors[] = 'Database Error: ' . $e->getMessage();
    }
}
$pageTitle = 'Add Department';
$activePage = 'Departments';
require __DIR__ . '/../includes/header.php';
?>
<section class="page-actions">
    <div>
        <p class="eyebrow">Department Management</p>
        <h2>Add Department</h2>
    </div><a class="button subtle" href="departments.php">Back to Departments</a>
</section>
<?php if ($errors): ?>
    <div class="alert error">
        <ul><?php foreach ($errors as $error): ?>
                <li><?= e($error) ?></li><?php endforeach; ?>
        </ul>
    </div><?php endif; ?>
<section class="panel form-panel">
    <form method="post" action="department_add.php" data-validate-department><?= csrfField() ?><label
            for="college_id">College<select id="college_id" name="college_id" required>
                <option value="">Select a college</option><?php foreach ($colleges as $college): ?>
                    <option value="<?= (int) $college['college_id'] ?>" <?= $collegeId === (int) $college['college_id'] ? 'selected' : '' ?>><?= e($college['college_name']) ?></option><?php endforeach; ?>
            </select></label><label for="department_name">Department Name<input id="department_name"
                name="department_name" type="text" maxlength="150" value="<?= e($name) ?>" required></label>
        <div class="form-actions"><button class="button primary" type="submit">Add Department</button><a
                class="button subtle" href="departments.php">Cancel</a></div>
    </form>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>