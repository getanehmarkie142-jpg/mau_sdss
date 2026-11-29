<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    getJsonResponse(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$office = trim($_POST['office'] ?? '');
$studentId = trim($_POST['student_id'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$email = trim($_POST['email'] ?? '');
$subject = trim($_POST['subject'] ?? '');
$message = trim($_POST['message'] ?? '');

if ($office === '' || $studentId === '' || $subject === '') {
    getJsonResponse(['success' => false, 'message' => 'Office, student ID, and subject are required.'], 400);
}

$pdo = getPDO();
$stmt = $pdo->prepare('INSERT INTO tickets (student_id, office, phone, email, subject, message) VALUES (:student_id, :office, :phone, :email, :subject, :message)');
$stmt->execute([
    ':student_id' => $studentId,
    ':office' => $office,
    ':phone' => $phone,
    ':email' => $email,
    ':subject' => $subject,
    ':message' => $message,
]);

getJsonResponse(['success' => true, 'message' => 'Ticket created successfully.']);
