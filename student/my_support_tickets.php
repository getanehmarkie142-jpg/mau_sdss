<?php
/**
 * My Support Tickets
 * 
 * Shows student their submitted support tickets and responses.
 */

session_start();

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';

// Verify student is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: /mau_sdss/login.html');
    exit;
}

$student_id = (int) $_SESSION['user_id'];
$tickets = [];
$error = null;

try {
    $pdo = getPDO();

    // Fetch student's tickets with office information
    $stmt = $pdo->prepare('
        SELECT 
            t.id,
            t.subject,
            t.message,
            t.priority,
            t.status,
            t.admin_response,
            t.response_date,
            t.created_at,
            t.updated_at,
            COALESCE(o.office_name, "General Support") as office_name
        FROM support_tickets t
        LEFT JOIN support_offices o ON t.office_id = o.id
        WHERE t.student_id = :student_id
        ORDER BY 
            CASE t.status
                WHEN "open" THEN 1
                WHEN "in_progress" THEN 2
                WHEN "resolved" THEN 3
                WHEN "closed" THEN 4
                ELSE 5
            END ASC,
            CASE t.priority
                WHEN "urgent" THEN 1
                WHEN "high" THEN 2
                WHEN "normal" THEN 3
                WHEN "low" THEN 4
                ELSE 5
            END ASC,
            t.created_at DESC
    ');

    $stmt->execute([':student_id' => $student_id]);
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {
    error_log('My Tickets Error: ' . $e->getMessage());
    $error = 'Unable to load your tickets. Please try again later.';
}

// Get session messages
$success = $_SESSION['success'] ?? null;
if ($success)
    unset($_SESSION['success']);

$error = $error ?? ($_SESSION['error'] ?? null);
if ($error)
    unset($_SESSION['error']);

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Support Tickets - Mekdela Amba University</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal">
    <link rel="stylesheet" href="../assets/css/support.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css">
</head>

<body class="light-mode">
    <?php include __DIR__ . '/../includes/header.php'; ?>

    <div class="dashboard-container">
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <main class="main-content">
            <!-- Back Button -->
            <div class="back-button-container">
                <a href="/student/support.php" class="back-button">
                    <i class="fas fa-arrow-left"></i> Back to Support Center
                </a>
            </div>

            <!-- Page Header -->
            <section class="support-header">
                <div class="header-content">
                    <h1><i class="fas fa-ticket-alt"></i> My Support Tickets</h1>
                    <p>Track your submitted support requests and responses</p>
                </div>
            </section>

            <!-- Success Messages -->
            <?php if ($success): ?>
                <div class="alert alert-success" role="alert">
                    <i class="fas fa-check-circle"></i> <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <!-- Error Messages -->
            <?php if ($error): ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fas fa-exclamation-circle"></i> <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <!-- Tickets Container -->
            <section class="tickets-section">
                <?php if (empty($tickets)): ?>
                    <div class="empty-state">
                        <i class="fas fa-inbox"></i>
                        <h3>No Tickets Yet</h3>
                        <p>You haven't submitted any support tickets yet.</p>
                        <a href="/student/support.php" class="btn btn-primary">
                            <i class="fas fa-plus"></i> Submit a Request
                        </a>
                    </div>
                <?php else: ?>
                    <div class="tickets-list">
                        <?php foreach ($tickets as $ticket): ?>
                            <div class="ticket-card">
                                <div class="ticket-header">
                                    <div class="ticket-title-group">
                                        <h3><?php echo e($ticket['subject']); ?></h3>
                                        <span class="ticket-id">Ticket #<?php echo $ticket['id']; ?></span>
                                    </div>
                                    <div class="ticket-badges">
                                        <span class="badge badge-status badge-<?php echo $ticket['status']; ?>">
                                            <?php echo ucfirst($ticket['status']); ?>
                                        </span>
                                        <span class="badge badge-priority badge-priority-<?php echo $ticket['priority']; ?>">
                                            <?php echo ucfirst($ticket['priority']); ?>
                                        </span>
                                    </div>
                                </div>

                                <div class="ticket-body">
                                    <div class="ticket-meta">
                                        <span class="meta-item">
                                            <i class="fas fa-building"></i>
                                            <?php echo e($ticket['office_name']); ?>
                                        </span>
                                        <span class="meta-item">
                                            <i class="fas fa-calendar"></i>
                                            <?php echo date('M d, Y H:i', strtotime($ticket['created_at'])); ?>
                                        </span>
                                    </div>

                                    <div class="ticket-message">
                                        <p><?php echo nl2br(e(substr($ticket['message'], 0, 200))); ?><?php echo strlen($ticket['message']) > 200 ? '...' : ''; ?>
                                        </p>
                                    </div>

                                    <?php if ($ticket['admin_response']): ?>
                                        <div class="admin-response">
                                            <strong><i class="fas fa-reply"></i> Admin Response</strong>
                                            <p><?php echo nl2br(e(substr($ticket['admin_response'], 0, 200))); ?><?php echo strlen($ticket['admin_response']) > 200 ? '...' : ''; ?>
                                            </p>
                                            <?php if ($ticket['response_date']): ?>
                                                <small>Responded on
                                                    <?php echo date('M d, Y H:i', strtotime($ticket['response_date'])); ?></small>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div class="ticket-actions">
                                    <a href="/student/ticket_detail.php?id=<?php echo $ticket['id']; ?>"
                                        class="btn btn-small btn-info">
                                        <i class="fas fa-eye"></i> View Details
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>

    <?php include __DIR__ . '/../includes/footer.php'; ?>

    <script src="/mau_sdss/assets/js/support.js"></script>
</body>

</html>