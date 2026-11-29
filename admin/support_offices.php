<?php
/**
 * Admin: Support Office Management
 * 
 * CRUD operations for support offices.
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
$offices = [];
$office = null;

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Security token validation failed.';
    } else {
        $action_type = $_POST['action_type'] ?? '';

        if ($action_type === 'add') {
            // Add new office
            $office_name = trim($_POST['office_name'] ?? '');
            $location = trim($_POST['location'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $display_order = (int) ($_POST['display_order'] ?? 0);

            if (empty($office_name) || strlen($office_name) < 3 || strlen($office_name) > 150) {
                $error = 'Office name must be between 3 and 150 characters.';
            } elseif (empty($location) || strlen($location) > 255) {
                $error = 'Location must be provided and not exceed 255 characters.';
            } elseif (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Invalid email format.';
            } else {
                try {
                    $stmt = $pdo->prepare('
                        INSERT INTO support_offices
                        (office_name, location, phone, email, description, display_order, status)
                        VALUES (:office_name, :location, :phone, :email, :description, :display_order, :status)
                    ');

                    $stmt->execute([
                        ':office_name' => $office_name,
                        ':location' => $location,
                        ':phone' => $phone ?: null,
                        ':email' => $email ?: null,
                        ':description' => $description ?: null,
                        ':display_order' => $display_order,
                        ':status' => 'active'
                    ]);

                    $success = 'Support office added successfully.';
                    $action = 'list';
                } catch (Exception $e) {
                    error_log('Add Office Error: ' . $e->getMessage());
                    $error = 'An error occurred while adding the office.';
                }
            }
        } elseif ($action_type === 'update') {
            // Update existing office
            $office_id = (int) ($_POST['office_id'] ?? 0);
            $office_name = trim($_POST['office_name'] ?? '');
            $location = trim($_POST['location'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $display_order = (int) ($_POST['display_order'] ?? 0);
            $status = $_POST['status'] ?? 'active';

            if ($office_id <= 0) {
                $error = 'Invalid office ID.';
            } elseif (empty($office_name) || strlen($office_name) < 3 || strlen($office_name) > 150) {
                $error = 'Office name must be between 3 and 150 characters.';
            } elseif (empty($location) || strlen($location) > 255) {
                $error = 'Location must be provided and not exceed 255 characters.';
            } elseif (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Invalid email format.';
            } elseif (!in_array($status, ['active', 'inactive'])) {
                $error = 'Invalid status.';
            } else {
                try {
                    $stmt = $pdo->prepare('
                        UPDATE support_offices
                        SET office_name = :office_name,
                            location = :location,
                            phone = :phone,
                            email = :email,
                            description = :description,
                            display_order = :display_order,
                            status = :status
                        WHERE id = :id
                    ');

                    $stmt->execute([
                        ':id' => $office_id,
                        ':office_name' => $office_name,
                        ':location' => $location,
                        ':phone' => $phone ?: null,
                        ':email' => $email ?: null,
                        ':description' => $description ?: null,
                        ':display_order' => $display_order,
                        ':status' => $status
                    ]);

                    $success = 'Support office updated successfully.';
                    $action = 'list';
                } catch (Exception $e) {
                    error_log('Update Office Error: ' . $e->getMessage());
                    $error = 'An error occurred while updating the office.';
                }
            }
        } elseif ($action_type === 'delete') {
            // Soft delete (deactivate)
            $office_id = (int) ($_POST['office_id'] ?? 0);

            if ($office_id <= 0) {
                $error = 'Invalid office ID.';
            } else {
                try {
                    $stmt = $pdo->prepare('
                        UPDATE support_offices
                        SET status = :status
                        WHERE id = :id
                    ');

                    $stmt->execute([
                        ':id' => $office_id,
                        ':status' => 'inactive'
                    ]);

                    $success = 'Support office deactivated successfully.';
                    $action = 'list';
                } catch (Exception $e) {
                    error_log('Delete Office Error: ' . $e->getMessage());
                    $error = 'An error occurred while deleting the office.';
                }
            }
        }
    }
}

// Fetch offices for display
try {
    if ($action === 'edit' && isset($_GET['id'])) {
        $office_id = (int) $_GET['id'];
        $stmt = $pdo->prepare('SELECT * FROM support_offices WHERE id = :id');
        $stmt->execute([':id' => $office_id]);
        $office = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$office) {
            $error = 'Office not found.';
            $action = 'list';
        }
    }

    if ($action === 'list') {
        $stmt = $pdo->query('SELECT * FROM support_offices ORDER BY display_order ASC, office_name ASC');
        $offices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {
    error_log('Fetch Offices Error: ' . $e->getMessage());
    $error = 'An error occurred while fetching offices.';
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
    <title>Support Office Management - Admin</title>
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
        }

        .form-group textarea {
            resize: vertical;
            min-height: 100px;
        }

        .btn-group {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }

        .offices-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }

        .offices-table thead {
            background: #f5f5f5;
            border-bottom: 2px solid #ddd;
        }

        .offices-table th {
            padding: 12px;
            text-align: left;
            font-weight: 600;
            color: #333;
        }

        .offices-table td {
            padding: 12px;
            border-bottom: 1px solid #eee;
        }

        .offices-table tr:hover {
            background: #fafafa;
        }

        .status-active {
            background: #e8f5e9;
            color: #2e7d32;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 600;
        }

        .status-inactive {
            background: #ffebee;
            color: #c62828;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 600;
        }

        .action-buttons {
            display: flex;
            gap: 8px;
        }

        .btn-small {
            padding: 6px 12px;
            font-size: 12px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: all 0.3s ease;
        }

        .btn-edit {
            background: #2196f3;
            color: white;
        }

        .btn-delete {
            background: #f44336;
            color: white;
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
                <a href="/admin/support_offices.php" class="sidebar-item active">
                    <i class="fas fa-building"></i> Support Offices
                </a>
                <a href="/admin/support_settings.php" class="sidebar-item">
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

            <h1><i class="fas fa-building"></i> Support Office Management</h1>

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

            <?php if ($action === 'add' || $action === 'edit'): ?>
                <!-- Form for adding/editing office -->
                <div class="admin-container">
                    <h2><?php echo $action === 'add' ? 'Add New Support Office' : 'Edit Support Office'; ?></h2>

                    <form method="POST" class="office-form">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action_type"
                            value="<?php echo $action === 'edit' ? 'update' : 'add'; ?>">

                        <?php if ($office): ?>
                            <input type="hidden" name="office_id" value="<?php echo $office['id']; ?>">
                        <?php endif; ?>

                        <div class="form-group">
                            <label for="office_name">Office Name *</label>
                            <input type="text" id="office_name" name="office_name"
                                value="<?php echo e($office['office_name'] ?? ''); ?>"
                                placeholder="e.g., Academic Registrar Office" maxlength="150" required>
                        </div>

                        <div class="form-group">
                            <label for="location">Location *</label>
                            <input type="text" id="location" name="location"
                                value="<?php echo e($office['location'] ?? ''); ?>" placeholder="e.g., Building B, Room 102"
                                maxlength="255" required>
                        </div>

                        <div class="form-group">
                            <label for="phone">Phone Number</label>
                            <input type="tel" id="phone" name="phone" value="<?php echo e($office['phone'] ?? ''); ?>"
                                placeholder="e.g., +251 91 234 5678" maxlength="50">
                        </div>

                        <div class="form-group">
                            <label for="email">Email Address</label>
                            <input type="email" id="email" name="email" value="<?php echo e($office['email'] ?? ''); ?>"
                                placeholder="e.g., registrar@mau.edu.et" maxlength="150">
                        </div>

                        <div class="form-group">
                            <label for="description">Description</label>
                            <textarea id="description" name="description"
                                placeholder="Brief description of office services"><?php echo e($office['description'] ?? ''); ?></textarea>
                        </div>

                        <div class="form-group">
                            <label for="display_order">Display Order</label>
                            <input type="number" id="display_order" name="display_order"
                                value="<?php echo $office['display_order'] ?? 0; ?>" min="0">
                            <small>Lower numbers appear first</small>
                        </div>

                        <?php if ($office): ?>
                            <div class="form-group">
                                <label for="status">Status</label>
                                <select id="status" name="status">
                                    <option value="active" <?php echo $office['status'] === 'active' ? 'selected' : ''; ?>>Active
                                    </option>
                                    <option value="inactive" <?php echo $office['status'] === 'inactive' ? 'selected' : ''; ?>>
                                        Inactive</option>
                                </select>
                            </div>
                        <?php endif; ?>

                        <div class="btn-group">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save"></i>
                                <?php echo $action === 'edit' ? 'Update Office' : 'Add Office'; ?>
                            </button>
                            <a href="/admin/support_offices.php" class="btn btn-secondary">
                                <i class="fas fa-times"></i> Cancel
                            </a>
                        </div>
                    </form>
                </div>
            <?php else: ?>
                <!-- Office listing -->
                <div class="admin-container">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                        <h2>Support Offices</h2>
                        <a href="/admin/support_offices.php?action=add" class="btn btn-primary">
                            <i class="fas fa-plus"></i> Add New Office
                        </a>
                    </div>

                    <?php if (empty($offices)): ?>
                        <p>No support offices found.</p>
                    <?php else: ?>
                        <table class="offices-table">
                            <thead>
                                <tr>
                                    <th>Office Name</th>
                                    <th>Location</th>
                                    <th>Phone</th>
                                    <th>Email</th>
                                    <th>Status</th>
                                    <th>Order</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($offices as $off): ?>
                                    <tr>
                                        <td><strong><?php echo e($off['office_name']); ?></strong></td>
                                        <td><?php echo e($off['location']); ?></td>
                                        <td><?php echo e($off['phone'] ?? '-'); ?></td>
                                        <td><?php echo e($off['email'] ?? '-'); ?></td>
                                        <td>
                                            <span class="status-<?php echo $off['status']; ?>">
                                                <?php echo ucfirst($off['status']); ?>
                                            </span>
                                        </td>
                                        <td><?php echo $off['display_order']; ?></td>
                                        <td>
                                            <div class="action-buttons">
                                                <a href="/admin/support_offices.php?action=edit&id=<?php echo $off['id']; ?>"
                                                    class="btn-small btn-edit">
                                                    <i class="fas fa-edit"></i> Edit
                                                </a>
                                                <form method="POST" style="display: inline;"
                                                    onsubmit="return confirm('Deactivate this office?');">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="action_type" value="delete">
                                                    <input type="hidden" name="office_id" value="<?php echo $off['id']; ?>">
                                                    <button type="submit" class="btn-small btn-delete">
                                                        <i class="fas fa-trash"></i> Deactivate
                                                    </button>
                                                </form>
                                            </div>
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