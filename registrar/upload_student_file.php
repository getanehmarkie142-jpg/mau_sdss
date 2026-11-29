<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/academic_results.php';
require_once __DIR__ . '/../includes/security.php';
ensureRole('registrar_officer');
ensureSessionStarted();
$user = getCurrentUser();

const UNIFIED_UPLOAD_MAX_BYTES = 15 * 1024 * 1024;
const UNIFIED_UPLOAD_COLUMNS = [
    'student_id',
    'full_name',
    'email',
    'gender',
    'college',
    'academic_year',
    'phone',
    'student_type',
    'sgpa',
    'cgpa',
    'esslce_score',
    'remedial_score',
    'coc_score',
    'disability',
    'minority',
];
const UNIFIED_STUDENT_TYPES = ['first_semester', 'full_first_year', 'other_first_year'];

class UnifiedUploadValidationException extends RuntimeException
{
}

function unifiedSpreadsheetAvailable(): bool
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }
    return class_exists('PhpOffice\\PhpSpreadsheet\\IOFactory');
}

function unifiedUploadHasNullByte(string $path): bool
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

function unifiedReadTable(string $path, string $extension): array
{
    if ($extension === 'csv') {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new UnifiedUploadValidationException('Unable to open the uploaded CSV file.');
        }
        try {
            $firstLine = (string) fgets($handle);
            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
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

    if (!unifiedSpreadsheetAvailable()) {
        throw new UnifiedUploadValidationException('Excel support is not installed. Run: composer require phpoffice/phpspreadsheet');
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
        throw new UnifiedUploadValidationException('Invalid or corrupted Excel file. Check that the workbook can be opened.');
    }
}

function unifiedRowIsEmpty(array $values): bool
{
    foreach ($values as $value) {
        if (trim((string) ($value ?? '')) !== '') {
            return false;
        }
    }
    return true;
}

function normalizeUnifiedStudentType(string $value): ?string
{
    $normalized = strtolower(trim($value));
    $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? $normalized;
    $normalized = trim($normalized, '_');
    $aliases = [
        'first_semester' => 'first_semester',
        'full_first_year' => 'full_first_year',
        'other_first_year' => 'other_first_year',
        'first_year' => 'other_first_year',
        'regular' => 'other_first_year',
        'extension' => 'other_first_year',
        'transfer' => 'other_first_year',
        'transfer_student' => 'other_first_year',
        'remedial' => 'other_first_year',
    ];
    return $aliases[$normalized] ?? null;
}

function normalizeUnifiedGender(string $value): ?string
{
    $normalized = strtolower(trim($value));
    $aliases = ['male' => 'male', 'm' => 'male', 'female' => 'female', 'f' => 'female', 'other' => 'other'];
    return $aliases[$normalized] ?? null;
}

function unifiedAddProblem(array &$row, string $field, string $reason, mixed $originalValue): void
{
    $value = trim((string) ($originalValue ?? ''));
    $displayValue = $value === '' ? '(blank)' : "'{$value}'";
    $row['problems'][] = "{$field}: {$reason} Received {$displayValue}.";
}

function unifiedDuplicateProblems(array $row): bool
{
    foreach ($row['problems'] as $problem) {
        $problem = strtolower((string) $problem);
        if (str_contains($problem, 'duplicate') || str_contains($problem, 'already exists') || str_contains($problem, 'existing student')) {
            return true;
        }
    }
    return false;
}

function unifiedCounts(array $rows): array
{
    $counts = ['total' => count($rows), 'valid' => 0, 'invalid' => 0, 'duplicates' => 0, 'missing' => 0];
    foreach ($rows as $row) {
        if ($row['status'] === 'valid') {
            $counts['valid']++;
        } elseif ($row['status'] === 'duplicate') {
            $counts['duplicates']++;
        } else {
            $counts['invalid']++;
        }
        foreach ($row['problems'] as $problem) {
            if (str_contains(strtolower($problem), 'missing')) {
                $counts['missing']++;
                break;
            }
        }
    }
    return $counts;
}

function unifiedUploadMimeIsValid(string $path, string $extension, string $mime): bool
{
    $signature = file_get_contents($path, false, null, 0, 8);
    if ($signature === false) {
        return false;
    }
    if ($extension === 'csv') {
        return !unifiedUploadHasNullByte($path) && in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'], true);
    }
    if ($extension === 'xlsx') {
        return str_starts_with($signature, 'PK') && in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/octet-stream'], true);
    }
    return str_starts_with($signature, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") && in_array($mime, ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/octet-stream'], true);
}

function unifiedCharacterLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function validateUnifiedRows(array $table, PDO $pdo): array
{
    $header = array_shift($table);
    if ($header === null || unifiedRowIsEmpty($header)) {
        throw new UnifiedUploadValidationException('The uploaded file is empty.');
    }
    $columns = array_map(static function ($column): string {
        $column = trim((string) $column);
        $column = preg_replace('/^\xEF\xBB\xBF/', '', $column) ?? $column;
        return strtolower($column);
    }, $header);
    if ($columns !== UNIFIED_UPLOAD_COLUMNS) {
        $missing = array_values(array_diff(UNIFIED_UPLOAD_COLUMNS, $columns));
        if ($missing) {
            throw new UnifiedUploadValidationException('Missing required column: ' . implode(', ', $missing) . '.');
        }
        $unexpected = array_values(array_diff($columns, UNIFIED_UPLOAD_COLUMNS));
        if ($unexpected) {
            throw new UnifiedUploadValidationException('Unexpected column: ' . implode(', ', $unexpected) . '.');
        }
        throw new UnifiedUploadValidationException('Column names and order must be: ' . implode(', ', UNIFIED_UPLOAD_COLUMNS) . '.');
    }

    $studentCheck = $pdo->prepare("SELECT 1 FROM students WHERE UPPER(REPLACE(student_id, ' ', '')) = :student_id LIMIT 1");
    $identityCheck = $pdo->prepare('SELECT username, email FROM users WHERE username = :username OR LOWER(TRIM(email)) = LOWER(TRIM(:email))');
    $collegeCheck = $pdo->prepare("SELECT 1 FROM colleges WHERE status = 'active' AND LOWER(TRIM(college_name)) = LOWER(TRIM(:college)) LIMIT 1");
    $seenIds = [];
    $seenEmails = [];
    $rows = [];

    foreach ($table as $index => $values) {
        $line = $index + 2;
        if (unifiedRowIsEmpty($values)) {
            continue;
        }
        $extraValues = array_slice($values, count($columns));
        $hasExtraValues = !unifiedRowIsEmpty($extraValues);
        $values = array_slice(array_pad($values, count(UNIFIED_UPLOAD_COLUMNS), ''), 0, count(UNIFIED_UPLOAD_COLUMNS));
        $originalData = array_combine(UNIFIED_UPLOAD_COLUMNS, array_map(static fn($value): string => (string) ($value ?? ''), $values));
        $data = array_map(static fn(string $value): string => trim($value), $originalData);
        $data['email'] = strtolower($data['email']);
        $gender = normalizeUnifiedGender($data['gender']);
        $studentType = normalizeUnifiedStudentType($data['student_type']);
        if ($gender !== null) {
            $data['gender'] = $gender;
        }
        if ($studentType !== null) {
            $data['student_type'] = $studentType;
        }
        $row = ['line' => $line, 'values' => $data, 'original_values' => $originalData, 'problems' => [], 'status' => 'valid', 'academic_data' => null];
        if ($hasExtraValues) {
            unifiedAddProblem($row, 'file', 'Unexpected extra values after the required columns', implode(', ', $extraValues));
        }

        foreach (['student_id' => 50, 'full_name' => 150, 'email' => 150, 'college' => 150, 'academic_year' => 50, 'phone' => 50] as $field => $maximum) {
            if (unifiedCharacterLength($data[$field]) > $maximum) {
                unifiedAddProblem($row, $field, "Value exceeds the {$maximum}-character limit", $originalData[$field]);
            }
        }
        foreach (UNIFIED_UPLOAD_COLUMNS as $column) {
            if (preg_match('//u', $originalData[$column]) !== 1) {
                unifiedAddProblem($row, $column, 'Invalid UTF-8 text', $originalData[$column]);
            }
        }

        if ($data['student_id'] === '') {
            unifiedAddProblem($row, 'student_id', 'Required value is missing', $originalData['student_id']);
        }
        if ($data['full_name'] === '') {
            unifiedAddProblem($row, 'full_name', 'Required value is missing', $originalData['full_name']);
        }
        if ($data['email'] === '') {
            unifiedAddProblem($row, 'email', 'Required value is missing', $originalData['email']);
        } elseif (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            unifiedAddProblem($row, 'email', 'Invalid email format', $originalData['email']);
        }
        if ($gender === null) {
            unifiedAddProblem($row, 'gender', 'Invalid value; use male, female, or other', $originalData['gender']);
        }
        if ($data['academic_year'] === '') {
            unifiedAddProblem($row, 'academic_year', 'Required value is missing', $originalData['academic_year']);
        }
        if ($studentType === null) {
            unifiedAddProblem($row, 'student_type', 'Invalid value; use first_semester, full_first_year, or other_first_year', $originalData['student_type']);
        }

        $idKey = strtoupper(preg_replace('/\s+/', '', $data['student_id']) ?? $data['student_id']);
        if ($idKey !== '') {
            if (isset($seenIds[$idKey])) {
                unifiedAddProblem($row, 'student_id', 'Duplicate value in this file', $originalData['student_id']);
            }
            $seenIds[$idKey] = true;
            $studentCheck->execute([':student_id' => $idKey]);
            if ($studentCheck->fetchColumn() !== false) {
                unifiedAddProblem($row, 'student_id', 'Student ID already exists in the database', $originalData['student_id']);
            }
        }
        if ($data['email'] !== '') {
            if (isset($seenEmails[$data['email']])) {
                unifiedAddProblem($row, 'email', 'Duplicate value in this file', $originalData['email']);
            }
            $seenEmails[$data['email']] = true;
            $identityCheck->execute([':username' => $data['student_id'], ':email' => $data['email']]);
            foreach ($identityCheck->fetchAll(PDO::FETCH_ASSOC) as $identity) {
                if (strcasecmp((string) $identity['username'], $data['student_id']) === 0) {
                    unifiedAddProblem($row, 'student_id', 'Student username already exists', $originalData['student_id']);
                }
                if (strcasecmp((string) $identity['email'], $data['email']) === 0) {
                    unifiedAddProblem($row, 'email', 'Email already exists', $originalData['email']);
                }
            }
        }
        if ($data['college'] !== '') {
            $collegeCheck->execute([':college' => $data['college']]);
            if ($collegeCheck->fetchColumn() === false) {
                unifiedAddProblem($row, 'college', 'College does not exist or is inactive', $originalData['college']);
            }
        }

        $scores = [];
        foreach (['sgpa' => 4.0, 'cgpa' => 4.0, 'esslce_score' => 100.0, 'remedial_score' => 100.0, 'coc_score' => 30.0] as $field => $maximum) {
            $raw = $data[$field];
            if ($raw === '') {
                $scores[$field] = 0.0;
                continue;
            }
            $numeric = str_replace(',', '.', $raw);
            if (!is_numeric($numeric) || !is_finite((float) $numeric)) {
                unifiedAddProblem($row, $field, 'Invalid numeric value', $originalData[$field]);
                continue;
            }
            $scores[$field] = (float) $numeric;
            if ($scores[$field] < 0 || $scores[$field] > $maximum) {
                $reason = $scores[$field] < 0
                    ? 'Value is below the allowed minimum 0'
                    : 'Value exceeds the allowed maximum ' . (int) $maximum;
                unifiedAddProblem($row, $field, $reason, $originalData[$field]);
            }
        }
        $scores += ['sgpa' => 0.0, 'cgpa' => 0.0, 'esslce_score' => 0.0, 'remedial_score' => 0.0, 'coc_score' => 0.0];
        $academicType = in_array($data['student_type'], UNIFIED_STUDENT_TYPES, true)
            ? normalizeResultStudentType($data['student_type'])
            : '';
        if ($academicType === 'other_first_year' && $scores['cgpa'] === 0.0 && $scores['sgpa'] > 0.0) {
            $scores['cgpa'] = $scores['sgpa'];
            $scores['sgpa'] = 0.0;
        } elseif ($academicType === 'first_semester' && $scores['sgpa'] === 0.0 && $scores['cgpa'] > 0.0) {
            $scores['sgpa'] = $scores['cgpa'];
            $scores['cgpa'] = 0.0;
        }

        $disability = parseYesNoFlag($data['disability']);
        $minority = parseYesNoFlag($data['minority']);
        if ($disability === null) {
            unifiedAddProblem($row, 'disability', 'Invalid value; use an accepted yes/no value', $originalData['disability']);
        }
        if ($minority === null) {
            unifiedAddProblem($row, 'minority', 'Invalid value; use an accepted yes/no value', $originalData['minority']);
        }
        if ($academicType === 'first_semester' && $scores['cgpa'] != 0.0) {
            unifiedAddProblem($row, 'cgpa', 'Must be 0 for first_semester students', $originalData['cgpa']);
        }
        if ($academicType === 'other_first_year' && $scores['sgpa'] != 0.0) {
            unifiedAddProblem($row, 'sgpa', 'Must be 0 for first-year students', $originalData['sgpa']);
        }
        $entranceType = $scores['esslce_score'] > 0 ? 'esslce' : 'remedial';
        if ($entranceType === 'esslce' && $scores['remedial_score'] != 0.0) {
            unifiedAddProblem($row, 'remedial_score', 'Must be 0 when ESSLCE is used', $originalData['remedial_score']);
        }
        if ($entranceType === 'remedial' && $scores['esslce_score'] != 0.0) {
            unifiedAddProblem($row, 'esslce_score', 'Must be 0 when remedial is used', $originalData['esslce_score']);
        }

        if (!$row['problems']) {
            $academicInput = [
                'student_type' => $academicType,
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
            $validation = validateAcademicResultInput($academicInput);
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
            $row['status'] = unifiedDuplicateProblems($row) ? 'duplicate' : 'invalid';
        }
        $rows[] = $row;
    }
    return $rows;
}

function removeUnifiedStagedFile(?string $path): void
{
    if ($path && str_starts_with(basename($path), 'mau-unified-upload-') && dirname($path) === sys_get_temp_dir() && is_file($path)) {
        @unlink($path);
    }
}

function unifiedEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$errors = [];
$message = '';
$report = null;
$preview = $_SESSION['unified_student_upload_preview'] ?? null;
if (is_array($preview) && time() - (int) ($preview['created_at'] ?? 0) > 7200) {
    removeUnifiedStagedFile($preview['staged_path'] ?? null);
    unset($_SESSION['unified_student_upload_preview']);
    $preview = null;
}

if (($_GET['download'] ?? '') === 'template') {
    if (unifiedSpreadsheetAvailable()) {
        $spreadsheetClass = 'PhpOffice\\PhpSpreadsheet\\Spreadsheet';
        $writerClass = 'PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx';
        $spreadsheet = new $spreadsheetClass();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Upload Data');
        $sample = ['RAM/1001/15', 'Abebe Bikila', 'abebe.bikila@mau.edu.et', 'male', '', '1st Year', '0911122334', 'first_semester', 3.5, 0, 75, 0, 25, 'no', 'no'];
        $sheet->fromArray([UNIFIED_UPLOAD_COLUMNS, $sample], null, 'A1');
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('A1:O1')->getFont()->setBold(true);
        foreach (range('A', 'O') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $instructions = $spreadsheet->createSheet();
        $instructions->setTitle('Instructions');
        $instructions->fromArray([
            ['Field', 'Accepted values and validation rules'],
            ['student_id', 'Required text, up to 50 characters. Keep this column formatted as text to preserve leading zeros.'],
            ['full_name', 'Required, up to 150 characters.'],
            ['email', 'Required valid email, up to 150 characters; must be unique.'],
            ['gender', 'Canonical values: male, female, other. M/F are accepted aliases and stored as male/female.'],
            ['college', 'May be blank for first-year categories. If provided, it must match an active college.'],
            ['academic_year', 'Required, up to 50 characters.'],
            ['phone', 'Optional, up to 50 characters.'],
            ['student_type', 'Canonical values: first_semester, full_first_year, other_first_year. Existing aliases regular, first_year, extension, transfer, transfer_student, remedial map to other_first_year.'],
            ['sgpa', '0 to 4.00. For first_semester use the SGPA; otherwise enter 0. If this is the only nonzero GPA column for other_first_year, it is imported as CGPA.'],
            ['cgpa', '0 to 4.00. For first_semester enter 0; otherwise use the CGPA. If this is the only nonzero GPA column for first_semester, it is imported as SGPA.'],
            ['esslce_score', '0 to 100. If ESSLCE is used, enter its score here and enter 0 for remedial_score.'],
            ['remedial_score', '0 to 100. If remedial is used, enter its score here and enter 0 for esslce_score.'],
            ['coc_score', '0 to 30.'],
            ['disability, minority', 'Use values accepted by the application yes/no rules, such as yes or no.'],
            ['Valid example', 'RAM/1001/15 | Abebe Bikila | abebe.bikila@mau.edu.et | male | blank | 1st Year | 0911122334 | first_semester | 3.5 | 0 | 75 | 0 | 25 | no | no'],
        ], null, 'A1');
        $instructions->getStyle('A1:B1')->getFont()->setBold(true);
        $instructions->getColumnDimension('A')->setWidth(24);
        $instructions->getColumnDimension('B')->setWidth(110);
        $instructions->getStyle('B1:B16')->getAlignment()->setWrapText(true);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="student_file_upload_template.xlsx"');
        (new $writerClass($spreadsheet))->save('php://output');
        $spreadsheet->disconnectWorksheets();
    } else {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="student_file_upload_template.csv"');
        $output = fopen('php://output', 'wb');
        fputcsv($output, UNIFIED_UPLOAD_COLUMNS);
        fputcsv($output, ['RAM/1001/15', 'Abebe Bikila', 'abebe.bikila@mau.edu.et', 'male', '', '1st Year', '0911122334', 'first_semester', 3.5, 0, 75, 0, 25, 'no', 'no']);
        fclose($output);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $errors[] = 'Invalid request token. Please refresh the page and try again.';
    } elseif (isset($_POST['cancel_preview'])) {
        removeUnifiedStagedFile(is_array($preview) ? ($preview['staged_path'] ?? null) : null);
        unset($_SESSION['unified_student_upload_preview']);
        $preview = null;
    } elseif (isset($_POST['confirm_import'])) {
        $preview = $_SESSION['unified_student_upload_preview'] ?? null;
        $stagedPath = is_array($preview) ? (string) ($preview['staged_path'] ?? '') : '';
        if (!is_array($preview) || !is_file($stagedPath) || time() - (int) ($preview['created_at'] ?? 0) > 7200) {
            removeUnifiedStagedFile($stagedPath);
            unset($_SESSION['unified_student_upload_preview']);
            $preview = null;
            $errors[] = 'Your preview expired. Please upload the file again.';
        } elseif ((int) $preview['counts']['valid'] !== (int) $preview['counts']['total']) {
            $errors[] = 'Correct or remove every invalid or duplicate row before importing. No records have been saved.';
        } else {
            $pdo = null;
            try {
                $fileContent = file_get_contents($stagedPath);
                $actualHash = hash_file('sha256', $stagedPath);
                if ($fileContent === false || $actualHash === false || !hash_equals((string) $preview['hash'], $actualHash)) {
                    throw new UnifiedUploadValidationException('The staged file is unavailable or has changed. Upload it again.');
                }
                $pdo = getPDO();
                $pdo->beginTransaction();

                $existingUpload = $pdo->prepare('SELECT id FROM student_uploads WHERE file_hash = :hash LIMIT 1');
                $existingUpload->execute([':hash' => $actualHash]);
                if ($existingUpload->fetchColumn() !== false) {
                    throw new UnifiedUploadValidationException('This exact file was already imported. No records were saved.');
                }

                $studentUploadStmt = $pdo->prepare('INSERT INTO student_uploads (file_name, file_hash, uploaded_by, tracking_complete) VALUES (:file_name, :file_hash, :uploaded_by, 1)');
                $studentUploadStmt->execute([
                    ':file_name' => basename((string) $preview['name']),
                    ':file_hash' => $actualHash,
                    ':uploaded_by' => (int) $user['id'],
                ]);
                $studentUploadId = (int) $pdo->lastInsertId();

                $resultUploadStmt = $pdo->prepare('INSERT INTO result_uploads (file_name, file_hash, file_content, uploaded_by) VALUES (:file_name, :file_hash, :file_content, :uploaded_by)');
                $resultUploadStmt->bindValue(':file_name', basename((string) $preview['name']));
                $resultUploadStmt->bindValue(':file_hash', $actualHash);
                $resultUploadStmt->bindValue(':file_content', $fileContent, PDO::PARAM_LOB);
                $resultUploadStmt->bindValue(':uploaded_by', (int) $user['id'], PDO::PARAM_INT);
                $resultUploadStmt->execute();
                $resultUploadId = (int) $pdo->lastInsertId();

                $studentCheck = $pdo->prepare("SELECT 1 FROM students WHERE UPPER(REPLACE(student_id, ' ', '')) = :student_id LIMIT 1 FOR UPDATE");
                $identityCheck = $pdo->prepare('SELECT 1 FROM users WHERE username = :username OR LOWER(TRIM(email)) = LOWER(TRIM(:email)) LIMIT 1 FOR UPDATE');
                $collegeCheck = $pdo->prepare("SELECT 1 FROM colleges WHERE status = 'active' AND LOWER(TRIM(college_name)) = LOWER(TRIM(:college)) LIMIT 1 FOR UPDATE");
                $userInsert = $pdo->prepare('INSERT INTO users (full_name, username, email, password, role, status) VALUES (:full_name, :username, :email, :password, "student", "ACTIVE")');
                $studentInsert = $pdo->prepare('INSERT INTO students (user_id, username, student_id, email, gender, college, academic_year, phone, eligibility_status, profile_completed, student_type, account_source) VALUES (:user_id, :username, :student_id, :email, :gender, :college, :academic_year, :phone, "pending", 0, :student_type, "freshman_upload")');
                $trackingInsert = $pdo->prepare('INSERT INTO student_upload_records (upload_id, user_id) VALUES (:upload_id, :user_id)');
                $resultCount = 0;

                foreach ($preview['rows'] as $row) {
                    $student = $row['values'];
                    $studentIdKey = strtoupper(preg_replace('/\s+/', '', $student['student_id']) ?? $student['student_id']);
                    $studentCheck->execute([':student_id' => $studentIdKey]);
                    $identityCheck->execute([':username' => $student['student_id'], ':email' => $student['email']]);
                    if ($studentCheck->fetchColumn() !== false || $identityCheck->fetchColumn() !== false) {
                        throw new UnifiedUploadValidationException('A student ID, username, or email became a duplicate after preview. No records were saved; upload the corrected file again.');
                    }
                    if ($student['college'] !== '') {
                        $collegeCheck->execute([':college' => $student['college']]);
                        if ($collegeCheck->fetchColumn() === false) {
                            throw new UnifiedUploadValidationException('A college became inactive after preview. No records were saved; upload the corrected file again.');
                        }
                    }

                    $userInsert->execute([
                        ':full_name' => $student['full_name'],
                        ':username' => $student['student_id'],
                        ':email' => $student['email'],
                        ':password' => password_hash('Mau@123', PASSWORD_DEFAULT),
                    ]);
                    $userId = (int) $pdo->lastInsertId();
                    $studentInsert->execute([
                        ':user_id' => $userId,
                        ':username' => $student['student_id'],
                        ':student_id' => $student['student_id'],
                        ':email' => $student['email'],
                        ':gender' => $student['gender'],
                        ':college' => $student['college'] !== '' ? $student['college'] : null,
                        ':academic_year' => $student['academic_year'],
                        ':phone' => $student['phone'] !== '' ? $student['phone'] : null,
                        ':student_type' => $student['student_type'],
                    ]);
                    $trackingInsert->execute([':upload_id' => $studentUploadId, ':user_id' => $userId]);
                    saveAcademicResult($pdo, $userId, $row['academic_data']);
                    $resultCount++;
                }

                $pdo->prepare('UPDATE result_uploads SET imported_records = :imported WHERE id = :id')->execute([
                    ':imported' => $resultCount,
                    ':id' => $resultUploadId,
                ]);
                auditLog($pdo, 'STUDENT_AND_RESULT_BULK_IMPORT', 'student_uploads', $studentUploadId, "Imported {$resultCount} students with their academic results from one file.");
                $pdo->commit();
                $report = ['total' => $resultCount, 'file_name' => basename((string) $preview['name'])];
                removeUnifiedStagedFile($stagedPath);
                unset($_SESSION['unified_student_upload_preview']);
                $preview = null;
            } catch (Throwable $exception) {
                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Unified student/results import failed: ' . $exception->getMessage());
                $errors[] = $exception instanceof UnifiedUploadValidationException
                    ? $exception->getMessage()
                    : 'The import failed. The transaction was rolled back and no records were saved.';
            }
        }
    } elseif (isset($_FILES['student_file'])) {
        $file = $_FILES['student_file'];
        $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errors[] = 'Please choose a valid Excel or CSV file.';
        } elseif (!in_array($extension, ['csv', 'xls', 'xlsx'], true)) {
            $errors[] = 'Unsupported file type. Upload an .xlsx, .xls, or .csv file.';
        } elseif ((int) $file['size'] > UNIFIED_UPLOAD_MAX_BYTES) {
            $errors[] = 'The combined file must be 15 MB or smaller.';
        } elseif (!is_uploaded_file((string) $file['tmp_name']) || !is_file((string) $file['tmp_name']) || !is_readable((string) $file['tmp_name'])) {
            $errors[] = 'The uploaded file is unavailable or invalid.';
        } else {
            $stagedPath = null;
            try {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']) ?: '';
                if (!unifiedUploadMimeIsValid((string) $file['tmp_name'], $extension, $mime)) {
                    throw new UnifiedUploadValidationException('The file extension does not match a supported Excel or CSV file.');
                }
                if (in_array($extension, ['xls', 'xlsx'], true) && !unifiedSpreadsheetAvailable()) {
                    throw new UnifiedUploadValidationException('Excel support is not installed. Run: composer require phpoffice/phpspreadsheet');
                }
                $table = unifiedReadTable((string) $file['tmp_name'], $extension);
                $rows = validateUnifiedRows($table, getPDO());
                if (!$rows) {
                    throw new UnifiedUploadValidationException('The file contains no student records.');
                }
                $stagedPath = tempnam(sys_get_temp_dir(), 'mau-unified-upload-');
                if ($stagedPath === false || !copy((string) $file['tmp_name'], $stagedPath)) {
                    throw new UnifiedUploadValidationException('Unable to securely stage the uploaded file for confirmation.');
                }
                chmod($stagedPath, 0600);
                $fileHash = hash_file('sha256', $stagedPath);
                if ($fileHash === false) {
                    throw new UnifiedUploadValidationException('Unable to validate the uploaded file.');
                }
                removeUnifiedStagedFile(is_array($preview) ? ($preview['staged_path'] ?? null) : null);
                $preview = [
                    'name' => basename((string) $file['name']),
                    'hash' => $fileHash,
                    'staged_path' => $stagedPath,
                    'created_at' => time(),
                    'rows' => $rows,
                    'counts' => unifiedCounts($rows),
                ];
                $_SESSION['unified_student_upload_preview'] = $preview;
            } catch (Throwable $exception) {
                removeUnifiedStagedFile(is_string($stagedPath) ? $stagedPath : null);
                error_log('Unified student/results validation failed: ' . $exception->getMessage());
                $errors[] = $exception instanceof UnifiedUploadValidationException
                    ? $exception->getMessage()
                    : 'The file could not be checked against the database. Please try again later.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Upload Student File | Registrar Dashboard | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=4">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous">
    <style>
        .unified-upload-page .section-header {
            margin: 4px 0 18px;
        }

        .unified-upload-page .section-header h2 {
            color: #102b45;
            font-size: 1.55rem;
            font-weight: 800;
        }

        .unified-upload-page .section-header p {
            margin-top: 5px;
            color: #5b7083;
        }

        .unified-upload-page .card {
            margin-bottom: 18px;
            padding: clamp(20px, 2.6vw, 30px);
            overflow: hidden;
            border: 1px solid #dce7ee;
            border-radius: 16px;
            background: rgba(255, 255, 255, .98);
            box-shadow: 0 14px 32px rgba(19, 52, 77, .08);
        }

        .unified-upload-page .card::before {
            opacity: 0;
        }

        .unified-upload-page .card h2 {
            margin: 0 0 10px;
            color: #102b45;
            font-size: 1.18rem;
            font-weight: 750;
        }

        .unified-upload-page .card>p {
            margin: 0 0 14px;
            color: #5b7083;
            line-height: 1.65;
        }

        .unified-upload-page .upload-card {
            border-top: 4px solid #0e9fa6;
            animation: upload-reveal .32s ease-out both;
        }

        .unified-upload-page .upload-card-heading {
            display: flex;
            align-items: center;
            gap: 15px;
            margin-bottom: 22px;
        }

        .unified-upload-page .upload-icon {
            display: grid;
            flex: 0 0 50px;
            width: 50px;
            height: 50px;
            place-items: center;
            border: 1px solid #b8e4e6;
            border-radius: 13px;
            background: linear-gradient(145deg, #e1f7f5, #e7f2ff);
            color: #087f83;
            font-size: 1.25rem;
        }

        .unified-upload-page .upload-heading-copy {
            flex: 1;
            min-width: 0;
        }

        .unified-upload-page .upload-kicker {
            margin: 0 0 4px !important;
            color: #0b8388 !important;
            font-size: .72rem !important;
            font-weight: 800;
            letter-spacing: .08em;
            text-transform: uppercase;
        }

        .unified-upload-page .upload-heading-copy h2 {
            margin: 0 0 4px;
            font-size: 1.35rem;
        }

        .unified-upload-page .upload-heading-copy p {
            margin: 0;
            color: #5b7083;
            font-size: .92rem;
            line-height: 1.5;
        }

        .unified-upload-page .upload-limit {
            flex: 0 0 auto;
            padding: 7px 10px;
            border: 1px solid #d7e5ed;
            border-radius: 7px;
            background: #f7fafc;
            color: #48647d;
            font-size: .72rem;
            font-weight: 750;
        }

        .unified-upload-page .upload-form {
            margin-top: 0;
        }

        .unified-upload-page .upload-form label {
            display: block;
            margin: 0 0 8px;
            color: #263d52;
            font-size: .88rem;
            font-weight: 700;
        }

        .unified-upload-page .upload-file-input {
            display: block;
            width: 100%;
            min-height: 64px;
            margin: 0;
            padding: 10px;
            border: 1px dashed #9bb9c8;
            border-radius: 10px;
            background: #f5fafc;
            color: #40596c;
            font: inherit;
            cursor: pointer;
            transition: border-color .18s ease, background .18s ease, box-shadow .18s ease;
        }

        .unified-upload-page .upload-file-input:hover {
            border-color: #159da5;
            background: #f0fbfa;
        }

        .unified-upload-page .upload-file-input:focus-visible {
            outline: 3px solid rgba(14, 159, 166, .2);
            border-color: #0e9fa6;
        }

        .unified-upload-page .upload-file-input::file-selector-button {
            margin-right: 12px;
            padding: 10px 14px;
            border: 0;
            border-radius: 7px;
            background: #e2eff7;
            color: #174b6a;
            font: inherit;
            font-size: .85rem;
            font-weight: 700;
            cursor: pointer;
        }

        .unified-upload-page .upload-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            margin-top: 16px;
        }

        .unified-upload-page .btn {
            display: inline-flex;
            min-height: 44px;
            align-items: center;
            justify-content: center;
            gap: 9px;
            margin: 0;
            padding: 10px 16px;
            border: 1px solid transparent;
            border-radius: 8px;
            text-decoration: none;
            font: inherit;
            font-size: .9rem;
            font-weight: 700;
            line-height: 1.25;
            cursor: pointer;
            transition: transform .16s ease, box-shadow .16s ease, background .16s ease, border-color .16s ease;
        }

        .unified-upload-page .btn-primary {
            background: linear-gradient(110deg, #1266a4, #087f83);
            color: #fff;
            box-shadow: 0 7px 16px rgba(10, 112, 142, .2);
        }

        .unified-upload-page .btn-secondary {
            border-color: #cbdde7;
            background: #fff;
            color: #174b6a;
        }

        .unified-upload-page .btn:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 9px 18px rgba(19, 52, 77, .14);
        }

        .unified-upload-page .btn:focus-visible {
            outline: 3px solid rgba(14, 159, 166, .25);
            outline-offset: 2px;
        }

        .unified-upload-page .btn:disabled {
            cursor: not-allowed;
            opacity: .48;
            box-shadow: none;
        }

        .unified-upload-page .upload-guidance {
            margin-top: 16px;
            color: #5b7083;
        }

        .unified-upload-page .guideline-card {
            border-left: 4px solid #2b83b9;
            animation: upload-reveal .38s ease-out .05s both;
        }

        .unified-upload-page .column-list {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 8px;
            margin: 14px 0 20px;
            padding: 0;
            list-style: none;
        }

        .unified-upload-page .column-list li {
            display: flex;
            min-width: 0;
            align-items: center;
            gap: 10px;
            padding: 9px 10px;
            border: 1px solid #e0eaf0;
            border-radius: 7px;
            background: #f8fbfd;
        }

        .unified-upload-page .column-number {
            flex: 0 0 24px;
            color: #0a8c94;
            font-size: .7rem;
            font-weight: 800;
        }

        .unified-upload-page .column-list code {
            overflow-wrap: anywhere;
            color: #174b6a;
            font-size: .78rem;
        }

        .unified-upload-page .guideline-list {
            display: grid;
            gap: 9px;
            margin: 0;
            padding-left: 20px;
            color: #435b6f;
            line-height: 1.55;
        }

        .unified-upload-page .upload-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(145px, 1fr));
            gap: 12px;
            margin: 18px 0;
        }

        .unified-upload-page .upload-stats strong {
            display: flex;
            min-height: 74px;
            flex-direction: column;
            justify-content: space-between;
            gap: 6px;
            padding: 12px 14px;
            border: 1px solid #e0eaf0;
            border-radius: 9px;
            background: #f8fbfd;
            color: #526a7c;
            font-size: .82rem;
        }

        .unified-upload-page .upload-stats span {
            color: #102b45;
            font-size: 1.4rem;
        }

        .unified-upload-page .status-valid {
            color: #15803d;
        }

        .unified-upload-page .status-invalid {
            color: #b91c1c;
        }

        .unified-upload-page .status-duplicate {
            color: #a16207;
        }

        .unified-upload-page .preview-wrap {
            overflow: auto;
            max-height: 65vh;
            margin: 14px 0 18px;
            border: 1px solid #dce7ee;
            border-radius: 9px;
        }

        .unified-upload-page .preview-table {
            min-width: 1900px;
            margin: 0;
        }

        .unified-upload-page .preview-table th {
            position: sticky;
            top: 0;
            z-index: 1;
            background: #edf5f8;
            color: #24465d;
        }

        .unified-upload-page .preview-table td {
            vertical-align: top;
        }

        .unified-upload-page .alert {
            padding: 13px 15px;
            border-radius: 8px;
            line-height: 1.5;
        }

        .unified-upload-page .alert-danger {
            border: 1px solid #fecaca;
            background: #fff5f5;
            color: #991b1b;
        }

        .unified-upload-page .alert-success {
            border: 1px solid #b7e4c7;
            background: #f0fbf4;
            color: #166534;
        }

        @keyframes upload-reveal {
            from {
                opacity: 0;
                transform: translateY(7px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (max-width: 900px) {
            .unified-upload-page .column-list {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 640px) {
            .unified-upload-page .upload-card-heading {
                align-items: flex-start;
            }

            .unified-upload-page .upload-limit {
                display: none;
            }

            .unified-upload-page .column-list {
                grid-template-columns: 1fr;
            }

            .unified-upload-page .upload-actions {
                align-items: stretch;
            }

            .unified-upload-page .upload-actions .btn {
                width: 100%;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            .unified-upload-page .upload-card,
            .unified-upload-page .guideline-card {
                animation: none;
            }
        }
    </style>
</head>

<body class="registrar-dashboard-page unified-upload-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <main class="main-area">
            <?php $pageTitle = 'Upload Student File';
            $pageEyebrow = 'Registrar uploads';
            include __DIR__ . '/includes/header.php'; ?>
            <section class="section-header">
                <div>
                    <h2>Student and Academic Results Upload</h2>
                    <p>Import student information and matching academic results together from one file.</p>
                </div>
            </section>
            <?php foreach ($errors as $error): ?>
                <div class="alert alert-danger" role="alert"><?= unifiedEscape($error) ?></div>
            <?php endforeach; ?>
            <?php if ($report): ?>
                <section class="card">
                    <div class="alert alert-success" role="status">
                        Imported <?= (int) $report['total'] ?> student records with academic results from
                        <?= unifiedEscape($report['file_name']) ?>.
                    </div>
                    <p>Student accounts, academic results, upload history, and score calculations were committed together.
                    </p>
                    <a class="btn btn-primary" href="upload_student_file.php"><i class="fa-solid fa-upload"></i> Upload
                        Another File</a>
                </section>
            <?php elseif ($preview): ?>
                <section class="card">
                    <h2>Review Combined Import</h2>
                    <p><?= unifiedEscape($preview['name']) ?>. Import is all-or-nothing: every data row must be valid before
                        confirmation.</p>
                    <div class="upload-stats">
                        <strong>Total rows <span><?= (int) $preview['counts']['total'] ?></span></strong>
                        <strong>Valid records <span
                                class="status-valid"><?= (int) $preview['counts']['valid'] ?></span></strong>
                        <strong>Invalid records <span
                                class="status-invalid"><?= (int) $preview['counts']['invalid'] ?></span></strong>
                        <strong>Duplicate records <span
                                class="status-duplicate"><?= (int) $preview['counts']['duplicates'] ?></span></strong>
                        <strong>Rows missing required values
                            <span><?= (int) $preview['counts']['missing'] ?></span></strong>
                    </div>
                    <div class="preview-wrap">
                        <table class="preview-table">
                            <thead>
                                <tr>
                                    <th>Excel row</th><?php foreach (UNIFIED_UPLOAD_COLUMNS as $column): ?>
                                        <th><?= unifiedEscape($column) ?></th><?php endforeach; ?>
                                    <th>Status</th>
                                    <th>Error description</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($preview['rows'] as $row): ?>
                                    <?php $statusClass = $row['status'] === 'valid' ? 'status-valid' : ($row['status'] === 'duplicate' ? 'status-duplicate' : 'status-invalid'); ?>
                                    <tr>
                                        <td><?= (int) $row['line'] ?></td>
                                        <?php foreach (UNIFIED_UPLOAD_COLUMNS as $column): ?>
                                            <td><?= unifiedEscape($row['original_values'][$column]) ?></td><?php endforeach; ?>
                                        <td class="<?= $statusClass ?>"><?= unifiedEscape(ucfirst($row['status'])) ?></td>
                                        <td><?= $row['problems'] ? 'Excel Row ' . (int) $row['line'] . ': ' . unifiedEscape(implode('; ', $row['problems'])) : 'Ready to import' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <form method="post" class="upload-actions">
                        <?= csrfField() ?>
                        <button class="btn btn-secondary" type="submit" name="cancel_preview"><i
                                class="fa-solid fa-xmark"></i> Cancel</button>
                        <button class="btn btn-primary" type="submit" name="confirm_import" <?= $preview['counts']['valid'] !== $preview['counts']['total'] ? 'disabled' : '' ?>><i class="fa-solid fa-check"></i> Import All
                            Records</button>
                    </form>
                </section>
            <?php else: ?>
                <section class="card upload-card">
                    <div class="upload-card-heading">
                        <span class="upload-icon" aria-hidden="true"><i class="fa-solid fa-file-arrow-up"></i></span>
                        <div class="upload-heading-copy">
                            <p class="upload-kicker">One combined registrar import</p>
                            <h2>Upload Excel or CSV File</h2>
                            <p>Student details and academic results are validated and imported together.</p>
                        </div>
                        <span class="upload-limit">15 MB MAX</span>
                    </div>
                    <?php if (!unifiedSpreadsheetAvailable()): ?>
                        <p class="alert alert-danger">Excel support requires PhpSpreadsheet. Run
                            <code>composer require phpoffice/phpspreadsheet</code>. CSV upload is available now.</p>
                    <?php endif; ?>
                    <form class="upload-form" method="post" enctype="multipart/form-data">
                        <?= csrfField() ?>
                        <label for="studentFile">Choose the combined file <span>(.xlsx, .xls, or .csv)</span></label>
                        <input class="upload-file-input" type="file" id="studentFile" name="student_file"
                            accept=".xlsx,.xls,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,text/csv"
                            required>
                        <div class="upload-actions">
                            <a class="btn btn-secondary" href="?download=template"><i class="fa-solid fa-download"></i>
                                <?= unifiedSpreadsheetAvailable() ? 'Download Combined Excel Template' : 'Download Combined CSV Template' ?></a>
                            <button class="btn btn-primary" type="submit"><i class="fa-solid fa-upload"></i> Upload and
                                Preview</button>
                        </div>
                    </form>
                </section>
                <section class="card guideline-card">
                    <h2>Required combined columns</h2>
                    <p>Use this exact order in the first worksheet or CSV header:</p>
                    <ol class="column-list">
                        <?php foreach (UNIFIED_UPLOAD_COLUMNS as $index => $column): ?>
                            <li><span
                                    class="column-number"><?= str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) ?></span><code><?= unifiedEscape($column) ?></code>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <ul class="guideline-list">
                        <li>Columns and order must match the template exactly. The first worksheet is read by default.</li>
                        <li>Required student values: student_id, full_name, email, gender, academic_year, and student_type.
                            Phone may be blank. College may be blank for the accepted first-year student types; a provided
                            college must be active.</li>
                        <li>Gender: male, female, or other; M/F normalize to male/female. Student type: first_semester,
                            full_first_year, or other_first_year; supported existing aliases normalize to these database
                            values.</li>
                        <li>SGPA and CGPA: 0 to 4. ESSLCE and remedial: 0 to 100. CoC: 0 to 30. If only the alternate GPA
                            column is populated, its value is routed according to student type; conflicting nonzero GPA
                            values remain invalid. Blank score cells are treated as zero.</li>
                        <li>Student IDs are treated as text. Disability and minority must use values accepted by the
                            existing yes/no rules.</li>
                        <li>Every row must validate and must not already exist before the single transaction can be
                            confirmed.</li>
                    </ul>
                </section>
            <?php endif; ?>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>
    <script src="../assets/js/dashboard.js"></script>
</body>

</html>