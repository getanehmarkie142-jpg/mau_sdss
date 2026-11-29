<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/username-validation.php';

ensureRole('registrar_officer');
ensureSessionStarted();
$user = getCurrentUser();

const MAX_UPLOAD_BYTES = 5 * 1024 * 1024 * 1024;
// CSV columns now include 'department' and 'academic_status'
const STUDENT_COLUMNS = ['student_id', 'full_name', 'username', 'email', 'gender', 'program', 'admission_year', 'academic_status', 'college', 'department'];
const STUDENT_TYPES = ['first_semester', 'full_first_year', 'other_first_year'];
const VALID_ACADEMIC_STATUS = ['Freshman', 'Sophomore', 'Junior', 'Senior', 'Other'];
const VALID_GENDERS = ['Male', 'Female', 'Other', 'male', 'female', 'other'];

function csvText(mixed $value): string
{
    return trim((string) $value);
}

/**
 * Count valid, invalid, and duplicate rows
 */
function counts(array $rows): array
{
    $result = ['total' => count($rows), 'valid' => 0, 'invalid' => 0, 'duplicates' => 0];
    foreach ($rows as $row) {
        if ($row['status'] === 'valid') {
            $result['valid']++;
            continue;
        }
        $isDuplicate = false;
        foreach ($row['problems'] as $problem) {
            if (str_contains(strtolower($problem), 'already exists') || str_contains(strtolower($problem), 'duplicate')) {
                $isDuplicate = true;
                break;
            }
        }
        $isDuplicate ? $result['duplicates']++ : $result['invalid']++;
    }
    return $result;
}

/**
 * Check if row is a duplicate error
 */
function isDuplicateRow(array $row): bool
{
    foreach ($row['problems'] as $problem) {
        $problem = strtolower((string) $problem);
        if (str_contains($problem, 'already exists') || str_contains($problem, 'duplicate'))
            return true;
    }
    return false;
}

/**
 * Parse and validate CSV file
 * 
 * Key logic:
 * - Freshman students (academic_status = "Freshman") can have empty college/department
 * - For Freshman students, empty college/department are treated as NULL (not yet placed)
 * - For other students, college/department should be provided per business rules
 * - placement_status will be set to 'pending' for Freshman, 'placed' for others with college/department
 */
function parseStudents(string $path, PDO $pdo): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false)
        throw new RuntimeException('Unable to open the CSV file.');
    try {
        $first = (string) fgets($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        rewind($handle);
        $header = fgetcsv($handle, 0, $delimiter);
        if ($header === false)
            throw new RuntimeException('The CSV file is empty.');

        $columns = array_map(static function ($column): string {
            $column = trim((string) $column);
            return strtolower(preg_replace('/^\xEF\xBB\xBF/', '', $column) ?? $column);
        }, $header);

        if ($columns !== STUDENT_COLUMNS)
            throw new RuntimeException('CSV columns must be exactly: ' . implode(', ', STUDENT_COLUMNS) . '.');

        // Prepare SQL statements
        $studentCheck = $pdo->prepare("SELECT 1 FROM students WHERE REPLACE(student_id, ' ', '') = REPLACE(:id, ' ', '') LIMIT 1");
        $usernameCheck = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(username) = LOWER(:username) LIMIT 1');
        $emailCheck = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1');
        $collegeCheck = $pdo->prepare("SELECT id FROM colleges WHERE status = 'active' AND LOWER(TRIM(college_name)) = LOWER(TRIM(:college)) LIMIT 1");
        $departmentCheck = $pdo->prepare("SELECT id FROM departments WHERE status = 'active' AND LOWER(TRIM(department_name)) = LOWER(TRIM(:department)) LIMIT 1");

        $rows = [];
        $ids = [];
        $usernames = [];
        $emails = [];
        $line = 1;

        while (($values = fgetcsv($handle, 0, $delimiter)) !== false) {
            $line++;
            // Skip empty lines
            if (count($values) === 1 && csvText($values[0]) === '')
                continue;

            $values = array_pad($values, count(STUDENT_COLUMNS), '');
            $data = array_combine(STUDENT_COLUMNS, array_slice($values, 0, count(STUDENT_COLUMNS)));

            $row = [
                'line' => $line,
                'student_id' => csvText($data['student_id'] ?? ''),
                'full_name' => csvText($data['full_name'] ?? ''),
                'username' => csvText($data['username'] ?? ''),
                'email' => strtolower(csvText($data['email'] ?? '')),
                'gender' => csvText($data['gender'] ?? ''),
                'program' => csvText($data['program'] ?? ''),
                'admission_year' => csvText($data['admission_year'] ?? ''),
                'academic_status' => csvText($data['academic_status'] ?? ''),
                'college' => csvText($data['college'] ?? ''),
                'department' => csvText($data['department'] ?? ''),
                'problems' => [],
                'status' => 'valid'
            ];

            // Validate required fields
            if ($row['student_id'] === '')
                $row['problems'][] = 'Missing student_id';

            if ($row['full_name'] === '')
                $row['problems'][] = 'Missing full_name';

            if ($row['username'] === '')
                $row['problems'][] = 'Missing username';
            elseif (!isValidUsername($row['username']))
                $row['problems'][] = 'Username must be 3-50 characters, include at least one letter and one number, and may use @, period, underscore, or hyphen';

            if ($row['email'] === '')
                $row['problems'][] = 'Missing email';
            elseif (!filter_var($row['email'], FILTER_VALIDATE_EMAIL))
                $row['problems'][] = 'Invalid email format';

            if ($row['gender'] === '')
                $row['problems'][] = 'Missing gender';
            elseif (!in_array($row['gender'], VALID_GENDERS, true))
                $row['problems'][] = 'Gender must be Male, Female, or Other';

            if ($row['program'] === '')
                $row['problems'][] = 'Missing program';

            if ($row['admission_year'] === '')
                $row['problems'][] = 'Missing admission_year';

            if ($row['academic_status'] === '')
                $row['problems'][] = 'Missing academic_status';
            elseif (!in_array($row['academic_status'], VALID_ACADEMIC_STATUS, true))
                $row['problems'][] = 'Invalid academic_status. Must be: ' . implode(', ', VALID_ACADEMIC_STATUS);

            // CRITICAL BUSINESS LOGIC:
            // For Freshman students, college and department are OPTIONAL (can be empty/NULL)
            // They will be assigned during the placement process
            if ($row['academic_status'] === 'Freshman') {
                // Freshman: college and department are optional
                // Empty values will be converted to NULL in the database
                // No error for missing college/department
            } else {
                // For non-Freshman students, college and department should be provided
                // but we still validate only if they are provided
                if ($row['college'] === '' && $row['academic_status'] !== 'Freshman')
                    $row['problems'][] = 'Non-Freshman students should have a college assigned';
            }

            // Check for duplicates within this CSV file
            $idKey = strtoupper(preg_replace('/\s+/', '', $row['student_id']) ?? $row['student_id']);
            if ($idKey !== '' && isset($ids[$idKey]))
                $row['problems'][] = 'Duplicate student_id in this file';
            if ($idKey !== '')
                $ids[$idKey] = true;

            $usernameKey = strtolower($row['username']);
            if ($usernameKey !== '' && isset($usernames[$usernameKey]))
                $row['problems'][] = 'Duplicate username in this file';
            if ($usernameKey !== '')
                $usernames[$usernameKey] = true;

            if ($row['email'] !== '' && isset($emails[$row['email']]))
                $row['problems'][] = 'Duplicate email in this file';
            if ($row['email'] !== '')
                $emails[$row['email']] = true;

            // Check database for duplicates only if no validation errors yet
            if (!$row['problems']) {
                $studentCheck->execute([':id' => $row['student_id']]);
                if ($studentCheck->fetchColumn() !== false)
                    $row['problems'][] = 'Student ID already exists in database';

                $usernameCheck->execute([':username' => $row['username']]);
                if ($usernameCheck->fetchColumn() !== false)
                    $row['problems'][] = 'Username already exists in database';

                $emailCheck->execute([':email' => $row['email']]);
                if ($emailCheck->fetchColumn() !== false)
                    $row['problems'][] = 'Email already exists in database';

                // Validate college and department if provided
                if ($row['college'] !== '') {
                    $collegeCheck->execute([':college' => $row['college']]);
                    if ($collegeCheck->fetchColumn() === false)
                        $row['problems'][] = 'College does not exist or is inactive';
                }

                if ($row['department'] !== '') {
                    $departmentCheck->execute([':department' => $row['department']]);
                    if ($departmentCheck->fetchColumn() === false)
                        $row['problems'][] = 'Department does not exist or is inactive';
                }
            }

            if ($row['problems'])
                $row['status'] = 'invalid';

            $rows[] = $row;
        }
        return $rows;
    } finally {
        fclose($handle);
    }
}

$errors = [];
$studentUploadMessage = trim((string) ($_SESSION['student_upload_message'] ?? ''));
unset($_SESSION['student_upload_message']);
$preview = $_SESSION['student_upload_preview'] ?? null;
$report = $_SESSION['student_import_report'] ?? null;
unset($_SESSION['student_import_report']);

// Handle template download
if (($_GET['download'] ?? '') === 'template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="student_upload_template.csv"');
    $out = fopen('php://output', 'wb');
    fputcsv($out, STUDENT_COLUMNS);
    // Example Freshman student (empty college/department)
    fputcsv($out, ['MAU001', 'Abebe Kebede', 'student01', 'student01@mau.edu.et', 'Male', 'Computer Science', '2026', 'Freshman', '', '']);
    // Another Freshman example
    fputcsv($out, ['MAU002', 'Almaz Tesfaye', 'student02', 'student02@mau.edu.et', 'Female', 'Information Technology', '2026', 'Freshman', '', '']);
    // Already placed student (with college/department)
    fputcsv($out, ['MAU003', 'John Doe', 'student03', 'student03@mau.edu.et', 'Male', 'Software Engineering', '2025', 'Sophomore', 'College of Computing', 'Software Engineering']);
    fclose($out);
    exit;
}

// Handle error download
if (($_GET['download'] ?? '') === 'errors') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="student_upload_errors.csv"');
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['Row', 'Student ID', 'Problem']);
    $errorRows = $_SESSION['student_upload_errors'] ?? [];
    if ($report)
        $errorRows = array_merge($report['duplicate_rows'] ?? [], $report['invalid_rows'] ?? []);
    foreach ($errorRows as $row)
        fputcsv($out, [$row['line'], $row['student_id'], implode('; ', $row['problems'])]);
    fclose($out);
    exit;
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken())
        $errors[] = 'Invalid request token. Please refresh the page and try again.';
    elseif (isset($_POST['delete_upload'])) {
        $uploadId = filter_var($_POST['upload_id'] ?? null, FILTER_VALIDATE_INT);
        if ($uploadId === false || $uploadId < 1) {
            $errors[] = 'Select a valid upload history record.';
        } else {
            try {
                $deletedStudents = deleteStudentUpload(getPDO(), (int) $uploadId);
                $_SESSION['student_upload_message'] = $deletedStudents > 0
                    ? "The selected upload and its {$deletedStudents} imported student account(s), including their related records, were deleted. Other uploads were not changed."
                    : 'The selected upload was removed from history. Student records and other uploads were not changed.';
                header('Location: upload_students_new.php');
                exit;
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }
    } elseif (isset($_POST['cancel_preview'])) {
        unset($_SESSION['student_upload_preview'], $_SESSION['student_upload_errors']);
        $preview = null;
    } elseif (isset($_POST['confirm_import'])) {
        $preview = $_SESSION['student_upload_preview'] ?? null;
        if (!$preview)
            $errors[] = 'Your preview has expired. Please upload the CSV again.';
        else {
            $pdo = getPDO();
            $added = 0;
            $duplicateRows = [];
            $invalidRows = [];
            try {
                $pdo->beginTransaction();

                $studentCheck = $pdo->prepare("SELECT 1 FROM students WHERE REPLACE(student_id, ' ', '') = REPLACE(:student_id, ' ', '') LIMIT 1");
                $usernameCheck = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(username) = LOWER(:username) LIMIT 1');
                $emailCheck = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(:email)) LIMIT 1');
                $collegeCheck = $pdo->prepare("SELECT id FROM colleges WHERE status = 'active' AND LOWER(TRIM(college_name)) = LOWER(TRIM(:college)) LIMIT 1");
                $departmentCheck = $pdo->prepare("SELECT id FROM departments WHERE status = 'active' AND LOWER(TRIM(department_name)) = LOWER(TRIM(:department)) LIMIT 1");
                $fileExistsStmt = $pdo->prepare('SELECT id FROM student_uploads WHERE file_hash = :hash LIMIT 1');

                $fileExistsStmt->execute([':hash' => $preview['hash']]);
                if ($fileExistsStmt->fetchColumn() === false) {
                    $pdo->prepare('INSERT INTO student_uploads (file_name,file_hash,uploaded_by,tracking_complete) VALUES (:name,:hash,:user_id,1)')
                        ->execute([':name' => $preview['name'], ':hash' => $preview['hash'], ':user_id' => (int) $user['id']]);
                }
                $uploadIdStmt = $pdo->prepare('SELECT id FROM student_uploads WHERE file_hash = :hash LIMIT 1');
                $uploadIdStmt->execute([':hash' => $preview['hash']]);
                $uploadId = (int) $uploadIdStmt->fetchColumn();

                $userStmt = $pdo->prepare('INSERT INTO users (full_name,username,email,password,role,status) VALUES (:name,:username,:email,:password,"student","ACTIVE")');
                $studentStmt = $pdo->prepare('INSERT INTO students (user_id,username,student_id,email,gender,program,admission_year,academic_status,college,department,placement_status,eligibility_status,profile_completed,account_source) 
                    VALUES (:user_id,:username,:student_id,:email,:gender,:program,:admission_year,:academic_status,:college,:department,:placement_status,"pending",0,"csv_upload")');
                $uploadRecordStmt = $pdo->prepare('INSERT IGNORE INTO student_upload_records (upload_id, user_id) VALUES (:upload_id, :user_id)');

                foreach ($preview['rows'] as $row) {
                    if ($row['status'] !== 'valid') {
                        isDuplicateRow($row) ? $duplicateRows[] = $row : $invalidRows[] = $row;
                        continue;
                    }

                    $studentCheck->execute([':student_id' => $row['student_id']]);
                    $usernameCheck->execute([':username' => $row['username']]);
                    $emailCheck->execute([':email' => $row['email']]);

                    $studentExists = $studentCheck->fetchColumn() !== false;
                    $usernameExists = $usernameCheck->fetchColumn() !== false;
                    $emailExists = $emailCheck->fetchColumn() !== false;

                    if ($studentExists || $usernameExists || $emailExists) {
                        if ($studentExists)
                            $row['problems'][] = 'Student ID already exists';
                        if ($usernameExists)
                            $row['problems'][] = 'Username already exists';
                        if ($emailExists)
                            $row['problems'][] = 'Email already exists';
                        $duplicateRows[] = $row;
                        continue;
                    }

                    $pdo->exec('SAVEPOINT student_import_row');
                    try {
                        // Create user account
                        $userStmt->execute([
                            ':name' => $row['full_name'],
                            ':username' => $row['username'],
                            ':email' => $row['email'],
                            ':password' => password_hash('Mau@2026', PASSWORD_DEFAULT)
                        ]);
                        $userId = (int) $pdo->lastInsertId();
                        createNotification(
                            $pdo,
                            $userId,
                            'Welcome to MAU SDSS',
                            'Your student account has been created. Please sign in and complete your profile.',
                            'unread',
                            'info',
                            '/mau_sdss/student/dashboard.php'
                        );

                        // Get college_id and department_id if provided
                        $collegeId = null;
                        $departmentId = null;

                        if ($row['college'] !== '') {
                            $collegeCheck->execute([':college' => $row['college']]);
                            $collegeId = (int) $collegeCheck->fetchColumn();
                        }

                        if ($row['department'] !== '') {
                            $departmentCheck->execute([':department' => $row['department']]);
                            $departmentId = (int) $departmentCheck->fetchColumn();
                        }

                        // Determine placement status
                        // Freshman students without placement start with 'pending'
                        // Others with college/department are considered 'placed'
                        $placementStatus = 'pending';
                        if ($row['academic_status'] !== 'Freshman' && $collegeId !== null && $departmentId !== null) {
                            $placementStatus = 'placed';
                        }

                        // Create student record
                        $studentStmt->execute([
                            ':user_id' => $userId,
                            ':username' => $row['username'],
                            ':student_id' => $row['student_id'],
                            ':email' => $row['email'],
                            ':gender' => ucfirst(strtolower($row['gender'])),
                            ':program' => $row['program'],
                            ':admission_year' => $row['admission_year'],
                            ':academic_status' => $row['academic_status'],
                            ':college' => !empty($row['college']) ? $row['college'] : null,
                            ':department' => !empty($row['department']) ? $row['department'] : null,
                            ':placement_status' => $placementStatus
                        ]);
                        $uploadRecordStmt->execute([':upload_id' => $uploadId, ':user_id' => $userId]);

                        // Log the CSV import action
                        $placementLogStmt = $pdo->prepare('INSERT INTO placement_logs (user_id, action, details, created_by, created_at) VALUES (:user_id, :action, :details, :created_by, NOW())');
                        $placementLogStmt->execute([
                            ':user_id' => $userId,
                            ':action' => 'CSV_IMPORT',
                            ':details' => json_encode([
                                'student_id' => $row['student_id'],
                                'academic_status' => $row['academic_status'],
                                'placement_status' => $placementStatus
                            ]),
                            ':created_by' => (int) $user['id']
                        ]);

                        $added++;
                        $pdo->exec('RELEASE SAVEPOINT student_import_row');
                    } catch (PDOException $exception) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT student_import_row');
                        if ($exception->getCode() !== '23000')
                            throw $exception;
                        $row['problems'][] = 'Error: Already exists in database';
                        $duplicateRows[] = $row;
                    }
                }

                $summary = ['total' => count($preview['rows']), 'added' => $added, 'duplicates' => count($duplicateRows), 'invalid' => count($invalidRows), 'failed' => 0];

                // Audit log
                auditLog($pdo, 'STUDENT_CSV_IMPORT', 'students', null, "Imported {$added}/{$summary['total']} students; {$summary['duplicates']} duplicates; {$summary['invalid']} invalid");

                $pdo->commit();
                $_SESSION['student_upload_errors'] = array_merge($duplicateRows, $invalidRows);
                $_SESSION['student_import_report'] = [
                    'total' => $summary['total'],
                    'added' => $added,
                    'duplicates' => $summary['duplicates'],
                    'invalid' => $summary['invalid'],
                    'failed' => 0,
                    'duplicate_rows' => $duplicateRows,
                    'invalid_rows' => $invalidRows
                ];
                unset($_SESSION['student_upload_preview']);
                header('Location: upload_students.php');
                exit;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction())
                    $pdo->rollBack();
                error_log('Student CSV import failed: ' . $exception->getMessage());
                $errors[] = 'The import failed and no records were saved. Please check your CSV file and try again.';
            }
        }
    } elseif (!empty($_FILES['student_file'])) {
        $file = $_FILES['student_file'];
        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);

        if ($file['error'] !== UPLOAD_ERR_OK)
            $errors[] = 'File upload error. Please try again.';
        elseif ($extension !== 'csv' || !in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'], true))
            $errors[] = 'Only valid CSV files are supported.';
        elseif ((int) $file['size'] > MAX_UPLOAD_BYTES)
            $errors[] = 'The CSV file must be 5 GB or smaller.';
        else {
            try {
                $pdo = getPDO();
                $fileHash = hash_file('sha256', (string) $file['tmp_name']);
                if ($fileHash === false)
                    throw new RuntimeException('Unable to read the uploaded CSV file.');

                $rows = parseStudents((string) $file['tmp_name'], $pdo);
                if (!$rows)
                    throw new RuntimeException('The CSV contains no student records.');

                $preview = ['name' => basename((string) $file['name']), 'hash' => $fileHash, 'rows' => $rows, 'counts' => counts($rows)];
                $_SESSION['student_upload_preview'] = $preview;
                $_SESSION['student_upload_errors'] = array_values(array_filter($rows, static fn(array $row): bool => $row['status'] !== 'valid'));
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }
    }
}

$summary = $preview['counts'] ?? null;
$totalAvailableStudents = 0;
try {
    $totalAvailableStudents = (int) getPDO()->query("SELECT COUNT(*) FROM students s INNER JOIN users u ON u.id = s.user_id AND u.role = 'student'")->fetchColumn();
} catch (Throwable $exception) {
    error_log('Unable to load total student count: ' . $exception->getMessage());
}

$uploadHistory = [];
try {
    $historyStmt = getPDO()->query(
        'SELECT su.id, su.file_name, su.uploaded_at, u.full_name
         FROM student_uploads su
         LEFT JOIN users u ON u.id = su.uploaded_by
         ORDER BY su.uploaded_at DESC
         LIMIT 10'
    );
    $uploadHistory = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('Unable to load student upload history: ' . $exception->getMessage());
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Upload Students | Registrar Dashboard | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=4">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous">
    <style>
        .alert-info {
            background: #e3f2fd;
            border-left: 4px solid #2196F3;
            padding: 12px 16px;
            margin: 16px 0;
            border-radius: 4px;
        }

        .alert-info strong {
            color: #1565c0;
        }

        .csv-guidelines {
            background: #f5f5f5;
            padding: 16px;
            border-radius: 4px;
            margin: 16px 0;
        }

        .guidelines-section {
            margin-bottom: 16px;
        }

        .guidelines-section h3 {
            margin: 0 0 8px 0;
            color: #1976d2;
            font-size: 14px;
            font-weight: 600;
        }

        .guidelines-section ul {
            margin: 0;
            padding-left: 20px;
        }

        .guidelines-section li {
            margin: 4px 0;
            font-size: 13px;
            color: #666;
        }

        .placement-note {
            background: #fff3cd;
            border-left: 4px solid #ffc107;
            padding: 12px 16px;
            margin: 12px 0;
            border-radius: 4px;
            font-size: 13px;
        }

        .placement-note strong {
            color: #856404;
        }
    </style>
</head>

<body class="registrar-dashboard-page student-upload-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Upload Student Records';
            $pageEyebrow = 'Registrar uploads';
            include __DIR__ . '/includes/header.php'; ?>

            <?php foreach ($errors as $error): ?>
                <div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i> <?= e($error) ?></div>
            <?php endforeach; ?>
            <?php if ($studentUploadMessage !== ''): ?>
                <div class="alert alert-success"><i class="fa-solid fa-circle-check"></i> <?= e($studentUploadMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($report): ?>
                <section class="card">
                    <h2><i class="fa-solid fa-circle-check"></i> Student Import Completed</h2>
                    <div class="upload-stats">
                        <strong>Total Records <span><?= (int) $report['total'] ?></span></strong>
                        <strong>Successfully Added <span class="success-text"><?= (int) $report['added'] ?></span></strong>
                        <strong>Duplicates <span><?= (int) $report['duplicates'] ?></span></strong>
                        <strong>Invalid Records <span><?= (int) $report['invalid'] ?></span></strong>
                        <strong>Failed Records <span><?= (int) $report['failed'] ?></span></strong>
                        <strong>Total Available Students <span><?= (int) $totalAvailableStudents ?></span></strong>
                    </div>
                    <?php if (!empty($report['duplicate_rows']) || !empty($report['invalid_rows'])): ?>
                        <p style="margin-top: 16px;">
                            <a href="?download=errors" class="btn btn-secondary" title="Download error CSV">
                                <i class="fa-solid fa-download"></i> Download Error Report
                            </a>
                        </p>
                    <?php endif; ?>
                    <p style="margin-top: 16px;">
                        <a href="upload_students.php" class="btn btn-primary"><i class="fa-solid fa-arrow-up"></i> Upload
                            Another File</a>
                    </p>
                </section>
            <?php elseif ($preview): ?>
                <section class="card">
                    <h2><i class="fa-solid fa-eye"></i> Preview CSV Import</h2>
                    <div class="upload-stats">
                        <strong>Total Records <span><?= (int) $summary['total'] ?></span></strong>
                        <strong>Valid Records <span class="success-text"><?= (int) $summary['valid'] ?></span></strong>
                        <strong>Duplicates <span><?= (int) $summary['duplicates'] ?></span></strong>
                        <strong>Invalid Records <span><?= (int) $summary['invalid'] ?></span></strong>
                    </div>

                    <?php if (!empty($_SESSION['student_upload_errors'])): ?>
                        <details style="margin-top: 16px;">
                            <summary style="cursor: pointer; font-weight: 600; padding: 8px 0; color: #d32f2f;">
                                <i class="fa-solid fa-exclamation-triangle"></i> Show Errors
                                (<?= count($_SESSION['student_upload_errors']) ?>)
                            </summary>
                            <div
                                style="background: #ffebee; padding: 12px; border-radius: 4px; margin-top: 8px; max-height: 300px; overflow-y: auto;">
                                <?php foreach ($_SESSION['student_upload_errors'] as $errorRow): ?>
                                    <div style="padding: 8px; border-bottom: 1px solid #ffcdd2; font-size: 13px;">
                                        <strong>Row <?= (int) $errorRow['line'] ?></strong> -
                                        <?= e($errorRow['student_id']) ?><br />
                                        <small style="color: #c62828;"><?= e(implode('; ', $errorRow['problems'])) ?></small>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </details>
                    <?php endif; ?>

                    <div style="margin-top: 16px;">
                        <form method="post">
                            <?= csrfField() ?>
                            <button type="submit" name="confirm_import" class="btn btn-success" <?= $summary['valid'] === 0 ? 'disabled' : '' ?>>
                                <i class="fa-solid fa-check"></i> Confirm and Import
                            </button>
                            <button type="submit" name="cancel_preview" class="btn btn-secondary">
                                <i class="fa-solid fa-times"></i> Cancel
                            </button>
                        </form>
                    </div>
                </section>
            <?php else: ?>
                <section class="card">
                    <h2><i class="fa-solid fa-upload"></i> Student Data Upload</h2>
                    <p style="margin: 0 0 16px 0; color: #666; font-size: 14px;">Upload a CSV file containing student basic
                        information. Academic results are uploaded separately.</p>

                    <form method="post" enctype="multipart/form-data">
                        <?= csrfField() ?>
                        <div style="margin: 16px 0;">
                            <label style="display: block; margin-bottom: 8px; font-weight: 600;">Choose student CSV</label>
                            <input type="file" name="student_file" accept=".csv" required
                                style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px;">
                            <small style="display: block; margin-top: 4px; color: #999;">Accepted format: .csv | Maximum
                                file size: 5 GB</small>
                        </div>
                        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-arrow-up"></i> Upload and
                            Preview</button>
                        <a href="?download=template" class="btn btn-secondary"><i class="fa-solid fa-download"></i> Download
                            CSV Template</a>
                    </form>

                    <!-- CSV Upload Guidelines -->
                    <section class="csv-guidelines">
                        <h3 style="margin-top: 0;"><i class="fa-solid fa-info-circle"></i> CSV Upload Guidelines</h3>

                        <div class="guidelines-section">
                            <h3>Required Columns (in exact order)</h3>
                            <ul>
                                <li><strong>student_id</strong> - Unique student ID (e.g., MAU001)</li>
                                <li><strong>full_name</strong> - Student's full name</li>
                                <li><strong>username</strong> - Unique login name (3-50 characters; at least one letter and one number; optional @, period, underscore, or hyphen)</li>
                                <li><strong>email</strong> - Valid email address</li>
                                <li><strong>gender</strong> - Male, Female, or Other</li>
                                <li><strong>program</strong> - Program/field of study</li>
                                <li><strong>admission_year</strong> - Year of admission (e.g., 2026)</li>
                                <li><strong>academic_status</strong> - Freshman, Sophomore, Junior, Senior, or Other</li>
                                <li><strong>college</strong> - College name (optional for Freshman before placement)</li>
                                <li><strong>department</strong> - Department name (optional for Freshman before placement)
                                </li>
                            </ul>
                        </div>

                        <div class="placement-note">
                            <strong><i class="fa-solid fa-lightbulb"></i> Important:</strong> Freshman students do NOT need
                            a college or department during initial registration. These fields will be assigned automatically
                            during the department selection and placement process.
                        </div>

                        <div class="guidelines-section">
                            <h3>Validation Rules</h3>
                            <ul>
                                <li>Student ID must be unique</li>
                                <li>Username must be unique (used for login)</li>
                                <li>Email must be unique and valid</li>
                                <li>Gender must be: Male, Female, or Other</li>
                                <li>Academic Status must be: Freshman, Sophomore, Junior, Senior, or Other</li>
                                <li>College and Department can be empty for Freshman students (will be assigned during
                                    placement)</li>
                                <li>All required fields cannot be empty</li>
                            </ul>
                        </div>

                        <div class="guidelines-section">
                            <h3>Example CSV</h3>
                            <div
                                style="background: #fff; padding: 12px; border: 1px solid #ddd; border-radius: 4px; font-family: monospace; font-size: 12px; overflow-x: auto;">
                                student_id,full_name,username,email,gender,program,admission_year,academic_status,college,department<br />
                                MAU001,Abebe Kebede,student01,student01@mau.edu.et,Male,Computer
                                Science,2026,Freshman,,<br />
                                MAU002,Almaz Tesfaye,student02,student02@mau.edu.et,Female,Information
                                Technology,2026,Freshman,,<br />
                                MAU003,John Doe,student03,student03@mau.edu.et,Male,Software
                                Engineering,2025,Sophomore,College of Computing,Software Engineering
                            </div>
                        </div>

                        <div class="guidelines-section">
                            <h3>Notes</h3>
                            <ul>
                                <li>Keep the exact column order from the template</li>
                                <li>Student ID and email must be unique across the system</li>
                                <li>Required fields cannot be empty</li>
                                <li>Upload academic results separately through "Upload Results"</li>
                                <li>For Freshman students: Leave college and department columns empty</li>
                                <li>For already-placed students: Provide both college and department</li>
                            </ul>
                        </div>
                    </section>
                </section>

                <!-- Upload History -->
                <?php if (!empty($uploadHistory)): ?>
                    <section class="card" style="margin-top: 24px;">
                        <h3><i class="fa-solid fa-history"></i> Recent Uploads</h3>
                        <table style="width: 100%; border-collapse: collapse; font-size: 14px;">
                            <thead>
                                <tr style="border-bottom: 2px solid #ddd;">
                                    <th style="text-align: left; padding: 12px;">File Name</th>
                                    <th style="text-align: left; padding: 12px;">Uploaded By</th>
                                    <th style="text-align: left; padding: 12px;">Uploaded At</th>
                                    <th style="text-align: left; padding: 12px;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($uploadHistory as $upload): ?>
                                    <tr style="border-bottom: 1px solid #eee;">
                                        <td style="padding: 12px;"><i class="fa-solid fa-file-csv"></i>
                                            <?= e($upload['file_name']) ?>
                                        </td>
                                        <td style="padding: 12px;"><?= e($upload['full_name'] ?? 'System') ?></td>
                                        <td style="padding: 12px;"><?= date('M d, Y H:i', strtotime($upload['uploaded_at'])) ?></td>
                                        <td style="padding: 12px;">
                                            <form method="post"
                                                onsubmit="return confirm('Permanently remove this upload and all student accounts created by it, including their related records? This cannot be undone.');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="upload_id" value="<?= (int) $upload['id'] ?>">
                                                <button type="submit" name="delete_upload" value="1">Remove</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>
                <?php endif; ?>
            <?php endif; ?>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
</body>

</html>