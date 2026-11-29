<?php
declare(strict_types=1);
require_once __DIR__ . '/config/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    $stmt = getPDO()->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'announcement_%'");
    $settings = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $settings[(string) $row['setting_key']] = (string) $row['setting_value'];
    }
    $settings['announcement_footer'] = 'Developed by:- Getaneh Markie Yeshanew | Department of Computer Science';
    echo json_encode(['success' => true, 'settings' => $settings], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'settings' => []]);
}