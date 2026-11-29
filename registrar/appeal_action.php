<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/security.php';

ensureRole('registrar_officer');

$user = getCurrentUser();
$error = '';
$success = false;

function getIpAddress(): string
{
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        return $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $_SERVER['HTTP_X_FORWARDED_FOR'];
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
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
        throw new Exception('Invalid request token.');
    }

    // Verify POST request
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Invalid request method.');
    }

    // Get and validate action
    $action = trim((string) ($_POST['action'] ?? ''));
    $validActions = ['mark_under_review', 'approve', 'reject', 'delete'];

    if (!in_array($action, $validActions, true)) {
        throw new Exception('Invalid action.');
    }

    // Get and validate appeal ID
    $appealId = (int) ($_POST['appeal_id'] ?? 0);
    if ($appealId <= 0) {
        throw new Exception('Invalid appeal ID.');
    }

    // Get optional comment
    $comment = trim((string) ($_POST['comment'] ?? ''));
    if (in_array($action, ['approve', 'reject'], true) && strlen($comment) === 0) {
        throw new Exception('Please provide a Registrar response before approving or rejecting an appeal.');
    }

    if (strlen($comment) > 2000) {
        throw new Exception('Comment cannot exceed 2000 characters.');
    }

    $comment = $comment ?: null;

    // Database transaction
    $pdo = getPDO();
    $pdo->beginTransaction();

    try {
        // Fetch appeal and verify it exists
        $stmt = $pdo->prepare(
            'SELECT id, student_id, status FROM appeals WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$appealId]);
        $appeal = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$appeal) {
            throw new Exception('Appeal not found.');
        }

        // Verify appeal is in a valid state for action
        if ($action === 'mark_under_review' && $appeal['status'] !== 'pending') {
            throw new Exception('Appeal is not in pending status.');
        }

        if (($action === 'approve' || $action === 'reject') && !in_array($appeal['status'], ['pending', 'under_review'], true)) {
            throw new Exception('Appeal decision has already been made.');
        }

        if ($action === 'delete') {
            $stmt = $pdo->prepare('DELETE FROM appeals WHERE id = ?');
            $stmt->execute([$appealId]);
        }

        // Update appeal based on action
        if ($action === 'delete') {
            // Deletion is complete; do not run decision or notification logic.
        } elseif ($action === 'mark_under_review') {
            $stmt = $pdo->prepare(
                'UPDATE appeals 
                 SET status = ?, registrar_id = ?, registrar_comment = ?, response = ?, reviewed_by = ?
                 WHERE id = ?'
            );
            $stmt->execute(['under_review', (int) $user['id'], $comment, $comment, (int) $user['id'], $appealId]);

            logAuditEvent($pdo, $appealId, (int) $user['id'], 'appeal_marked_under_review', getIpAddress(), 'Appeal marked as under review by registrar');

        } elseif ($action === 'approve') {
            $stmt = $pdo->prepare(
                'UPDATE appeals 
                 SET status = ?, registrar_id = ?, registrar_comment = ?, response = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );
            $stmt->execute(['approved', (int) $user['id'], $comment, $comment, (int) $user['id'], $appealId]);

            logAuditEvent($pdo, $appealId, (int) $user['id'], 'appeal_approved', getIpAddress(), 'Appeal approved by registrar');

        } elseif ($action === 'reject') {
            $stmt = $pdo->prepare(
                'UPDATE appeals 
                 SET status = ?, registrar_id = ?, registrar_comment = ?, response = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );
            $stmt->execute(['rejected', (int) $user['id'], $comment, $comment, (int) $user['id'], $appealId]);

            logAuditEvent($pdo, $appealId, (int) $user['id'], 'appeal_rejected', getIpAddress(), 'Appeal rejected by registrar');
        }

        if ($action !== 'delete') {
            // Create notification for student about the decision
            $stmt = $pdo->prepare(
                'SELECT student_id FROM appeals WHERE id = ? LIMIT 1'
            );
            $stmt->execute([$appealId]);
            $appealRecord = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($appealRecord) {
                $statusMap = [
                    'mark_under_review' => ['Under Review', 'info'],
                    'approve' => ['Appeal Approved', 'success'],
                    'reject' => ['Appeal Rejected', 'error'],
                ];

                list($title, $type) = $statusMap[$action];

                $messages = [
                    'mark_under_review' => 'Your appeal is now under review by the registrar.',
                    'approve' => 'Good news! Your appeal has been approved by the registrar.',
                    'reject' => 'Your appeal has been reviewed and unfortunately has been rejected by the registrar.',
                ];

                $message = $messages[$action];
                if ($comment !== null) {
                    $message .= ' Registrar note: ' . $comment;
                }
                $actionUrl = sprintf('/mau_sdss/student/appeal_status.php?id=%d', $appealId);

                try {
                    createNotification(
                        $pdo,
                        (int) $appealRecord['student_id'],
                        $title,
                        $message,
                        'unread',
                        $type,
                        $actionUrl
                    );
                } catch (Throwable $notificationException) {
                    error_log('Appeal notification error: ' . $notificationException->getMessage());
                }
            }
        }

        $pdo->commit();
        $success = true;

    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

} catch (Throwable $exception) {
    error_log('Appeal action error: ' . $exception->getMessage());
    $error = $exception->getMessage();
}

// Redirect based on result
if ($success) {
    $_SESSION['action_success'] = true;
    $redirect = $action === 'delete'
        ? 'appeals.php'
        : 'appeal_details.php?id=' . (int) $appealId . '&success=1';
    header('Location: ' . $redirect);
    exit;
} else {
    $_SESSION['action_error'] = $error;
    header('Location: appeal_details.php?id=' . (int) $appealId . '&error=1');
    exit;
}
