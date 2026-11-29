<?php

declare(strict_types=1);

session_start();

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/username-validation.php';

requireAdmin();

function normalizeDisplayName(?string $value): string
{
    $name = trim((string) ($value ?? ''));
    if ($name === '') {
        return '';
    }

    return ucwords(strtolower($name));
}

$pdo = getPDO();

// Ensure audit_logs table exists and includes all required columns
try {
    $pdo->query(<<<'SQL'
CREATE TABLE IF NOT EXISTS audit_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT,
  action VARCHAR(100) NOT NULL,
  target_type VARCHAR(50) NOT NULL,
  target_id INT,
  description TEXT,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL
    );
    $pdo->exec('ALTER TABLE audit_logs ADD COLUMN IF NOT EXISTS ip_address VARCHAR(45) NULL AFTER description');
    $pdo->exec('ALTER TABLE audit_logs ADD COLUMN IF NOT EXISTS user_agent VARCHAR(500) NULL AFTER ip_address');
} catch (PDOException $e) {
    error_log('Audit log schema error: ' . $e->getMessage());
}

// Flash messages from query string
$successMessage = trim((string) ($_GET['success'] ?? ''));
$errorMessage = trim((string) ($_GET['error'] ?? ''));

// HANDLE POST REQUESTS FOR USERS CRUD
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if (!verifyCsrfToken()) {
            throw new InvalidArgumentException('Invalid request. Please refresh the page and try again.');
        }

        switch ($action) {
            case 'add_user':
                handleAddUser($pdo);
                break;

            case 'update_user':
                handleUpdateUser($pdo);
                break;

            case 'delete_user':
                handleDeleteUser($pdo);
                break;

            case 'toggle_user_status':
                handleToggleUserStatus($pdo);
                break;

            case 'reset_user_password':
                handleResetUserPassword($pdo);
                break;

            default:
                throw new InvalidArgumentException('Invalid action.');
        }
    } catch (InvalidArgumentException $e) {
        header('Location: users.php?error=' . urlencode($e->getMessage()));
        exit;
    } catch (PDOException $e) {
        error_log('User DB error: ' . $e->getMessage());
        header('Location: users.php?error=' . urlencode('Database operation failed. Please try again.'));
        exit;
    } catch (Throwable $e) {
        error_log('User error: ' . $e->getMessage());
        header('Location: users.php?error=' . urlencode('An unexpected error occurred.'));
        exit;
    }
}

// HELPER FUNCTIONS

function validateUserPayload(
    string $fullName,
    string $username,
    string $email,
    string $role,
    string $accountStatus,
    ?string $password = null,
    ?string $passwordConfirm = null,
    ?int $existingUserId = null
): array {
    $name = trim($fullName);
    $user = strtolower(trim($username));
    $mail = strtolower(trim($email));
    $normalizedRole = strtolower(trim($role));
    $status = strtoupper(trim($accountStatus));

    if ($name === '' || mb_strlen($name) < 3 || mb_strlen($name) > 150) {
        throw new InvalidArgumentException('Full name must be between 3 and 150 characters.');
    }

    if (!isValidUsername($user)) {
        throw new InvalidArgumentException('Username must be 3-50 characters, include at least one letter and one number, and may use @, period, underscore, or hyphen.');
    }

    if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Email must be a valid email address.');
    }

    if (!in_array($normalizedRole, ['student', 'admin', 'department_head', 'college_dean', 'registrar_officer'], true)) {
        throw new InvalidArgumentException('Invalid role selected.');
    }

    if (!in_array($status, ['ACTIVE', 'INACTIVE', 'SUSPENDED'], true)) {
        throw new InvalidArgumentException('Invalid account status.');
    }

    if ($password !== null && $password !== '') {
        if (mb_strlen($password) < 8) {
            throw new InvalidArgumentException('Password must be at least 8 characters.');
        }
        if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            throw new InvalidArgumentException('Password must include uppercase, lowercase, and a number.');
        }
        if ($passwordConfirm !== null && $passwordConfirm !== '' && $password !== $passwordConfirm) {
            throw new InvalidArgumentException('Passwords do not match.');
        }
    }

    return [
        'full_name' => normalizeDisplayName($name),
        'username' => $user,
        'email' => $mail,
        'role' => $normalizedRole,
        'status' => $status,
        'password' => $password,
    ];
}

function handleAddUser(PDO $pdo): void
{
    $phone = trim((string) ($_POST['phone'] ?? ''));
    if (mb_strlen($phone) > 50) {
        throw new InvalidArgumentException('Phone number must be 50 characters or fewer.');
    }
    $validated = validateUserPayload(
        (string) ($_POST['full_name'] ?? ''),
        (string) ($_POST['username'] ?? ''),
        (string) ($_POST['email'] ?? ''),
        (string) ($_POST['role'] ?? 'student'),
        (string) ($_POST['account_status'] ?? 'ACTIVE'),
        (string) ($_POST['password'] ?? ''),
        (string) ($_POST['password_confirm'] ?? '')
    );

    if (($validated['password'] ?? '') === '') {
        throw new InvalidArgumentException('Password is required.');
    }

    // Check for duplicate username
    $dupUserCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(:username)');
    $dupUserCheck->execute([':username' => $validated['username']]);
    if ((int) $dupUserCheck->fetchColumn() > 0) {
        throw new InvalidArgumentException('Username already exists.');
    }

    // Check for duplicate email
    $dupEmailCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(:email)');
    $dupEmailCheck->execute([':email' => $validated['email']]);
    if ((int) $dupEmailCheck->fetchColumn() > 0) {
        throw new InvalidArgumentException('Email already exists.');
    }

    try {
        $pdo->beginTransaction();

        // Insert user
        $stmt = $pdo->prepare(
            'INSERT INTO users (full_name, username, email, phone, password, role, status) 
             VALUES (:full_name, :username, :email, :phone, :password, :role, :status)'
        );
        $stmt->execute([
            ':full_name' => $validated['full_name'],
            ':username' => $validated['username'],
            ':email' => $validated['email'],
            ':phone' => $phone !== '' ? $phone : null,
            ':password' => password_hash($validated['password'], PASSWORD_DEFAULT),
            ':role' => $validated['role'],
            ':status' => $validated['status'],
        ]);

        $userId = (int) $pdo->lastInsertId();

        createNotification(
            $pdo,
            $userId,
            'Welcome to MAU SDSS',
            "Your account has been created successfully as {$validated['role']}. Please sign in and complete your setup.",
            'unread',
            'info',
            '/mau_sdss/' . ($validated['role'] === 'student' ? 'student/dashboard.php' : 'login.php')
        );

        // Role-specific backend data handling
        if ($validated['role'] === 'department_head') {
            $departmentId = isset($_POST['department_id']) ? validId($_POST['department_id']) : null;
            if ($departmentId === null) {
                throw new InvalidArgumentException('Department is required for department head accounts.');
            }

            $deptStmt = $pdo->prepare(
                'INSERT INTO department_heads (user_id, department_id)
                 VALUES (:user_id, :department_id)
                 ON DUPLICATE KEY UPDATE department_id = VALUES(department_id)'
            );
            $deptStmt->execute([':user_id' => $userId, ':department_id' => $departmentId]);
        }

        if ($validated['role'] === 'college_dean') {
            $collegeName = trim((string) ($_POST['college_id'] ?? ''));
            if ($collegeName === '') {
                throw new InvalidArgumentException('Please select a college before saving this college dean account.');
            }

            $collegeUpdate = $pdo->prepare(
                'UPDATE colleges SET dean_name = :dean_name, dean_email = :dean_email WHERE college_name = :college_name LIMIT 1'
            );
            $collegeUpdate->execute([
                ':dean_name' => $validated['full_name'],
                ':dean_email' => $validated['email'],
                ':college_name' => $collegeName,
            ]);
        }

        // If student role, also create student record
        if ($validated['role'] === 'student') {
            $studentUsernameUpdate = $pdo->prepare('UPDATE students SET username = :username WHERE user_id = :user_id');
            $studentUsernameUpdate->execute([':username' => $validated['username'], ':user_id' => $userId]);
            $studentId = trim((string) ($_POST['student_id'] ?? ''));
            $gender = strtolower(trim((string) ($_POST['gender'] ?? 'other')));
            $collegeId = filter_input(INPUT_POST, 'college_id', FILTER_VALIDATE_INT);
            $departmentId = filter_input(INPUT_POST, 'department_id', FILTER_VALIDATE_INT);
            $academicYear = trim((string) ($_POST['academic_year'] ?? '1st Year')) ?: '1st Year';
            $eligibilityStatus = strtolower(trim((string) ($_POST['eligibility_status'] ?? 'pending')));

            if ($studentId === '') {
                throw new InvalidArgumentException('Student ID is required for student accounts.');
            }

            if ($collegeId === false || $collegeId <= 0) {
                throw new InvalidArgumentException('Please select a valid college for the student.');
            }

            if ($departmentId === false || $departmentId <= 0) {
                throw new InvalidArgumentException('Please select a valid department for the student.');
            }

            $departmentCheck = $pdo->prepare(
                'SELECT id FROM departments WHERE id = :department_id AND college_id = :college_id LIMIT 1'
            );
            $departmentCheck->execute([
                ':department_id' => $departmentId,
                ':college_id' => $collegeId,
            ]);
            if (!$departmentCheck->fetch()) {
                throw new InvalidArgumentException('The selected department does not belong to the selected college.');
            }

            $collegeNameStmt = $pdo->prepare('SELECT college_name FROM colleges WHERE college_id = :college_id LIMIT 1');
            $collegeNameStmt->execute([':college_id' => $collegeId]);
            $collegeName = $collegeNameStmt->fetchColumn();
            if ($collegeName === false) {
                throw new InvalidArgumentException('The selected college could not be found.');
            }

            // Check duplicate student ID
            $dupStudentCheck = $pdo->prepare('SELECT COUNT(*) FROM students WHERE student_id = :student_id');
            $dupStudentCheck->execute([':student_id' => $studentId]);
            if ((int) $dupStudentCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException('Student ID already exists.');
            }

            if (!in_array($gender, ['male', 'female', 'other'], true)) {
                throw new InvalidArgumentException('Invalid gender selected.');
            }

            if (!in_array($eligibilityStatus, ['pending', 'eligible', 'not_eligible'], true)) {
                throw new InvalidArgumentException('Invalid eligibility status.');
            }

            $studentStmt = $pdo->prepare(
                'INSERT INTO students (user_id, student_id, email, gender, college, academic_year, eligibility_status) 
                 VALUES (:user_id, :student_id, :email, :gender, :college, :academic_year, :eligibility_status)'
            );
            $studentStmt->execute([
                ':user_id' => $userId,
                ':student_id' => $studentId,
                ':email' => $validated['email'],
                ':gender' => $gender,
                ':college' => $collegeName,
                ':academic_year' => $academicYear !== '' ? $academicYear : null,
                ':eligibility_status' => $eligibilityStatus,
            ]);
        }

        $pdo->commit();
        auditLog($pdo, 'user_created', 'user', $userId, "User '{$validated['full_name']}' created as {$validated['role']}.");
        header('Location: users.php?success=' . urlencode('User created successfully.'));
        exit;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function handleUpdateUser(PDO $pdo): void
{
    $userId = validId($_POST['user_id'] ?? null);
    $phone = trim((string) ($_POST['phone'] ?? ''));
    if (mb_strlen($phone) > 50) {
        throw new InvalidArgumentException('Phone number must be 50 characters or fewer.');
    }

    $newPassword = (string) ($_POST['new_password'] ?? '');
    $newPasswordConfirm = (string) ($_POST['new_password_confirm'] ?? '');

    if ($newPassword !== '' || $newPasswordConfirm !== '') {
        if ($newPassword === '' || $newPasswordConfirm === '') {
            throw new InvalidArgumentException('New password and confirm new password are both required when changing the password.');
        }

        if ($newPassword !== $newPasswordConfirm) {
            throw new InvalidArgumentException('New password and confirm new password do not match.');
        }

        if (mb_strlen($newPassword) < 8 || !preg_match('/[A-Z]/', $newPassword) || !preg_match('/[a-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
            throw new InvalidArgumentException('New password must be at least 8 characters and include uppercase, lowercase, and a number.');
        }
    }

    $validated = validateUserPayload(
        (string) ($_POST['full_name'] ?? ''),
        (string) ($_POST['username'] ?? ''),
        (string) ($_POST['email'] ?? ''),
        (string) ($_POST['role'] ?? 'student'),
        (string) ($_POST['account_status'] ?? 'ACTIVE'),
        null,
        null,
        $userId
    );

    // Verify user exists
    $userCheck = $pdo->prepare('SELECT id, role FROM users WHERE id = :id');
    $userCheck->execute([':id' => $userId]);
    $existingUser = $userCheck->fetch();
    if (!$existingUser) {
        throw new InvalidArgumentException('User not found.');
    }

    $oldRole = $existingUser['role'];
    $oldUsernameStmt = $pdo->prepare('SELECT username FROM users WHERE id = :id LIMIT 1');
    $oldUsernameStmt->execute([':id' => $userId]);
    $oldUsername = (string) $oldUsernameStmt->fetchColumn();

    // Check for duplicate username (excluding current user)
    $dupUserCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(:username) AND id <> :id');
    $dupUserCheck->execute([':username' => $validated['username'], ':id' => $userId]);
    if ((int) $dupUserCheck->fetchColumn() > 0) {
        throw new InvalidArgumentException('Username already exists.');
    }

    // Check for duplicate email (excluding current user)
    $dupEmailCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(:email) AND id <> :id');
    $dupEmailCheck->execute([':email' => $validated['email'], ':id' => $userId]);
    if ((int) $dupEmailCheck->fetchColumn() > 0) {
        throw new InvalidArgumentException('Email already exists.');
    }

    try {
        $pdo->beginTransaction();

        $updateSql = 'UPDATE users SET full_name = :full_name, username = :username, email = :email, phone = :phone, role = :role, status = :status';
        $updateParams = [
            ':full_name' => $validated['full_name'],
            ':username' => $validated['username'],
            ':email' => $validated['email'],
            ':phone' => $phone !== '' ? $phone : null,
            ':role' => $validated['role'],
            ':status' => $validated['status'],
        ];

        if ($newPassword !== '') {
            $updateSql .= ', password = :password';
            $updateParams[':password'] = password_hash($newPassword, PASSWORD_DEFAULT);
        }

        $updateSql .= ' WHERE id = :id';
        $updateParams[':id'] = $userId;

        $updateStmt = $pdo->prepare($updateSql);
        $updateStmt->execute($updateParams);

        if ($validated['role'] === 'department_head') {
            $departmentId = isset($_POST['department_id']) ? validId($_POST['department_id']) : null;
            if ($departmentId === null) {
                throw new InvalidArgumentException('Department is required for department head accounts.');
            }

            $deptUpsert = $pdo->prepare(
                'INSERT INTO department_heads (user_id, department_id)
                 VALUES (:user_id, :department_id)
                 ON DUPLICATE KEY UPDATE department_id = VALUES(department_id)'
            );
            $deptUpsert->execute([':user_id' => $userId, ':department_id' => $departmentId]);
        } elseif ($oldRole === 'department_head') {
            $pdo->prepare('DELETE FROM department_heads WHERE user_id = :user_id')->execute([':user_id' => $userId]);
        }

        if ($validated['role'] === 'college_dean') {
            $collegeName = trim((string) ($_POST['college_id'] ?? ''));
            if ($collegeName === '') {
                throw new InvalidArgumentException('Please select a college before saving this college dean account.');
            }

            $collegeUpdate = $pdo->prepare(
                'UPDATE colleges SET dean_name = :dean_name, dean_email = :dean_email WHERE college_name = :college_name LIMIT 1'
            );
            $collegeUpdate->execute([
                ':dean_name' => $validated['full_name'],
                ':dean_email' => $validated['email'],
                ':college_name' => $collegeName,
            ]);
        } elseif ($oldRole === 'college_dean') {
            $clearDean = $pdo->prepare('UPDATE colleges SET dean_name = NULL, dean_email = NULL WHERE dean_email = :email OR dean_name = :full_name');
            $clearDean->execute([':email' => $validated['email'], ':full_name' => $validated['full_name']]);
        }

        // If role changed to student, create student record if doesn't exist
        if ($validated['role'] === 'student' && $oldRole !== 'student') {
            $studentCheck = $pdo->prepare('SELECT user_id FROM students WHERE user_id = :user_id');
            $studentCheck->execute([':user_id' => $userId]);
            if (!$studentCheck->fetch()) {
                $studentId = trim((string) ($_POST['student_id'] ?? ''));
                if ($studentId === '') {
                    throw new InvalidArgumentException('Student ID is required when converting to student role.');
                }

                $dupStudentCheck = $pdo->prepare('SELECT COUNT(*) FROM students WHERE student_id = :student_id');
                $dupStudentCheck->execute([':student_id' => $studentId]);
                if ((int) $dupStudentCheck->fetchColumn() > 0) {
                    throw new InvalidArgumentException('Student ID already exists.');
                }

                $studentStmt = $pdo->prepare(
                    'INSERT INTO students (user_id, student_id, email) 
                     VALUES (:user_id, :student_id, :email)'
                );
                $studentStmt->execute([
                    ':user_id' => $userId,
                    ':student_id' => $studentId,
                    ':email' => $validated['email'],
                ]);
            }
        }

        // Update student-specific fields if role is student
        if ($validated['role'] === 'student') {
            $studentId = trim((string) ($_POST['student_id'] ?? ''));
            $gender = strtolower(trim((string) ($_POST['gender'] ?? 'other')));
            $college = trim((string) ($_POST['college'] ?? ''));
            $academicYear = trim((string) ($_POST['academic_year'] ?? '1st Year')) ?: '1st Year';
            $eligibilityStatus = strtolower(trim((string) ($_POST['eligibility_status'] ?? 'pending')));

            // Check if student record exists
            $studentCheck = $pdo->prepare('SELECT user_id FROM students WHERE user_id = :user_id');
            $studentCheck->execute([':user_id' => $userId]);
            $studentRec = $studentCheck->fetch();

            if ($studentRec) {
                // Update existing student record
                $studentUpdateStmt = $pdo->prepare(
                    'UPDATE students SET student_id = :student_id, email = :email, gender = :gender, college = :college, academic_year = :academic_year, eligibility_status = :eligibility_status WHERE user_id = :user_id'
                );
                $studentUpdateStmt->execute([
                    ':student_id' => $studentId !== '' ? $studentId : null,
                    ':email' => $validated['email'],
                    ':gender' => $gender,
                    ':college' => $college !== '' ? $college : null,
                    ':academic_year' => $academicYear !== '' ? $academicYear : null,
                    ':eligibility_status' => $eligibilityStatus,
                    ':user_id' => $userId,
                ]);
            }
        }

        $pdo->commit();
        auditLog($pdo, 'user_updated', 'user', $userId, "User '{$validated['full_name']}' updated.");
        if (strcasecmp($oldUsername, $validated['username']) !== 0) {
            auditLog($pdo, 'username_changed', 'user', $userId, "Username changed from '{$oldUsername}' to '{$validated['username']}'.");
        }
        header('Location: users.php?success=' . urlencode('User updated successfully.'));
        exit;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function handleDeleteUser(PDO $pdo): void
{
    $userId = validId($_POST['user_id'] ?? null);

    if ($userId === (int) ($_SESSION['user_id'] ?? 0)) {
        throw new InvalidArgumentException('You cannot delete your own account.');
    }

    $pdo->beginTransaction();
    try {
        $userCheck = $pdo->prepare('SELECT full_name, role FROM users WHERE id = :id FOR UPDATE');
        $userCheck->execute([':id' => $userId]);
        $user = $userCheck->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new InvalidArgumentException('User not found.');
        }

        foreach (['student_uploads', 'result_uploads'] as $uploadTable) {
            $uploadCheck = $pdo->prepare("SELECT COUNT(*) FROM {$uploadTable} WHERE uploaded_by = :user_id");
            $uploadCheck->execute([':user_id' => $userId]);
            if ((int) $uploadCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException('This account cannot be deleted because it owns uploaded files. Remove or reassign its upload records first.');
            }
        }

        if ($user['role'] === 'student') {
            $runResultsStmt = $pdo->prepare('DELETE FROM placement_run_results WHERE student_id = :user_id');
            $runResultsStmt->execute([':user_id' => $userId]);
        }

        $placementLogsExist = $pdo->query("SHOW TABLES LIKE 'placement_logs'")->fetchColumn() !== false;
        if ($placementLogsExist) {
            $pdo->prepare('DELETE FROM placement_logs WHERE user_id = :user_id')->execute([':user_id' => $userId]);
        }

        auditLog($pdo, 'user_deleted', 'user', $userId, "User '{$user['full_name']}' and related records permanently deleted.");

        $deleteStmt = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $deleteStmt->execute([':id' => $userId]);
        if ($deleteStmt->rowCount() !== 1) {
            throw new RuntimeException('User account could not be deleted.');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    header('Location: users.php?success=' . urlencode('User deleted successfully.'));
    exit;
}

function handleToggleUserStatus(PDO $pdo): void
{
    $userId = validId($_POST['user_id'] ?? null);
    if ($userId === (int) $_SESSION['user_id']) {
        throw new InvalidArgumentException('You cannot deactivate your own account.');
    }
    $stmt = $pdo->prepare('SELECT full_name, status FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        throw new InvalidArgumentException('User not found.');
    }
    $newStatus = strtoupper((string) $user['status']) === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';
    $update = $pdo->prepare('UPDATE users SET status = :status WHERE id = :id');
    $update->execute([':status' => $newStatus, ':id' => $userId]);
    auditLog($pdo, $newStatus === 'ACTIVE' ? 'user_activated' : 'user_deactivated', 'user', $userId, "User '{$user['full_name']}' status changed to {$newStatus}.");
    header('Location: users.php?success=' . urlencode('User status changed successfully.'));
    exit;
}

function handleResetUserPassword(PDO $pdo): void
{
    $userId = validId($_POST['user_id'] ?? null);
    $password = (string) ($_POST['new_password'] ?? '');
    $confirmation = (string) ($_POST['confirm_password'] ?? '');
    if ($password !== $confirmation) {
        throw new InvalidArgumentException('Passwords do not match.');
    }
    if (strlen($password) < 8 || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        throw new InvalidArgumentException('Password must be at least 8 characters and include uppercase, lowercase, and a number.');
    }
    $userStmt = $pdo->prepare('SELECT full_name FROM users WHERE id = :id LIMIT 1');
    $userStmt->execute([':id' => $userId]);
    $target = $userStmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        throw new InvalidArgumentException('User not found.');
    }
    $pdo->beginTransaction();
    try {
        $update = $pdo->prepare('UPDATE users SET password = :password WHERE id = :id');
        $update->execute([':password' => password_hash($password, PASSWORD_DEFAULT), ':id' => $userId]);
        $invalidate = $pdo->prepare('UPDATE password_resets SET used_at = COALESCE(used_at, NOW()) WHERE user_id = :user_id AND used_at IS NULL');
        $invalidate->execute([':user_id' => $userId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
    auditLog($pdo, 'admin_password_reset', 'user', $userId, "Administrator reset the password for '{$target['full_name']}'.");
    header('Location: users.php?success=' . urlencode('Password reset successfully.'));
    exit;
}

// RETRIEVE DATA FOR DISPLAY

$search = trim((string) ($_GET['search'] ?? ''));
$roleFilter = in_array($_GET['role'] ?? '', ['student', 'admin', 'department_head', 'college_dean', 'registrar_officer', 'placement_officer'], true) ? (string) $_GET['role'] : '';
$statusFilter = in_array($_GET['status'] ?? '', ['ACTIVE', 'INACTIVE', 'SUSPENDED'], true) ? (string) $_GET['status'] : '';
$page = max(1, (int) ($_GET['page'] ?? 1));
$limit = 10;
$offset = ($page - 1) * $limit;

// Build WHERE clause
$where = [];
$params = [];

if ($search !== '') {
    $searchTerm = '%' . $search . '%';
    $where[] = '(u.full_name LIKE :search_full_name OR u.username LIKE :search_username OR u.email LIKE :search_email OR u.phone LIKE :search_phone OR s.student_id LIKE :search_student_id)';
    $params[':search_full_name'] = $searchTerm;
    $params[':search_username'] = $searchTerm;
    $params[':search_email'] = $searchTerm;
    $params[':search_phone'] = $searchTerm;
    $params[':search_student_id'] = $searchTerm;
}

if ($roleFilter !== '') {
    $where[] = 'u.role = :role';
    $params[':role'] = $roleFilter;
}

if ($statusFilter !== '') {
    $where[] = 'u.status = :status';
    $params[':status'] = $statusFilter;
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

if (($_GET['export'] ?? '') === 'excel') {
    $exportStmt = $pdo->prepare(
        "SELECT u.id, u.full_name, u.username, u.email, u.phone, u.role, u.status, u.created_at,
                s.student_id
         FROM users u
         LEFT JOIN students s ON u.id = s.user_id
         {$whereClause}
         ORDER BY u.created_at DESC"
    );
    $exportStmt->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-sdss-users.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['ID', 'Student ID', 'Full Name', 'Username', 'Email', 'Phone', 'Role', 'Status', 'Created']);
    while ($account = $exportStmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, [
            $account['id'],
            $account['student_id'] ?: 'N/A',
            normalizeDisplayName($account['full_name'] ?? ''),
            $account['username'],
            $account['email'],
            $account['phone'] ?: 'Not provided',
            str_replace('_', ' ', ucfirst((string) $account['role'])),
            ucfirst((string) $account['status']),
            $account['created_at'],
        ]);
    }
    fclose($output);
    exit;
}

// Get total count for pagination
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u LEFT JOIN students s ON u.id = s.user_id {$whereClause}");
$countStmt->execute($params);
$totalUsers = (int) $countStmt->fetchColumn();
$totalPages = ceil($totalUsers / $limit);

// Get users data with pagination
$stmt = $pdo->prepare(
    "SELECT 
        u.id,
        u.full_name,
        u.username,
        u.email,
        u.phone,
        u.role,
        u.status,
        u.created_at,
        u.updated_at,
        u.last_login,
        s.student_id,
        s.gender,
        s.college,
        s.academic_year,
        s.eligibility_status
     FROM users u
     LEFT JOIN students s ON u.id = s.user_id
     {$whereClause}
     ORDER BY u.created_at DESC
     LIMIT :limit OFFSET :offset"
);
$limitParam = (int) $limit;
$offsetParam = (int) $offset;
$stmt->execute(array_merge($params, [':limit' => $limitParam, ':offset' => $offsetParam]));
$users = $stmt->fetchAll();

// Get KPI statistics
$totalUsersCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$activeUsersCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'ACTIVE'")->fetchColumn();
$studentAccountsCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn();
$inactiveUsersCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status IN ('INACTIVE', 'SUSPENDED')")->fetchColumn();
$administratorCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();

// Get available colleges for student and dean forms
$collegeOptions = $pdo->query('SELECT college_id, college_name FROM colleges ORDER BY college_name ASC')->fetchAll(PDO::FETCH_ASSOC);
$colleges = array_column($collegeOptions, 'college_name');

$departmentsStmt = $pdo->query('SELECT d.id, d.department_name, d.college_id, c.college_name FROM departments d INNER JOIN colleges c ON c.college_id = d.college_id WHERE d.status = "active" ORDER BY c.college_name ASC, d.department_name ASC');
$departments = $departmentsStmt->fetchAll(PDO::FETCH_ASSOC);

// Get current admin user data
$userId = (int) ($_SESSION['user_id'] ?? 0);
$userStmt = $pdo->prepare('SELECT id, full_name, username, email, role FROM users WHERE id = :id LIMIT 1');
$userStmt->execute([':id' => $userId]);
$user = $userStmt->fetch() ?: [];

$pageTitle = 'Manage Users';
$activePage = 'Users';
require __DIR__ . '/../includes/header.php';
?>

<style>
    :root {
        --primary: #2563eb;
        --primary-dark: #1d4ed8;
        --danger: #d9534f;
        --danger-dark: #b63d3a;
        --success: #2e8b57;
        --warning: #d88b1f;
        --muted: #58677a;
        --border: #cbd5e1;
        --shadow: 0 20px 50px rgba(0, 0, 0, 0.25);
    }

    * {
        box-sizing: border-box;
    }

    body {
        background: #f3f7fb;
        color: #1e293b;
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    }

    .content {
        flex: 1;
        min-width: 0;
        padding: 22px;
    }

    .page-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 16px;
        margin-bottom: 24px;
    }

    .page-header h1 {
        margin: 0;
        font-size: 2rem;
        color: #102b46;
        font-weight: 800;
        letter-spacing: -0.03em;
    }

    .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 42px;
        padding: 0 18px;
        border: none;
        border-radius: 8px;
        font-size: 14px;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
        transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }

    .btn:hover {
        transform: translateY(-1px);
    }

    .btn-primary {
        background: var(--primary);
        color: white;
    }

    .btn-primary:hover {
        background: var(--primary-dark);
        box-shadow: 0 5px 15px rgba(37, 99, 235, 0.25);
    }

    .btn-secondary {
        background: #e2e8f0;
        color: #334155;
    }

    .btn-secondary:hover {
        background: #cbd5e1;
    }

    .btn-small {
        padding: 7px 10px;
        font-size: 0.8rem;
    }

    .btn-edit {
        background: #eaf3ff;
        color: #1d4ed8;
    }

    .btn-delete {
        background: #fdeaea;
        color: #b63d3a;
    }

    .alert {
        padding: 12px 14px;
        border-radius: 8px;
        margin-bottom: 16px;
        font-weight: 600;
    }

    .alert.success {
        background: rgba(46, 139, 87, 0.12);
        color: var(--success);
        border: 1px solid rgba(46, 139, 87, 0.2);
    }

    .alert.error {
        background: rgba(217, 83, 79, 0.08);
        color: var(--danger);
        border: 1px solid rgba(217, 83, 79, 0.2);
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 18px;
        margin-bottom: 22px;
    }

    .stat-card {
        position: relative;
        overflow: hidden;
        background: white;
        box-shadow: 0 5px 18px rgba(20, 54, 82, 0.06);
        border-radius: 10px;
        padding: 20px;
        border: 1px solid #e0e9f1;
    }

    .stat-card::after {
        content: "";
        position: absolute;
        right: 18px;
        bottom: 14px;
        width: 40px;
        height: 4px;
        border-radius: 4px;
        background: linear-gradient(90deg, #168b91, #56c2bd);
    }

    .stat-label {
        font-size: 0.82rem;
        color: var(--muted);
        font-weight: 600;
    }

    .stat-value {
        font-size: 2.1rem;
        line-height: 1;
        font-weight: 800;
        color: #102b46;
        margin: 14px 0 4px;
    }

    .panel {
        min-width: 0;
        background: white;
        box-shadow: 0 7px 24px rgba(20, 54, 82, 0.06);
        border: 1px solid #e0e9f1;
        border-radius: 10px;
        padding: 20px;
    }

    .panel-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 16px;
    }

    .panel-header h2 {
        margin: 0;
        font-size: 1.4rem;
        color: #102b46;
        font-weight: 800;
        letter-spacing: -0.02em;
    }

    .panel-header>span {
        color: var(--muted);
        font-size: 0.9rem;
        font-weight: 600;
    }

    .filters {
        display: flex;
        gap: 12px;
        align-items: end;
        margin-bottom: 20px;
        flex-wrap: wrap;
    }

    .filters .field {
        flex: 1 1 180px;
    }

    .field {
        display: flex;
        flex-direction: column;
        gap: 6px;
        font-weight: 600;
        color: var(--muted);
    }

    .field input,
    .field select {
        min-width: 185px;
        padding: 10px 12px;
        border: 1px solid var(--border);
        border-radius: 8px;
        font-size: 0.95rem;
        background: white;
    }

    .field input:focus,
    .field select:focus {
        border-color: var(--primary);
        box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        outline: none;
    }

    .field input.password-error,
    .field select.password-error {
        border-color: #dc2626;
        box-shadow: 0 0 0 3px rgba(220, 38, 38, 0.12);
        background: #fff7f7;
    }

    .password-validation-error {
        color: #dc2626;
        font-size: 0.82rem;
        font-weight: 600;
        margin-top: 0.35rem;
        line-height: 1.4;
    }

    table {
        width: 100%;
        border-collapse: collapse;
    }

    .table-wrap {
        width: 100%;
        overflow-x: auto;
        overscroll-behavior-x: contain;
        border: 1px solid #e5edf4;
        border-radius: 8px;
    }

    .table-wrap table {
        min-width: 980px;
    }

    th,
    td {
        padding: 12px 10px;
        border-bottom: 1px solid var(--border);
        text-align: left;
        vertical-align: top;
    }

    th {
        font-size: 0.78rem;
        color: var(--muted);
        text-transform: uppercase;
        letter-spacing: 0.04em;
        background: #f6f9fc;
        white-space: nowrap;
    }

    tbody tr {
        transition: background-color 0.16s ease;
    }

    tbody tr:hover {
        background: #f5fafb;
    }

    td {
        color: #34465a;
        line-height: 1.45;
    }

    .actions-row {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
    }

    .status-badge {
        display: inline-block;
        padding: 5px 10px;
        border-radius: 999px;
        font-size: 0.75rem;
        font-weight: 700;
    }

    .status-active {
        background: rgba(46, 139, 87, 0.12);
        color: var(--success);
    }

    .status-inactive {
        background: rgba(216, 139, 31, 0.12);
        color: var(--warning);
    }

    .status-suspended {
        background: rgba(217, 83, 79, 0.12);
        color: var(--danger);
    }

    .role-badge {
        display: inline-block;
        padding: 5px 10px;
        border-radius: 6px;
        font-size: 0.75rem;
        font-weight: 700;
    }

    .role-student {
        background: #cfe9ff;
        color: #0c5282;
    }

    .role-admin {
        background: #fed7d7;
        color: #742a2a;
    }

    .role-department_head {
        background: #c6f6d5;
        color: #22543d;
    }

    .role-college_dean {
        background: #feebc8;
        color: #7c2d12;
    }

    .role-registrar_officer {
        background: #e6fffa;
        color: #234e52;
    }

    .pagination {
        display: flex;
        gap: 8px;
        justify-content: center;
        margin-top: 20px;
    }

    .pagination a,
    .pagination span {
        padding: 8px 12px;
        border: 1px solid var(--border);
        border-radius: 6px;
        text-decoration: none;
        color: var(--primary);
    }

    .pagination .current {
        background: var(--primary);
        color: white;
    }

    .pagination a:hover {
        background: #edf3f9;
    }

    /* ========================================
       MODAL OVERLAY - ENHANCED
       ======================================== */
    .modal {
        position: fixed;
        inset: 0;
        width: 100%;
        height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 20px;
        background: rgba(8, 20, 40, 0.72);
        backdrop-filter: blur(6px);
        z-index: 1050;
        overflow-y: auto;
        border: none;
        -webkit-backdrop-filter: blur(6px);
    }

    .modal::backdrop {
        background: rgba(8, 20, 40, 0.72);
        backdrop-filter: blur(6px);
        -webkit-backdrop-filter: blur(6px);
        z-index: 1040;
    }

    .modal[open] {
        display: flex;
        animation: modalFadeIn 0.35s ease;
    }

    @keyframes modalFadeIn {
        from {
            opacity: 0;
        }

        to {
            opacity: 1;
        }
    }

    .modal:not([open]) {
        display: none;
    }

    /* ========================================
       MODAL CONTENT - ENHANCED
       ======================================== */
    .modal-inner {
        position: relative;
        z-index: 1051;
        width: min(100%, 720px);
        max-height: calc(100vh - 40px);
        background: #ffffff;
        border-radius: 16px;
        box-shadow: 0 20px 60px rgba(15, 47, 70, 0.25), 0 0 0 1px rgba(37, 99, 235, 0.1);
        overflow: hidden;
        display: flex;
        flex-direction: column;
        animation: modalSlideIn 0.35s cubic-bezier(0.34, 1.56, 0.64, 1);
    }

    @keyframes modalSlideIn {
        from {
            opacity: 0;
            transform: translateY(-40px) scale(0.95);
            filter: blur(4px);
        }

        to {
            opacity: 1;
            transform: translateY(0) scale(1);
            filter: blur(0);
        }
    }

    /* ========================================
       MODAL HEADER - ENHANCED
       ======================================== */
    .modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 24px 28px;
        background: linear-gradient(135deg, #0b1f3a 0%, #1a3556 100%);
        color: #ffffff;
        border-bottom: 2px solid rgba(37, 99, 235, 0.2);
        flex-shrink: 0;
        box-shadow: 0 4px 12px rgba(11, 31, 58, 0.15);
    }

    .modal-header h2 {
        margin: 0;
        font-size: 22px;
        font-weight: 800;
        letter-spacing: -0.5px;
        background: linear-gradient(135deg, #ffffff 0%, #f0f4ff 100%);
        -webkit-background-clip: text;
        -webkit-text-fill-color: transparent;
        background-clip: text;
    }

    .close-btn {
        width: 40px;
        height: 40px;
        display: flex;
        align-items: center;
        justify-content: center;
        border: none;
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.12);
        color: #ffffff;
        font-size: 24px;
        font-weight: 300;
        cursor: pointer;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        line-height: 1;
    }

    .close-btn:hover {
        background: rgba(255, 255, 255, 0.25);
        transform: rotate(90deg) scale(1.1);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2);
    }

    /* ========================================
       MODAL BODY - ENHANCED
       ======================================== */
    .modal-body {
        padding: 28px;
        max-height: calc(100vh - 200px);
        overflow-y: auto;
        flex: 1;
        background: #ffffff;
    }

    .modal-body::-webkit-scrollbar {
        width: 8px;
    }

    .modal-body::-webkit-scrollbar-track {
        background: #f1f5f9;
        border-radius: 10px;
    }

    .modal-body::-webkit-scrollbar-thumb {
        background: linear-gradient(180deg, #94a3b8 0%, #64748b 100%);
        border-radius: 10px;
        transition: background 0.3s;
    }

    .modal-body::-webkit-scrollbar-thumb:hover {
        background: linear-gradient(180deg, #64748b 0%, #475569 100%);
    }

    /* ========================================
       FORM STYLES - ENHANCED & BEAUTIFUL
       ======================================== */
    .form-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16px;
    }

    .form-group,
    .field {
        display: flex;
        flex-direction: column;
        gap: 8px;
        min-width: 0;
    }

    .form-group.full-width,
    .field.full-width {
        grid-column: 1 / -1;
    }

    .form-group label,
    .field label {
        color: #1e293b;
        font-size: 13px;
        font-weight: 700;
        letter-spacing: 0.3px;
        text-transform: uppercase;
    }

    .form-group label small,
    .field label small {
        font-size: 11px;
        text-transform: none;
        color: #64748b;
        font-weight: 500;
        margin-top: 2px;
        display: block;
    }

    .required {
        color: #ef4444;
        font-weight: 900;
    }

    .form-group input,
    .form-group select,
    .field input,
    .field select {
        width: 100%;
        min-height: 42px;
        padding: 10px 14px;
        box-sizing: border-box;
        border: 1.5px solid #e2e8f0;
        border-radius: 10px;
        background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
        color: #1e293b;
        font-size: 14px;
        font-family: inherit;
        outline: none;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
    }

    .form-group input:hover,
    .form-group select:hover,
    .field input:hover,
    .field select:hover {
        border-color: #cbd5e1;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
    }

    .form-group input:focus,
    .form-group select:focus,
    .field input:focus,
    .field select:focus {
        border-color: var(--primary);
        background: #ffffff;
        box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.15), inset 0 1px 2px rgba(0, 0, 0, 0.05);
    }

    .form-group input::placeholder,
    .field input::placeholder {
        color: #cbd5e1;
    }

    .form-group textarea {
        font-family: inherit;
    }

    /* ========================================
       STUDENT-SPECIFIC SECTION - ENHANCED
       ======================================== */
    .field-hidden {
        display: none !important;
    }

    #studentFields {
        grid-column: 1 / -1;
        margin-top: 12px;
        padding: 20px;
        border: 2px solid #dbeafe;
        border-radius: 12px;
        background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%);
        box-shadow: 0 2px 8px rgba(3, 102, 214, 0.08), inset 0 0 0 1px rgba(3, 102, 214, 0.12);
    }

    #studentFields .form-grid {
        gap: 16px;
    }

    #studentFields .field label {
        color: #0c4a6e;
    }

    /* ========================================
       MODAL FOOTER - ENHANCED
       ======================================== */
    .form-actions {
        display: flex;
        justify-content: flex-end;
        gap: 12px;
        padding: 20px 28px;
        border-top: 2px solid #e2e8f0;
        background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
        flex-shrink: 0;
        box-shadow: inset 0 1px 3px rgba(0, 0, 0, 0.05);
    }

    .form-actions .btn {
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        font-weight: 600;
        letter-spacing: 0.3px;
    }

    .form-actions .btn-primary {
        background: linear-gradient(135deg, var(--primary) 0%, #1e40af 100%);
        box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
    }

    .form-actions .btn-primary:hover {
        transform: translateY(-2px);
        box-shadow: 0 8px 20px rgba(37, 99, 235, 0.4);
    }

    .form-actions .btn-secondary {
        background: #e2e8f0;
        color: #475569;
        border: 1.5px solid #cbd5e1;
    }

    .form-actions .btn-secondary:hover {
        background: #cbd5e1;
        border-color: #94a3b8;
        transform: translateY(-2px);
    }

    /* ========================================
       MOBILE RESPONSIVE - ENHANCED
       ======================================== */
    @media (max-width: 768px) {
        .stats-grid {
            grid-template-columns: repeat(2, 1fr);
        }

        .filters {
            flex-direction: column;
            align-items: stretch;
        }

        .field input,
        .field select {
            width: 100%;
            min-width: auto;
        }

        .form-grid {
            grid-template-columns: 1fr;
        }

        .modal-inner {
            width: 100%;
            max-height: calc(100vh - 20px);
            border-radius: 16px;
        }

        .modal-body {
            padding: 20px;
        }

        .modal-header {
            padding: 20px;
        }

        .modal-header h2 {
            font-size: 18px;
        }

        .form-actions {
            flex-direction: column-reverse;
            gap: 10px;
        }

        .form-actions .btn {
            width: 100%;
        }

        #studentFields {
            padding: 16px;
            margin-top: 8px;
        }
    }

    @media (max-width: 480px) {
        .modal-inner {
            border-radius: 12px;
        }

        .modal {
            padding: 10px;
        }

        .modal-header h2 {
            font-size: 16px;
        }

        .modal-body {
            padding: 16px;
        }

        .form-grid {
            gap: 12px;
        }

        .field label {
            font-size: 12px;
        }

        .field input,
        .field select {
            min-height: 38px;
            padding: 8px 12px;
            font-size: 14px;
        }
    }
</style>

<main class="content">
    <style>
        @media print {

            .print-hidden,
            aside,
            nav,
            footer,
            dialog {
                display: none !important;
            }

            .content {
                margin: 0 !important;
                width: 100% !important;
            }
        }
    </style>
    <div class="page-header">
        <h1>Manage Users</h1>
        <div class="actions-row print-hidden">
            <button class="btn btn-primary" type="button" onclick="openAddUserModal()">+ Add User</button>
            <a class="btn btn-secondary"
                href="?<?= http_build_query(['search' => $search, 'role' => $roleFilter, 'status' => $statusFilter, 'export' => 'excel']) ?>">
                <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Export Excel
            </a>
            <button class="btn btn-secondary" type="button" onclick="window.print()">
                <i class="fa-solid fa-print" aria-hidden="true"></i> Print / PDF
            </button>
        </div>
    </div>

    <?php if ($successMessage !== ''): ?>
        <div class="alert success"><?= e($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($errorMessage !== ''): ?>
        <div class="alert error"><?= e($errorMessage) ?></div>
    <?php endif; ?>

    <section class="stats-grid">
        <div class="stat-card">
            <div class="stat-label">Total Users</div>
            <div class="stat-value"><?= $totalUsersCount ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Active Users</div>
            <div class="stat-value"><?= $activeUsersCount ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Administrators</div>
            <div class="stat-value"><?= $administratorCount ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Inactive/Suspended</div>
            <div class="stat-value"><?= $inactiveUsersCount ?></div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-header print-hidden">
            <h2>User Directory</h2>
            <span><?= count($users) ?> result(s)</span>
        </div>

        <form method="GET" action="users.php" class="filters print-hidden">
            <div class="field">
                <label for="search">Search</label>
                <input id="search" type="search" name="search" value="<?= e($search) ?>"
                    placeholder="Name, username, email, or student ID...">
            </div>
            <div class="field">
                <label for="roleFilter">Role</label>
                <select id="roleFilter" name="role">
                    <option value="">All Roles</option>
                    <option value="student" <?= $roleFilter === 'student' ? 'selected' : '' ?>>Student</option>
                    <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Admin</option>
                    <option value="department_head" <?= $roleFilter === 'department_head' ? 'selected' : '' ?>>Department
                        Head</option>
                    <option value="college_dean" <?= $roleFilter === 'college_dean' ? 'selected' : '' ?>>College Dean
                    </option>
                    <option value="registrar_officer" <?= $roleFilter === 'registrar_officer' ? 'selected' : '' ?>>
                        Registrar Officer</option>
                </select>
            </div>
            <div class="field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">All Status</option>
                    <option value="ACTIVE" <?= $statusFilter === 'ACTIVE' ? 'selected' : '' ?>>Active</option>
                    <option value="INACTIVE" <?= $statusFilter === 'INACTIVE' ? 'selected' : '' ?>>Inactive</option>
                    <option value="SUSPENDED" <?= $statusFilter === 'SUSPENDED' ? 'selected' : '' ?>>Suspended</option>
                </select>
            </div>
            <div class="actions-row">
                <button class="btn btn-secondary" type="submit">Filter</button>
                <a class="btn btn-secondary" href="users.php">Clear</a>
            </div>
        </form>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Full Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Phone</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th class="print-hidden">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($users === []): ?>
                        <tr>
                            <td colspan="9" style="text-align:center; padding: 20px; color: var(--muted);">No users found.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($users as $index => $user): ?>
                            <tr>
                                <td><?= (int) ($offset + $index + 1) ?></td>
                                <td><?= e(normalizeDisplayName($user['full_name'] ?? '')) ?></td>
                                <td><?= e($user['username']) ?></td>
                                <td><?= e($user['email']) ?></td>
                                <td><?= e($user['phone'] ?? 'Not provided') ?></td>
                                <td><span
                                        class="role-badge role-<?= e($user['role']) ?>"><?= e(str_replace('_', ' ', ucfirst($user['role']))) ?></span>
                                </td>
                                <td class="print-hidden">
                                    <span class="status-badge status-<?= strtolower(e($user['status'])) ?>">
                                        <?= e($user['status']) ?>
                                    </span>
                                </td>
                                <td><?= e($user['created_at']) ?></td>
                                <td>
                                    <div class="actions-row">
                                        <a class="btn btn-small btn-secondary" href="view_user.php?id=<?= (int) $user['id'] ?>"
                                            title="View user"><i class="fa-solid fa-eye"></i> View</a>
                                        <?php if ($user['role'] !== 'student'): ?>
                                            <button class="btn btn-small btn-edit" type="button"
                                                onclick="openEditUserModal(<?= (int) $user['id'] ?>, '<?= e(addslashes($user['full_name'])) ?>', '<?= e(addslashes($user['username'])) ?>', '<?= e(addslashes($user['email'])) ?>', '<?= e(addslashes($user['phone'] ?? '')) ?>', '<?= e($user['role']) ?>', '<?= e($user['status']) ?>', '<?= e($user['student_id'] ?? '') ?>', '<?= e($user['gender'] ?? '') ?>', '<?= e($user['college'] ?? '') ?>', '<?= e($user['academic_year'] ?? '') ?>', '<?= e($user['eligibility_status'] ?? '') ?>', '<?= e($user['department_id'] ?? '') ?>', '<?= e($user['college_name'] ?? '') ?>')">Edit</button>
                                        <?php endif; ?>
                                        <?php if ((int) $user['id'] !== (int) $_SESSION['user_id']): ?>
                                            <form method="POST" action="users.php"
                                                onsubmit="return confirm('Permanently delete this account and its related records? This action cannot be undone.');"
                                                style="display: inline;">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="delete_user">
                                                <input type="hidden" name="user_id" value="<?= (int) $user['id'] ?>">
                                                <button class="btn btn-small btn-delete" type="submit">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="POST" action="users.php" style="display: inline;">
                                            <?= csrfField() ?><input type="hidden" name="action"
                                                value="toggle_user_status"><input type="hidden" name="user_id"
                                                value="<?= (int) $user['id'] ?>">
                                            <button class="btn btn-small btn-secondary"
                                                type="submit"><?= strtoupper((string) $user['status']) === 'ACTIVE' ? 'Deactivate' : 'Activate' ?></button>
                                        </form>
                                        <button class="btn btn-small btn-secondary" type="button"
                                            onclick="openResetPasswordModal(<?= (int) $user['id'] ?>, '<?= e(addslashes($user['full_name'])) ?>')">Reset
                                            Password</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="pagination print-hidden">
                <?php if ($page > 1): ?>
                    <a
                        href="users.php?page=1<?php echo $search ? '&search=' . urlencode($search) : ''; ?><?php echo $roleFilter ? '&role=' . urlencode($roleFilter) : ''; ?><?php echo $statusFilter ? '&status=' . urlencode($statusFilter) : ''; ?>">First</a>
                    <a
                        href="users.php?page=<?= $page - 1 ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?><?php echo $roleFilter ? '&role=' . urlencode($roleFilter) : ''; ?><?php echo $statusFilter ? '&status=' . urlencode($statusFilter) : ''; ?>">Prev</a>
                <?php endif; ?>

                <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?>
                    <?php if ($i === $page): ?>
                        <span class="current"><?= $i ?></span>
                    <?php else: ?>
                        <a
                            href="users.php?page=<?= $i ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?><?php echo $roleFilter ? '&role=' . urlencode($roleFilter) : ''; ?><?php echo $statusFilter ? '&status=' . urlencode($statusFilter) : ''; ?>"><?= $i ?></a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a
                        href="users.php?page=<?= $page + 1 ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?><?php echo $roleFilter ? '&role=' . urlencode($roleFilter) : ''; ?><?php echo $statusFilter ? '&status=' . urlencode($statusFilter) : ''; ?>">Next</a>
                    <a
                        href="users.php?page=<?= $totalPages ?><?php echo $search ? '&search=' . urlencode($search) : ''; ?><?php echo $roleFilter ? '&role=' . urlencode($roleFilter) : ''; ?><?php echo $statusFilter ? '&status=' . urlencode($statusFilter) : ''; ?>">Last</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
</main>

<!-- ADD/EDIT USER MODAL -->
<dialog id="userModal" class="modal">
    <div class="modal-inner">
        <div class="modal-header">
            <h2 id="userModalTitle">Add User</h2>
            <button type="button" class="close-btn" onclick="closeUserModal()">×</button>
        </div>

        <div class="modal-body">
            <form method="POST" action="users.php" id="userForm">
                <?= csrfField() ?>
                <input type="hidden" name="action" id="userAction" value="add_user">
                <input type="hidden" name="user_id" id="userId" value="">

                <div class="form-grid">
                    <div class="field">
                        <label for="full_name">Full Name *</label>
                        <input id="full_name" name="full_name" type="text" maxlength="150" required>
                    </div>

                    <div class="field">
                        <label for="username">Username *</label>
                        <input id="username" name="username" type="text" minlength="3" maxlength="50"
                            pattern="(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9@._\-]{3,50}"
                            title="Use 3-50 characters with at least one letter and one number. Optional special characters: @ . _ -."
                            autocomplete="username" required>
                    </div>

                    <div class="field">
                        <label for="email">Email *</label>
                        <input id="email" name="email" type="email" maxlength="150" required>
                    </div>

                    <div class="field">
                        <label for="phone">Phone</label>
                        <input id="phone" name="phone" type="tel" maxlength="50">
                    </div>

                    <div class="field">
                        <label for="userRole">Role *</label>
                        <select id="userRole" name="role" required onchange="toggleRoleFields()">
                            <option value="">-- Select Role --</option>
                            <option value="student">Student</option>
                            <option value="admin">Admin</option>
                            <option value="department_head">Department Head</option>
                            <option value="college_dean">College Dean</option>
                            <option value="registrar_officer">Registrar Officer</option>
                        </select>
                    </div>

                    <div class="field field-hidden" id="departmentHeadFields">
                        <label for="department_college_id">College *</label>
                        <select id="department_college_id" name="department_college_id">
                            <option value="">-- Select College --</option>
                            <?php foreach ($collegeOptions as $college): ?>
                                <option value="<?= (int) $college['college_id'] ?>"><?= e($college['college_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field field-hidden" id="departmentSelectField">
                        <label for="department_id">Department *</label>
                        <select id="department_id" name="department_id">
                            <option value="">-- Select Department --</option>
                        </select>
                    </div>

                    <div class="field field-hidden" id="collegeDeanFields">
                        <label for="college_id">College *</label>
                        <select id="college_id" name="college_id">
                            <option value="">-- Select College --</option>
                            <?php foreach ($colleges as $collegeName): ?>
                                <option value="<?= e($collegeName) ?>"><?= e($collegeName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field" id="passwordFieldNew">
                        <label for="password">Password *</label>
                        <input id="password" name="password" type="password" minlength="8" required>
                    </div>

                    <div class="field" id="passwordConfirmFieldNew">
                        <label for="password_confirm">Confirm Password *</label>
                        <input id="password_confirm" name="password_confirm" type="password" minlength="8" required>
                    </div>

                    <div class="field">
                        <label for="accountStatus">Status <span class="required">*</span></label>
                        <select id="accountStatus" name="account_status" required>
                            <option value="ACTIVE">Active</option>
                            <option value="INACTIVE">Inactive</option>
                            <option value="SUSPENDED">Suspended</option>
                        </select>
                    </div>

                    <div class="field field-hidden" id="passwordFieldEdit">
                        <label for="new_password">New Password <small>(leave blank to keep current)</small></label>
                        <input id="new_password" name="new_password" type="password" minlength="8"
                            autocomplete="new-password" placeholder="Leave blank to keep current password">
                    </div>

                    <div class="field field-hidden" id="passwordConfirmFieldEdit">
                        <label for="new_password_confirm">Confirm New Password</label>
                        <input id="new_password_confirm" name="new_password_confirm" type="password" minlength="8"
                            autocomplete="new-password" placeholder="Confirm new password">
                    </div>

                    <div id="studentFields" class="field-hidden">
                        <div class="form-grid">
                            <div class="field">
                                <label for="student_id">User ID *</label>
                                <input id="student_id" name="student_id" type="text" maxlength="50">
                            </div>

                            <div class="field">
                                <label for="gender">Gender</label>
                                <select id="gender" name="gender">
                                    <option value="other">Other</option>
                                    <option value="male">Male</option>
                                    <option value="female">Female</option>
                                </select>
                            </div>

                            <div class="field">
                                <label for="studentCollegeSelect">College *</label>
                                <select id="studentCollegeSelect" name="college_id" required>
                                    <option value="">-- Select College --</option>
                                    <?php foreach ($collegeOptions as $college): ?>
                                        <option value="<?= (int) $college['college_id'] ?>">
                                            <?= e($college['college_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="field">
                                <label for="studentDeptSelect">Department *</label>
                                <select id="studentDeptSelect" name="department_id" required disabled>
                                    <option value="">-- Select College First --</option>
                                </select>
                            </div>

                            <div class="field">
                                <label for="academic_year">Academic Year</label>
                                <input id="academic_year" name="academic_year" type="text" maxlength="50"
                                    placeholder="1st Year">
                            </div>

                            <div class="field">
                                <label for="eligibility_status">Eligibility Status</label>
                                <select id="eligibility_status" name="eligibility_status">
                                    <option value="pending">Pending</option>
                                    <option value="eligible">Eligible</option>
                                    <option value="not_eligible">Not Eligible</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <div class="form-actions">
            <button class="btn btn-secondary" type="button" onclick="closeUserModal()">Cancel</button>
            <button class="btn btn-primary" type="submit" form="userForm" id="userFormSubmit">Save User</button>
        </div>
</dialog>

<dialog id="resetPasswordModal" class="modal">
    <div class="modal-inner">
        <div class="modal-header">
            <h2>Reset User Password</h2><button type="button" class="close-btn"
                onclick="closeResetPasswordModal()">×</button>
        </div>
        <div class="modal-body">
            <p>Set a new password for <strong id="resetPasswordUserName"></strong>. The existing password will not be
                displayed.</p>
            <form method="POST" action="users.php" id="resetPasswordForm">
                <?= csrfField() ?><input type="hidden" name="action" value="reset_user_password"><input type="hidden"
                    name="user_id" id="resetPasswordUserId">
                <div class="form-grid">
                    <div class="field"><label for="resetNewPassword">New Password *</label><input id="resetNewPassword"
                            name="new_password" type="password" minlength="8" required></div>
                    <div class="field"><label for="resetConfirmPassword">Confirm Password *</label><input
                            id="resetConfirmPassword" name="confirm_password" type="password" minlength="8" required>
                    </div>
                </div>
            </form>
        </div>
        <div class="form-actions"><button class="btn btn-secondary" type="button"
                onclick="closeResetPasswordModal()">Cancel</button><button class="btn btn-primary" type="submit"
                form="resetPasswordForm">Reset Password</button></div>
    </div>
</dialog>

<script>
    const userModal = document.getElementById('userModal');
    const userForm = document.getElementById('userForm');
    const userModalTitle = document.getElementById('userModalTitle');
    const userAction = document.getElementById('userAction');
    const userId = document.getElementById('userId');
    const fullNameInput = document.getElementById('full_name');
    const usernameInput = document.getElementById('username');
    const emailInput = document.getElementById('email');
    const roleInput = document.getElementById('userRole');
    const studentRoleOption = roleInput.querySelector('option[value="student"]');
    const phoneInput = document.getElementById('phone');
    const accountStatusInput = document.getElementById('accountStatus');
    const departmentHeadFields = document.getElementById('departmentHeadFields');
    const departmentSelectField = document.getElementById('departmentSelectField');
    const collegeDeanFields = document.getElementById('collegeDeanFields');
    const departmentCollegeSelect = document.getElementById('department_college_id');
    const departmentIdInput = document.getElementById('department_id');
    const collegeIdInput = document.getElementById('college_id');
    const passwordField = document.getElementById('passwordFieldNew');
    const passwordConfirmField = document.getElementById('passwordConfirmFieldNew');
    const passwordFieldEdit = document.getElementById('passwordFieldEdit');
    const passwordConfirmFieldEdit = document.getElementById('passwordConfirmFieldEdit');
    const studentFieldsDiv = document.getElementById('studentFields');
    const studentIdInput = document.getElementById('student_id');
    const genderInput = document.getElementById('gender');
    const studentCollegeSelect = document.getElementById('studentCollegeSelect');
    const studentDeptSelect = document.getElementById('studentDeptSelect');
    const academicYearInput = document.getElementById('academic_year');
    const eligibilityStatusInput = document.getElementById('eligibility_status');
    const collegeOptionNames = <?= json_encode($colleges, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const collegeOptionsData = <?= json_encode($collegeOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const departmentOptions = <?= json_encode($departments, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const resetPasswordModal = document.getElementById('resetPasswordModal');
    const resetPasswordUserId = document.getElementById('resetPasswordUserId');
    const resetPasswordUserName = document.getElementById('resetPasswordUserName');

    function openResetPasswordModal(id, name) {
        resetPasswordUserId.value = id;
        resetPasswordUserName.textContent = name || 'this user';
        resetPasswordModal.showModal();
    }

    function closeResetPasswordModal() {
        resetPasswordModal.close();
        document.getElementById('resetPasswordForm').reset();
    }

    function populateDepartmentOptions(collegeId = '') {
        const selectedCollege = String(collegeId ?? '');
        const currentValue = departmentIdInput.value;
        departmentIdInput.innerHTML = '<option value="">-- Select Department --</option>';

        if (!selectedCollege) {
            departmentIdInput.value = '';
            return;
        }

        const collegeDepartments = departmentOptions.filter((department) => String(department.college_id) === selectedCollege);
        collegeDepartments.forEach((department) => {
            const option = new Option(department.department_name, String(department.id));
            departmentIdInput.add(option);
        });

        if (collegeDepartments.some((department) => String(department.id) === String(currentValue))) {
            departmentIdInput.value = String(currentValue);
        } else {
            departmentIdInput.value = '';
        }
    }

    function populateStudentDepartmentOptions(collegeId = '') {
        const selectedCollege = String(collegeId ?? '');
        const currentValue = studentDeptSelect.value;
        studentDeptSelect.innerHTML = '<option value="">-- Select Department --</option>';

        if (!selectedCollege) {
            studentDeptSelect.value = '';
            studentDeptSelect.disabled = true;
            studentDeptSelect.innerHTML = '<option value="">-- Select College First --</option>';
            return;
        }

        const collegeDepartments = departmentOptions.filter((department) => String(department.college_id) === selectedCollege);
        if (collegeDepartments.length === 0) {
            studentDeptSelect.innerHTML = '<option value="">-- No Departments Found --</option>';
            studentDeptSelect.disabled = true;
            return;
        }

        collegeDepartments.forEach((department) => {
            const option = new Option(department.department_name, String(department.id));
            studentDeptSelect.add(option);
        });

        if (collegeDepartments.some((department) => String(department.id) === String(currentValue))) {
            studentDeptSelect.value = String(currentValue);
        } else {
            studentDeptSelect.value = '';
        }

        studentDeptSelect.disabled = false;
    }

    async function loadStudentDepartments(collegeId) {
        if (!collegeId) {
            studentDeptSelect.innerHTML = '<option value="">-- Select College First --</option>';
            studentDeptSelect.disabled = true;
            return;
        }

        studentDeptSelect.disabled = true;
        studentDeptSelect.innerHTML = '<option value="">-- Loading Departments... --</option>';

        try {
            const response = await fetch(`get_departments.php?college_id=${encodeURIComponent(collegeId)}`);
            const result = await response.json();

            if (!response.ok || !result.success) {
                studentDeptSelect.innerHTML = '<option value="">-- Failed to Load Departments --</option>';
                return;
            }

            const departments = Array.isArray(result.data) ? result.data : [];
            if (departments.length === 0) {
                studentDeptSelect.innerHTML = '<option value="">-- No Departments Found --</option>';
                return;
            }

            studentDeptSelect.innerHTML = '<option value="">-- Select Department --</option>';
            departments.forEach((department) => {
                const option = new Option(department.department_name, String(department.id));
                studentDeptSelect.add(option);
            });

            studentDeptSelect.disabled = false;
        } catch (error) {
            console.error('Failed to load departments:', error);
            studentDeptSelect.innerHTML = '<option value="">-- Failed to Load Departments --</option>';
        }
    }

    function refreshCollegeSelectOptions() {
        const selects = [document.getElementById('college_id'), document.getElementById('college')];

        selects.forEach((select) => {
            if (!select) return;

            const currentValues = Array.from(select.options).map((option) => option.value);
            collegeOptionNames.forEach((collegeName) => {
                if (!currentValues.includes(collegeName)) {
                    select.add(new Option(collegeName, collegeName));
                }
            });

            if (!select.value && select.options.length > 1) {
                select.selectedIndex = 1;
            }
        });
    }

    function toggleRoleFields() {
        const selectedRole = roleInput.value;
        const isStudent = selectedRole === 'student';
        const isDepartmentHead = selectedRole === 'department_head';
        const isCollegeDean = selectedRole === 'college_dean';

        studentFieldsDiv.classList.toggle('field-hidden', !isStudent);
        departmentHeadFields.classList.toggle('field-hidden', !isDepartmentHead);
        departmentSelectField.classList.toggle('field-hidden', !isDepartmentHead);
        collegeDeanFields.classList.toggle('field-hidden', !isCollegeDean);

        studentIdInput.required = isStudent;
        studentCollegeSelect.required = isStudent;
        studentDeptSelect.required = isStudent;
        departmentCollegeSelect.required = isDepartmentHead;
        departmentIdInput.required = isDepartmentHead;
        collegeIdInput.required = isCollegeDean;

        studentCollegeSelect.disabled = !isStudent;
        studentDeptSelect.disabled = !isStudent;
        departmentCollegeSelect.disabled = !isDepartmentHead;
        departmentIdInput.disabled = !isDepartmentHead;
        collegeIdInput.disabled = !isCollegeDean;

        if (!isStudent) {
            studentIdInput.value = '';
            genderInput.value = 'other';
            studentCollegeSelect.value = '';
            studentDeptSelect.value = '';
            studentDeptSelect.innerHTML = '<option value="">-- Select College First --</option>';
            studentDeptSelect.disabled = true;
            academicYearInput.value = '';
            eligibilityStatusInput.value = 'pending';
        }

        if (!isDepartmentHead) {
            departmentCollegeSelect.value = '';
            departmentIdInput.value = '';
            departmentIdInput.innerHTML = '<option value="">-- Select Department --</option>';
        }

        if (!isCollegeDean) {
            collegeIdInput.value = '';
        }
    }

    function openAddUserModal() {
        userModalTitle.textContent = 'Add User';
        userAction.value = 'add_user';
        studentRoleOption.hidden = true;
        studentRoleOption.disabled = true;
        userId.value = '';
        userForm.reset();
        document.getElementById('password').value = '';
        document.getElementById('password_confirm').value = '';
        document.getElementById('new_password').value = '';
        document.getElementById('new_password_confirm').value = '';
        roleInput.value = '';
        accountStatusInput.value = 'ACTIVE';
        passwordField.classList.remove('field-hidden');
        passwordConfirmField.classList.remove('field-hidden');
        passwordFieldEdit.classList.add('field-hidden');
        passwordConfirmFieldEdit.classList.add('field-hidden');
        document.getElementById('password').required = true;
        document.getElementById('password_confirm').required = true;
        document.getElementById('new_password').required = false;
        document.getElementById('new_password_confirm').required = false;
        departmentCollegeSelect.value = '';
        departmentCollegeSelect.disabled = true;
        departmentIdInput.value = '';
        departmentIdInput.disabled = true;
        departmentIdInput.innerHTML = '<option value="">-- Select Department --</option>';
        studentCollegeSelect.value = '';
        studentCollegeSelect.disabled = true;
        studentDeptSelect.value = '';
        studentDeptSelect.innerHTML = '<option value="">-- Select College First --</option>';
        studentDeptSelect.disabled = true;
        collegeIdInput.value = '';
        collegeIdInput.disabled = true;
        refreshCollegeSelectOptions();
        toggleRoleFields();
        document.body.style.overflow = 'hidden';
        userModal.showModal();
    }

    function openEditUserModal(id, fullName, username, email, phone, role, status, studentId, gender, college, academicYear, eligibilityStatus, departmentId, collegeName) {
        userModalTitle.textContent = 'Edit User';
        userAction.value = 'update_user';
        studentRoleOption.hidden = false;
        studentRoleOption.disabled = false;
        userId.value = id;
        userForm.reset();
        document.getElementById('new_password').value = '';
        document.getElementById('new_password_confirm').value = '';
        fullNameInput.value = fullName || '';
        usernameInput.value = username || '';
        emailInput.value = email || '';
        phoneInput.value = phone || '';
        roleInput.value = role || 'student';
        accountStatusInput.value = status || 'ACTIVE';
        passwordField.classList.add('field-hidden');
        passwordConfirmField.classList.add('field-hidden');
        passwordFieldEdit.classList.remove('field-hidden');
        passwordConfirmFieldEdit.classList.remove('field-hidden');
        document.getElementById('password').required = false;
        document.getElementById('password_confirm').required = false;
        document.getElementById('new_password').required = false;
        document.getElementById('new_password_confirm').required = false;

        departmentCollegeSelect.disabled = role === 'department_head' ? false : true;
        departmentIdInput.disabled = role === 'department_head' ? false : true;
        studentCollegeSelect.disabled = role === 'student' ? false : true;
        collegeIdInput.disabled = role === 'college_dean' ? false : true;

        if (role === 'student') {
            studentFieldsDiv.classList.remove('field-hidden');
            studentIdInput.value = studentId || '';
            genderInput.value = gender || 'other';

            const matchedCollege = (Array.isArray(collegeOptionsData) ? collegeOptionsData : []).find((collegeItem) => collegeItem.college_name === (college || ''));
            studentCollegeSelect.value = matchedCollege ? String(matchedCollege.college_id) : '';
            if (studentCollegeSelect.value) {
                loadStudentDepartments(studentCollegeSelect.value);
            } else {
                studentDeptSelect.innerHTML = '<option value="">-- Select College First --</option>';
                studentDeptSelect.disabled = true;
            }
            academicYearInput.value = academicYear || '';
            eligibilityStatusInput.value = eligibilityStatus || 'pending';
            studentIdInput.required = true;
        } else {
            studentFieldsDiv.classList.add('field-hidden');
            studentIdInput.required = false;
        }

        if (role === 'department_head') {
            departmentHeadFields.classList.remove('field-hidden');
            departmentSelectField.classList.remove('field-hidden');

            const matchedDepartment = departmentOptions.find((department) => String(department.id) === String(departmentId || ''));
            const selectedCollegeId = matchedDepartment ? String(matchedDepartment.college_id) : '';
            departmentCollegeSelect.value = selectedCollegeId;
            populateDepartmentOptions(selectedCollegeId);
            departmentIdInput.value = departmentId || '';
            departmentCollegeSelect.required = true;
            departmentIdInput.required = true;
        } else {
            departmentHeadFields.classList.add('field-hidden');
            departmentSelectField.classList.add('field-hidden');
            departmentCollegeSelect.required = false;
            departmentIdInput.required = false;
        }

        if (role === 'college_dean') {
            collegeDeanFields.classList.remove('field-hidden');
            collegeIdInput.disabled = false;
            collegeIdInput.value = collegeName || '';
            collegeIdInput.required = true;
        } else {
            collegeDeanFields.classList.add('field-hidden');
            collegeIdInput.required = false;
        }

        document.body.style.overflow = 'hidden';
        userModal.showModal();
    }

    function closeUserModal() {
        userForm.reset();
        document.getElementById('new_password').value = '';
        document.getElementById('new_password_confirm').value = '';
        document.getElementById('password').value = '';
        document.getElementById('password_confirm').value = '';
        if (userModal.open) {
            userModal.close();
        }
        document.body.style.overflow = '';
    }

    function setPasswordError(form, message) {
        let errorBox = form.querySelector('.password-validation-error');
        if (!errorBox) {
            errorBox = document.createElement('div');
            errorBox.className = 'password-validation-error';
            form.appendChild(errorBox);
        }
        errorBox.textContent = message;
    }

    function clearPasswordError(form) {
        const errorBox = form.querySelector('.password-validation-error');
        if (errorBox) {
            errorBox.remove();
        }
    }

    function applyPasswordFieldState(form, passwordInput, confirmInput, isValid, message) {
        if (!passwordInput || !confirmInput) {
            return;
        }

        passwordInput.classList.toggle('password-error', !isValid);
        confirmInput.classList.toggle('password-error', !isValid);

        if (isValid) {
            clearPasswordError(form);
            return;
        }

        setPasswordError(form, message);
    }

    function validatePasswordFields(form, passwordName, confirmName) {
        const passwordInput = form.querySelector(`[name="${passwordName}"]`);
        const confirmInput = form.querySelector(`[name="${confirmName}"]`);

        if (!passwordInput || !confirmInput) {
            return true;
        }

        const password = passwordInput.value.trim();
        const confirmation = confirmInput.value.trim();

        if (password === '' && confirmation === '') {
            passwordInput.classList.remove('password-error');
            confirmInput.classList.remove('password-error');
            clearPasswordError(form);
            return true;
        }

        if (password === '' || confirmation === '') {
            applyPasswordFieldState(form, passwordInput, confirmInput, false, 'Password and confirm password are both required when one is entered.');
            return false;
        }

        const weakPassword = password.length < 8 || !/[A-Z]/.test(password) || !/[a-z]/.test(password) || !/[0-9]/.test(password);
        if (weakPassword) {
            applyPasswordFieldState(form, passwordInput, confirmInput, false, 'Password must be at least 8 characters and include uppercase, lowercase, and a number.');
            return false;
        }

        if (password !== confirmation) {
            applyPasswordFieldState(form, passwordInput, confirmInput, false, 'New password and confirm password do not match.');
            return false;
        }

        passwordInput.classList.remove('password-error');
        confirmInput.classList.remove('password-error');
        clearPasswordError(form);
        return true;
    }

    function bindPasswordValidation(form, passwordName, confirmName) {
        const passwordInput = form.querySelector(`[name="${passwordName}"]`);
        const confirmInput = form.querySelector(`[name="${confirmName}"]`);

        if (!passwordInput || !confirmInput) {
            return;
        }

        passwordInput.addEventListener('input', () => validatePasswordFields(form, passwordName, confirmName));
        confirmInput.addEventListener('input', () => validatePasswordFields(form, passwordName, confirmName));
    }

    userForm.addEventListener('submit', function (event) {
        const addUserPasswordValid = validatePasswordFields(userForm, 'password', 'password_confirm');
        const editUserPasswordValid = validatePasswordFields(userForm, 'new_password', 'new_password_confirm');

        if (!addUserPasswordValid || !editUserPasswordValid) {
            event.preventDefault();
            const passwordInput = userForm.querySelector('[name="new_password"]') || userForm.querySelector('[name="password"]');
            if (passwordInput) {
                passwordInput.focus();
            }
        }
    });

    const resetPasswordForm = document.getElementById('resetPasswordForm');
    if (resetPasswordForm) {
        resetPasswordForm.addEventListener('submit', function (event) {
            const isValid = validatePasswordFields(this, 'new_password', 'confirm_password');
            if (!isValid) {
                event.preventDefault();
                const passwordInput = this.querySelector('[name="new_password"]');
                if (passwordInput) {
                    passwordInput.focus();
                }
            }
        });
    }

    bindPasswordValidation(userForm, 'password', 'password_confirm');
    bindPasswordValidation(userForm, 'new_password', 'new_password_confirm');
    bindPasswordValidation(document.getElementById('resetPasswordForm'), 'new_password', 'confirm_password');

    departmentCollegeSelect.addEventListener('change', function () {
        const selectedCollegeId = this.value;
        populateDepartmentOptions(selectedCollegeId);
    });

    studentCollegeSelect.addEventListener('change', function () {
        const selectedCollegeId = this.value;
        loadStudentDepartments(selectedCollegeId);
    });

    document.addEventListener('DOMContentLoaded', function () {
        refreshCollegeSelectOptions();
        departmentIdInput.innerHTML = '<option value="">-- Select Department --</option>';
        studentDeptSelect.innerHTML = '<option value="">-- Select College First --</option>';
        studentDeptSelect.disabled = true;
    });

    userModal.addEventListener('click', function (event) {
        if (event.target === userModal) {
            closeUserModal();
        }
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>