<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';
ensureRole('registrar_officer');
ensureSessionStarted();
$user = getCurrentUser();
const MAX_UPLOAD_BYTES = 5 * 1024 * 1024 * 1024;
const STUDENT_COLUMNS = ['student_id', 'full_name', 'email', 'gender', 'college', 'academic_year', 'phone', 'student_type'];
const STUDENT_TYPES = ['first_semester', 'full_first_year', 'other_first_year'];
const FRESHMAN_STUDENT_TYPES = ['first_semester', 'full_first_year', 'other_first_year'];

class StudentUploadValidationException extends RuntimeException
{
}

function studentSpreadsheetAvailable(): bool
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }
    return class_exists('PhpOffice\\PhpSpreadsheet\\IOFactory');
}

function csvText(mixed $value): string
{
    return trim((string) $value);
}

function uploadContainsNullByte(string $path): bool
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return true;
    }
    try {
        while (!feof($handle)) {
            $chunk = fread($handle, 8192);
            if ($chunk === false || str_contains($chunk, "\0")) {
                return true;
            }
        }
        return false;
    } finally {
        fclose($handle);
    }
}

function readStudentUploadTable(string $path, string $extension): array
{
    if ($extension === 'csv') {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new StudentUploadValidationException('Unable to open the uploaded CSV file.');
        }
        try {
            $first = (string) fgets($handle);
            $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
            rewind($handle);
            $table = [];
            while (($values = fgetcsv($handle, 0, $delimiter)) !== false) {
                $table[] = $values;
            }
            return $table;
        } finally {
            fclose($handle);
        }
    }

    if (!studentSpreadsheetAvailable()) {
        throw new StudentUploadValidationException('Excel support is not installed. Run: composer require phpoffice/phpspreadsheet');
    }

    try {
        $ioFactory = 'PhpOffice\\PhpSpreadsheet\\IOFactory';
        $reader = $ioFactory::createReaderForFile($path);
        $reader->setReadDataOnly(false);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getSheet(0);
        $table = [];
        foreach ($sheet->getRowIterator() as $row) {
            $values = [];
            $cellIterator = $row->getCellIterator('A', $sheet->getHighestColumn());
            $cellIterator->setIterateOnlyExistingCells(false);
            foreach ($cellIterator as $cell) {
                if ($cell->getColumn() === 'A') {
                    $value = $cell->getFormattedValue();
                } else {
                    try {
                        $value = $cell->getCalculatedValue();
                    } catch (Throwable) {
                        $value = method_exists($cell, 'getOldCalculatedValue') ? $cell->getOldCalculatedValue() : $cell->getValue();
                    }
                }
                $values[] = $value === null ? '' : (string) $value;
            }
            $table[] = $values;
        }
        $spreadsheet->disconnectWorksheets();
        return $table;
    } catch (Throwable $exception) {
        throw new StudentUploadValidationException('Invalid or corrupted Excel file. Check that the workbook can be opened.');
    }
}

function isEmptyUploadRow(array $values): bool
{
    foreach ($values as $value) {
        if (trim((string) ($value ?? '')) !== '') {
            return false;
        }
    }
    return true;
}

function counts(array $rows): array
{
    $result = ['total' => count($rows), 'valid' => 0, 'invalid' => 0, 'duplicates' => 0, 'missing' => 0];
    foreach ($rows as $row) {
        foreach ($row['problems'] as $problem) {
            if (str_contains(strtolower($problem), 'missing')) {
                $result['missing']++;
                break;
            }
        }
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

function isDuplicateRow(array $row): bool
{
    foreach ($row['problems'] as $problem) {
        $problem = strtolower((string) $problem);
        if (str_contains($problem, 'already exists') || str_contains($problem, 'duplicate'))
            return true;
    }
    return false;
}
function parseStudents(string $path, PDO $pdo, string $extension): array
{
    $table = readStudentUploadTable($path, $extension);
    $header = array_shift($table);
    if ($header === null || isEmptyUploadRow($header))
        throw new StudentUploadValidationException('The uploaded file is empty.');
    $columns = array_map(static function ($column): string {
        $column = trim((string) $column);
        return strtolower(preg_replace('/^\xEF\xBB\xBF/', '', $column) ?? $column);
    }, $header);
    if ($columns !== STUDENT_COLUMNS) {
        $missing = array_diff(STUDENT_COLUMNS, $columns);
        if ($missing) {
            throw new StudentUploadValidationException('Missing required column: ' . implode(', ', $missing) . '.');
        }
        throw new StudentUploadValidationException('Column names and order must be: ' . implode(', ', STUDENT_COLUMNS) . '.');
    }
    $studentCheck = $pdo->prepare("SELECT 1 FROM students WHERE REPLACE(student_id, ' ', '') = REPLACE(:id, ' ', '') LIMIT 1");
    $emailCheck = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1');
    $collegeCheck = $pdo->prepare("SELECT 1 FROM colleges WHERE status = 'active' AND LOWER(TRIM(college_name)) = LOWER(TRIM(:college)) LIMIT 1");
    $rows = [];
    $ids = [];
    $emails = [];
    foreach ($table as $index => $values) {
        $line = $index + 2;
        if (isEmptyUploadRow($values))
            continue;
        $values = array_pad($values, count(STUDENT_COLUMNS), '');
        $data = array_combine(STUDENT_COLUMNS, array_slice($values, 0, count(STUDENT_COLUMNS)));
        $row = ['line' => $line, 'student_id' => csvText($data['student_id'] ?? ''), 'full_name' => csvText($data['full_name'] ?? ''), 'email' => strtolower(csvText($data['email'] ?? '')), 'gender' => strtolower(csvText($data['gender'] ?? '')), 'college' => csvText($data['college'] ?? ''), 'academic_year' => csvText($data['academic_year'] ?? ''), 'phone' => csvText($data['phone'] ?? ''), 'student_type' => strtolower(csvText($data['student_type'] ?? '')), 'problems' => [], 'status' => 'valid'];
        if ($row['student_id'] === '')
            $row['problems'][] = 'Missing student ID';
        if ($row['full_name'] === '')
            $row['problems'][] = 'Missing full name';
        if ($row['email'] === '')
            $row['problems'][] = 'Missing email';
        elseif (!filter_var($row['email'], FILTER_VALIDATE_EMAIL))
            $row['problems'][] = 'Invalid email';
        if (!in_array($row['gender'], ['male', 'female', 'other'], true))
            $row['problems'][] = 'Gender must be male, female, or other';
        if ($row['academic_year'] === '')
            $row['problems'][] = 'Missing academic year';
        if (!in_array($row['student_type'], STUDENT_TYPES, true))
            $row['problems'][] = 'Invalid student type';
        if ($row['college'] === '' && !in_array($row['student_type'], FRESHMAN_STUDENT_TYPES, true))
            $row['problems'][] = 'Missing college';
        if (count($values) > count(STUDENT_COLUMNS) && !isEmptyUploadRow(array_slice($values, count(STUDENT_COLUMNS))))
            $row['problems'][] = 'Unexpected extra columns in this row';
        $idKey = strtoupper(preg_replace('/\s+/', '', $row['student_id']) ?? $row['student_id']);
        if ($idKey !== '' && isset($ids[$idKey]))
            $row['problems'][] = 'Duplicate student ID in this file';
        if ($idKey !== '')
            $ids[$idKey] = true;
        if ($row['email'] !== '' && isset($emails[$row['email']]))
            $row['problems'][] = 'Duplicate email in this file';
        if ($row['email'] !== '')
            $emails[$row['email']] = true;
        if ($row['student_id'] !== '') {
            $studentCheck->execute([':id' => $row['student_id']]);
            if ($studentCheck->fetchColumn() !== false)
                $row['problems'][] = 'Student ID already exists';
        }
        if ($row['email'] !== '') {
            $emailCheck->execute([':email' => $row['email']]);
            if ($emailCheck->fetchColumn() !== false)
                $row['problems'][] = 'Email already exists';
        }
        if ($row['college'] !== '') {
            $collegeCheck->execute([':college' => $row['college']]);
            if ($collegeCheck->fetchColumn() === false)
                $row['problems'][] = 'College does not exist or is inactive';
        }
        if ($row['problems'])
            $row['status'] = isDuplicateRow($row) ? 'duplicate' : 'invalid';
        $rows[] = $row;
    }
    return $rows;
}

$errors = [];
$uploadMessage = $_SESSION['student_upload_message'] ?? null;
unset($_SESSION['student_upload_message']);
$preview = $_SESSION['student_upload_preview'] ?? null;
$report = $_SESSION['student_import_report'] ?? null;
unset($_SESSION['student_import_report']);
if (($_GET['download'] ?? '') === 'template') {
    if (studentSpreadsheetAvailable()) {
        $spreadsheetClass = 'PhpOffice\\PhpSpreadsheet\\Spreadsheet';
        $writerClass = 'PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx';
        $spreadsheet = new $spreadsheetClass();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([STUDENT_COLUMNS, ['RAM/1001/15', 'Abebe Bikila', 'abebe.bikila@mau.edu.et', 'male', '', '1st Year', '0911122334', 'full_first_year']], null, 'A1');
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode('@');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="student_upload_template.xlsx"');
        (new $writerClass($spreadsheet))->save('php://output');
        $spreadsheet->disconnectWorksheets();
    } else {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="student_upload_template.csv"');
        $out = fopen('php://output', 'wb');
        fputcsv($out, STUDENT_COLUMNS);
        fputcsv($out, ['RAM/1001/15', 'Abebe Bikila', 'abebe.bikila@mau.edu.et', 'male', '', '1st Year', '0911122334', 'full_first_year']);
        fclose($out);
    }
    exit;
}
if (($_GET['download'] ?? '') === 'errors') {
    header('Content-Type: text/csv');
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
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken())
        $errors[] = 'Invalid request token. Please refresh the page and try again.';
    elseif (isset($_POST['delete_upload'])) {
        $uploadId = filter_var($_POST['upload_id'] ?? null, FILTER_VALIDATE_INT);
        if ($uploadId === false || $uploadId < 1) {
            $errors[] = 'Select a valid upload history record.';
        } else {
            $pdo = getPDO();
            try {
                $deletedStudents = deleteStudentUpload($pdo, $uploadId);
                if ($deletedStudents > 0) {
                    $_SESSION['student_upload_message'] = "The selected upload and its {$deletedStudents} imported student account(s), including their related records, were deleted. Other uploads were not changed.";
                } else {
                    unset($_SESSION['student_upload_message']);
                }
                header('Location: upload_students.php');
                exit;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction())
                    $pdo->rollBack();
                error_log('Unable to remove student upload history: ' . $exception->getMessage());
                $errors[] = $exception instanceof RuntimeException
                    ? $exception->getMessage()
                    : 'The selected upload history record could not be removed.';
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
                $emailCheck = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(:email)) LIMIT 1');
                $fileExistsStmt = $pdo->prepare('SELECT 1 FROM student_uploads WHERE file_hash = :hash LIMIT 1');
                $fileExistsStmt->execute([':hash' => $preview['hash']]);
                if ($fileExistsStmt->fetchColumn() === false)
                    $pdo->prepare('INSERT INTO student_uploads (file_name,file_hash,uploaded_by,tracking_complete) VALUES (:name,:hash,:user_id,1)')->execute([':name' => $preview['name'], ':hash' => $preview['hash'], ':user_id' => (int) $user['id']]);
                $uploadIdStmt = $pdo->prepare('SELECT id FROM student_uploads WHERE file_hash = :hash LIMIT 1');
                $uploadIdStmt->execute([':hash' => $preview['hash']]);
                $uploadId = (int) $uploadIdStmt->fetchColumn();
                $userStmt = $pdo->prepare('INSERT INTO users (full_name,username,email,password,role,status) VALUES (:name,:username,:email,:password,"student","ACTIVE")');
                $studentStmt = $pdo->prepare('INSERT INTO students (user_id,username,student_id,email,gender,college,academic_year,phone,eligibility_status,profile_completed,student_type,account_source) VALUES (:user_id,:username,:student_id,:email,:gender,:college,:year,:phone,"pending",0,:type,"freshman_upload")');
                $uploadRecordStmt = $pdo->prepare('INSERT IGNORE INTO student_upload_records (upload_id, user_id) VALUES (:upload_id, :user_id)');
                foreach ($preview['rows'] as $row) {
                    if ($row['status'] !== 'valid') {
                        isDuplicateRow($row) ? $duplicateRows[] = $row : $invalidRows[] = $row;
                        continue;
                    }
                    $studentCheck->execute([':student_id' => $row['student_id']]);
                    $emailCheck->execute([':email' => $row['email']]);
                    $studentExists = $studentCheck->fetchColumn() !== false;
                    $emailExists = $emailCheck->fetchColumn() !== false;
                    if ($studentExists || $emailExists) {
                        if ($studentExists)
                            $row['problems'][] = 'Student ID already exists';
                        if ($emailExists)
                            $row['problems'][] = 'Email already exists';
                        $duplicateRows[] = $row;
                        continue;
                    }
                    $pdo->exec('SAVEPOINT student_import_row');
                    try {
                        $userStmt->execute([':name' => $row['full_name'], ':username' => $row['student_id'], ':email' => $row['email'], ':password' => password_hash('Mau@123', PASSWORD_DEFAULT)]);
                        $id = (int) $pdo->lastInsertId();
                        $studentStmt->execute([':user_id' => $id, ':username' => $row['student_id'], ':student_id' => $row['student_id'], ':email' => $row['email'], ':gender' => $row['gender'], ':college' => $row['college'] ?: null, ':year' => $row['academic_year'], ':phone' => $row['phone'] ?: null, ':type' => $row['student_type']]);
                        $uploadRecordStmt->execute([':upload_id' => $uploadId, ':user_id' => $id]);
                        $added++;
                        $pdo->exec('RELEASE SAVEPOINT student_import_row');
                    } catch (PDOException $exception) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT student_import_row');
                        if ($exception->getCode() !== '23000')
                            throw $exception;
                        $row['problems'][] = 'Already exists in database';
                        $duplicateRows[] = $row;
                    }
                }
                $summary = ['total' => count($preview['rows']), 'added' => $added, 'duplicates' => count($duplicateRows), 'invalid' => count($invalidRows), 'failed' => 0];
                auditLog($pdo, 'STUDENT_BULK_IMPORT', 'students', null, "Imported {$added} students; {$summary['duplicates']} duplicates; {$summary['invalid']} invalid records");
                $pdo->commit();
                $_SESSION['student_upload_errors'] = array_merge($duplicateRows, $invalidRows);
                $_SESSION['student_import_report'] = ['total' => $summary['total'], 'added' => $added, 'duplicates' => $summary['duplicates'], 'invalid' => $summary['invalid'], 'failed' => 0, 'duplicate_rows' => $duplicateRows, 'invalid_rows' => $invalidRows];
                unset($_SESSION['student_upload_preview']);
                header('Location: upload_students.php');
                exit;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction())
                    $pdo->rollBack();
                error_log('Student bulk import failed: ' . $exception->getMessage());
                $errors[] = 'The import failed and no records were saved.';
            }
        }
    } elseif (!empty($_FILES['student_file'])) {
        $file = $_FILES['student_file'];
        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        if ($file['error'] !== UPLOAD_ERR_OK)
            $errors[] = 'The file could not be uploaded. Please choose an Excel or CSV file.';
        elseif (!in_array($extension, ['csv', 'xls', 'xlsx'], true))
            $errors[] = 'Unsupported file type. Upload an .xlsx, .xls, or .csv file.';
        elseif ((int) $file['size'] > MAX_UPLOAD_BYTES)
            $errors[] = 'The file must be 5 GB or smaller.';
        elseif (!is_uploaded_file((string) $file['tmp_name']) || !is_file((string) $file['tmp_name']) || !is_readable((string) $file['tmp_name']))
            $errors[] = 'The uploaded file is unavailable or invalid.';
        else
            try {
                $bytes = file_get_contents((string) $file['tmp_name'], false, null, 0, 8);
                $validContent = $extension === 'csv'
                    ? $bytes !== false && !uploadContainsNullByte((string) $file['tmp_name']) && in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'], true)
                    : ($extension === 'xlsx'
                        ? $bytes !== false && str_starts_with($bytes, "PK") && in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/octet-stream'], true)
                        : $bytes !== false && str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") && in_array($mime, ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/octet-stream'], true));
                if (!$validContent)
                    throw new StudentUploadValidationException('The file extension does not match a supported Excel or CSV file.');
                $pdo = getPDO();
                $fileHash = hash_file('sha256', (string) $file['tmp_name']);
                if ($fileHash === false)
                    throw new StudentUploadValidationException('Unable to read the uploaded file.');
                $rows = parseStudents((string) $file['tmp_name'], $pdo, $extension);
                if (!$rows)
                    throw new StudentUploadValidationException('The file contains no student records.');
                $preview = ['name' => basename((string) $file['name']), 'hash' => $fileHash, 'rows' => $rows, 'counts' => counts($rows)];
                $_SESSION['student_upload_preview'] = $preview;
                $_SESSION['student_upload_errors'] = array_values(array_filter($rows, static fn(array $row): bool => $row['status'] !== 'valid'));
            } catch (Throwable $exception) {
                error_log('Student upload validation failed: ' . $exception->getMessage());
                $errors[] = $exception instanceof StudentUploadValidationException
                    ? $exception->getMessage()
                    : 'The file could not be checked against student records. Please try again later.';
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
        .student-upload-page .status-warning {
            color: #a16207;
        }
    </style>
</head>

<body class="registrar-dashboard-page student-upload-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Upload Student Records';
            $pageEyebrow = 'Registrar uploads';
            include __DIR__ . '/includes/header.php'; ?><?php foreach ($errors as $error): ?>
                <div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i> <?= e($error) ?></div>
            <?php endforeach; ?><?php if ($uploadMessage): ?>
                <div class="alert alert-success"><?= e($uploadMessage) ?></div>
            <?php endif; ?><?php if ($report): ?>
                <section class="card">
                    <h2><i class="fa-solid fa-circle-check"></i> Student Import Completed</h2>
                    <div class="upload-stats"><strong>Total Records
                            <span><?= (int) $report['total'] ?></span></strong><strong>Successfully Added <span
                                class="success-text"><?= (int) $report['added'] ?></span></strong><strong>Duplicates
                            <span><?= (int) $report['duplicates'] ?></span></strong><strong>Invalid Records
                            <span><?= (int) $report['invalid'] ?></span></strong><strong>Failed Records
                            <span><?= (int) $report['failed'] ?></span></strong><strong>Total Available Students
                            <span><?= $totalAvailableStudents ?></span></strong></div>
                    <p><a class="btn btn-primary" href="manage_students.php"><i class="fa-solid fa-users"></i> View
                            Students</a> <a class="btn btn-secondary" href="upload_students.php"><i
                                class="fa-solid fa-upload"></i> Upload Another File</a> <a class="btn btn-secondary"
                            href="dashboard.php"><i class="fa-solid fa-arrow-left"></i> Back to
                            Dashboard</a><?php if (!empty($report['duplicate_rows']) || !empty($report['invalid_rows'])): ?>
                            <a class="btn btn-secondary" href="?download=errors"><i class="fa-solid fa-download"></i> Download
                                Error Report</a><?php endif; ?>
                    </p>
                    <?php if (!empty($report['duplicate_rows'])): ?>
                        <div class="import-report-section">
                            <h3><i class="fa-solid fa-copy"></i> Duplicate Students</h3>
                            <div class="report-table-wrap">
                                <table class="report-table">
                                    <thead>
                                        <tr>
                                            <th>CSV row</th>
                                            <th>Student ID</th>
                                            <th>Name</th>
                                            <th>Reason</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($report['duplicate_rows'] as $duplicateRow): ?>
                                            <tr>
                                                <td><?= (int) $duplicateRow['line'] ?></td>
                                                <td><code><?= e($duplicateRow['student_id']) ?></code></td>
                                                <td><?= e($duplicateRow['full_name']) ?></td>
                                                <td><?= e(implode('; ', $duplicateRow['problems'])) ?></td>
                                            </tr><?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($report['invalid_rows'])): ?>
                        <div class="import-report-section">
                            <h3><i class="fa-solid fa-triangle-exclamation"></i> Invalid Rows</h3>
                            <div class="report-table-wrap">
                                <table class="report-table">
                                    <thead>
                                        <tr>
                                            <th>CSV row</th>
                                            <th>Student ID</th>
                                            <th>Name</th>
                                            <th>Reason</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($report['invalid_rows'] as $invalidRow): ?>
                                            <tr>
                                                <td><?= (int) $invalidRow['line'] ?></td>
                                                <td><code><?= e($invalidRow['student_id']) ?></code></td>
                                                <td><?= e($invalidRow['full_name']) ?></td>
                                                <td><?= e(implode('; ', $invalidRow['problems'])) ?></td>
                                            </tr><?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </section><?php elseif ($preview): ?>
                <section class="section-header">
                    <div>
                        <h2>Review Student Import</h2>
                        <p>Check validated records before confirmation.</p>
                    </div><a class="btn btn-secondary" href="?download=errors"><i class="fa-solid fa-download"></i> Download
                        Error Report</a>
                </section>
                <div class="upload-stats card"><strong>Total Records
                        <span><?= (int) $summary['total'] ?></span></strong><strong>Valid Records <span
                            class="success-text"><?= (int) $summary['valid'] ?></span></strong><strong>Duplicate Records
                        <span><?= (int) $summary['duplicates'] ?></span></strong><strong>Invalid Records
                        <span><?= (int) $summary['invalid'] ?></span></strong><strong>Rows Missing Required Values
                        <span><?= (int) $summary['missing'] ?></span></strong></div>
                <section class="card">
                    <div style="overflow:auto">
                        <table>
                            <thead>
                                <tr>
                                    <th>Row</th><?php foreach (STUDENT_COLUMNS as $column): ?>
                                        <th><?= e(ucwords(str_replace('_', ' ', $column))) ?></th><?php endforeach; ?>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody><?php foreach ($preview['rows'] as $row): ?>
                                    <?php $rowStatusClass = $row['status'] === 'valid' ? 'status-good' : ($row['status'] === 'duplicate' ? 'status-warning' : 'status-bad'); ?>
                                    <tr>
                                        <td><?= (int) $row['line'] ?></td>
                                        <td><?= e($row['student_id']) ?></td>
                                        <td><?= e($row['full_name']) ?></td>
                                        <td><?= e($row['email']) ?></td>
                                        <td><?= e($row['gender']) ?></td>
                                        <td><?= e($row['college']) ?></td>
                                        <td><?= e($row['academic_year']) ?></td>
                                        <td><?= e($row['phone']) ?></td>
                                        <td><?= e($row['student_type']) ?></td>
                                        <td><span
                                                class="<?= $rowStatusClass ?>"><?= $row['status'] === 'valid' ? 'Valid' : e(implode('; ', $row['problems'])) ?></span>
                                        </td>
                                    </tr><?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <form method="post"><?= csrfField() ?><button class="btn btn-secondary" name="cancel_preview"><i
                                class="fa-solid fa-xmark"></i> Cancel</button><button class="btn btn-primary"
                            name="confirm_import" <?= $summary['valid'] < 1 ? 'disabled' : '' ?>><i
                                class="fa-solid fa-check"></i> Import Valid Records</button></form>
                </section><?php else: ?>
                <section class="section-header">
                    <div>
                        <h2>Student data upload</h2>
                        <p>Upload an Excel or CSV file containing student basic information. Academic results are uploaded
                            separately.
                        </p>
                    </div>
                </section>
                <section class="card">
                    <h2><i class="fa-solid fa-file-arrow-up"></i> Choose student file</h2>
                    <p>Accepted formats: .xlsx, .xls, .csv | Maximum file size: 5 GB</p>
                    <?php if (!studentSpreadsheetAvailable()): ?>
                        <p class="alert alert-danger">Excel support requires PhpSpreadsheet. Run
                            <code>composer require phpoffice/phpspreadsheet</code>; CSV uploads remain available.
                        </p>
                    <?php endif; ?>
                    <form method="post" enctype="multipart/form-data"><?= csrfField() ?><label for="studentFile">Excel or
                            CSV file</label><input class="form-control" type="file" id="studentFile" name="student_file"
                            accept=".xlsx,.xls,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,text/csv"
                            required>
                        <p><a class="btn btn-secondary" href="?download=template"><i class="fa-solid fa-download"></i>
                                <?= studentSpreadsheetAvailable() ? 'Download Student Excel Template' : 'Download Student CSV Template' ?></a>
                            <button class="btn btn-primary" type="submit"><i class="fa-solid fa-upload"></i> Submit and
                                Preview</button>
                        </p>
                    </form>
                </section>
                <section class="card">
                    <h2><i class="fa-solid fa-circle-info"></i> Upload Guidelines</h2>
                    <p class="guideline-intro">Your Excel or CSV header must contain these columns in this exact order:</p>
                    <div class="guideline-table-wrap">
                        <table class="guideline-table">
                            <thead>
                                <tr>
                                    <th>Column names</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (STUDENT_COLUMNS as $column): ?>
                                    <tr>
                                        <td><code><?= e($column) ?></code></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <ul>
                        <li>Keep the exact column names from the template.</li>
                        <li>Student ID and email must be unique.</li>
                        <li>Required: <code>student_id</code>, <code>full_name</code>, <code>email</code>,
                            <code>gender</code>, <code>academic_year</code>, and <code>student_type</code>.
                            <code>phone</code> is optional; for Freshman/First-Year students, <code>college</code> may be
                            empty until placement.
                        </li>
                        <li>Use: first_semester, full_first_year, or other_first_year.</li>
                        <li>Leave <code>college</code> blank for Freshman/First-Year students who have not been placed yet.
                            It will be stored as NULL.</li>
                        <li>Upload academic results separately through <a href="upload_results.php">Upload Results</a>.</li>
                    </ul>
                </section><?php endif; ?>
            <?php if ($uploadHistory): ?>
                <section class="card upload-history" aria-labelledby="uploadHistoryTitle">
                    <div class="upload-history-heading">
                        <div>
                            <p class="helper-text">Recorded uploads</p>
                            <h2 id="uploadHistoryTitle">Uploaded student files</h2>
                            <p class="helper-text">Removing an upload permanently deletes the student accounts created by
                                that file and their related records.</p>
                        </div>
                        <a class="btn btn-secondary" href="manage_students.php"><i class="fa-solid fa-users"></i> View
                            Students</a>
                    </div>
                    <div class="upload-history-table-wrap">
                        <table class="upload-history-table">
                            <thead>
                                <tr>
                                    <th>File name</th>
                                    <th>Uploaded by</th>
                                    <th>Date uploaded</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody><?php foreach ($uploadHistory as $upload): ?>
                                    <tr>
                                        <td><i class="fa-solid fa-file-csv" aria-hidden="true"></i>
                                            <?= e($upload['file_name']) ?>
                                        </td>
                                        <td><?= e($upload['full_name'] ?? 'Registrar Officer') ?></td>
                                        <td><?= e(date('d M Y, H:i', strtotime((string) $upload['uploaded_at']))) ?></td>
                                        <td>
                                            <form method="post"
                                                onsubmit="return confirm('Permanently remove this upload and all student accounts created by it, including their results, choices, placements, appeals, and notifications? This cannot be undone.');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="upload_id" value="<?= (int) $upload['id'] ?>">
                                                <button class="btn btn-secondary" type="submit" name="delete_upload"
                                                    value="1">Remove</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
</body>

</html>