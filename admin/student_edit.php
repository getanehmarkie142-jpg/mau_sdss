<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';

requireAdmin();
$user = getCurrentUser();
$pdo = getPDO();

try {
    $studentUserId = validId($_GET['id'] ?? $_POST['user_id'] ?? null);
} catch (InvalidArgumentException $exception) {
    header('Location: students.php');
    exit;
}

// Fetch student info and placement data
$stmt = $pdo->prepare(
    "SELECT u.id, u.full_name, u.email, s.college, s.phone, s.academic_year, 
            p.id as placement_id, p.department_id, p.status as placement_status
     FROM users u 
     LEFT JOIN students s ON s.user_id = u.id 
     LEFT JOIN placements p ON p.student_id = u.id
     WHERE u.id = :id AND u.role = 'student'"
);
$stmt->execute([':id' => $studentUserId]);
$student = $stmt->fetch();
if (!$student) {
    header('Location: students.php');
    exit;
}

// Fetch all departments for dropdown
$departmentsStmt = $pdo->query("SELECT id, name FROM departments WHERE status = 'active' ORDER BY name ASC");
$departments = $departmentsStmt->fetchAll(PDO::FETCH_ASSOC);

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        requireValidCsrf();

        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $academicYear = trim((string) ($_POST['academic_year'] ?? ''));
        $departmentId = trim((string) ($_POST['department_id'] ?? ''));
        $placementStatus = trim((string) ($_POST['placement_status'] ?? 'pending'));

        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a full name and valid email.');
        }
        // Update user info
        $updateUser = $pdo->prepare('UPDATE users SET full_name = :full_name, email = :email WHERE id = :id AND role = "student"');
        $updateUser->execute([':full_name' => $fullName, ':email' => $email, ':id' => $studentUserId]);

        // Update student profile
        $updateStudent = $pdo->prepare('UPDATE students SET phone = :phone, academic_year = :academic_year WHERE user_id = :id');
        $updateStudent->execute([':phone' => $phone, ':academic_year' => $academicYear, ':id' => $studentUserId]);

        // Handle placement assignment
        if (!empty($departmentId)) {
            // Check if placement record exists
            $checkPlacement = $pdo->prepare('SELECT id FROM placements WHERE student_id = :student_id');
            $checkPlacement->execute([':student_id' => $studentUserId]);
            $placement = $checkPlacement->fetch();

            if ($placement) {
                // Update existing placement
                $updatePlacement = $pdo->prepare(
                    'UPDATE placements SET department_id = :dept_id, status = :status, assigned_at = NOW() WHERE student_id = :student_id'
                );
                $updatePlacement->execute([
                    ':dept_id' => $departmentId,
                    ':status' => $placementStatus,
                    ':student_id' => $studentUserId
                ]);
            } else {
                // Create new placement record
                $insertPlacement = $pdo->prepare(
                    'INSERT INTO placements (student_id, department_id, status, assigned_at, created_at) 
                     VALUES (:student_id, :dept_id, :status, NOW(), NOW())'
                );
                $insertPlacement->execute([
                    ':student_id' => $studentUserId,
                    ':dept_id' => $departmentId,
                    ':status' => $placementStatus
                ]);
            }
        }

        auditLog($pdo, 'student_updated', 'student', $studentUserId, 'Student profile and placement updated.');
        header('Location: students.php?message=' . rawurlencode('Student updated successfully.'));
        exit;
    } catch (Throwable $exception) {
        error_log('Student edit error: ' . $exception->getMessage());
        $errors[] = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Unable to update student.';
        $student = array_merge($student, $_POST);
    }
}
$pageTitle = 'Edit Student';
$activePage = 'Manage Students';
require __DIR__ . '/../includes/header.php';
?>
<section class="page-actions">
    <div>
        <p class="eyebrow">Student records</p>
        <h2>Edit Student</h2>
    </div><a class="button subtle" href="students.php">Back to students</a>
</section>

<?php if ($errors): ?>
    <div class="alert error"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>

<section class="panel form-panel">
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="user_id" value="<?= $studentUserId ?>">

        <label>Student account ID
            <input value="<?= $studentUserId ?>" disabled>
        </label>

        <label>Full name
            <input name="full_name" maxlength="150" required value="<?= e($student['full_name']) ?>">
        </label>

        <label>Email
            <input name="email" type="email" maxlength="150" required value="<?= e($student['email']) ?>">
        </label>

        <label>Phone
            <input name="phone" maxlength="50" value="<?= e($student['phone'] ?? '') ?>">
        </label>

        <label>Academic year
            <input name="academic_year" maxlength="50" value="<?= e($student['academic_year'] ?? '') ?>">
        </label>

        <label>Assigned Department
            <select name="department_id">
                <option value="">-- Select Department --</option>
                <?php foreach ($departments as $dept): ?>
                    <option value="<?= $dept['id'] ?>" <?= ($student['department_id'] == $dept['id']) ? 'selected' : '' ?>>
                        <?= e($dept['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label>Placement Status
            <select name="placement_status">
                <option value="pending" <?= ($student['placement_status'] === 'pending') ? 'selected' : '' ?>>Pending
                </option>
                <option value="approved" <?= ($student['placement_status'] === 'approved') ? 'selected' : '' ?>>Approved
                </option>
                <option value="assigned" <?= ($student['placement_status'] === 'assigned') ? 'selected' : '' ?>>Assigned
                </option>
                <option value="rejected" <?= ($student['placement_status'] === 'rejected') ? 'selected' : '' ?>>Rejected
                </option>
            </select>
        </label>

        <button class="button primary" type="submit">Save changes</button>
    </form>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>