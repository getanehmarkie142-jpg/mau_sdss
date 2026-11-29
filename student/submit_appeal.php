<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/functions.php';

ensureRole('student');

$user = getCurrentUser();
$sessionStudentId = trim((string) ($_SESSION['student_id'] ?? ''));

$error = '';
$success = false;
$appealId = null;

function getIpAddress(): string
{
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        return $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $_SERVER['HTTP_X_FORWARDED_FOR'];
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function sanitizeFilename(string $filename): string
{
    return preg_replace('/[^a-zA-Z0-9._-]/', '', basename($filename)) ?: 'file';
}

function logAuditEvent(PDO $pdo, int $appealId, int $userId, string $action, string $ipAddress, ?string $details = null): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO appeal_audit_log (appeal_id, user_id, action, ip_address, details, created_at)
             VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
        );
        $stmt->execute([
            $appealId,
            $userId,
            $action,
            $ipAddress,
            $details,
        ]);
    } catch (Throwable $e) {
        error_log('Audit log error: ' . $e->getMessage());
    }
}

try {
    // Verify CSRF token
    if (!verifyCsrfToken()) {
        throw new Exception('Invalid request token. Please refresh and try again.');
    }

    // Verify POST request
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Invalid request method.');
    }

    // Get and validate placement ID
    $placementId = (int) ($_POST['placement_id'] ?? 0);
    if ($placementId < 0) {
        throw new Exception('Invalid placement ID.');
    }

    // Get and validate appeal reason
    $reason = trim((string) ($_POST['reason'] ?? ''));
    $validReasons = ['incorrect_placement', 'academic_record_issue', 'department_allocation_issue', 'eligibility_issue', 'gpa_academic_score_issue', 'other'];
    if (!in_array($reason, $validReasons, true)) {
        throw new Exception('Invalid appeal reason.');
    }

    // Get and validate explanation
    $explanation = trim((string) ($_POST['explanation'] ?? ''));
    if (strlen($explanation) < 20 || strlen($explanation) > 2000) {
        throw new Exception('Explanation must be between 20 and 2000 characters.');
    }

    // Sanitize explanation (remove malicious HTML)
    $explanation = htmlspecialchars($explanation, ENT_QUOTES, 'UTF-8');

    // Get and validate other reason (if applicable)
    $otherReason = null;
    if ($reason === 'other') {
        $otherReason = trim((string) ($_POST['other_reason'] ?? ''));
        if (strlen($otherReason) === 0) {
            throw new Exception('Please specify the reason for "Other".');
        }
        if (strlen($otherReason) > 255) {
            throw new Exception('Other reason cannot exceed 255 characters.');
        }
        $otherReason = htmlspecialchars($otherReason, ENT_QUOTES, 'UTF-8');
    }

    // Database transaction
    $pdo = getPDO();
    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare(
            'SELECT id, department_id FROM placements
             WHERE student_id = ? AND status = ? AND department_id IS NOT NULL
             ORDER BY assigned_at DESC, created_at DESC
             LIMIT 1'
        );
        $stmt->execute([(int) $user['id'], 'assigned']);
        $placementCheck = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$placementCheck) {
            throw new Exception('You can submit an appeal only after a department has been assigned to you.');
        }
        if ($placementId !== (int) $placementCheck['id']) {
            throw new Exception('Invalid placement ID or access denied.');
        }

        // Check for existing active appeal
        $stmt = $pdo->prepare(
            'SELECT id FROM appeals
             WHERE student_id = ? AND status IN (?, ?)
             LIMIT 1'
        );
        $stmt->execute([
            (int) $user['id'],
            'pending',
            'under_review',
        ]);

        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
            throw new Exception('You already have an active appeal for this placement.');
        }

        $currentDepartmentId = $placementCheck && $placementCheck['department_id'] !== null
            ? (int) $placementCheck['department_id']
            : null;

        // Store the appeal using the shared placement appeal schema.
        $stmt = $pdo->prepare(
            'INSERT INTO appeals (student_id, placement_id, current_department_id, reason, other_reason, explanation, status, submitted_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
        );

        $stmt->execute([
            (int) $user['id'],
            $placementId > 0 ? $placementId : null,
            $currentDepartmentId,
            $reason,
            $otherReason,
            $explanation,
            'pending',
        ]);

        $appealId = (int) $pdo->lastInsertId();

        if ($appealId <= 0) {
            throw new Exception('Failed to create appeal record.');
        }

        // Log audit event
        logAuditEvent($pdo, $appealId, (int) $user['id'], 'appeal_submitted', getIpAddress(), 'Appeal submitted by student');

        // Notify active Registrar officers so the appeal appears in the Registrar workflow.
        $stmt = $pdo->prepare(
            'SELECT id FROM users WHERE role = ? AND status = ? ORDER BY id'
        );
        $stmt->execute(['registrar_officer', 'ACTIVE']);
        $registrars = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($registrars as $registrarId) {
            $notificationTitle = 'New Student Appeal';
            $notificationMessage = sprintf(
                'A new appeal has been submitted by %s (Student ID: %s). Appeal ID: AP-%05d',
                htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($sessionStudentId, ENT_QUOTES, 'UTF-8'),
                $appealId
            );
            $actionUrl = sprintf('/mau_sdss/registrar/appeal_details.php?id=%d', $appealId);

            createNotification(
                $pdo,
                (int) $registrarId,
                $notificationTitle,
                $notificationMessage,
                'unread',
                'warning',
                $actionUrl
            );
        }

        $pdo->commit();
        $success = true;

    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

} catch (Throwable $exception) {
    error_log('Appeal submission error: ' . $exception->getMessage());
    $error = $exception->getMessage();
}

// Redirect based on result
if ($success && $appealId) {
    $_SESSION['appeal_success'] = true;
    $_SESSION['appeal_id'] = $appealId;
    header('Location: appeal_status.php?id=' . (int) $appealId . '&success=1');
    exit;
} else {
    $_SESSION['appeal_error'] = $error;
    header('Location: appeal.php?error=1');
    exit;
}
