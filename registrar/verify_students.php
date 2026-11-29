<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

ensureRole('registrar_officer');
$user = getCurrentUser();

$pdo = getPDO();

// CSRF Token Setup for Security
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Flash messages - check session first, then GET
$message = '';
$messageType = 'success';

// Check for session flash message (from previous redirect)
if (!empty($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    $messageType = $_SESSION['flash_type'] ?? 'success';
    unset($_SESSION['flash_message']);
    unset($_SESSION['flash_type']);
}
// Fallback to GET parameters if no session message
elseif (!empty($_GET['message'])) {
    $message = trim((string) $_GET['message']);
    $messageType = trim((string) ($_GET['type'] ?? 'success'));
}

// Handle Verification & Rejection Actions via POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    if (empty($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        $_SESSION['flash_message'] = 'Invalid security token. Please refresh and try again.';
        $_SESSION['flash_type'] = 'error';
        header('Location: verify_students.php');
        exit;
    }

    $action = $_POST['action'] ?? '';
    $studentId = trim((string) ($_POST['student_id'] ?? ''));

    try {
        if ($action === 'verify' && $studentId !== '') {
            // BEGIN TRANSACTION
            $pdo->beginTransaction();

            // Only update if student is still in 'pending' status (prevent duplicate verification)
            $checkStmt = $pdo->prepare(
                'SELECT user_id FROM students WHERE student_id = :student_id AND eligibility_status = :current_status'
            );
            $checkStmt->execute([
                ':student_id' => $studentId,
                ':current_status' => 'pending',
            ]);

            $studentRecord = $checkStmt->fetch(PDO::FETCH_ASSOC);
            if (!$studentRecord) {
                $pdo->rollBack();
                $_SESSION['flash_message'] = "Student ID {$studentId} is no longer in pending status or does not exist.";
                $_SESSION['flash_type'] = 'warning';
                header('Location: verify_students.php');
                exit;
            }

            // Update student eligibility status to 'eligible'
            $updateStmt = $pdo->prepare(
                'UPDATE students SET eligibility_status = :status WHERE student_id = :student_id'
            );
            $updateStmt->execute([
                ':status' => 'eligible',
                ':student_id' => $studentId,
            ]);

            // Record audit log
            auditLog(
                $pdo,
                'student_verified',
                'student',
                (int) $studentRecord['user_id'],
                "Student ID {$studentId} verified by registrar."
            );

            // COMMIT TRANSACTION
            $pdo->commit();

            $_SESSION['flash_message'] = "Student ID {$studentId} has been successfully verified!";
            $_SESSION['flash_type'] = 'success';
            header('Location: verify_students.php');
            exit;

        } elseif ($action === 'reject' && $studentId !== '') {
            // BEGIN TRANSACTION
            $pdo->beginTransaction();

            // Only update if student is still in 'pending' status (prevent duplicate rejection)
            $checkStmt = $pdo->prepare(
                'SELECT user_id FROM students WHERE student_id = :student_id AND eligibility_status = :current_status'
            );
            $checkStmt->execute([
                ':student_id' => $studentId,
                ':current_status' => 'pending',
            ]);

            $studentRecord = $checkStmt->fetch(PDO::FETCH_ASSOC);
            if (!$studentRecord) {
                $pdo->rollBack();
                $_SESSION['flash_message'] = "Student ID {$studentId} is no longer in pending status or does not exist.";
                $_SESSION['flash_type'] = 'warning';
                header('Location: verify_students.php');
                exit;
            }

            // Update student eligibility status to 'not_eligible'
            $updateStmt = $pdo->prepare(
                'UPDATE students SET eligibility_status = :status WHERE student_id = :student_id'
            );
            $updateStmt->execute([
                ':status' => 'not_eligible',
                ':student_id' => $studentId,
            ]);

            // Record audit log
            auditLog(
                $pdo,
                'student_rejected',
                'student',
                (int) $studentRecord['user_id'],
                "Student ID {$studentId} rejected by registrar."
            );

            // COMMIT TRANSACTION
            $pdo->commit();

            $_SESSION['flash_message'] = "Student ID {$studentId} has been marked as not eligible.";
            $_SESSION['flash_type'] = 'success';
            header('Location: verify_students.php');
            exit;

        } elseif ($action === 'verify_all') {
            // BEGIN TRANSACTION
            $pdo->beginTransaction();

            // Update all pending students to 'eligible' using prepared statement
            $updateStmt = $pdo->prepare(
                'UPDATE students SET eligibility_status = :status WHERE eligibility_status = :current_status'
            );
            $updateStmt->execute([
                ':status' => 'eligible',
                ':current_status' => 'pending',
            ]);
            $count = $updateStmt->rowCount();

            // Record audit log
            auditLog(
                $pdo,
                'bulk_students_verified',
                'student',
                null,
                "Verified all {$count} pending student records."
            );

            // COMMIT TRANSACTION
            $pdo->commit();

            $_SESSION['flash_message'] = "Successfully verified all {$count} pending student record(s)!";
            $_SESSION['flash_type'] = 'success';
            header('Location: verify_students.php');
            exit;
        } else {
            $_SESSION['flash_message'] = 'Invalid action or missing student ID.';
            $_SESSION['flash_type'] = 'error';
            header('Location: verify_students.php');
            exit;
        }

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Student Verification Error: ' . $e->getMessage());
        $_SESSION['flash_message'] = 'Database operation failed. Please try again.';
        $_SESSION['flash_type'] = 'error';
        header('Location: verify_students.php');
        exit;
    }
}

// Fetch Pending Students Queue
$pendingStudents = [];
try {
    $query = "SELECT s.user_id, s.student_id, u.full_name, COALESCE(s.email, u.email) AS email,
                     s.college, s.academic_year, s.eligibility_status
              FROM students s
              INNER JOIN users u ON u.id = s.user_id AND u.role = 'student'
              WHERE s.eligibility_status = 'pending'
              ORDER BY u.full_name ASC";
    $stmt = $pdo->query($query);
    if ($stmt) {
        $pendingStudents = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {
    error_log('Fetch Pending Students Error: ' . $e->getMessage());
    // Don't set error message - silently fail and show empty state
    $pendingStudents = [];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Verify Students | Registrar Dashboard | MAU SDSS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
        crossorigin="anonymous">
    <link rel="stylesheet" href="../assets/css/dashboard.css" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
</head>

<body class="registrar-dashboard-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <!-- Main Workspace -->
        <main class="main-area">
            <?php $pageTitle = 'Verify Student Records';
            $pageEyebrow = 'Registrar verification';
            include __DIR__ . '/includes/header.php'; ?>

            <section class="section-header d-flex justify-content-between align-items-center">
                <div>
                    <h2>Verification queue</h2>
                    <p>Review uploaded student records and mark them as verified.</p>
                </div>
                <?php if (!empty($pendingStudents)): ?>
                    <form method="post" onsubmit="return confirm('Are you sure you want to verify all pending records?');">
                        <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION['csrf_token']); ?>">
                        <input type="hidden" name="action" value="verify_all">
                        <button type="submit" class="btn btn-success">
                            <i class="fa-solid fa-check-double me-1"></i> Verify All Pending
                        </button>
                    </form>
                <?php endif; ?>
            </section>

            <!-- Alerts -->
            <?php if (!empty($message)): ?>
                <div class="alert alert-<?php echo $messageType === 'error' ? 'danger' : ($messageType === 'warning' ? 'warning' : 'success'); ?> alert-dismissible fade show ms-4 me-4"
                    role="alert">
                    <i
                        class="fa-solid fa-<?php echo $messageType === 'error' ? 'triangle-exclamation' : ($messageType === 'warning' ? 'exclamation-circle' : 'circle-check'); ?> me-2"></i><?php echo e($message); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <!-- Verification Table Card -->
            <div class="card table-card ms-4 me-4">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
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
                            <?php if (empty($pendingStudents)): ?>
                                <tr>
                                    <td colspan="7" class="text-center py-5 text-muted">
                                        <i class="fa-solid fa-circle-check fs-2 d-block mb-3 text-success"></i>
                                        No pending student records to verify!
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($pendingStudents as $student): ?>
                                    <tr>
                                        <td><strong><?php echo e($student['student_id']); ?></strong></td>
                                        <td><?php echo e($student['full_name']); ?></td>
                                        <td><?php echo e($student['email'] ?? 'N/A'); ?></td>
                                        <td><?php echo e($student['college'] ?? 'N/A'); ?></td>
                                        <td><?php echo e($student['academic_year'] ?? 'N/A'); ?></td>
                                        <td><span class="badge bg-warning text-dark">Pending</span></td>
                                        <td class="text-end">
                                            <form method="post" class="d-inline-block"
                                                onsubmit="return confirm('Are you sure you want to verify this student?');">
                                                <input type="hidden" name="csrf_token"
                                                    value="<?php echo e($_SESSION['csrf_token']); ?>">
                                                <input type="hidden" name="student_id"
                                                    value="<?php echo e($student['student_id']); ?>">
                                                <input type="hidden" name="action" value="verify">
                                                <button type="submit" class="btn btn-sm btn-outline-success me-1">
                                                    <i class="fa-solid fa-check"></i> Verify
                                                </button>
                                            </form>
                                            <form method="post" class="d-inline-block"
                                                onsubmit="return confirm('Are you sure you want to reject this record?');">
                                                <input type="hidden" name="csrf_token"
                                                    value="<?php echo e($_SESSION['csrf_token']); ?>">
                                                <input type="hidden" name="student_id"
                                                    value="<?php echo e($student['student_id']); ?>">
                                                <input type="hidden" name="action" value="reject">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                                    <i class="fa-solid fa-xmark"></i> Reject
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/dashboard.js"></script>
</body>

</html>