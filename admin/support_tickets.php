<?php
/**
 * Admin: Support Tickets Management
 * 
 * View and respond to student support tickets.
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
$action = $_GET['action'] ?? 'list';
$error = null;
$success = null;
$tickets = [];
$ticket = null;

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Security token validation failed.';
    } else {
        $action_type = $_POST['action_type'] ?? '';

        if ($action_type === 'respond') {
            // Add response to ticket
            $ticket_id = (int) ($_POST['ticket_id'] ?? 0);
            $admin_response = trim($_POST['admin_response'] ?? '');
            $status = $_POST['status'] ?? 'in_progress';

            if ($ticket_id <= 0) {
                $error = 'Invalid ticket ID.';
            } elseif (empty($admin_response) || strlen($admin_response) < 5) {
                $error = 'Response must be at least 5 characters.';
            } elseif (!in_array($status, ['open', 'in_progress', 'resolved', 'closed'])) {
                $error = 'Invalid status.';
            } else {
                try {
                    $stmt = $pdo->prepare('
                        UPDATE support_tickets
                        SET admin_response = :response,
                            response_date = NOW(),
                            status = :status,
                            updated_at = NOW()
                        WHERE id = :id
                    ');

                    $stmt->execute([
                        ':id' => $ticket_id,
                        ':response' => $admin_response,
                        ':status' => $status
                    ]);

                    $success = 'Ticket response saved successfully.';
                    $action = 'list';
                } catch (Exception $e) {
                    error_log('Respond to Ticket Error: ' . $e->getMessage());
                    $error = 'An error occurred while responding to the ticket.';
                }
            }
        } elseif ($action_type === 'change_status') {
            // Change ticket status
            $ticket_id = (int) ($_POST['ticket_id'] ?? 0);
            $status = $_POST['status'] ?? 'open';

            if ($ticket_id <= 0) {
                $error = 'Invalid ticket ID.';
            } elseif (!in_array($status, ['open', 'in_progress', 'resolved', 'closed'])) {
                $error = 'Invalid status.';
            } else {
                try {
                    $stmt = $pdo->prepare('
                        UPDATE support_tickets
                        SET status = :status, updated_at = NOW()
                        WHERE id = :id
                    ');

                    $stmt->execute([
                        ':id' => $ticket_id,
                        ':status' => $status
                    ]);

                    $success = 'Ticket status updated successfully.';
                } catch (Exception $e) {
                    error_log('Update Ticket Status Error: ' . $e->getMessage());
                    $error = 'An error occurred while updating ticket status.';
                }
            }
        }
    }
}

// Fetch tickets
try {
    if ($action === 'respond' && isset($_GET['id'])) {
        $ticket_id = (int) $_GET['id'];
        $stmt = $pdo->prepare('
            SELECT 
                t.id, t.subject, t.message, t.priority, t.status,
                t.admin_response, t.response_date, t.created_at, t.updated_at,
                t.student_id, u.first_name, u.last_name, u.email,
                COALESCE(o.office_name, "General Support") as office_name
            FROM support_tickets t
            LEFT JOIN users u ON t.student_id = u.id
            LEFT JOIN support_offices o ON t.office_id = o.id
            WHERE t.id = :id
        ');
        $stmt->execute([':id' => $ticket_id]);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$ticket) {
            $error = 'Ticket not found.';
            $action = 'list';
        }
    }

    if ($action === 'list') {
        // Fetch all tickets with sorting
        $stmt = $pdo->query('
            SELECT 
                t.id, t.subject, t.priority, t.status, t.created_at,
                t.student_id, u.first_name, u.last_name,
                COALESCE(o.office_name, "General") as office_name,
                CASE WHEN t.admin_response IS NULL THEN 1 ELSE 0 END as no_response
            FROM support_tickets t
            LEFT JOIN users u ON t.student_id = u.id
            LEFT JOIN support_offices o ON t.office_id = o.id
            ORDER BY no_response DESC, 
                     CASE t.status
                        WHEN "open" THEN 1
                        WHEN "in_progress" THEN 2
                        WHEN "resolved" THEN 3
                        WHEN "closed" THEN 4
                     END ASC,
                     CASE t.priority
                        WHEN "urgent" THEN 1
                        WHEN "high" THEN 2
                        WHEN "normal" THEN 3
                        WHEN "low" THEN 4
                     END ASC,
                     t.created_at DESC
        ');
        $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {
    error_log('Fetch Tickets Error: ' . $e->getMessage());
    $error = 'An error occurred while fetching tickets.';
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

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support Tickets - Admin</title>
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

        .tickets-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }

        .tickets-table thead {
            background: #f5f5f5;
            border-bottom: 2px solid #ddd;
        }

        .tickets-table th {
            padding: 12px;
            text-align: left;
            font-weight: 600;
            color: #333;
        }

        .tickets-table td {
            padding: 12px;
            border-bottom: 1px solid #eee;
        }

        .tickets-table tr:hover {
            background: #fafafa;
        }

        .status-badge {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 600;
        }

        .status-open {
            background: #e3f2fd;
            color: #1976d2;
        }

        .status-in_progress {
            background: #fff3e0;
            color: #e65100;
        }

        .status-resolved {
            background: #e8f5e9;
            color: #2e7d32;
        }

        .status-closed {
            background: #f5f5f5;
            color: #666;
        }

        .priority-badge {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 600;
        }

        .priority-urgent {
            background: #ffebee;
            color: #c62828;
        }

        .priority-high {
            background: #ffe0b2;
            color: #e65100;
        }

        .priority-normal {
            background: #f3e5f5;
            color: #512da8;
        }

        .priority-low {
            background: #e8f5e9;
            color: #2e7d32;
        }

        .no-response-badge {
            background: #ff9800;
            color: white;
            padding: 2px 6px;
            border-radius: 3px;
            font-size: 11px;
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
        }

        .form-group input,
        .form-group textarea,
        .form-group select {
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
            min-height: 120px;
        }

        .ticket-info-box {
            background: #f9f9f9;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            border-left: 4px solid #667eea;
        }

        .ticket-info-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 8px;
            font-size: 14px;
        }

        .ticket-info-row strong {
            color: #333;
        }

        .ticket-message-box {
            background: #f5f5f5;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            border-left: 4px solid #2196f3;
            white-space: pre-wrap;
            word-wrap: break-word;
        }

        .btn-group {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }

        .btn-view {
            background: #2196f3;
            color: white;
            padding: 6px 12px;
            text-decoration: none;
            border-radius: 4px;
            font-size: 12px;
            border: none;
            cursor: pointer;
            display: inline-block;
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
                <a href="/admin/support_settings.php" class="sidebar-item">
                    <i class="fas fa-cog"></i> Support Settings
                </a>
                <a href="/admin/support_tickets.php" class="sidebar-item active">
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

            <h1><i class="fas fa-ticket-alt"></i> Support Tickets</h1>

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

            <?php if ($action === 'respond' && $ticket): ?>
                <!-- Ticket Response Form -->
                <div class="admin-container">
                    <h2>Respond to Support Ticket</h2>

                    <div class="ticket-info-box">
                        <div class="ticket-info-row">
                            <strong>Ticket #<?php echo $ticket['id']; ?></strong>
                            <span class="status-badge status-<?php echo $ticket['status']; ?>">
                                <?php echo ucfirst($ticket['status']); ?>
                            </span>
                            <span class="priority-badge priority-<?php echo $ticket['priority']; ?>">
                                <?php echo ucfirst($ticket['priority']); ?>
                            </span>
                        </div>
                        <div class="ticket-info-row">
                            <strong>Subject:</strong>
                            <span><?php echo e($ticket['subject']); ?></span>
                        </div>
                        <div class="ticket-info-row">
                            <strong>Student:</strong>
                            <span><?php echo e($ticket['first_name'] . ' ' . $ticket['last_name']); ?>
                                (<?php echo e($ticket['email']); ?>)</span>
                        </div>
                        <div class="ticket-info-row">
                            <strong>Office:</strong>
                            <span><?php echo e($ticket['office_name']); ?></span>
                        </div>
                        <div class="ticket-info-row">
                            <strong>Submitted:</strong>
                            <span><?php echo date('M d, Y H:i', strtotime($ticket['created_at'])); ?></span>
                        </div>
                    </div>

                    <div class="ticket-message-box">
                        <strong><i class="fas fa-message"></i> Student Message:</strong>
                        <p><?php echo e($ticket['message']); ?></p>
                    </div>

                    <form method="POST" class="response-form">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action_type" value="respond">
                        <input type="hidden" name="ticket_id" value="<?php echo $ticket['id']; ?>">

                        <div class="form-group">
                            <label for="admin_response">Your Response *</label>
                            <textarea id="admin_response" name="admin_response"
                                placeholder="Type your response to the student"
                                required><?php echo e($ticket['admin_response'] ?? ''); ?></textarea>
                        </div>

                        <div class="form-group">
                            <label for="status">Ticket Status</label>
                            <select id="status" name="status">
                                <option value="open" <?php echo $ticket['status'] === 'open' ? 'selected' : ''; ?>>Open
                                </option>
                                <option value="in_progress" <?php echo $ticket['status'] === 'in_progress' ? 'selected' : ''; ?>>In Progress</option>
                                <option value="resolved" <?php echo $ticket['status'] === 'resolved' ? 'selected' : ''; ?>>
                                    Resolved</option>
                                <option value="closed" <?php echo $ticket['status'] === 'closed' ? 'selected' : ''; ?>>Closed
                                </option>
                            </select>
                        </div>

                        <div class="btn-group">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-paper-plane"></i> Send Response
                            </button>
                            <a href="/admin/support_tickets.php" class="btn btn-secondary">
                                <i class="fas fa-times"></i> Cancel
                            </a>
                        </div>
                    </form>
                </div>
            <?php else: ?>
                <!-- Tickets List -->
                <div class="admin-container">
                    <h2>All Support Tickets</h2>

                    <?php if (empty($tickets)): ?>
                        <p>No support tickets found.</p>
                    <?php else: ?>
                        <table class="tickets-table">
                            <thead>
                                <tr>
                                    <th>Ticket ID</th>
                                    <th>Subject</th>
                                    <th>Student</th>
                                    <th>Office</th>
                                    <th>Priority</th>
                                    <th>Status</th>
                                    <th>Submitted</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($tickets as $t): ?>
                                    <tr>
                                        <td>
                                            <strong>#<?php echo $t['id']; ?></strong>
                                            <?php if ($t['no_response']): ?>
                                                <br><span class="no-response-badge">NO RESPONSE</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo e($t['subject']); ?></td>
                                        <td>
                                            <?php echo e($t['first_name'] . ' ' . $t['last_name']); ?>
                                        </td>
                                        <td><?php echo e($t['office_name']); ?></td>
                                        <td>
                                            <span class="priority-badge priority-<?php echo $t['priority']; ?>">
                                                <?php echo ucfirst($t['priority']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="status-badge status-<?php echo $t['status']; ?>">
                                                <?php echo ucfirst($t['status']); ?>
                                            </span>
                                        </td>
                                        <td><?php echo date('M d, Y', strtotime($t['created_at'])); ?></td>
                                        <td>
                                            <a href="/admin/support_tickets.php?action=respond&id=<?php echo $t['id']; ?>"
                                                class="btn-view">
                                                <i class="fas fa-reply"></i> Respond
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <?php include __DIR__ . '/../includes/footer.php'; ?>
</body>

</html>