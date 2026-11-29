<?php

declare(strict_types=1);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/auth/session.php';

startSecureSession();

$pdo = getPDO();
$role = normalizeRole((string) ($_SESSION['role'] ?? ''));
$loginUrl = file_exists(__DIR__ . '/login.php') ? 'login.php' : 'login.html';
$maintenanceMessage = 'The system is currently under maintenance. Please try again later.';

$roleDashboardMap = [
    'admin' => 'admin/dashboard.php',
    'student' => 'student/dashboard.php',
    'department_head' => 'department_head/dashboard.php',
    'college_dean' => 'college_dean/dashboard.php',
    'registrar_officer' => 'registrar/dashboard.php',
];

$dashboardUrl = $roleDashboardMap[$role] ?? $loginUrl;

function isMaintenancePageModeEnabled(PDO $pdo): bool
{
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode' LIMIT 1");
        $stmt->execute();
        $value = trim((string) ($stmt->fetchColumn() ?: '0'));
        return $value === '1' || strtolower($value) === 'true';
    } catch (Throwable $e) {
        error_log('Maintenance mode check error: ' . $e->getMessage());
        return true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['check_again'])) {
    $maintenanceEnabled = isMaintenancePageModeEnabled($pdo);

    if (!$maintenanceEnabled) {
        if ($role !== '' && isset($roleDashboardMap[$role])) {
            header('Location: ' . $roleDashboardMap[$role]);
            exit;
        }

        header('Location: ' . $loginUrl);
        exit;
    }

    header('Location: maintenance.php');
    exit;
}

$maintenanceEnabled = isMaintenancePageModeEnabled($pdo);

if (!$maintenanceEnabled) {
    if ($role !== '' && isset($roleDashboardMap[$role])) {
        header('Location: ' . $roleDashboardMap[$role]);
        exit;
    }

    header('Location: ' . $loginUrl);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_message' LIMIT 1");
    $stmt->execute();
    $customMessage = trim((string) ($stmt->fetchColumn() ?: ''));
    if ($customMessage !== '') {
        $maintenanceMessage = $customMessage;
    }
} catch (Throwable $e) {
    error_log('Maintenance message error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Maintenance | MAU SDSS</title>
    <style>
        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: linear-gradient(135deg, #eaf6ff, #f5f7fb);
            color: #1f2a37;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
        }

        .maintenance-box {
            max-width: 620px;
            background: #fff;
            border-radius: 18px;
            box-shadow: 0 12px 40px rgba(15, 23, 42, 0.12);
            padding: 40px 32px;
            text-align: center;
        }

        .badge {
            display: inline-block;
            background: #dbeafe;
            color: #1d4ed8;
            border-radius: 999px;
            padding: 8px 14px;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        h1 {
            margin: 18px 0 12px;
            font-size: 2.1rem;
        }

        p {
            font-size: 1rem;
            line-height: 1.6;
            color: #475569;
        }

        .actions {
            margin-top: 22px;
            display: flex;
            justify-content: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        form {
            display: inline-block;
        }

        .action-btn {
            display: inline-block;
            text-decoration: none;
            padding: 12px 18px;
            border-radius: 10px;
            font-weight: 600;
            border: none;
            cursor: pointer;
            font-size: 1rem;
            line-height: 1.2;
            transition: all 0.2s ease;
        }

        .action-btn.primary {
            background: #0f6cbd;
            color: white;
        }

        .action-btn.secondary {
            background: #e2e8f0;
            color: #1f2a37;
        }

        .action-btn:hover {
            filter: brightness(0.98);
        }
    </style>
</head>

<body>
    <div class="maintenance-box">
        <div class="badge">Maintenance</div>
        <h1>System Under Maintenance</h1>
        <p><?= htmlspecialchars($maintenanceMessage, ENT_QUOTES, 'UTF-8'); ?></p>
        <div class="actions">
            <form method="POST" action="maintenance.php">
                <button class="action-btn primary" type="submit" name="check_again" value="1">Check Again</button>
            </form>
            <a class="action-btn secondary" href="auth/logout.php">Logout</a>
        </div>
    </div>
</body>

</html>