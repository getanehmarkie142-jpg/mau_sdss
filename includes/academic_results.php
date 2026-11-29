<?php
declare(strict_types=1);

require_once __DIR__ . '/functions.php';

function normalizeString(mixed $value): string
{
    return trim((string) ($value ?? ''));
}

function parseFloatValue(mixed $value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }

    if (is_numeric($value)) {
        return (float) $value;
    }

    $value = trim((string) $value);
    return $value === '' ? null : (is_numeric($value) ? (float) $value : null);
}

function parseYesNoFlag(mixed $value): ?string
{
    $normalized = strtolower(trim((string) ($value ?? '')));
    $normalized = preg_replace('/[^a-z0-9_]+/', '_', $normalized) ?? $normalized;
    $normalized = trim($normalized, '_');

    if (in_array($normalized, ['0', 'no', 'n', 'false', 'off', 'none', 'not_applicable', 'non_minority', 'non_disability'], true)) {
        return 'no';
    }

    if (in_array($normalized, ['1', 'yes', 'y', 'true', 'on', 'minority', 'disabled', 'disability', 'with_disability', 'minority_group'], true)) {
        return 'yes';
    }

    return null;
}

function normalizeYesNoFlag(mixed $value): string
{
    return parseYesNoFlag($value) ?? 'no';
}

function normalizeResultStudentType(mixed $value): string
{
    $normalized = strtolower(trim((string) ($value ?? '')));
    $normalized = preg_replace('/[^a-z_]+/', '_', $normalized) ?? $normalized;
    $normalized = trim($normalized, '_');

    $aliases = [
        'regular' => 'other_first_year',
        'full_first_year' => 'other_first_year',
        'first_year' => 'other_first_year',
        'extension' => 'other_first_year',
        'transfer' => 'other_first_year',
        'transfer_student' => 'other_first_year',
        'remedial' => 'other_first_year',
        'first_semester' => 'first_semester',
        'other_first_year' => 'other_first_year',
    ];

    return $aliases[$normalized] ?? 'other_first_year';
}

function validateAcademicResultInput(array $input): array
{
    $errors = [];

    $studentType = normalizeResultStudentType($input['student_type'] ?? '');
    $entranceType = normalizeString($input['entrance_type'] ?? '');
    $firstSemesterSgpa = parseFloatValue($input['first_semester_sgpa'] ?? null);
    $otherFirstYearGpa = parseFloatValue($input['other_first_year_gpa'] ?? null);
    $esslceResult = parseFloatValue($input['esslce_average_score'] ?? $input['esslce_result'] ?? null);
    $remedialResult = parseFloatValue($input['remedial_result'] ?? null);
    $cocResult = parseFloatValue($input['coc_result'] ?? null);
    if ($cocResult !== null && $cocResult > 30.0) {
        $cocResult = 30.0;
    }

    $totalScore = parseFloatValue($input['total_score'] ?? $input['merit_score'] ?? null);
    if ($totalScore === null) {
        $gpaValue = $studentType === 'first_semester' ? $firstSemesterSgpa : $otherFirstYearGpa;
        $entranceScore = $entranceType === 'esslce' ? $esslceResult : $remedialResult;
        if ($gpaValue !== null && $entranceScore !== null && $cocResult !== null) {
            $totalScore = ($gpaValue * 12.5) + ($entranceScore * 0.20) + $cocResult;
            $totalScore = max(0.0, min(100.0, $totalScore));
        }
    }

    $allowedStudentTypes = ['first_semester', 'other_first_year'];
    $allowedEntranceTypes = ['esslce', 'remedial'];

    if (!in_array($studentType, $allowedStudentTypes, true)) {
        $errors[] = 'Invalid student category. Choose First Semester or Other First-Year.';
    }
    if (!in_array($entranceType, $allowedEntranceTypes, true)) {
        $errors[] = 'Invalid entrance category. Choose ESSLCE or Remedial.';
    }

    if ($firstSemesterSgpa === null || !is_finite($firstSemesterSgpa)) {
        $errors[] = 'Please enter a valid SGPA between 0.00 and 4.00.';
    } elseif ($firstSemesterSgpa < 0.0 || $firstSemesterSgpa > 4.0) {
        $errors[] = 'Please enter a valid SGPA between 0.00 and 4.00.';
    }

    if ($otherFirstYearGpa === null || !is_finite($otherFirstYearGpa)) {
        $errors[] = 'Please enter a valid Other First-Year GPA between 0.00 and 4.00.';
    } elseif ($otherFirstYearGpa < 0.0 || $otherFirstYearGpa > 4.0) {
        $errors[] = 'Please enter a valid Other First-Year GPA between 0.00 and 4.00.';
    }

    if ($esslceResult === null || !is_finite($esslceResult)) {
        $errors[] = 'Please enter a valid ESSLCE result between 0 and 100.';
    } elseif ($esslceResult < 0.0 || $esslceResult > 100.0) {
        $errors[] = 'Please enter a valid ESSLCE result between 0 and 100.';
    }

    if ($remedialResult === null || !is_finite($remedialResult)) {
        $errors[] = 'Please enter a valid Remedial result between 0 and 100.';
    } elseif ($remedialResult < 0.0 || $remedialResult > 100.0) {
        $errors[] = 'Please enter a valid Remedial result between 0 and 100.';
    }

    if ($cocResult === null || !is_finite($cocResult)) {
        $errors[] = 'Please enter a valid CoC result between 0 and 30.';
    } elseif ($cocResult < 0.0 || $cocResult > 30.0) {
        $cocResult = 30.0;
    }

    if ($totalScore !== null && (!is_finite($totalScore) || $totalScore < 0.0 || $totalScore > 100.0)) {
        $errors[] = 'Total score must be between 0 and 100.';
    }

    if ($studentType === 'first_semester' && $otherFirstYearGpa !== 0.0) {
        $errors[] = 'Other First-Year GPA must be 0 for First Semester students.';
    }
    if ($studentType === 'other_first_year' && $firstSemesterSgpa !== 0.0) {
        $errors[] = 'First Semester SGPA must be 0 for Other First-Year students.';
    }

    if ($entranceType === 'esslce' && $remedialResult !== 0.0) {
        $errors[] = 'Remedial Result must be 0 for ESSLCE students.';
    }
    if ($entranceType === 'remedial' && $esslceResult !== 0.0) {
        $errors[] = 'ESSLCE Result must be 0 for Remedial students.';
    }

    $sanitized = [
        'student_type' => $studentType,
        'entrance_type' => $entranceType,
        'first_semester_sgpa' => $firstSemesterSgpa === null ? 0.0 : round($firstSemesterSgpa, 2),
        'other_first_year_gpa' => $otherFirstYearGpa === null ? 0.0 : round($otherFirstYearGpa, 2),
        'esslce_result' => $esslceResult === null ? 0.0 : round($esslceResult, 2),
        'esslce_average_score' => $esslceResult === null ? 0.0 : round($esslceResult, 2),
        'remedial_result' => $remedialResult === null ? 0.0 : round($remedialResult, 2),
        'coc_result' => $cocResult === null ? 0.0 : round($cocResult, 2),
        'total_score' => $totalScore === null ? 0.0 : round($totalScore, 2),
        'merit_score' => $totalScore === null ? 0.0 : round($totalScore, 2),
    ];

    if (!empty($errors)) {
        return ['errors' => array_values(array_unique($errors)), 'data' => $sanitized];
    }

    if ($studentType === 'first_semester') {
        $sanitized['other_first_year_gpa'] = 0.0;
    }
    if ($studentType === 'other_first_year') {
        $sanitized['first_semester_sgpa'] = 0.0;
    }
    if ($entranceType === 'esslce') {
        $sanitized['remedial_result'] = 0.0;
    }
    if ($entranceType === 'remedial') {
        $sanitized['esslce_result'] = 0.0;
    }
    if ($sanitized['coc_result'] > 30.0) {
        $sanitized['coc_result'] = 30.0;
    }
    if ($sanitized['coc_result'] > 30.0) {
        $sanitized['coc_result'] = 30.0;
    }

    return ['errors' => $errors, 'data' => $sanitized];
}

function calculateMeritScoreFromAcademicData(array $data): float
{
    $studentType = (string) ($data['student_type'] ?? 'other_first_year');
    $entranceType = (string) ($data['entrance_type'] ?? 'esslce');
    $firstSemesterSgpa = (float) ($data['first_semester_sgpa'] ?? 0.0);
    $otherFirstYearGpa = (float) ($data['other_first_year_gpa'] ?? 0.0);
    $esslceResult = (float) ($data['esslce_result'] ?? 0.0);
    $remedialResult = (float) ($data['remedial_result'] ?? 0.0);
    $cocResult = (float) ($data['coc_result'] ?? 0.0);

    if ($studentType === 'first_semester') {
        $gpa = $firstSemesterSgpa;
    } else {
        $gpa = $otherFirstYearGpa;
    }

    if ($gpa < 0.0 || $gpa > 4.0) {
        throw new InvalidArgumentException('GPA out of range.');
    }

    if ($entranceType === 'esslce') {
        $entranceScore = $esslceResult;
    } else {
        $entranceScore = $remedialResult;
    }

    if ($entranceScore < 0.0 || $entranceScore > 100.0) {
        throw new InvalidArgumentException('Entrance score out of range.');
    }

    if ($cocResult < 0.0 || $cocResult > 30.0) {
        $cocResult = min(max($cocResult, 0.0), 30.0);
    }

    $gpaContribution = $gpa * 12.5;
    $entranceContribution = $entranceScore * 0.20;
    $cocContribution = $cocResult;
    $merit = $gpaContribution + $entranceContribution + $cocContribution;
    return round(max(0.0, min(100.0, $merit)), 2);
}

function getLatestAcademicResult(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM student_academic_results WHERE student_id = :student_id LIMIT 1');
    $stmt->execute([':student_id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function syncStudentScoreColumns(PDO $pdo, int $userId, array $data): void
{
    $studentType = normalizeResultStudentType($data['student_type'] ?? 'other_first_year');
    $entranceType = normalizeString($data['entrance_type'] ?? 'esslce');

    $firstSemesterSgpa = parseFloatValue($data['first_semester_sgpa'] ?? null);
    $otherFirstYearGpa = parseFloatValue($data['other_first_year_gpa'] ?? null);
    $esslceResult = parseFloatValue($data['esslce_result'] ?? $data['esslce_average_score'] ?? null);
    $remedialResult = parseFloatValue($data['remedial_result'] ?? null);
    $cocResult = parseFloatValue($data['coc_result'] ?? null);

    $sgpa = $studentType === 'first_semester' ? ($firstSemesterSgpa ?? 0.0) : null;
    $cgpa = $studentType === 'other_first_year' ? ($otherFirstYearGpa ?? 0.0) : null;
    $esslceScore = $entranceType === 'esslce' ? ($esslceResult ?? 0.0) : 0.0;
    $remedialScore = $entranceType === 'remedial' ? ($remedialResult ?? 0.0) : 0.0;
    $cocScore = $cocResult ?? 0.0;

    $disability = normalizeYesNoFlag($data['disability'] ?? 'no');
    $minority = normalizeYesNoFlag($data['minority'] ?? 'no');

    $stmt = $pdo->prepare(<<<'SQL'
UPDATE students
SET student_type = :student_type,
    sgpa = :sgpa,
    cgpa = :cgpa,
    esslce_score = :esslce_score,
    remedial_score = :remedial_score,
    coc_score = :coc_score,
    disability = :disability,
    minority = :minority
WHERE user_id = :user_id
SQL
    );

    $stmt->execute([
        ':student_type' => $studentType,
        ':sgpa' => $sgpa,
        ':cgpa' => $cgpa,
        ':esslce_score' => $esslceScore,
        ':remedial_score' => $remedialScore,
        ':coc_score' => $cocScore,
        ':disability' => $disability,
        ':minority' => $minority,
        ':user_id' => $userId,
    ]);
}

function saveAcademicResult(PDO $pdo, int $userId, array $data): array
{
    $normalizedData = [
        'student_type' => $data['student_type'] ?? 'other_first_year',
        'entrance_type' => $data['entrance_type'] ?? 'esslce',
        'first_semester_sgpa' => $data['first_semester_sgpa'] ?? 0.0,
        'other_first_year_gpa' => $data['other_first_year_gpa'] ?? 0.0,
        'esslce_result' => $data['esslce_result'] ?? $data['esslce_average_score'] ?? 0.0,
        'esslce_raw_score' => $data['esslce_raw_score'] ?? $data['esslce_result'] ?? $data['esslce_average_score'] ?? 0.0,
        'esslce_max_score' => $data['esslce_max_score'] ?? 100.0,
        'remedial_result' => $data['remedial_result'] ?? 0.0,
        'coc_result' => $data['coc_result'] ?? 0.0,
        'disability' => normalizeYesNoFlag($data['disability'] ?? 'no'),
        'minority' => normalizeYesNoFlag($data['minority'] ?? 'no'),
        'merit_score' => $data['merit_score'] ?? $data['total_score'] ?? 0.0,
    ];

    $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO student_academic_results
    (student_id, student_type, entrance_type, first_semester_sgpa, other_first_year_gpa, esslce_result, esslce_raw_score, esslce_max_score, remedial_result, coc_result, disability, minority, merit_score, calculation_status)
VALUES
    (:student_id, :student_type, :entrance_type, :first_semester_sgpa, :other_first_year_gpa, :esslce_result, :esslce_raw_score, :esslce_max_score, :remedial_result, :coc_result, :disability, :minority, :merit_score, :status)
ON DUPLICATE KEY UPDATE
  student_type = VALUES(student_type),
  entrance_type = VALUES(entrance_type),
  first_semester_sgpa = VALUES(first_semester_sgpa),
  other_first_year_gpa = VALUES(other_first_year_gpa),
  esslce_result = VALUES(esslce_result),
    esslce_raw_score = VALUES(esslce_raw_score),
    esslce_max_score = VALUES(esslce_max_score),
  remedial_result = VALUES(remedial_result),
  coc_result = VALUES(coc_result),
    disability = VALUES(disability),
    minority = VALUES(minority),
  merit_score = VALUES(merit_score),
  calculation_status = VALUES(calculation_status),
  updated_at = CURRENT_TIMESTAMP
SQL
    );

    $stmt->execute([
        ':student_id' => $userId,
        ':student_type' => $normalizedData['student_type'],
        ':entrance_type' => $normalizedData['entrance_type'],
        ':first_semester_sgpa' => $normalizedData['first_semester_sgpa'],
        ':other_first_year_gpa' => $normalizedData['other_first_year_gpa'],
        ':esslce_result' => $normalizedData['esslce_result'],
        ':esslce_raw_score' => $normalizedData['esslce_raw_score'],
        ':esslce_max_score' => $normalizedData['esslce_max_score'],
        ':remedial_result' => $normalizedData['remedial_result'],
        ':coc_result' => $normalizedData['coc_result'],
        ':disability' => $normalizedData['disability'],
        ':minority' => $normalizedData['minority'],
        ':merit_score' => $normalizedData['merit_score'],
        ':status' => 'calculated',
    ]);

    syncStudentScoreColumns($pdo, $userId, $data);

    return getLatestAcademicResult($pdo, $userId) ?? [];
}

function getEligibleDepartments(PDO $pdo, float $meritScore): array
{
    $stmt = $pdo->prepare(<<<'SQL'
SELECT d.id, d.department_name AS department_name, d.code AS department_code, c.college_name, d.capacity, IFNULL(d.min_merit_score, 0.00) AS min_merit_score
FROM departments d
LEFT JOIN colleges c ON c.college_id = d.college_id
WHERE d.status = 'active'
  AND IFNULL(d.min_merit_score, 0.00) <= :merit_score
ORDER BY IFNULL(d.min_merit_score, 0.00) DESC, department_name ASC
SQL
    );
    $stmt->execute([':merit_score' => $meritScore]);

    $departments = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $departments[] = [
            'id' => (int) ($row['id'] ?? 0),
            'department_name' => (string) ($row['department_name'] ?? ''),
            'department_code' => (string) ($row['department_code'] ?? ''),
            'college_name' => (string) ($row['college_name'] ?? ''),
            'capacity' => (int) ($row['capacity'] ?? 0),
            'min_merit_score' => (float) ($row['min_merit_score'] ?? 0.0),
        ];
    }
    return $departments;
}

function getStudentProfile(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM students WHERE user_id = :user_id LIMIT 1');
    $stmt->execute([':user_id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}
