<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/security.php';

ensureRole('registrar_officer');
$user = getCurrentUser();

$appeals = [];
$error = '';
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$validStatuses = ['pending', 'under_review', 'approved', 'rejected'];

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function getStatusBadgeClass(string $status): string
{
    return match (strtolower($status)) {
        'pending' => 'status-warning',
        'under_review' => 'status-info',
        'approved' => 'status-success',
        'rejected' => 'status-danger',
        default => 'status-neutral',
    };
}

function getStatusLabel(string $status): string
{
    return match (strtolower($status)) {
        'pending' => 'Pending Registrar Review',
        'under_review' => 'Under Review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        default => ucfirst($status),
    };
}

function getReasonLabel(string $reason): string
{
    $labels = [
        'incorrect_placement' => 'Incorrect Placement',
        'academic_record_issue' => 'Academic Record Issue',
        'department_allocation_issue' => 'Department Allocation Issue',
        'eligibility_issue' => 'Eligibility Issue',
        'gpa_academic_score_issue' => 'GPA/Academic Score Issue',
        'other' => 'Other',
    ];

    return $labels[$reason] ?? ucfirst(str_replace('_', ' ', $reason));
}

try {
    $pdo = getPDO();

    // Build query with optional status filter
    $query = '
        SELECT
            a.id,
            a.student_id,
            a.placement_id,
            a.reason,
            a.status,
            a.submitted_at,
            a.reviewed_at,
            s.student_id AS student_number,
            s.cgpa,
            s.sgpa,
            u.full_name,
            d.name AS department_name,
            d.code AS department_code
        FROM appeals a
        LEFT JOIN placements p ON p.id = a.placement_id
        LEFT JOIN departments d ON d.id = p.department_id
        LEFT JOIN students s ON s.user_id = a.student_id
        LEFT JOIN users u ON u.id = a.student_id
    ';

    $params = [];

    if (!empty($statusFilter) && in_array($statusFilter, $validStatuses, true)) {
        $query .= ' WHERE a.status = ?';
        $params[] = $statusFilter;
    }

    $query .= ' ORDER BY a.submitted_at DESC';

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $appeals = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {
    error_log('Registrar appeals list error: ' . $exception->getMessage());
    $error = 'Unable to load appeals. Please try again later.';
}

// Count appeals by status
$statusCounts = [
    'pending' => 0,
    'under_review' => 0,
    'approved' => 0,
    'rejected' => 0,
];

foreach ($appeals as $appeal) {
    $status = strtolower($appeal['status'] ?? '');
    if (isset($statusCounts[$status])) {
        $statusCounts[$status]++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Student Appeals - MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
    <style>
        .appeals-container {
            max-width: 1200px;
            margin: 0 auto;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        .stat-card {
            background-color: white;
            border-radius: 0.5rem;
            padding: 1.5rem;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            text-align: center;
            cursor: pointer;
            transition: all 0.3s;
            border: 2px solid transparent;
        }

        .stat-card:hover {
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.1);
            border-color: #0d6efd;
        }

        .stat-card.active {
            background-color: #f0f7ff;
            border-color: #0d6efd;
        }

        .stat-card a {
            text-decoration: none;
            color: inherit;
            display: block;
        }

        .stat-number {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
        }

        .stat-number.pending {
            color: #ff9800;
        }

        .stat-number.under-review {
            color: #2196f3;
        }

        .stat-number.approved {
            color: #4caf50;
        }

        .stat-number.rejected {
            color: #f44336;
        }

        .stat-label {
            font-size: 0.95rem;
            color: #666;
            font-weight: 500;
        }

        .filters {
            display: flex;
            gap: 1rem;
            margin-bottom: 2rem;
            flex-wrap: wrap;
        }

        .filter-btn {
            padding: 0.75rem 1.5rem;
            border: 2px solid #ddd;
            background-color: white;
            border-radius: 0.375rem;
            font-size: 0.95rem;
            cursor: pointer;
            transition: all 0.3s;
            text-decoration: none;
            display: inline-block;
            font-weight: 500;
        }

        .filter-btn:hover {
            border-color: #0d6efd;
            color: #0d6efd;
        }

        .filter-btn.active {
            background-color: #0d6efd;
            color: white;
            border-color: #0d6efd;
        }

        .appeals-table {
            background-color: white;
            border-radius: 0.5rem;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            overflow: hidden;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        thead {
            background-color: #f9f9f9;
            border-bottom: 2px solid #e0e0e0;
        }

        th {
            padding: 1rem;
            text-align: left;
            font-weight: 600;
            color: #1a1a1a;
            font-size: 0.95rem;
        }

        td {
            padding: 1rem;
            border-bottom: 1px solid #e0e0e0;
        }

        tbody tr:hover {
            background-color: #f9f9f9;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .appeal-id {
            font-weight: 600;
            color: #0d6efd;
        }

        .status-badge {
            display: inline-block;
            padding: 0.4rem 0.8rem;
            border-radius: 0.375rem;
            font-size: 0.85rem;
            font-weight: 500;
        }

        .status-warning {
            background-color: #fff3cd;
            color: #856404;
        }

        .status-info {
            background-color: #d1ecf1;
            color: #0c5460;
        }

        .status-success {
            background-color: #d4edda;
            color: #155724;
        }

        .status-danger {
            background-color: #f8d7da;
            color: #721c24;
        }

        .status-neutral {
            background-color: #e2e3e5;
            color: #383d41;
        }

        .view-btn {
            display: inline-block;
            padding: 0.5rem 1rem;
            background-color: #0d6efd;
            color: white;
            text-decoration: none;
            border-radius: 0.375rem;
            font-size: 0.9rem;
            font-weight: 500;
            transition: all 0.2s;
            border: none;
            cursor: pointer;
        }

        .view-btn:hover {
            background-color: #0b5ed7;
            text-decoration: none;
            color: white;
        }

        .delete-btn {
            background-color: #dc3545;
            margin-left: 0.35rem;
        }

        .delete-btn:hover {
            background-color: #bb2d3b;
        }

        .alert {
            padding: 1rem;
            border-radius: 0.375rem;
            margin-bottom: 1.5rem;
            display: flex;
            gap: 1rem;
            align-items: flex-start;
        }

        .alert-danger {
            background-color: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .alert-icon {
            font-size: 1.25rem;
            flex-shrink: 0;
            margin-top: 0.125rem;
        }

        .empty-state {
            text-align: center;
            padding: 3rem;
            color: #999;
        }

        .empty-state-icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            opacity: 0.5;
        }

        .student-name {
            font-weight: 500;
            color: #1a1a1a;
        }

        .student-id {
            font-size: 0.85rem;
            color: #999;
        }

        .responsive-table-wrapper {
            overflow-x: auto;
        }

        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            }

            table {
                font-size: 0.9rem;
            }

            th,
            td {
                padding: 0.75rem;
            }

            .view-btn {
                padding: 0.4rem 0.8rem;
                font-size: 0.85rem;
            }
        }
    </style>
</head>

<body class="registrar-dashboard-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <main class="main-area">
            <?php $pageTitle = 'Student Appeals';
            $pageEyebrow = 'Registrar portal';
            include __DIR__ . '/includes/header.php'; ?>

            <div class="appeals-container">
                <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <div class="alert-icon"><i class="fa-solid fa-circle-xmark"></i></div>
                        <div><?php echo e($error); ?></div>
                    </div>
                <?php endif; ?>

                <!-- Statistics -->
                <div class="stats-grid">
                    <div class="stat-card <?php echo empty($statusFilter) ? 'active' : ''; ?>">
                        <a href="appeals.php">
                            <div class="stat-number"><?php echo count($appeals); ?></div>
                            <div class="stat-label">Total Appeals</div>
                        </a>
                    </div>
                    <div class="stat-card <?php echo $statusFilter === 'pending' ? 'active' : ''; ?>">
                        <a href="appeals.php?status=pending">
                            <div class="stat-number pending"><?php echo $statusCounts['pending']; ?></div>
                            <div class="stat-label">Pending Review</div>
                        </a>
                    </div>
                    <div class="stat-card <?php echo $statusFilter === 'under_review' ? 'active' : ''; ?>">
                        <a href="appeals.php?status=under_review">
                            <div class="stat-number under-review"><?php echo $statusCounts['under_review']; ?></div>
                            <div class="stat-label">Under Review</div>
                        </a>
                    </div>
                    <div class="stat-card <?php echo $statusFilter === 'approved' ? 'active' : ''; ?>">
                        <a href="appeals.php?status=approved">
                            <div class="stat-number approved"><?php echo $statusCounts['approved']; ?></div>
                            <div class="stat-label">Approved</div>
                        </a>
                    </div>
                    <div class="stat-card <?php echo $statusFilter === 'rejected' ? 'active' : ''; ?>">
                        <a href="appeals.php?status=rejected">
                            <div class="stat-number rejected"><?php echo $statusCounts['rejected']; ?></div>
                            <div class="stat-label">Rejected</div>
                        </a>
                    </div>
                </div>

                <!-- Filters -->
                <div class="filters">
                    <a href="appeals.php" class="filter-btn <?php echo empty($statusFilter) ? 'active' : ''; ?>">
                        <i class="fa-solid fa-list" style="margin-right: 0.5rem;"></i>
                        All Appeals
                    </a>
                    <a href="appeals.php?status=pending"
                        class="filter-btn <?php echo $statusFilter === 'pending' ? 'active' : ''; ?>">
                        <i class="fa-solid fa-clock" style="margin-right: 0.5rem;"></i>
                        Pending
                    </a>
                    <a href="appeals.php?status=under_review"
                        class="filter-btn <?php echo $statusFilter === 'under_review' ? 'active' : ''; ?>">
                        <i class="fa-solid fa-eye" style="margin-right: 0.5rem;"></i>
                        Under Review
                    </a>
                    <a href="appeals.php?status=approved"
                        class="filter-btn <?php echo $statusFilter === 'approved' ? 'active' : ''; ?>">
                        <i class="fa-solid fa-check" style="margin-right: 0.5rem;"></i>
                        Approved
                    </a>
                    <a href="appeals.php?status=rejected"
                        class="filter-btn <?php echo $statusFilter === 'rejected' ? 'active' : ''; ?>">
                        <i class="fa-solid fa-times" style="margin-right: 0.5rem;"></i>
                        Rejected
                    </a>
                </div>

                <!-- Appeals Table -->
                <?php if (!empty($appeals)): ?>
                    <div class="appeals-table">
                        <div class="responsive-table-wrapper">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Appeal ID</th>
                                        <th>Student</th>
                                        <th>Department</th>
                                        <th>Reason</th>
                                        <th>Status</th>
                                        <th>Submitted</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($appeals as $appeal): ?>
                                        <tr>
                                            <td>
                                                <span class="appeal-id">
                                                    #<?php echo str_pad((string) $appeal['id'], 5, '0', STR_PAD_LEFT); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="student-name"><?php echo e($appeal['full_name'] ?? 'N/A'); ?></div>
                                                <div class="student-id"><?php echo e($appeal['student_number'] ?? 'N/A'); ?>
                                                </div>
                                            </td>
                                            <td>
                                                <?php
                                                if ($appeal['department_name']) {
                                                    echo e($appeal['department_name']) . '<br />';
                                                    echo '<small style="color: #999;">(' . e($appeal['department_code'] ?? '') . ')</small>';
                                                } else {
                                                    echo '<span style="color: #999;">Not assigned</span>';
                                                }
                                                ?>
                                            </td>
                                            <td>
                                                <?php echo getReasonLabel($appeal['reason']); ?>
                                            </td>
                                            <td>
                                                <span
                                                    class="status-badge <?php echo getStatusBadgeClass($appeal['status']); ?>">
                                                    <?php echo getStatusLabel($appeal['status']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <small>
                                                    <?php echo date('M d, Y', strtotime($appeal['submitted_at'])); ?>
                                                    <br />
                                                    <?php echo date('h:i A', strtotime($appeal['submitted_at'])); ?>
                                                </small>
                                            </td>
                                            <td>
                                                <a href="appeal_details.php?id=<?php echo (int) $appeal['id']; ?>"
                                                    class="view-btn">
                                                    <i class="fa-solid fa-arrow-right" style="margin-right: 0.5rem;"></i>
                                                    View
                                                </a>
                                                <form method="post" action="appeal_action.php" style="display: inline;"
                                                    onsubmit="return confirm('Delete appeal #<?php echo str_pad((string) $appeal['id'], 5, '0', STR_PAD_LEFT); ?>? This cannot be undone.');">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="appeal_id"
                                                        value="<?php echo (int) $appeal['id']; ?>">
                                                    <button type="submit" class="view-btn delete-btn" title="Delete appeal">
                                                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                                        Delete
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="appeals-table">
                        <div class="empty-state">
                            <div class="empty-state-icon">
                                <i class="fa-solid fa-inbox"></i>
                            </div>
                            <p>No appeals
                                found<?php echo !empty($statusFilter) ? ' with status: ' . e(getStatusLabel($statusFilter)) : ''; ?>.
                            </p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>

    <script>
        // Auto-refresh to show new appeals
        setTimeout(function () {
            location.reload();
        }, 60000); // Refresh every 60 seconds
    </script>
</body>

</html>