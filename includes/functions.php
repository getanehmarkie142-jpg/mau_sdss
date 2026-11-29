<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function getDashboardCopyrightText(): string
{
    $default = '© 2026 Mekdela Amba University. All Rights Reserved.';
    try {
        $stmt = getPDO()->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :key LIMIT 1');
        $stmt->execute([':key' => 'dashboard_copyright_text']);
        $value = trim((string) ($stmt->fetchColumn() ?: ''));
        return $value !== '' ? $value : $default;
    } catch (Throwable) {
        return $default;
    }
}

function getDashboardLogoUrl(): string
{
    $default = 'image/logo.png';
    try {
        $stmt = getPDO()->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :key LIMIT 1');
        $stmt->execute([':key' => 'dashboard_logo_path']);
        $path = trim((string) ($stmt->fetchColumn() ?: ''));
        if ($path !== $default && !preg_match('#^uploads/branding/[A-Za-z0-9._-]+\.(?:png|jpe?g|jfif|webp)$#i', $path)) {
            $path = $default;
        }
        return '/mau_sdss/' . $path;
    } catch (Throwable) {
        return '/mau_sdss/' . $default;
    }
}

function getDashboardHeaderLogoUrl(): string
{
    return getDashboardLogoUrl();
}

function redirectWithMessage(string $message, string $type = 'success'): never
{
    $location = 'departments.php?' . http_build_query(['message' => $message, 'type' => $type]);
    header('Location: ' . $location);
    exit;
}

function validateDepartmentName(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('Department name is required.');
    }
    if (mb_strlen($name) > 150) {
        throw new InvalidArgumentException('Department name must be 150 characters or fewer.');
    }
    return $name;
}

function validId(mixed $value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        throw new InvalidArgumentException('Invalid record ID.');
    }
    return (int) $id;
}

function auditLog(PDO $pdo, string $action, string $targetType, ?int $targetId, string $description): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, target_type, target_id, description, ip_address, user_agent)
         VALUES (:user_id, :action, :target_type, :target_id, :description, :ip_address, :user_agent)'
    );
    $stmt->execute([
        ':user_id' => $_SESSION['user_id'] ?? null,
        ':action' => $action,
        ':target_type' => $targetType,
        ':target_id' => $targetId,
        ':description' => $description,
        ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
        ':user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 500) : null,
    ]);
}

function deleteStudentUpload(PDO $pdo, int $uploadId): int
{
    $pdo->beginTransaction();
    try {
        $uploadStmt = $pdo->prepare('SELECT file_name, tracking_complete FROM student_uploads WHERE id = :id FOR UPDATE');
        $uploadStmt->execute([':id' => $uploadId]);
        $upload = $uploadStmt->fetch(PDO::FETCH_ASSOC);
        if (!$upload) {
            throw new RuntimeException('That upload history record no longer exists.');
        }
        if ((int) $upload['tracking_complete'] !== 1) {
            $deleteUploadStmt = $pdo->prepare('DELETE FROM student_uploads WHERE id = :id');
            $deleteUploadStmt->execute([':id' => $uploadId]);
            auditLog(
                $pdo,
                'STUDENT_UPLOAD_HISTORY_DELETED',
                'student_uploads',
                $uploadId,
                'Removed only this legacy upload history entry; student records and other uploads were not changed.'
            );
            $pdo->commit();
            return 0;
        }

        $recordsStmt = $pdo->prepare('SELECT user_id FROM student_upload_records WHERE upload_id = :upload_id FOR UPDATE');
        $recordsStmt->execute([':upload_id' => $uploadId]);
        $userIds = array_map('intval', $recordsStmt->fetchAll(PDO::FETCH_COLUMN));

        $deleteResultsStmt = $pdo->prepare('DELETE FROM placement_run_results WHERE student_id = :user_id');
        $deleteUserStmt = $pdo->prepare("DELETE FROM users WHERE id = :user_id AND role = 'student'");
        $placementLogsExist = $pdo->query("SHOW TABLES LIKE 'placement_logs'")->fetchColumn() !== false;
        $deletePlacementLogsStmt = $placementLogsExist
            ? $pdo->prepare('DELETE FROM placement_logs WHERE user_id = :user_id')
            : null;
        foreach ($userIds as $userId) {
            $deleteResultsStmt->execute([':user_id' => $userId]);
            $deletePlacementLogsStmt?->execute([':user_id' => $userId]);
            $deleteUserStmt->execute([':user_id' => $userId]);
        }

        $deleteUploadStmt = $pdo->prepare('DELETE FROM student_uploads WHERE id = :id');
        $deleteUploadStmt->execute([':id' => $uploadId]);
        auditLog(
            $pdo,
            'STUDENT_UPLOAD_AND_RECORDS_DELETED',
            'student_uploads',
            $uploadId,
            'Removed upload history and ' . count($userIds) . ' student account(s) created by that file, including their related records.'
        );
        $pdo->commit();
        return count($userIds);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function createNotification(PDO $pdo, int $userId, string $title, string $message, string $status = 'unread', ?string $type = null, ?string $actionUrl = null): void
{
    if ($userId <= 0) {
        return;
    }

    $title = trim($title);
    $message = trim($message);
    if ($title === '' || $message === '') {
        return;
    }

    $columns = [];
    try {
        $columns = $pdo->query('SHOW COLUMNS FROM notifications')->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        $columns = [];
    }

    $fields = ['user_id', 'title', 'message', 'status'];
    $params = [
        ':user_id' => $userId,
        ':title' => $title,
        ':message' => $message,
        ':status' => in_array($status, ['read', 'unread'], true) ? $status : 'unread',
    ];

    if (in_array('is_read', $columns, true)) {
        $fields[] = 'is_read';
        $params[':is_read'] = $params[':status'] === 'read' ? 1 : 0;
    }

    if (in_array('type', $columns, true) && $type !== null) {
        $fields[] = 'type';
        $params[':type'] = $type;
    }

    if (in_array('action_url', $columns, true) && $actionUrl !== null) {
        $fields[] = 'action_url';
        $params[':action_url'] = $actionUrl;
    }

    if (in_array('created_at', $columns, true)) {
        $fields[] = 'created_at';
        $params[':created_at'] = date('Y-m-d H:i:s');
    }

    $sql = sprintf(
        'INSERT INTO notifications (%s) VALUES (%s)',
        implode(', ', $fields),
        implode(', ', array_map(static fn(string $field): string => ':' . ltrim($field, ':'), $fields))
    );

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
}

function getActiveDepartmentCount(PDO $pdo): int
{
    $stmt = $pdo->query("SELECT COUNT(*)
        FROM departments d
        INNER JOIN colleges c ON c.college_id = d.college_id
        WHERE d.status = 'active'
          AND c.status = 'active'
          AND c.stream IN ('Natural Science', 'Social Science')");
    return min(255, (int) $stmt->fetchColumn());
}

/**
 * Get the active placement rule for a given academic year.
 * Returns the rule array or null if no active rule exists.
 */
function getActivePlacementRule(PDO $pdo, int $academicYearId): ?array
{
    $stmt = $pdo->prepare('
        SELECT pr.* 
        FROM placement_rules pr 
        WHERE pr.academic_year_id = :academic_year_id 
        AND pr.status = "active"
        LIMIT 1
    ');
    $stmt->execute([':academic_year_id' => $academicYearId]);
    $rule = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$rule) {
        return null;
    }
    $rule['max_choices'] = getActiveDepartmentCount($pdo);
    return $rule;
}

function getAffirmativeActionScores(PDO $pdo): array
{
    $pdo->exec("INSERT IGNORE INTO affirmative_scores (category, points) VALUES ('female', 0.00), ('disability', 0.00), ('minority', 0.00)");
    $scores = [
        'female' => 0.0,
        'disability' => 0.0,
        'minority' => 0.0,
    ];
    $stmt = $pdo->query('SELECT category, points FROM affirmative_scores ORDER BY category ASC');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $category = (string) ($row['category'] ?? '');
        if (array_key_exists($category, $scores)) {
            $scores[$category] = (float) $row['points'];
        }
    }
    return $scores;
}

/**
 * Get all placement rules for an academic year (active and inactive).
 */
function getPlacementRulesByAcademicYear(PDO $pdo, int $academicYearId): array
{
    $stmt = $pdo->prepare('
        SELECT pr.*, u.full_name AS created_by_name
        FROM placement_rules pr
        LEFT JOIN users u ON u.id = pr.created_by
        WHERE pr.academic_year_id = :academic_year_id
        ORDER BY pr.status = "active" DESC, pr.created_at DESC
    ');
    $stmt->execute([':academic_year_id' => $academicYearId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Get a specific placement rule by ID.
 */
function getPlacementRuleById(PDO $pdo, int $ruleId): ?array
{
    $stmt = $pdo->prepare('
        SELECT pr.*, u.full_name AS created_by_name
        FROM placement_rules pr
        LEFT JOIN users u ON u.id = pr.created_by
        WHERE pr.id = :id
        LIMIT 1
    ');
    $stmt->execute([':id' => $ruleId]);
    $rule = $stmt->fetch(PDO::FETCH_ASSOC);
    return $rule ?: null;
}

/**
 * Create a new placement rule and deactivate any existing active rule for the same academic year.
 * Returns the new rule ID or throws an exception.
 */
function createPlacementRule(PDO $pdo, int $academicYearId, float $minCgpa, int $maxChoices, string $tieBreaker, ?string $eligibilityNotes, int $createdByUserId): int
{
    // Validate inputs
    if ($minCgpa < 0 || $minCgpa > 4.00) {
        throw new InvalidArgumentException('Minimum CGPA must be between 0.00 and 4.00.');
    }
    $activeDepartmentCount = getActiveDepartmentCount($pdo);
    if ($activeDepartmentCount < 1 || $maxChoices < 1 || $maxChoices > $activeDepartmentCount) {
        throw new InvalidArgumentException('Maximum choices must be between 1 and the number of active departments (' . $activeDepartmentCount . ').');
    }
    if (!in_array($tieBreaker, ['highest_cgpa', 'earliest_submission', 'random'], true)) {
        throw new InvalidArgumentException('Invalid tie breaker value.');
    }
    if ($eligibilityNotes !== null && mb_strlen($eligibilityNotes) > 2000) {
        throw new InvalidArgumentException('Eligibility notes must be 2000 characters or fewer.');
    }

    // Start transaction
    $pdo->beginTransaction();
    try {
        // Deactivate any existing active rule for this academic year
        $deactivateStmt = $pdo->prepare('
            UPDATE placement_rules 
            SET status = "inactive", updated_at = CURRENT_TIMESTAMP
            WHERE academic_year_id = :academic_year_id AND status = "active"
        ');
        $deactivateStmt->execute([':academic_year_id' => $academicYearId]);

        // Create the new rule
        $insertStmt = $pdo->prepare('
            INSERT INTO placement_rules 
            (academic_year_id, min_cgpa, max_choices, tie_breaker, eligibility_notes, status, created_by, created_at, updated_at)
            VALUES (:academic_year_id, :min_cgpa, :max_choices, :tie_breaker, :eligibility_notes, "active", :created_by, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ');
        $insertStmt->execute([
            ':academic_year_id' => $academicYearId,
            ':min_cgpa' => $minCgpa,
            ':max_choices' => $maxChoices,
            ':tie_breaker' => $tieBreaker,
            ':eligibility_notes' => $eligibilityNotes,
            ':created_by' => $createdByUserId,
        ]);

        $newRuleId = (int) $pdo->lastInsertId();

        $pdo->commit();
        return $newRuleId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Update an existing placement rule.
 */
function updatePlacementRule(PDO $pdo, int $ruleId, float $minCgpa, int $maxChoices, string $tieBreaker, ?string $eligibilityNotes): void
{
    // Validate inputs
    if ($minCgpa < 0 || $minCgpa > 4.00) {
        throw new InvalidArgumentException('Minimum CGPA must be between 0.00 and 4.00.');
    }
    $activeDepartmentCount = getActiveDepartmentCount($pdo);
    if ($activeDepartmentCount < 1 || $maxChoices < 1 || $maxChoices > $activeDepartmentCount) {
        throw new InvalidArgumentException('Maximum choices must be between 1 and the number of active departments (' . $activeDepartmentCount . ').');
    }
    if (!in_array($tieBreaker, ['highest_cgpa', 'earliest_submission', 'random'], true)) {
        throw new InvalidArgumentException('Invalid tie breaker value.');
    }
    if ($eligibilityNotes !== null && mb_strlen($eligibilityNotes) > 2000) {
        throw new InvalidArgumentException('Eligibility notes must be 2000 characters or fewer.');
    }

    $stmt = $pdo->prepare('
        UPDATE placement_rules
        SET min_cgpa = :min_cgpa,
            max_choices = :max_choices,
            tie_breaker = :tie_breaker,
            eligibility_notes = :eligibility_notes,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
    ');
    $stmt->execute([
        ':id' => $ruleId,
        ':min_cgpa' => $minCgpa,
        ':max_choices' => $maxChoices,
        ':tie_breaker' => $tieBreaker,
        ':eligibility_notes' => $eligibilityNotes,
    ]);
}

/**
 * Activate a specific rule and deactivate others for the same academic year.
 */
function activatePlacementRule(PDO $pdo, int $ruleId, int $academicYearId): void
{
    $pdo->beginTransaction();
    try {
        // Get the rule to verify it exists
        $rule = getPlacementRuleById($pdo, $ruleId);
        if (!$rule) {
            throw new InvalidArgumentException('Placement rule not found.');
        }

        // Deactivate all other rules for this academic year
        $deactivateStmt = $pdo->prepare('
            UPDATE placement_rules 
            SET status = "inactive", updated_at = CURRENT_TIMESTAMP
            WHERE academic_year_id = :academic_year_id AND id != :id
        ');
        $deactivateStmt->execute([
            ':academic_year_id' => $academicYearId,
            ':id' => $ruleId,
        ]);

        // Activate this rule
        $activateStmt = $pdo->prepare('
            UPDATE placement_rules
            SET status = "active", updated_at = CURRENT_TIMESTAMP
            WHERE id = :id
        ');
        $activateStmt->execute([':id' => $ruleId]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Deactivate a placement rule.
 */
function deactivatePlacementRule(PDO $pdo, int $ruleId): void
{
    $stmt = $pdo->prepare('
        UPDATE placement_rules
        SET status = "inactive", updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
    ');
    $stmt->execute([':id' => $ruleId]);
}

/**
 * Delete a placement rule permanently.
 * Note: This only deletes the rule definition, not the historical placement data.
 * The foreign key constraint in the placements table will set placement_rule_id to NULL.
 */
function deletePlacementRule(PDO $pdo, int $ruleId): void
{
    $stmt = $pdo->prepare('DELETE FROM placement_rules WHERE id = :id');
    $stmt->execute([':id' => $ruleId]);
}

/**
 * Create or reuse an academic year record using a manually entered label.
 */
function findOrCreateAcademicYear(PDO $pdo, string $yearLabel): int
{
    $label = trim($yearLabel);
    if ($label === '') {
        throw new InvalidArgumentException('Academic year is required.');
    }

    $existingStmt = $pdo->prepare('
        SELECT id
        FROM academic_years
        WHERE year_label = :year_label
        LIMIT 1
    ');
    $existingStmt->execute([':year_label' => $label]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        return (int) $existing['id'];
    }

    $startYear = null;
    $endYear = null;

    if (preg_match('/(\d{4})\s*\/\s*(\d{4})/', $label, $matches)) {
        $startYear = (int) $matches[1];
        $endYear = (int) $matches[2];
    } elseif (preg_match('/(\d{4})/', $label, $matches)) {
        $startYear = (int) $matches[1];
        $endYear = $startYear + 1;
    }

    if ($startYear === null || $endYear === null) {
        $startYear = (int) date('Y');
        $endYear = $startYear + 1;
    }

    $insertStmt = $pdo->prepare('
        INSERT INTO academic_years (year_label, start_year, end_year, is_active)
        VALUES (:year_label, :start_year, :end_year, 1)
    ');
    $insertStmt->execute([
        ':year_label' => $label,
        ':start_year' => $startYear,
        ':end_year' => $endYear,
    ]);

    return (int) $pdo->lastInsertId();
}

/**
 * Get all academic years from the database.
 */
function getAcademicYears(PDO $pdo): array
{
    $stmt = $pdo->query('
        SELECT id, year_label, start_year, end_year, is_active
        FROM academic_years
        ORDER BY end_year DESC, start_year DESC
    ');
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Get active academic years only.
 */
function getActiveAcademicYears(PDO $pdo): array
{
    $stmt = $pdo->query('
        SELECT id, year_label, start_year, end_year, is_active
        FROM academic_years
        WHERE is_active = 1
        ORDER BY end_year DESC, start_year DESC
    ');
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Get the most recent active academic year ID.
 */
function getCurrentAcademicYearId(PDO $pdo): ?int
{
    $stmt = $pdo->query('
        SELECT id 
        FROM academic_years
        WHERE is_active = 1
        ORDER BY end_year DESC, start_year DESC
        LIMIT 1
    ');
    $year = $stmt->fetch(PDO::FETCH_ASSOC);
    return $year ? (int) $year['id'] : null;
}
