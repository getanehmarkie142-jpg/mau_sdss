<?php
/**
 * Ticket Detail View
 * 
 * Shows full details of a single support ticket.
 * Students can only view their own tickets.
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
$ticket_id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$ticket = null;
$error = null;

try {
    if ($ticket_id <= 0) {
        $error = 'Invalid ticket ID.';
    } else {
        $pdo = getPDO();

        // Fetch ticket - verify it belongs to this student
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
            WHERE t.id = :id AND t.student_id = :student_id
        ');

        $stmt->execute([
            ':id' => $ticket_id,
            ':student_id' => $student_id
        ]);

        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$ticket) {
            $error = 'Ticket not found or you do not have access to it.';
        }
    }
} catch (Exception $e) {
    error_log('Ticket Detail Error: ' . $e->getMessage());
    $error = 'Unable to load ticket details. Please try again later.';
}

function getStatusColor($status)
{
    $colors = [
        'open' => '#ff9800',
        'in_progress' => '#2196f3',
        'resolved' => '#4caf50',
        'closed' => '#9e9e9e'
    ];
    return $colors[$status] ?? '#999';
}

function getPriorityColor($priority)
{
    $colors = [
        'low' => '#4caf50',
        'normal' => '#2196f3',
        'high' => '#ff9800',
        'urgent' => '#f44336'
    ];
    return $colors[$priority] ?? '#999';
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ticket Details - Support Center</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal">
    <link rel="stylesheet" href="../assets/css/support.css">
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css">
    <style>
        .ticket-detail-container {
            max-width: 900px;
            margin: 0 auto;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
            overflow: hidden;
        }

        .ticket-detail-header {
            padding: 30px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }

        .ticket-detail-header h2 {
            font-size: 28px;
            margin: 0 0 10px 0;
        }

        .ticket-meta-row {
            display: flex;
            gap: 30px;
            flex-wrap: wrap;
            margin-top: 15px;
        }

        .ticket-meta-item {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .ticket-detail-body {
            padding: 30px;
        }

        .detail-section {
            margin-bottom: 30px;
        }

        .detail-section h3 {
            font-size: 16px;
            font-weight: 600;
            color: #333;
            margin-bottom: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .detail-section p {
            color: #666;
            line-height: 1.6;
            white-space: pre-wrap;
            word-wrap: break-word;
        }

        .admin-response-box {
            background: #f5f5f5;
            border-left: 4px solid #4caf50;
            padding: 20px;
            border-radius: 4px;
            margin-top: 10px;
        }

        .admin-response-box strong {
            display: block;
            margin-bottom: 10px;
            color: #333;
        }

        .admin-response-box p {
            color: #555;
        }

        .response-date {
            font-size: 12px;
            color: #999;
            margin-top: 10px;
        }

        .back-button-container {
            margin-bottom: 20px;
        }
    </style>
</head>

<body class="light-mode">
    <?php include __DIR__ . '/../includes/header.php'; ?>

    <div class="dashboard-container">
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <main class="main-content">
            <div class="back-button-container">
                <a href="/student/my_support_tickets.php" class="back-button">
                    <i class="fas fa-arrow-left"></i> Back to Tickets
                </a>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-danger" role="alert">
                    <i class="fas fa-exclamation-circle"></i> <?php echo e($error); ?>
                </div>
            <?php elseif ($ticket): ?>
                <div class="ticket-detail-container">
                    <div class="ticket-detail-header">
                        <h2><?php echo e($ticket['subject']); ?></h2>
                        <div class="ticket-meta-row">
                            <div class="ticket-meta-item">
                                <i class="fas fa-hashtag"></i>
                                <span>Ticket #<?php echo $ticket['id']; ?></span>
                            </div>
                            <div class="ticket-meta-item">
                                <i class="fas fa-building"></i>
                                <span><?php echo e($ticket['office_name']); ?></span>
                            </div>
                            <div class="ticket-meta-item">
                                <i class="fas fa-calendar"></i>
                                <span><?php echo date('M d, Y H:i', strtotime($ticket['created_at'])); ?></span>
                            </div>
                        </div>
                    </div>

                    <div class="ticket-detail-body">
                        <div style="display: flex; gap: 20px; margin-bottom: 30px;">
                            <div>
                                <span class="badge badge-status badge-<?php echo $ticket['status']; ?>"
                                    style="background-color: <?php echo getStatusColor($ticket['status']); ?>;">
                                    <?php echo ucfirst($ticket['status']); ?>
                                </span>
                            </div>
                            <div>
                                <span class="badge badge-priority badge-priority-<?php echo $ticket['priority']; ?>"
                                    style="background-color: <?php echo getPriorityColor($ticket['priority']); ?>;">
                                    <?php echo ucfirst($ticket['priority']); ?> Priority
                                </span>
                            </div>
                        </div>

                        <div class="detail-section">
                            <h3><i class="fas fa-message"></i> Your Message</h3>
                            <p><?php echo e($ticket['message']); ?></p>
                        </div>

                        <?php if ($ticket['admin_response']): ?>
                            <div class="detail-section">
                                <h3><i class="fas fa-reply"></i> Admin Response</h3>
                                <div class="admin-response-box">
                                    <strong><i class="fas fa-user-shield"></i> Support Team</strong>
                                    <p><?php echo e($ticket['admin_response']); ?></p>
                                    <?php if ($ticket['response_date']): ?>
                                        <div class="response-date">
                                            <i class="fas fa-calendar"></i>
                                            Responded on <?php echo date('M d, Y H:i', strtotime($ticket['response_date'])); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="alert alert-info">
                                <i class="fas fa-info-circle"></i>
                                Your ticket is being reviewed. You will receive a response soon.
                            </div>
                        <?php endif; ?>

                        <div class="detail-section">
                            <h3><i class="fas fa-clock"></i> Ticket History</h3>
                            <table style="width: 100%; border-collapse: collapse;">
                                <tr style="border-bottom: 1px solid #eee;">
                                    <td style="padding: 10px 0; color: #666;">Submitted</td>
                                    <td style="padding: 10px 0; color: #333; font-weight: 500;">
                                        <?php echo date('M d, Y H:i', strtotime($ticket['created_at'])); ?>
                                    </td>
                                </tr>
                                <?php if ($ticket['updated_at'] && $ticket['updated_at'] !== $ticket['created_at']): ?>
                                    <tr style="border-bottom: 1px solid #eee;">
                                        <td style="padding: 10px 0; color: #666;">Last Updated</td>
                                        <td style="padding: 10px 0; color: #333; font-weight: 500;">
                                            <?php echo date('M d, Y H:i', strtotime($ticket['updated_at'])); ?>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                                <?php if ($ticket['response_date']): ?>
                                    <tr>
                                        <td style="padding: 10px 0; color: #666;">Response Received</td>
                                        <td style="padding: 10px 0; color: #333; font-weight: 500;">
                                            <?php echo date('M d, Y H:i', strtotime($ticket['response_date'])); ?>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <?php include __DIR__ . '/../includes/footer.php'; ?>
</body>

</html>