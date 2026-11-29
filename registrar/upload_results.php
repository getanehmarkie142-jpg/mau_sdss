<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/academic_results.php';
require_once __DIR__ . '/../includes/csrf.php';
ensureRole('registrar_officer');
$user = getCurrentUser();
$message = '';
$errors = [];
$totalRecords = 0;
$imported = 0;
$updated = 0;
$skipped = 0;
$seenStudentIds = [];
const RESULT_COLUMNS = ['student_id', 'student_type', 'sgpa', 'cgpa', 'esslce_score', 'remedial_score', 'coc_score', 'disability', 'minority'];
const MAX_RESULT_UPLOAD_BYTES = 15 * 1024 * 1024;

class ResultUploadValidationException extends RuntimeException
{
}

function resolveUploadUploaderId(PDO $pdo, mixed $currentUserId): int
{
    $candidateId = (int) ($currentUserId ?? 0);
    if ($candidateId > 0) {
        $userCheck = $pdo->prepare('SELECT id FROM users WHERE id = :id LIMIT 1');
        $userCheck->execute([':id' => $candidateId]);
        if ($userCheck->fetchColumn() !== false) {
            return $candidateId;
        }
    }

    $fallback = $pdo->prepare(
        "SELECT id FROM users WHERE role IN ('registrar_officer', 'registrar', 'admin') ORDER BY id ASC LIMIT 1"
    );
    $fallback->execute();
    $fallbackUserId = $fallback->fetchColumn();
    if ($fallbackUserId !== false && $fallbackUserId !== null) {
        return (int) $fallbackUserId;
    }

    throw new RuntimeException('No valid registrar account is available to log this upload.');
}

function normalizeStudentIdForResult(mixed $value): string
{
    $normalized = trim((string) ($value ?? ''));
    $normalized = preg_replace('/^\xEF\xBB\xBF/', '', $normalized) ?? $normalized;
    $normalized = preg_replace('/[\r\n\t]+/', '', $normalized) ?? $normalized;
    $normalized = preg_replace('/\s+/', '', $normalized) ?? $normalized;
    $normalized = str_replace(['-', '_'], '/', $normalized);
    $normalized = preg_replace('#/+#', '/', $normalized) ?? $normalized;
    return strtoupper(trim($normalized, '/'));
}

function resultUploadContainsNullByte(string $path): bool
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

function resultSpreadsheetAvailable(): bool
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }
    return class_exists('PhpOffice\\PhpSpreadsheet\\IOFactory');
}

function readResultUploadTable(string $path, string $extension): array
{
    if ($extension === 'csv') {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ResultUploadValidationException('Unable to open the uploaded CSV file.');
        }
        try {
            $first = (string) fgets($handle);
            $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
            rewind($handle);
            $table = [];
            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                $table[] = $row;
            }
            return $table;
        } finally {
            fclose($handle);
        }
    }

    if (!resultSpreadsheetAvailable()) {
        throw new ResultUploadValidationException('Excel support is not installed. Run: composer require phpoffice/phpspreadsheet');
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
    } catch (Throwable) {
        throw new ResultUploadValidationException('Invalid or corrupted Excel file. Check that the workbook can be opened.');
    }
}

function resultRowIsEmpty(array $values): bool
{
    foreach ($values as $value) {
        if (trim((string) ($value ?? '')) !== '') {
            return false;
        }
    }
    return true;
}

function resultUploadCounts(array $rows): array
{
    $counts = ['total' => count($rows), 'valid' => 0, 'invalid' => 0, 'duplicates' => 0, 'missing' => 0];
    foreach ($rows as $row) {
        foreach ($row['problems'] as $problem) {
            if (str_contains(strtolower($problem), 'missing')) {
                $counts['missing']++;
                break;
            }
        }
        $counts[$row['status'] === 'valid' ? 'valid' : ($row['status'] === 'duplicate' ? 'duplicates' : 'invalid')]++;
    }
    return $counts;
}

function resultUploadMimeIsValid(string $path, string $extension, string $mime): bool
{
    $signature = file_get_contents($path, false, null, 0, 8);
    if ($signature === false) {
        return false;
    }
    if ($extension === 'csv') {
        return !resultUploadContainsNullByte($path) && in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'], true);
    }
    if ($extension === 'xlsx') {
        return str_starts_with($signature, 'PK') && in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/octet-stream'], true);
    }
    return str_starts_with($signature, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") && in_array($mime, ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/octet-stream'], true);
}

function parseResultUpload(string $path, string $extension, PDO $pdo): array
{
    $table = readResultUploadTable($path, $extension);
    $header = array_shift($table);
    if ($header === null || resultRowIsEmpty($header)) {
        throw new ResultUploadValidationException('The uploaded result file is empty.');
    }
    $aliases = [
        'first_semester_sgpa' => 'sgpa',
        'other_first_year_gpa' => 'cgpa',
        'esslce_average_score' => 'esslce_score',
        'esslce_result' => 'esslce_score',
        'remedial_result' => 'remedial_score',
        'coc_result' => 'coc_score',
    ];
    $columns = array_map(static function ($column) use ($aliases): string {
        $column = strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $column) ?? (string) $column));
        return $aliases[$column] ?? $column;
    }, $header);
    if ($columns !== RESULT_COLUMNS) {
        $missing = array_diff(RESULT_COLUMNS, $columns);
        if ($missing) {
            throw new ResultUploadValidationException('Missing required column: ' . implode(', ', $missing) . '.');
        }
        throw new ResultUploadValidationException('Result columns and order must be: ' . implode(', ', RESULT_COLUMNS) . '.');
    }

    $studentStmt = $pdo->prepare(
        "SELECT s.user_id FROM students s INNER JOIN users u ON u.id = s.user_id
         WHERE UPPER(REPLACE(REPLACE(REPLACE(s.student_id, ' ', ''), '-', '/'), '_', '/')) = :student_id_norm
           AND u.role = 'student' LIMIT 1"
    );
    $existingResultStmt = $pdo->prepare('SELECT id FROM student_academic_results WHERE student_id = :student_id LIMIT 1');
    $seenIds = [];
    $rows = [];
    foreach ($table as $index => $values) {
        $line = $index + 2;
        if (resultRowIsEmpty($values)) {
            continue;
        }
        $values = array_pad($values, count(RESULT_COLUMNS), '');
        $data = array_combine(RESULT_COLUMNS, array_slice($values, 0, count(RESULT_COLUMNS)));
        $row = [
            'line' => $line,
            'student_id' => trim((string) ($data['student_id'] ?? '')),
            'student_type' => strtolower(trim((string) ($data['student_type'] ?? ''))),
            'problems' => [],
            'status' => 'valid',
            'academic_data' => null,
            'student_user_id' => null,
        ];
        if ($row['student_id'] === '') {
            $row['problems'][] = 'Missing required student_id';
        }
        if (count($values) > count(RESULT_COLUMNS) && !resultRowIsEmpty(array_slice($values, count(RESULT_COLUMNS)))) {
            $row['problems'][] = 'Unexpected extra columns in this row';
        }

        $acceptedTypes = ['first_semester', 'other_first_year', 'full_first_year', 'first_year', 'regular', 'extension', 'transfer', 'transfer_student', 'remedial'];
        $typeKey = strtolower(trim(preg_replace('/[^a-z_]+/', '_', $row['student_type']) ?? $row['student_type']));
        $typeKey = trim($typeKey, '_');
        if (!in_array($typeKey, $acceptedTypes, true)) {
            $row['problems'][] = 'Invalid student_type';
        } else {
            $row['student_type'] = normalizeResultStudentType($typeKey);
        }

        $scores = [];
        foreach (['sgpa' => 4.0, 'cgpa' => 4.0, 'esslce_score' => 100.0, 'remedial_score' => 100.0, 'coc_score' => 30.0] as $key => $maximum) {
            $raw = trim((string) ($data[$key] ?? ''));
            if ($raw === '') {
                $scores[$key] = 0.0;
                continue;
            }
            $numeric = str_replace(',', '.', $raw);
            if (!is_numeric($numeric) || !is_finite((float) $numeric)) {
                $row['problems'][] = 'Invalid ' . strtoupper(str_replace('_score', '', $key));
                continue;
            }
            $scores[$key] = (float) $numeric;
            if ($scores[$key] < 0 || $scores[$key] > $maximum) {
                $row['problems'][] = strtoupper(str_replace('_score', '', $key)) . ' must be between 0 and ' . (int) $maximum;
            }
        }
        $scores += ['sgpa' => 0.0, 'cgpa' => 0.0, 'esslce_score' => 0.0, 'remedial_score' => 0.0, 'coc_score' => 0.0];
        $disability = parseYesNoFlag($data['disability'] ?? null);
        $minority = parseYesNoFlag($data['minority'] ?? null);
        if ($disability === null) {
            $row['problems'][] = 'Disability must contain an accepted yes/no value';
        }
        if ($minority === null) {
            $row['problems'][] = 'Minority must contain an accepted yes/no value';
        }
        if ($row['student_type'] === 'first_semester' && $scores['cgpa'] != 0.0) {
            $row['problems'][] = 'CGPA must be 0 for first_semester students';
        }
        if ($row['student_type'] === 'other_first_year' && $scores['sgpa'] != 0.0) {
            $row['problems'][] = 'SGPA must be 0 for other_first_year students';
        }
        $entranceType = $scores['esslce_score'] > 0 ? 'esslce' : 'remedial';
        if ($entranceType === 'esslce' && $scores['remedial_score'] != 0.0) {
            $row['problems'][] = 'Remedial score must be 0 when ESSLCE is used';
        }
        if ($entranceType === 'remedial' && $scores['esslce_score'] != 0.0) {
            $row['problems'][] = 'ESSLCE score must be 0 when remedial is used';
        }

        $studentKey = normalizeStudentIdForResult($row['student_id']);
        if ($studentKey !== '') {
            if (isset($seenIds[$studentKey])) {
                $row['problems'][] = 'Duplicate student ID in this file';
            }
            $seenIds[$studentKey] = true;
            $studentStmt->execute([':student_id_norm' => $studentKey]);
            $studentUserId = $studentStmt->fetchColumn();
            if ($studentUserId === false) {
                $row['problems'][] = 'Unknown Student ID';
            } else {
                $row['student_user_id'] = (int) $studentUserId;
                $existingResultStmt->execute([':student_id' => (int) $studentUserId]);
                if ($existingResultStmt->fetchColumn() !== false) {
                    $row['problems'][] = 'Academic result already exists';
                }
            }
        }

        if (!$row['problems']) {
            $input = [
                'student_type' => $row['student_type'],
                'entrance_type' => $entranceType,
                'first_semester_sgpa' => $scores['sgpa'],
                'other_first_year_gpa' => $scores['cgpa'],
                'esslce_average_score' => $scores['esslce_score'],
                'esslce_result' => $scores['esslce_score'],
                'remedial_result' => $scores['remedial_score'],
                'coc_result' => $scores['coc_score'],
                'total_score' => '0',
                'merit_score' => '0',
            ];
            $validation = validateAcademicResultInput($input);
            if ($validation['errors']) {
                $row['problems'] = array_merge($row['problems'], $validation['errors']);
            } else {
                $academicData = $validation['data'];
                $academicData['disability'] = $disability;
                $academicData['minority'] = $minority;
                $academicData['esslce_raw_score'] = $scores['esslce_score'];
                $academicData['esslce_max_score'] = 100.0;
                $academicData['merit_score'] = calculateMeritScoreFromAcademicData($academicData);
                $academicData['total_score'] = $academicData['merit_score'];
                $row['academic_data'] = $academicData;
            }
        }
        if ($row['problems']) {
            $row['status'] = in_array('Duplicate student ID in this file', $row['problems'], true) || in_array('Academic result already exists', $row['problems'], true) ? 'duplicate' : 'invalid';
        }
        $rows[] = $row;
    }
    return $rows;
}

function removeStagedResultFile(?string $path): void
{
    if ($path && str_starts_with(basename($path), 'mau-result-upload-') && dirname($path) === sys_get_temp_dir() && is_file($path)) {
        @unlink($path);
    }
}

$preview = $_SESSION['result_upload_preview'] ?? null;
if ($preview && time() - (int) ($preview['created_at'] ?? 0) > 7200) {
    removeStagedResultFile($preview['staged_path'] ?? null);
    unset($_SESSION['result_upload_preview']);
    $preview = null;
}
$report = null;
$message = '';
$resultColumns = RESULT_COLUMNS;
if (($_GET['download'] ?? '') === 'template') {
    if (resultSpreadsheetAvailable()) {
        $spreadsheetClass = 'PhpOffice\\PhpSpreadsheet\\Spreadsheet';
        $writerClass = 'PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx';
        $spreadsheet = new $spreadsheetClass();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([RESULT_COLUMNS, ['RAM/1001/15', 'first_semester', 0, 0, 0, 0, 0, 'no', 'no']], null, 'A1');
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode('@');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="result_upload_template.xlsx"');
        (new $writerClass($spreadsheet))->save('php://output');
        $spreadsheet->disconnectWorksheets();
    } else {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="result_upload_template.csv"');
        $out = fopen('php://output', 'wb');
        fputcsv($out, RESULT_COLUMNS);
        fputcsv($out, ['RAM/1001/15', 'first_semester', 0, 0, 0, 0, 0, 'no', 'no']);
        fclose($out);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $errors[] = 'Invalid request token. Please refresh the page and try again.';
    } elseif (isset($_POST['cancel_preview'])) {
        removeStagedResultFile($preview['staged_path'] ?? null);
        unset($_SESSION['result_upload_preview']);
        $preview = null;
    } elseif (isset($_POST['confirm_import'])) {
        $preview = $_SESSION['result_upload_preview'] ?? null;
        $stagedPath = is_array($preview) ? (string) ($preview['staged_path'] ?? '') : '';
        if (!$preview || !is_file($stagedPath) || time() - (int) ($preview['created_at'] ?? 0) > 7200) {
            removeStagedResultFile($stagedPath);
            unset($_SESSION['result_upload_preview']);
            $preview = null;
            $errors[] = 'Your preview expired. Please upload the file again.';
        } else {
            $pdo = null;
            try {
                $fileContent = file_get_contents($stagedPath);
                if ($fileContent === false || strlen($fileContent) > MAX_RESULT_UPLOAD_BYTES) {
                    throw new RuntimeException('The staged file is unavailable or exceeds the upload limit.');
                }
                $pdo = getPDO();
                $pdo->beginTransaction();
                $uploaderId = resolveUploadUploaderId($pdo, $user['id'] ?? null);
                $fileLogStmt = $pdo->prepare('INSERT INTO result_uploads (file_name, file_hash, file_content, uploaded_by) VALUES (:file_name, :file_hash, :file_content, :uploaded_by)');
                $fileLogStmt->bindValue(':file_name', basename((string) $preview['name']));
                $fileLogStmt->bindValue(':file_hash', (string) $preview['hash']);
                $fileLogStmt->bindValue(':file_content', $fileContent, PDO::PARAM_LOB);
                $fileLogStmt->bindValue(':uploaded_by', $uploaderId, PDO::PARAM_INT);
                $fileLogStmt->execute();
                $uploadLogId = (int) $pdo->lastInsertId();
                $studentStmt = $pdo->prepare("SELECT s.user_id FROM students s INNER JOIN users u ON u.id = s.user_id WHERE UPPER(REPLACE(REPLACE(REPLACE(s.student_id, ' ', ''), '-', '/'), '_', '/')) = :student_id_norm AND u.role = 'student' LIMIT 1 FOR UPDATE");
                $existingResultStmt = $pdo->prepare('SELECT id FROM student_academic_results WHERE student_id = :student_id LIMIT 1 FOR UPDATE');
                $imported = 0;
                $skipped = 0;
                foreach ($preview['rows'] as $row) {
                    if ($row['status'] !== 'valid') {
                        $skipped++;
                        continue;
                    }
                    $studentKey = normalizeStudentIdForResult($row['student_id']);
                    $studentStmt->execute([':student_id_norm' => $studentKey]);
                    $studentUserId = $studentStmt->fetchColumn();
                    if ($studentUserId === false) {
                        $skipped++;
                        $row['problems'][] = 'Unknown Student ID at confirmation';
                        $row['status'] = 'invalid';
                        continue;
                    }
                    $existingResultStmt->execute([':student_id' => (int) $studentUserId]);
                    if ($existingResultStmt->fetchColumn() !== false) {
                        $skipped++;
                        $row['problems'][] = 'Academic result already exists at confirmation';
                        $row['status'] = 'duplicate';
                        continue;
                    }
                    saveAcademicResult($pdo, (int) $studentUserId, $row['academic_data']);
                    $imported++;
                }
                $pdo->prepare('UPDATE result_uploads SET imported_records = :imported, skipped_records = :skipped WHERE id = :id')->execute([
                    ':imported' => $imported,
                    ':skipped' => $skipped,
                    ':id' => $uploadLogId,
                ]);
                $pdo->commit();
                $totalRecords = (int) $preview['counts']['total'];
                $message = "Total Records: {$totalRecords}. Imported: {$imported}. Skipped: {$skipped}.";
                $report = ['rows' => $preview['rows'], 'counts' => $preview['counts']];
                removeStagedResultFile($stagedPath);
                unset($_SESSION['result_upload_preview']);
                $preview = null;
            } catch (Throwable $exception) {
                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Registrar result import failed: ' . $exception->getMessage());
                $errors[] = 'The import failed and no result records were saved. Please try again or contact support.';
            }
        }
    } elseif (isset($_FILES['result_file'])) {
        $file = $_FILES['result_file'];
        $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errors[] = 'Please choose a valid Excel or CSV file.';
        } elseif (!in_array($extension, ['csv', 'xls', 'xlsx'], true)) {
            $errors[] = 'Unsupported file type. Upload an .xlsx, .xls, or .csv file.';
        } elseif ((int) $file['size'] > MAX_RESULT_UPLOAD_BYTES) {
            $errors[] = 'The result file must be 15 MB or smaller.';
        } elseif (!is_uploaded_file((string) $file['tmp_name']) || !is_file((string) $file['tmp_name']) || !is_readable((string) $file['tmp_name'])) {
            $errors[] = 'The uploaded file is unavailable or invalid.';
        } else {
            try {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']) ?: '';
                if (!resultUploadMimeIsValid((string) $file['tmp_name'], $extension, $mime)) {
                    throw new ResultUploadValidationException('The file extension does not match a supported Excel or CSV file.');
                }
                if (in_array($extension, ['xls', 'xlsx'], true) && !resultSpreadsheetAvailable()) {
                    throw new ResultUploadValidationException('Excel support is not installed. Run: composer require phpoffice/phpspreadsheet');
                }
                $pdo = getPDO();
                $rows = parseResultUpload((string) $file['tmp_name'], $extension, $pdo);
                if (!$rows) {
                    throw new ResultUploadValidationException('The file contains no result records.');
                }
                removeStagedResultFile($preview['staged_path'] ?? null);
                $stagedPath = tempnam(sys_get_temp_dir(), 'mau-result-upload-');
                if ($stagedPath === false || !copy((string) $file['tmp_name'], $stagedPath)) {
                    throw new ResultUploadValidationException('Unable to securely stage the uploaded file for confirmation.');
                }
                chmod($stagedPath, 0600);
                $fileHash = hash_file('sha256', $stagedPath);
                if ($fileHash === false) {
                    throw new ResultUploadValidationException('Unable to validate the uploaded file.');
                }
                $preview = [
                    'name' => basename((string) $file['name']),
                    'hash' => $fileHash,
                    'staged_path' => $stagedPath,
                    'created_at' => time(),
                    'rows' => $rows,
                    'counts' => resultUploadCounts($rows),
                ];
                $_SESSION['result_upload_preview'] = $preview;
            } catch (Throwable $exception) {
                if (isset($stagedPath) && is_string($stagedPath)) {
                    removeStagedResultFile($stagedPath);
                }
                error_log('Registrar result file validation failed: ' . $exception->getMessage());
                $errors[] = $exception instanceof ResultUploadValidationException
                    ? $exception->getMessage()
                    : 'The result file could not be checked against student records. Please try again later.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Upload Results | Registrar Dashboard | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
    <style>
        .registrar-dashboard-page .status-good { color: #15803d; }
        .registrar-dashboard-page .status-warning { color: #a16207; }
        .registrar-dashboard-page .status-bad { color: #b91c1c; }
        .form-label {
            display: block;
            margin-bottom: 8px;
        }

        .form-control {
            width: 100%;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .mb-3 {
            margin-bottom: 16px;
        }

        .btn {
            border: 0;
            border-radius: 8px;
            padding: 11px 16px;
            cursor: pointer;
        }

        .btn-primary {
            background: var(--primary);
            color: #fff;
        }

        .alert {
            margin: 16px 0;
            padding: 12px 16px;
            border-radius: 8px;
        }

        .alert-success {
            background: #dcfce7;
            color: #166534;
        }

        .alert-danger {
            background: #fee2e2;
            color: #991b1b;
        }
    </style>
</head>

<body class="registrar-dashboard-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Upload Student Results';
            $pageEyebrow = 'Registrar uploads';
            include __DIR__ . '/includes/header.php'; ?>
            <section class="section-header">
                <h2>Result uploads</h2>
                <p>Upload student result files to update academic records.</p>
            </section>
            <?php if ($message): ?>
                <div class="alert alert-success" role="status">
                    <strong>Upload complete</strong>
                    <div>Total Records: <?php echo $totalRecords; ?> | Imported: <?php echo $imported; ?> | Updated:
                        <?php echo $updated; ?> | Skipped: <?php echo $skipped; ?> | Errors: <?php echo count($errors); ?>
                    </div>
                </div><?php endif; ?>
            <?php foreach ($errors as $uploadError): ?>
                <div class="alert alert-danger" role="alert">
                    <?php echo htmlspecialchars($uploadError, ENT_QUOTES, 'UTF-8'); ?>
                </div><?php endforeach; ?>
            <?php if ($report): ?>
                <div class="alert alert-success" role="status">Import finished. Previously stored academic results were not overwritten.</div>
            <?php endif; ?>
            <?php if ($preview || $report): ?>
                <?php $displayPreview = $preview ?? $report; $displayCounts = $displayPreview['counts']; ?>
                <section class="card" aria-labelledby="resultPreviewTitle">
                    <h2 id="resultPreviewTitle">Review result import</h2>
                    <p><?= htmlspecialchars((string) ($displayPreview['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
                    <div class="upload-stats">
                        <strong>Total rows <span><?= (int) $displayCounts['total'] ?></span></strong>
                        <strong>Valid <span class="success-text"><?= (int) $displayCounts['valid'] ?></span></strong>
                        <strong>Invalid <span><?= (int) $displayCounts['invalid'] ?></span></strong>
                        <strong>Duplicates <span><?= (int) $displayCounts['duplicates'] ?></span></strong>
                        <strong>Rows Missing Required Values <span><?= (int) $displayCounts['missing'] ?></span></strong>
                    </div>
                    <div style="overflow:auto">
                        <table>
                            <thead><tr><th>Row</th><th>Student ID</th><th>Status</th><th>Validation details</th></tr></thead>
                            <tbody>
                                <?php foreach ($displayPreview['rows'] as $row): ?>
                                    <?php $rowClass = $row['status'] === 'valid' ? 'status-good' : ($row['status'] === 'duplicate' ? 'status-warning' : 'status-bad'); ?>
                                    <tr>
                                        <td><?= (int) $row['line'] ?></td>
                                        <td><code><?= htmlspecialchars((string) $row['student_id'], ENT_QUOTES, 'UTF-8') ?></code></td>
                                        <td><span class="<?= $rowClass ?>"><?= htmlspecialchars(ucfirst((string) $row['status']), ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td><?= htmlspecialchars($row['problems'] ? implode('; ', $row['problems']) : 'Ready to import', ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($preview): ?>
                        <form method="post" class="mb-3"><?= csrfField() ?>
                            <button class="btn" type="submit" name="cancel_preview"><i class="fa-solid fa-xmark"></i> Cancel</button>
                            <button class="btn btn-primary" type="submit" name="confirm_import" <?= $displayCounts['valid'] < 1 ? 'disabled' : '' ?>><i class="fa-solid fa-check"></i> Import valid records</button>
                        </form>
                    <?php endif; ?>
                </section>
            <?php else: ?>
                <div class="card table-card">
                    <form method="post" enctype="multipart/form-data">
                        <?php echo csrfField(); ?>
                        <div class="mb-3">
                            <label for="resultFile" class="form-label">Upload Excel or CSV file</label>
                            <input class="form-control" type="file" id="resultFile" name="result_file"
                                accept=".xlsx,.xls,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,text/csv" required>
                            <p class="helper-text">Supported formats: .xlsx, .xls, .csv. Maximum file size: 15 MB.</p>
                        </div>
                        <?php if (!resultSpreadsheetAvailable()): ?><p class="alert alert-danger">Excel support requires PhpSpreadsheet. Run <code>composer require phpoffice/phpspreadsheet</code>; CSV uploads remain available.</p><?php endif; ?>
                        <p><a class="btn" href="?download=template"><i class="fa-solid fa-download"></i> <?= resultSpreadsheetAvailable() ? 'Download Results Excel Template' : 'Download Results CSV Template' ?></a>
                            <button class="btn btn-primary" type="submit"><i class="fa-solid fa-upload"></i> Upload and preview</button></p>
                    </form>
                </div>
                <section class="card result-header" aria-labelledby="resultHeaderTitle">
                    <div class="result-header-heading">
                        <div>
                            <p class="helper-text">Excel and CSV format</p>
                            <h2 id="resultHeaderTitle">Result file header columns</h2>
                        </div>
                        <i class="fa-solid fa-file-csv" aria-hidden="true"></i>
                    </div>
                    <code class="result-header-columns">student_id,student_type,sgpa,cgpa,esslce_score,remedial_score,coc_score,disability,minority</code>
                    <p class="helper-text">Student type: first_semester or other_first_year (existing aliases are accepted). SGPA/CGPA range: 0-4; ESSLCE/remedial: 0-100; CoC: 0-30. Blank score cells are treated as zero by the current academic rules. Disability and minority must use accepted yes/no values. An existing result is reported as a duplicate and is not updated.</p>
                </section>
            <?php endif; ?>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
    <script src="../assets/js/dashboard.js"></script>
</body>

</html>