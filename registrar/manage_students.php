<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

ensureRole('registrar_officer');
$user = getCurrentUser();

$pdo = getPDO();
$message = '';
$error = '';

// CSRF Protection
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// 1. Handle single and bulk delete actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['delete', 'delete_selected'], true)) {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        $error = 'Invalid security token. Please try again.';
    } else {
        $action = (string) $_POST['action'];
        $submittedIds = $action === 'delete_selected'
            ? ($_POST['user_ids'] ?? [])
            : [$_POST['user_id'] ?? null];
        if (!is_array($submittedIds)) {
            $error = 'Select one or more valid student accounts.';
        } else {
            $userIds = [];
            foreach ($submittedIds as $submittedId) {
                $validId = filter_var($submittedId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($validId === false) {
                    $error = 'Select one or more valid student accounts.';
                    break;
                }
                $userIds[] = (int) $validId;
            }
            $userIds = array_values(array_unique($userIds));
            if (!$userIds && $error === '') {
                $error = 'Select at least one student to delete.';
            }
        }

        if ($error === '') {
            try {
                $placeholders = implode(', ', array_fill(0, count($userIds), '?'));
                $pdo->beginTransaction();

                $studentStmt = $pdo->prepare(
                    "SELECT u.id, u.full_name, s.student_id
                     FROM users u
                     INNER JOIN students s ON s.user_id = u.id
                     WHERE u.id IN ($placeholders) AND u.role = 'student'"
                );
                $studentStmt->execute($userIds);
                $studentsToDelete = $studentStmt->fetchAll(PDO::FETCH_ASSOC);
                if (count($studentsToDelete) !== count($userIds)) {
                    throw new RuntimeException('One or more selected student accounts could not be found.');
                }

                $runResultsStmt = $pdo->prepare("DELETE FROM placement_run_results WHERE student_id IN ($placeholders)");
                $runResultsStmt->execute($userIds);

                $deleteUserStmt = $pdo->prepare("DELETE FROM users WHERE id IN ($placeholders) AND role = 'student'");
                $deleteUserStmt->execute($userIds);
                if ($deleteUserStmt->rowCount() !== count($userIds)) {
                    throw new RuntimeException('One or more selected student accounts could not be deleted.');
                }

                auditLog(
                    $pdo,
                    count($userIds) === 1 ? 'student_deleted' : 'students_bulk_deleted',
                    'student',
                    null,
                    count($userIds) . ' student account(s) and their related records were permanently deleted.'
                );
                $pdo->commit();
                $message = count($userIds) . ' student account(s) and related records deleted successfully.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Delete Error: ' . $e->getMessage());
                $error = 'Failed to delete the selected student account(s) and related records.';
            }
        }
    }
}

// 2. Handle Search & Filter Parameters
$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));

// 3. Build Dynamic Query
$query = "SELECT s.user_id, s.student_id, u.full_name, s.email, s.college, s.academic_year, s.eligibility_status 
          FROM students s
          LEFT JOIN users u ON u.id = s.user_id 
          WHERE 1=1";
$params = [];

if ($search !== '') {
    $query .= " AND (s.student_id LIKE :search OR u.full_name LIKE :search OR s.email LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

if ($statusFilter !== '') {
    $query .= " AND s.eligibility_status = :status";
    $params[':status'] = $statusFilter;
}

$students = [];
try {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Fetch Error: ' . $e->getMessage());
    // Silently fail - don't show error alert
    $students = [];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Manage Students | Registrar Dashboard | MAU SDSS</title>
    <link href="../assets/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/dashboard.css" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
</head>

<body class="registrar-dashboard-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <!-- Main Workspace -->
        <main class="main-area">
            <?php $pageTitle = 'Manage Students';
            $pageEyebrow = 'Registrar management';
            include __DIR__ . '/includes/header.php'; ?>

            <section class="section-header">
                <h2>Student records</h2>
                <p>Manage student profiles, enrollment status, and data quality checks.</p>
            </section>

            <!-- Alerts -->
            <?php if (!empty($message)): ?>
                <div class="alert alert-success alert-dismissible fade show ms-4 me-4" role="alert">
                    <i
                        class="fa-solid fa-circle-check me-2"></i><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show ms-4 me-4" role="alert">
                    <i
                        class="fa-solid fa-triangle-exclamation me-2"></i><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Search & Filter Controls -->
            <div class="card ms-4 me-4 mb-3 p-3 border-0 shadow-sm">
                <form method="get" class="row g-2 align-items-center">
                    <div class="col-md-5">
                        <div class="input-group">
                            <span class="input-group-text bg-white"><i
                                    class="fa-solid fa-magnifying-glass text-muted"></i></span>
                            <input type="text" name="search" class="form-control"
                                placeholder="Search by ID, Name, or Email..."
                                value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <select name="status" class="form-select">
                            <option value="">All Verification Statuses</option>
                            <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending
                            </option>
                            <option value="eligible" <?php echo $statusFilter === 'eligible' ? 'selected' : ''; ?>>
                                Eligible</option>
                            <option value="not_eligible" <?php echo $statusFilter === 'not_eligible' ? 'selected' : ''; ?>>Not Eligible</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex gap-2">
                        <button type="submit" class="btn btn-primary w-100"><i class="fa-solid fa-filter me-1"></i>
                            Filter</button>
                        <a href="manage_students.php" class="btn btn-outline-secondary"><i
                                class="fa-solid fa-rotate-left"></i></a>
                    </div>
                </form>
            </div>

            <!-- Student Management Table -->
            <div class="card table-card ms-4 me-4">
                <form id="bulk-delete-form" method="post" class="d-flex align-items-center gap-3 p-3">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="delete_selected">
                    <button id="bulk-delete-button" type="submit" class="btn btn-danger" disabled>
                        <i class="fa-solid fa-trash-can me-1"></i>Delete selected
                    </button>
                    <span id="selected-student-count" class="text-muted">Select students to delete</span>
                </form>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th><input id="select-all-students" type="checkbox" aria-label="Select all students">
                                </th>
                                <th>Student ID</th>
                                <th>Full Name</th>
                                <th>Email</th>
                                <th>College</th>
                                <th>Academic Year</th>
                                <th>Status</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($students)): ?>
                                <tr>
                                    <td colspan="8" class="text-center py-5 text-muted">
                                        <i class="fa-solid fa-user-slash fs-2 d-block mb-2"></i>
                                        No student records found matching your criteria.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($students as $student): ?>
                                    <tr>
                                        <td>
                                            <input class="student-select" type="checkbox" name="user_ids[]"
                                                value="<?= (int) $student['user_id'] ?>" form="bulk-delete-form"
                                                aria-label="Select student <?= e($student['student_id']) ?>">
                                        </td>
                                        <td><strong><?php echo htmlspecialchars($student['student_id'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                        </td>
                                        <td><?php echo htmlspecialchars($student['full_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars($student['email'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($student['college'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($student['academic_year'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?>
                                        </td>
                                        <td>
                                            <?php if ($student['eligibility_status'] === 'eligible'): ?>
                                                <span class="badge bg-success">Eligible</span>
                                            <?php elseif ($student['eligibility_status'] === 'not_eligible'): ?>
                                                <span class="badge bg-danger">Not Eligible</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark">Pending</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <form method="post" class="d-inline-block"
                                                onsubmit="return confirm('Permanently delete this student account and all related choices, placement, academic results, appeals, and notifications? This cannot be undone.');">
                                                <input type="hidden" name="csrf_token"
                                                    value="<?php echo $_SESSION['csrf_token']; ?>">
                                                <input type="hidden" name="user_id"
                                                    value="<?php echo (int) $student['user_id']; ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    title="Delete Student">
                                                    <i class="fa-solid fa-trash-can"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>

    <script src="../assets/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/dashboard.js"></script>
    <script>
        const selectAllStudents = document.getElementById('select-all-students');
        const studentCheckboxes = Array.from(document.querySelectorAll('.student-select'));
        const bulkDeleteForm = document.getElementById('bulk-delete-form');
        const bulkDeleteButton = document.getElementById('bulk-delete-button');
        const selectedStudentCount = document.getElementById('selected-student-count');

        function updateStudentSelection() {
            const selectedCount = studentCheckboxes.filter((checkbox) => checkbox.checked).length;
            bulkDeleteButton.disabled = selectedCount === 0;
            selectedStudentCount.textContent = selectedCount === 0
                ? 'Select students to delete'
                : `${selectedCount} student(s) selected`;
            selectAllStudents.checked = studentCheckboxes.length > 0 && selectedCount === studentCheckboxes.length;
            selectAllStudents.indeterminate = selectedCount > 0 && selectedCount < studentCheckboxes.length;
        }

        selectAllStudents.addEventListener('change', () => {
            studentCheckboxes.forEach((checkbox) => {
                checkbox.checked = selectAllStudents.checked;
            });
            updateStudentSelection();
        });

        studentCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', updateStudentSelection));
        bulkDeleteForm.addEventListener('submit', (event) => {
            const selectedCount = studentCheckboxes.filter((checkbox) => checkbox.checked).length;
            if (selectedCount === 0 || !confirm(`Permanently delete ${selectedCount} selected student account(s) and all related records? This cannot be undone.`)) {
                event.preventDefault();
            }
        });
    </script>
</body>

</html>