<?php
/**
 * Submit Support Ticket
 * 
 * Processes student support ticket submissions.
 * Associates ticket with authenticated student only.
 */

session_start();

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';

// Verify student is logged in
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    die(json_encode(['error' => 'Not authenticated']));
}

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /student/support.php');
    exit;
}

// Verify CSRF token
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $_SESSION['error'] = 'Security token validation failed. Please try again.';
    header('Location: /student/support.php');
    exit;
}

$student_id = (int) $_SESSION['user_id'];
$office_id = isset($_POST['office_id']) && !empty($_POST['office_id']) ? (int) $_POST['office_id'] : null;
$subject = trim($_POST['subject'] ?? '');
$message = trim($_POST['message'] ?? '');
$priority = $_POST['priority'] ?? 'normal';

$error = null;
$success = false;

// Validation
if (empty($subject) || strlen($subject) < 3 || strlen($subject) > 255) {
    $error = 'Subject must be between 3 and 255 characters.';
}

if (empty($message) || strlen($message) < 10 || strlen($message) > 2000) {
    $error = 'Message must be between 10 and 2000 characters.';
}

if (!in_array($priority, ['low', 'normal', 'high', 'urgent'])) {
    $error = 'Invalid priority level selected.';
}

try {
    if (!$error) {
        $pdo = getPDO();

        // If office_id provided, verify it exists and is active
        if ($office_id) {
            $check_stmt = $pdo->prepare('
                SELECT id FROM support_offices
                WHERE id = :id AND status = :status
            ');
            $check_stmt->execute([
                ':id' => $office_id,
                ':status' => 'active'
            ]);

            if (!$check_stmt->fetch()) {
                $error = 'Selected office is not available.';
            }
        }

        // Insert ticket
        if (!$error) {
            $insert_stmt = $pdo->prepare('
                INSERT INTO support_tickets
                (student_id, office_id, subject, message, priority, status, created_at, updated_at)
                VALUES (:student_id, :office_id, :subject, :message, :priority, :status, NOW(), NOW())
            ');

            $insert_stmt->execute([
                ':student_id' => $student_id,
                ':office_id' => $office_id,
                ':subject' => $subject,
                ':message' => $message,
                ':priority' => $priority,
                ':status' => 'open'
            ]);

            $success = true;
            $_SESSION['success'] = 'Support ticket submitted successfully. You can track your ticket status in "My Support Tickets".';
        }
    }
} catch (Exception $e) {
    error_log('Support Ticket Submission Error: ' . $e->getMessage());
    $error = 'An error occurred while submitting your ticket. Please try again.';
}

// Redirect back to support page
if ($error) {
    $_SESSION['error'] = $error;
}

header('Location: /student/support.php');
exit;
