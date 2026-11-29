<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

ensureSessionStarted();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
        redirectToDashboardByRole($_SESSION['role']);
    }
    header('Location: login.html');
    exit;
}

$rawPayload = file_get_contents('php://input');
$payload = json_decode($rawPayload, true) ?? [];
$username = trim($payload['username'] ?? $_POST['username'] ?? $_POST['userId'] ?? '');
$password = $payload['password'] ?? $_POST['password'] ?? '';
$isJson = !empty($rawPayload) && json_last_error() === JSON_ERROR_NONE;

if ($username === '' || $password === '') {
    $message = 'Username and password are required.';
    if ($isJson) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    }

    header('Location: login.html?error=' . urlencode($message));
    exit;
}

$result = authenticateUser($username, $password);
if (!$result['success']) {
    if ($isJson) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => $result['message']]);
        exit;
    }

    header('Location: login.html?error=' . urlencode($result['message']));
    exit;
}

setUserSession($result['user']);
$normalizedRole = normalizeRole((string)($result['user']['role'] ?? ''));
$redirectUrl = getDashboardByRole($normalizedRole);

if ($isJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'redirect' => $redirectUrl]);
    exit;
}

header('Location: ' . $redirectUrl);
exit;
