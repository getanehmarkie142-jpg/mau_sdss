<?php
declare(strict_types=1);

require_once __DIR__ . '/auth/session.php';
ensureSessionStarted();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_GET['current'] ?? '') === '1') {
    echo json_encode(['lang' => $_SESSION['language'] ?? 'en']);
    exit;
}

$language = (string) ($_GET['lang'] ?? '');
if (!in_array($language, ['en', 'am'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unsupported language.']);
    exit;
}

$_SESSION['language'] = $language;
echo json_encode(['success' => true, 'lang' => $language]);