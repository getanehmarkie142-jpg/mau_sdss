<?php
/**
 * Admin: Support Settings Management
 * 
 * Edit support center settings (working hours, messages, descriptions).
 * Only admin users can access this page.
 */

session_start();

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';

// Verify admin is logged in
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    die('Access Denied');
}

$pdo = getPDO();
$error = null;
$success = null;
$settings = [];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Security token validation failed.';
    } else {
        try {
            // Update each setting
            $settings_to_update = [
                'working_days' => $_POST['working_days'] ?? 'Monday - Friday',
                'morning_hours' => $_POST['morning_hours'] ?? '08:30 AM - 12:00 PM',
                'afternoon_hours' => $_POST['afternoon_hours'] ?? '01:00 PM - 05:00 PM',
                'support_center_description' => $_POST['support_center_description'] ?? '',
                'priority_message' => $_POST['priority_message'] ?? '',
                'no_offices_message' => $_POST['no_offices_message'] ?? ''
            ];

            $update_stmt = $pdo->prepare('
                UPDATE support_settings
                SET setting_value = :value
                WHERE setting_key = :key
            ');

            foreach ($settings_to_update as $key => $value) {
                $update_stmt->execute([
                    ':key' => $key,
                    ':value' => $value
                ]);
            }

            $success = 'Support settings updated successfully.';
        } catch (Exception $e) {
            error_log('Update Settings Error: ' . $e->getMessage());
            $error = 'An error occurred while updating settings.';
        }
    }
}

// Fetch current settings
try {
    $stmt = $pdo->query('SELECT setting_key, setting_value FROM support_settings');
    $settings_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($settings_rows as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
} catch (Exception $e) {
    error_log('Fetch Settings Error: ' . $e->getMessage());
    $error = 'An error occurred while fetching settings.';
}

// Get session messages
if (isset($_SESSION['success'])) {
    $success = $_SESSION['success'];
    unset($_SESSION['success']);
}

if (isset($_SESSION['error'])) {
    $error = $_SESSION['error'];
    unset($_SESSION['error']);
}

// Default values
$settings = array_merge([
    'working_days' => 'Monday - Friday',
    'morning_hours' => '08:30 AM - 12:00 PM',
    'afternoon_hours' => '01:00 PM - 05:00 PM',
    'support_center_description' => '',
    'priority_message' => '',
    'no_offices_message' => ''
], $settings);

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support Settings - Admin</title>
    <link rel="stylesheet" href="/mau_sdss/assets/css/dashboard.css">
    <link rel="stylesheet" href="/mau_sdss/assets/css/admin.css">
    <link rel="stylesheet" href="/mau_sdss/assets/css/support.css">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css">
    <style>
        .admin-container {
            background: white;
            border-radius: 8px;
            padding: 30px;
            margin-bottom: 30px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }

        .settings-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 30px;
        }

        .settings-section {
            padding: 20px;
            background: #f9f9f9;
            border-radius: 6px;
            border-left: 4px solid #667eea;
        }

        .settings-section h3 {
            margin-top: 0;
            color: #333;
            font-size: 16px;
            font-weight: 600;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            font-weight: 600;
            margin-bottom: 8px;
            color: #333;
            font-size: 14px;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            padding: 10px;
            border: 1px solid #ddd;
            border-radius: 4px;
            font-size: 14px;
            font-family: inherit;
            box-sizing: border-box;
        }

        .form-group textarea {
            resize: vertical;
            min-height: 80px;
        }

        .form-group small {
            display: block;
            margin-top: 5px;
            color: #999;
            font-size: 12px;
        }

        .full-width {
            grid-column: 1 / -1;
        }

        .btn-group {
            display: flex;
            gap: 10px;
            margin-top: 30px;
            grid-column: 1 / -1;
        }

        @media (max-width: 1024px) {
            .settings-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body class="light-mode">
    <?php include __DIR__ . '/../includes/header.php'; ?>

    <div class="dashboard-container">
        <!-- Simplified admin sidebar -->
        <aside class="sidebar">
            <nav class="sidebar-nav">
                <a href="/admin/dashboard.php" class="sidebar-item">
                    <i class="fas fa-home"></i> Dashboard
                </a>
                <a href="/admin/support_offices.php" class="sidebar-item">
                    <i class="fas fa-building"></i> Support Offices
                </a>
                <a href="/admin/support_settings.php" class="sidebar-item active">
                    <i class="fas fa-cog"></i> Support Settings
                </a>
                <a href="/admin/support_tickets.php" class="sidebar-item">
                    <i class="fas fa-ticket-alt"></i> Support Tickets
                </a>
            </nav>
        </aside>

        <main class="main-content">
            <div class="back-button-container">
                <a href="/admin/dashboard.php" class="back-button">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
            </div>

            <h1><i class="fas fa-cog"></i> Support Center Settings</h1>

            <?php if ($success): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i> <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i> <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <div class="admin-container">
                <form method="POST" class="settings-form">
                    <?php echo csrfField(); ?>

                    <div class="settings-grid">
                        <!-- Working Hours Section -->
                        <div class="settings-section">
                            <h3><i class="fas fa-clock"></i> Working Hours</h3>

                            <div class="form-group">
                                <label for="working_days">Working Days</label>
                                <input type="text" id="working_days" name="working_days"
                                    value="<?php echo e($settings['working_days']); ?>"
                                    placeholder="e.g., Monday - Friday">
                                <small>Days when support is available</small>
                            </div>

                            <div class="form-group">
                                <label for="morning_hours">Morning Shift</label>
                                <input type="text" id="morning_hours" name="morning_hours"
                                    value="<?php echo e($settings['morning_hours']); ?>"
                                    placeholder="e.g., 08:30 AM - 12:00 PM">
                                <small>Morning working hours</small>
                            </div>

                            <div class="form-group">
                                <label for="afternoon_hours">Afternoon Shift</label>
                                <input type="text" id="afternoon_hours" name="afternoon_hours"
                                    value="<?php echo e($settings['afternoon_hours']); ?>"
                                    placeholder="e.g., 01:00 PM - 05:00 PM">
                                <small>Afternoon working hours</small>
                            </div>
                        </div>

                        <!-- Page Messages Section -->
                        <div class="settings-section">
                            <h3><i class="fas fa-message"></i> Messages & Descriptions</h3>

                            <div class="form-group">
                                <label for="support_center_description">Support Center Description</label>
                                <textarea id="support_center_description" name="support_center_description"
                                    placeholder="Brief description shown at top of support page"><?php echo e($settings['support_center_description']); ?></textarea>
                                <small>Displayed in page header</small>
                            </div>
                        </div>

                        <!-- Support Messages Section -->
                        <div class="settings-section">
                            <h3><i class="fas fa-exclamation-triangle"></i> Support Messages</h3>

                            <div class="form-group">
                                <label for="priority_message">Priority Notice</label>
                                <textarea id="priority_message" name="priority_message"
                                    placeholder="Message about support priorities"><?php echo e($settings['priority_message']); ?></textarea>
                                <small>Explains support priority levels</small>
                            </div>
                        </div>

                        <!-- Empty State Message -->
                        <div class="settings-section">
                            <h3><i class="fas fa-inbox"></i> Empty State Message</h3>

                            <div class="form-group">
                                <label for="no_offices_message">No Offices Available Message</label>
                                <textarea id="no_offices_message" name="no_offices_message"
                                    placeholder="Message shown when no offices are available"><?php echo e($settings['no_offices_message']); ?></textarea>
                                <small>Displayed when support offices are unavailable</small>
                            </div>
                        </div>

                        <!-- Action Buttons -->
                        <div class="btn-group">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save"></i> Save Settings
                            </button>
                            <a href="/admin/dashboard.php" class="btn btn-secondary">
                                <i class="fas fa-times"></i> Cancel
                            </a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Settings Preview Card -->
            <div class="admin-container">
                <h2><i class="fas fa-eye"></i> Settings Preview</h2>
                <div class="settings-grid">
                    <div class="settings-section">
                        <h3><i class="fas fa-info-circle"></i> Working Hours Preview</h3>
                        <p><strong><?php echo e($settings['working_days']); ?></strong></p>
                        <p>Morning: <?php echo e($settings['morning_hours']); ?></p>
                        <p>Afternoon: <?php echo e($settings['afternoon_hours']); ?></p>
                    </div>

                    <div class="settings-section">
                        <h3><i class="fas fa-clipboard"></i> Page Description Preview</h3>
                        <p><?php echo e($settings['support_center_description']); ?></p>
                    </div>

                    <div class="settings-section">
                        <h3><i class="fas fa-star"></i> Priority Message Preview</h3>
                        <p><?php echo e($settings['priority_message']); ?></p>
                    </div>

                    <div class="settings-section">
                        <h3><i class="fas fa-inbox"></i> Empty State Preview</h3>
                        <p><?php echo e($settings['no_offices_message']); ?></p>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <?php include __DIR__ . '/../includes/footer.php'; ?>
</body>

</html>