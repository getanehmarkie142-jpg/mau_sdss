<?php
/**
 * Student Support Center
 * 
 * Displays university support offices and allows students
 * to contact appropriate departments or submit support tickets.
 * 
 * All office information is loaded dynamically from the database.
 */

session_start();

// Require authentication and necessary includes
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';

// Verify student is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: /mau_sdss/login.html');
    exit;
}

$error = null;
$success = null;
$support_offices = [];
$support_settings = [];

try {
    $pdo = getPDO();

    // Fetch active support offices
    $stmt = $pdo->prepare('
        SELECT id, office_name, location, phone, email, description, status
        FROM support_offices
        WHERE status = :status
        ORDER BY display_order ASC, office_name ASC
    ');
    $stmt->execute([':status' => 'active']);
    $support_offices = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch support settings
    $stmt = $pdo->prepare('
        SELECT setting_key, setting_value
        FROM support_settings
    ');
    $stmt->execute();
    $settings_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Convert settings to associative array
    foreach ($settings_rows as $row) {
        $support_settings[$row['setting_key']] = $row['setting_value'];
    }

} catch (Exception $e) {
    error_log('Support Center Error: ' . $e->getMessage());
    $error = 'Support information is temporarily unavailable. Please try again later.';
}

// Get page description
$page_description = $support_settings['support_center_description'] ??
    'Need help with registration, password recovery, or departmental placement? Reach the right office quickly.';
$no_offices_message = $support_settings['no_offices_message'] ??
    'No support offices are currently available. Please check again later.';
$priority_message = $support_settings['priority_message'] ??
    'Urgent issues such as password recovery receive high priority support.';
$working_days = $support_settings['working_days'] ?? 'Monday - Friday';
$morning_hours = $support_settings['morning_hours'] ?? '08:30 AM - 12:00 PM';
$afternoon_hours = $support_settings['afternoon_hours'] ?? '01:00 PM - 05:00 PM';

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support Center - Mekdela Amba University</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal">
    <link rel="stylesheet" href="../assets/css/support.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css">
</head>

<body class="student-dashboard student-support-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <main class="main-area">
            <!-- Back Button -->
            <div class="back-button-container">
                <a href="/student/dashboard.php" class="back-button">
                    <i class="fas fa-arrow-left"></i> Back
                </a>
            </div>

            <!-- Page Header -->
            <section class="support-header">
                <div class="header-content">
                    <h1><i class="fas fa-headset"></i> Support Center</h1>
                    <p><?php echo e($page_description); ?></p>
                </div>
            </section>

            <!-- Error Messages -->
            <?php if ($error): ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fas fa-exclamation-circle"></i> <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <!-- Quick Response Desk Section -->
            <section class="quick-response-section">
                <h2><i class="fas fa-bolt"></i> Quick Response Desk</h2>
                <div class="quick-desks">
                    <div class="quick-desk-item">
                        <strong>Academic Registrar Office</strong>
                        <p>Building B, Room 102</p>
                    </div>
                    <div class="quick-desk-item">
                        <strong>ICT Support & Password Recovery</strong>
                        <p>Building B, Room 104</p>
                    </div>
                    <div class="quick-desk-item">
                        <strong>Student Affairs & Disability Quota Office</strong>
                        <p>Support Desk</p>
                    </div>
                </div>
            </section>

            <!-- Support Offices Grid -->
            <section class="support-offices-section">
                <h2><i class="fas fa-building"></i> Support Offices</h2>

                <?php if (!empty($error) || empty($support_offices)): ?>
                    <div class="empty-state">
                        <i class="fas fa-info-circle"></i>
                        <p><?php echo e($no_offices_message); ?></p>
                    </div>
                <?php else: ?>
                    <div class="offices-grid">
                        <?php foreach ($support_offices as $office): ?>
                            <div class="office-card">
                                <div class="card-header">
                                    <i class="fas fa-building office-icon"></i>
                                    <h3><?php echo e($office['office_name']); ?></h3>
                                </div>

                                <div class="card-body">
                                    <?php if ($office['location']): ?>
                                        <div class="office-detail">
                                            <i class="fas fa-map-marker-alt"></i>
                                            <span><?php echo e($office['location']); ?></span>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($office['phone']): ?>
                                        <div class="office-detail">
                                            <i class="fas fa-phone"></i>
                                            <span><?php echo e($office['phone']); ?></span>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($office['email']): ?>
                                        <div class="office-detail">
                                            <i class="fas fa-envelope"></i>
                                            <span><?php echo e($office['email']); ?></span>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($office['description']): ?>
                                        <p class="office-description">
                                            <?php echo e($office['description']); ?>
                                        </p>
                                    <?php endif; ?>
                                </div>

                                <div class="card-actions">
                                    <?php if ($office['phone']): ?>
                                        <a href="tel:<?php echo e($office['phone']); ?>" class="btn btn-call"
                                            title="Call this office">
                                            <i class="fas fa-phone"></i> Call
                                        </a>
                                    <?php endif; ?>

                                    <?php if ($office['email']): ?>
                                        <a href="mailto:<?php echo e($office['email']); ?>" class="btn btn-email"
                                            title="Send email to this office">
                                            <i class="fas fa-envelope"></i> Email
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <!-- Working Hours Section -->
            <section class="working-hours-section">
                <h2><i class="fas fa-clock"></i> Office Working Hours</h2>
                <div class="hours-container">
                    <div class="hours-card">
                        <h3><?php echo e($working_days); ?></h3>
                        <div class="shift">
                            <strong>Morning Shift</strong>
                            <p><?php echo e($morning_hours); ?></p>
                        </div>
                        <div class="shift">
                            <strong>Afternoon Shift</strong>
                            <p><?php echo e($afternoon_hours); ?></p>
                        </div>
                    </div>

                    <div class="priority-notice">
                        <i class="fas fa-star"></i>
                        <p><strong>Support Priority:</strong></p>
                        <p><?php echo e($priority_message); ?></p>
                    </div>
                </div>
            </section>

            <!-- Submit Support Ticket Section -->
            <section class="support-ticket-section">
                <h2><i class="fas fa-ticket-alt"></i> Submit a Support Request</h2>
                <p>If you need additional assistance beyond what's available at the support desks, submit a ticket
                    below.</p>

                <div class="ticket-form-container">
                    <form method="POST" action="/student/submit_support_ticket.php" class="support-ticket-form">
                        <?php echo csrfField(); ?>

                        <div class="form-group">
                            <label for="office_id">Select Office (Optional)</label>
                            <select id="office_id" name="office_id" class="form-control">
                                <option value="">-- Choose an office --</option>
                                <?php foreach ($support_offices as $office): ?>
                                    <option value="<?php echo $office['id']; ?>">
                                        <?php echo e($office['office_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="subject">Subject *</label>
                            <input type="text" id="subject" name="subject" class="form-control"
                                placeholder="Brief subject of your request" maxlength="255" required>
                        </div>

                        <div class="form-group">
                            <label for="message">Message *</label>
                            <textarea id="message" name="message" class="form-control"
                                placeholder="Describe your issue in detail" rows="6" maxlength="2000"
                                required></textarea>
                            <small class="char-count">0/2000 characters</small>
                        </div>

                        <div class="form-group">
                            <label for="priority">Priority Level</label>
                            <select id="priority" name="priority" class="form-control">
                                <option value="normal">Normal</option>
                                <option value="high">High</option>
                                <option value="urgent">Urgent</option>
                            </select>
                            <small>Select "Urgent" only for portal lockouts or critical issues</small>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-paper-plane"></i> Submit Request
                            </button>
                            <button type="reset" class="btn btn-secondary">
                                <i class="fas fa-redo"></i> Clear
                            </button>
                        </div>
                    </form>
                </div>
            </section>

            <!-- My Tickets Section -->
            <section class="my-tickets-section">
                <h2><i class="fas fa-list"></i> My Support Tickets</h2>
                <p><a href="/student/my_support_tickets.php" class="link-button">View my submitted tickets and
                        responses</a></p>
            </section>
        </main>
    </div>
    <?php include __DIR__ . '/_footer.php'; ?>

    <script src="/mau_sdss/assets/js/support.js"></script>
</body>

</html>