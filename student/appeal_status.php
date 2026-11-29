<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';

ensureRole('student');
$user = getCurrentUser();

$appealId = (int) ($_GET['id'] ?? ($_SESSION['appeal_id'] ?? 0));
$appeal = null;
$placement = null;
$error = '';
$success = isset($_GET['success']);

// Clear session flags
unset($_SESSION['appeal_success'], $_SESSION['appeal_id'], $_SESSION['appeal_error']);

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function getStatusBadge(string $status): string
{
    $classes = match (strtolower($status)) {
        'pending' => 'status-warning',
        'under_review' => 'status-info',
        'approved' => 'status-success',
        'rejected' => 'status-danger',
        default => 'status-neutral',
    };

    $labels = match (strtolower($status)) {
        'pending' => 'Pending Registrar Review',
        'under_review' => 'Under Review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        default => ucfirst($status),
    };

    return '<span class="status-badge ' . e($classes) . '">' . e($labels) . '</span>';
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

    // The sidebar opens this page without an ID, so show the student's latest appeal.
    $appealWhere = $appealId > 0 ? 'a.id = ? AND a.student_id = ?' : 'a.student_id = ?';
    $appealParams = $appealId > 0 ? [$appealId, (int) $user['id']] : [(int) $user['id']];

    // Fetch the appeal using the shared Registrar appeal-review schema.
    $stmt = $pdo->prepare(
        'SELECT
                a.id,
                a.student_id,
                a.reason,
                a.explanation,
                a.other_reason,
                a.supporting_document,
                a.status,
                COALESCE(NULLIF(a.registrar_comment, ""), NULLIF(a.response, "")) AS registrar_comment,
                a.created_at AS submitted_at,
                CASE WHEN a.status IN ("approved", "rejected") THEN a.updated_at ELSE NULL END AS reviewed_at,
                ar.merit_score,
                s.academic_year,
                d.name AS department_name,
                d.code AS department_code,
                s.student_id AS student_number,
                s.cgpa,
                s.sgpa,
                u.full_name
             FROM appeals a
             LEFT JOIN placements p ON p.id = a.placement_id
             LEFT JOIN departments d ON d.id = a.current_department_id
             LEFT JOIN students s ON s.user_id = a.student_id
             LEFT JOIN student_academic_results ar ON ar.student_id = a.student_id
             LEFT JOIN users u ON u.id = a.student_id
             WHERE ' . $appealWhere . '
             ORDER BY a.created_at DESC
             LIMIT 1'
    );

    $stmt->execute($appealParams);
    $appeal = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$appeal) {
        $error = $appealId > 0
            ? 'Appeal not found or you do not have access to this appeal.'
            : 'You have not submitted an appeal yet.';
    } else {
        $appealId = (int) $appeal['id'];
    }
} catch (Throwable $exception) {
    error_log('Appeal status error: ' . $exception->getMessage());
    $error = 'Unable to load your appeal. Please try again later.';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Appeal Status - MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
    <style>
        :root {
            --appeal-bg: #edf4f8;
            --appeal-card: #ffffff;
            --appeal-border: rgba(148, 163, 184, 0.22);
            --appeal-primary: #102a43;
            --appeal-blue: #1d4ed8;
            --appeal-cyan: #14b8a6;
            --appeal-soft: #f8fbff;
            --appeal-muted: #64748b;
            --appeal-text: #1f2937;
            --appeal-warning: #fef3c7;
            --appeal-warning-text: #92400e;
            --appeal-success: #dcfce7;
            --appeal-success-text: #166534;
            --appeal-danger: #fee2e2;
            --appeal-danger-text: #991b1b;
            --appeal-info: #dbeafe;
            --appeal-info-text: #1d4ed8;
            --appeal-shadow: 0 18px 40px rgba(15, 23, 42, 0.08);
        }

        .appeal-status-container {
            max-width: 980px;
            margin: 0 auto;
            padding-bottom: 20px;
        }

        .card {
            background: linear-gradient(135deg, rgba(255, 255, 255, 0.98) 0%, rgba(248, 250, 252, 0.96) 100%);
            border: 1px solid var(--appeal-border);
            border-radius: 26px;
            box-shadow: var(--appeal-shadow);
            padding: 2.1rem 2.2rem;
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
        }

        .card::before {
            content: "";
            position: absolute;
            inset: 0 0 auto 0;
            height: 6px;
            background: linear-gradient(90deg, var(--appeal-primary), var(--appeal-blue), var(--appeal-cyan));
        }

        .status-section {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 1rem;
            margin-bottom: 1.75rem;
            padding: 0.2rem 0 1.5rem;
            border-bottom: 1px solid rgba(148, 163, 184, 0.22);
        }

        .status-left h2 {
            font-size: clamp(1.7rem, 2vw, 2.2rem);
            color: var(--appeal-primary);
            margin: 0 0 0.45rem;
            letter-spacing: -0.04em;
        }

        .status-left p {
            color: var(--appeal-muted);
            font-size: 0.96rem;
            margin: 0;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.72rem 1.15rem;
            border-radius: 999px;
            font-weight: 700;
            font-size: 0.8rem;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            border: 1px solid transparent;
            box-shadow: 0 8px 18px rgba(15, 23, 42, 0.08);
        }

        .status-success {
            background: linear-gradient(135deg, var(--appeal-success), #bbf7d0);
            color: var(--appeal-success-text);
            border-color: rgba(22, 101, 52, 0.1);
        }

        .status-danger {
            background: linear-gradient(135deg, var(--appeal-danger), #fecaca);
            color: var(--appeal-danger-text);
            border-color: rgba(153, 27, 27, 0.1);
        }

        .status-warning {
            background: linear-gradient(135deg, var(--appeal-warning), #fde68a);
            color: var(--appeal-warning-text);
            border-color: rgba(146, 64, 14, 0.1);
        }

        .status-info {
            background: linear-gradient(135deg, var(--appeal-info), #bfdbfe);
            color: var(--appeal-info-text);
            border-color: rgba(29, 78, 216, 0.1);
        }

        .status-neutral {
            background: linear-gradient(135deg, #e2e8f0, #cbd5e1);
            color: #334155;
            border-color: rgba(51, 65, 85, 0.08);
        }

        .info-section {
            margin-bottom: 2rem;
        }

        .info-section h3 {
            font-size: 1.12rem;
            font-weight: 800;
            color: var(--appeal-primary);
            margin: 0 0 1rem;
            padding-bottom: 0.6rem;
            border-bottom: 1px solid rgba(148, 163, 184, 0.2);
        }

        .info-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 1rem;
            padding: 0.92rem 0;
            border-bottom: 1px solid rgba(148, 163, 184, 0.14);
        }

        .info-row:last-child {
            border-bottom: none;
        }

        .info-label {
            font-weight: 700;
            color: var(--appeal-text);
            flex-basis: 42%;
        }

        .info-value {
            color: var(--appeal-muted);
            flex-basis: 58%;
            text-align: right;
            word-break: break-word;
            font-weight: 500;
        }

        .explanation-box {
            background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
            border: 1px solid rgba(96, 165, 250, 0.22);
            border-left: 4px solid var(--appeal-blue);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.4);
            padding: 1.3rem 1.4rem;
            border-radius: 16px;
            margin: 1rem 0;
            line-height: 1.7;
            color: var(--appeal-text);
            white-space: pre-wrap;
            word-wrap: break-word;
        }

        .alert {
            padding: 1.1rem 1.2rem;
            border-radius: 16px;
            margin-bottom: 1.5rem;
            display: flex;
            gap: 1rem;
            align-items: flex-start;
            box-shadow: 0 12px 22px rgba(15, 23, 42, 0.06);
            border: 1px solid transparent;
        }

        .alert-danger {
            background: linear-gradient(135deg, #fef2f2, #fee2e2);
            color: var(--appeal-danger-text);
            border-color: rgba(153, 27, 27, 0.08);
        }

        .alert-success {
            background: linear-gradient(135deg, #f0fdf4, #dcfce7);
            color: var(--appeal-success-text);
            border-color: rgba(21, 128, 61, 0.1);
        }

        .alert-icon {
            font-size: 1.25rem;
            flex-shrink: 0;
            margin-top: 0.125rem;
        }

        .decision-section {
            background: linear-gradient(135deg, #f8fbff 0%, #eff6ff 100%);
            border-left: 4px solid var(--appeal-blue);
            padding: 1.4rem 1.5rem;
            border-radius: 16px;
            margin: 1.5rem 0;
            border: 1px solid rgba(96, 165, 250, 0.18);
        }

        .decision-section h4 {
            font-weight: 700;
            color: var(--appeal-primary);
            margin-bottom: 0.75rem;
        }

        .decision-section p {
            color: var(--appeal-text);
            margin-bottom: 0.5rem;
            line-height: 1.7;
        }

        .approval-section {
            background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%);
            border-left: 4px solid #16a34a;
            border-color: rgba(22, 163, 74, 0.1);
        }

        .rejection-section {
            background: linear-gradient(135deg, #fef2f2 0%, #fee2e2 100%);
            border-left: 4px solid #dc2626;
            border-color: rgba(220, 38, 38, 0.1);
        }

        .approval-section h4,
        .rejection-section h4 {
            color: inherit;
        }

        .button-group {
            display: flex;
            gap: 1rem;
            margin-top: 2rem;
            flex-wrap: wrap;
        }

        .btn {
            padding: 0.8rem 1.4rem;
            border: none;
            border-radius: 12px;
            font-size: 0.95rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 10px 20px rgba(15, 23, 42, 0.06);
        }

        .btn-primary {
            background: linear-gradient(135deg, var(--appeal-blue), #2563eb);
            color: white;
        }

        .btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 12px 24px rgba(37, 99, 235, 0.25);
        }

        .btn-secondary {
            background: linear-gradient(135deg, #334155, #475569);
            color: white;
        }

        .btn-secondary:hover {
            background: linear-gradient(135deg, #1f2937, #334155);
        }

        .btn-outline {
            background: transparent;
            border: 2px solid var(--appeal-blue);
            color: var(--appeal-blue);
        }

        .btn-outline:hover {
            background: var(--appeal-blue);
            color: white;
        }

        .document-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.7rem 1rem;
            background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%);
            border: 1px solid rgba(37, 99, 235, 0.15);
            border-radius: 12px;
            color: var(--appeal-blue);
            text-decoration: none;
            font-weight: 700;
            transition: all 0.2s ease;
            box-shadow: 0 8px 18px rgba(59, 130, 246, 0.08);
        }

        .document-link:hover {
            background: linear-gradient(135deg, var(--appeal-blue), #2563eb);
            color: white;
            transform: translateY(-1px);
        }

        .no-document {
            color: #999;
            font-style: italic;
        }

        .timeline {
            margin: 1.5rem 0 0.5rem;
            display: grid;
            gap: 1rem;
        }

        .timeline-item {
            display: flex;
            gap: 1rem;
            align-items: flex-start;
        }

        .timeline-marker {
            flex-shrink: 0;
            width: 40px;
            height: 40px;
            background: linear-gradient(135deg, var(--appeal-blue), #3b82f6);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 700;
            box-shadow: 0 10px 20px rgba(59, 130, 246, 0.25);
        }

        .timeline-content {
            flex: 1;
            background: #f8fafc;
            border: 1px solid rgba(148, 163, 184, 0.18);
            border-radius: 14px;
            padding: 0.9rem 1rem;
        }

        .timeline-content h5 {
            font-weight: 700;
            color: var(--appeal-primary);
            margin: 0 0 0.25rem;
        }

        .timeline-content p {
            color: var(--appeal-muted);
            font-size: 0.9rem;
            margin: 0;
        }

        .empty-state {
            text-align: center;
            padding: 3rem 2rem;
            color: #999;
        }

        .empty-state-icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            opacity: 0.5;
        }

        @media (max-width: 720px) {
            .card {
                padding: 1.3rem 1rem;
                border-radius: 18px;
            }

            .status-section {
                flex-direction: column;
                align-items: flex-start;
            }

            .info-row {
                flex-direction: column;
                gap: 0.3rem;
            }

            .info-label,
            .info-value {
                flex-basis: 100%;
                text-align: left;
            }
        }
    </style>
</head>

<body class="student-dashboard">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">Appeal Status</p>
                    <h1 class="page-title">My Appeal</h1>
                </div>
                <a class="user-chip" href="profile.php" aria-label="Open profile">
                    <span class="dashboard-profile-photo dashboard-profile-placeholder">
                        <i class="fa-solid fa-user"></i>
                    </span>
                </a>
            </header>

            <div class="appeal-status-container">
                <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <div class="alert-icon"><i class="fa-solid fa-circle-xmark"></i></div>
                        <div><?php echo e($error); ?></div>
                    </div>
                    <div class="button-group">
                        <a href="dashboard.php" class="btn btn-secondary">
                            <i class="fa-solid fa-arrow-left" style="margin-right: 0.5rem;"></i>
                            Back to Dashboard
                        </a>
                    </div>
                <?php endif; ?>

                <?php if ($success && $appeal): ?>
                    <div class="alert alert-success">
                        <div class="alert-icon"><i class="fa-solid fa-check-circle"></i></div>
                        <div>
                            <strong>Appeal Submitted Successfully!</strong><br />
                            Your appeal has been sent to the Registrar and is pending review.
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($appeal): ?>
                    <div class="card">
                        <!-- Status Overview -->
                        <div class="status-section">
                            <div class="status-left">
                                <h2>Appeal #<?php echo str_pad((string) $appeal['id'], 5, '0', STR_PAD_LEFT); ?></h2>
                                <p>Submitted on <?php echo date('M d, Y', strtotime($appeal['submitted_at'])); ?></p>
                            </div>
                            <div>
                                <?php echo getStatusBadge($appeal['status']); ?>
                            </div>
                        </div>

                        <!-- Placement Information -->
                        <div class="info-section">
                            <h3>Placement Information</h3>
                            <div class="info-row">
                                <span class="info-label">Student ID:</span>
                                <span class="info-value"><?php echo e($appeal['student_number'] ?? 'N/A'); ?></span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">Student Name:</span>
                                <span class="info-value"><?php echo e($appeal['full_name'] ?? 'N/A'); ?></span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">Allocated Department:</span>
                                <span class="info-value">
                                    <?php
                                    if ($appeal['department_name']) {
                                        echo e($appeal['department_name']) . ' (' . e($appeal['department_code'] ?? '') . ')';
                                    } else {
                                        echo 'Not available';
                                    }
                                    ?>
                                </span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">Academic Year:</span>
                                <span class="info-value"><?php echo e($appeal['academic_year'] ?? 'N/A'); ?></span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">GPA:</span>
                                <span class="info-value">
                                    <?php
                                    $gpa = $appeal['cgpa'] ?? $appeal['sgpa'] ?? null;
                                    echo $gpa ? e((string) $gpa) : 'Not available';
                                    ?>
                                </span>
                            </div>
                        </div>

                        <!-- Appeal Details -->
                        <div class="info-section">
                            <h3>Appeal Details</h3>
                            <div class="info-row">
                                <span class="info-label">Appeal Reason:</span>
                                <span class="info-value">
                                    <?php echo getReasonLabel($appeal['reason']); ?>
                                    <?php if ($appeal['other_reason']): ?>
                                        <br /><small style="color: #666;">Details:
                                            <?php echo e($appeal['other_reason']); ?></small>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="info-row">
                                <span class="info-label">Submitted On:</span>
                                <span
                                    class="info-value"><?php echo date('M d, Y h:i A', strtotime($appeal['submitted_at'])); ?></span>
                            </div>
                        </div>

                        <!-- Explanation -->
                        <div class="info-section">
                            <h3>Your Explanation</h3>
                            <div class="explanation-box">
                                <?php echo e($appeal['explanation']); ?>
                            </div>
                        </div>

                        <!-- Supporting Document -->
                        <?php if ($appeal['supporting_document']): ?>
                            <div class="info-section">
                                <h3>Supporting Document</h3>
                                <div class="info-row">
                                    <span class="info-label">Document:</span>
                                    <span class="info-value">
                                        <a href="../<?php echo e($appeal['supporting_document']); ?>" class="document-link"
                                            download target="_blank">
                                            <i class="fa-solid fa-download" style="margin-right: 0.5rem;"></i>
                                            Download Document
                                        </a>
                                    </span>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Status Timeline -->
                        <div class="info-section">
                            <h3>Status Timeline</h3>
                            <div class="timeline">
                                <div class="timeline-item">
                                    <div class="timeline-marker">1</div>
                                    <div class="timeline-content">
                                        <h5>Submitted</h5>
                                        <p><?php echo date('M d, Y h:i A', strtotime($appeal['submitted_at'])); ?></p>
                                    </div>
                                </div>

                                <?php if (in_array($appeal['status'], ['under_review', 'approved', 'rejected'], true)): ?>
                                    <div class="timeline-item">
                                        <div class="timeline-marker">2</div>
                                        <div class="timeline-content">
                                            <h5>
                                                <?php echo match ($appeal['status']) {
                                                    'under_review' => 'Under Review (In Progress)',
                                                    'approved', 'rejected' => 'Decision Made',
                                                    default => 'Pending'
                                                }; ?>
                                            </h5>
                                            <?php if ($appeal['reviewed_at']): ?>
                                                <p><?php echo date('M d, Y h:i A', strtotime($appeal['reviewed_at'])); ?></p>
                                            <?php else: ?>
                                                <p>Currently being reviewed...</p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Registrar Decision (if available) -->
                        <?php if (in_array($appeal['status'], ['under_review', 'approved', 'rejected'], true)): ?>
                            <div class="info-section">
                                <h3>Registrar Decision</h3>
                                <?php if ($appeal['status'] === 'under_review'): ?>
                                    <div class="decision-section review-section">
                                        <h4><i class="fa-solid fa-eye" style="margin-right: 0.5rem;"></i>Appeal Under Review</h4>
                                        <p><strong>Status:</strong> Under Review</p>
                                        <?php if ($appeal['registrar_comment']): ?>
                                            <p><strong>Registrar's Note:</strong></p>
                                            <p><?php echo nl2br(e($appeal['registrar_comment'])); ?></p>
                                        <?php else: ?>
                                            <p><strong>Registrar's Note:</strong> No note provided yet.</p>
                                        <?php endif; ?>
                                    </div>
                                <?php elseif ($appeal['status'] === 'approved'): ?>
                                    <div class="decision-section approval-section">
                                        <h4><i class="fa-solid fa-check-circle" style="margin-right: 0.5rem;"></i>Appeal Approved
                                        </h4>
                                        <p><strong>Status:</strong> Approved</p>
                                        <?php if ($appeal['reviewed_at']): ?>
                                            <p><strong>Decision Date:</strong>
                                                <?php echo date('M d, Y h:i A', strtotime($appeal['reviewed_at'])); ?></p>
                                        <?php endif; ?>
                                        <?php if ($appeal['registrar_comment']): ?>
                                            <p><strong>Registrar's Note:</strong></p>
                                            <p><?php echo nl2br(e($appeal['registrar_comment'])); ?></p>
                                        <?php else: ?>
                                            <p><strong>Registrar's Note:</strong> No note provided.</p>
                                        <?php endif; ?>
                                    </div>
                                <?php elseif ($appeal['status'] === 'rejected'): ?>
                                    <div class="decision-section rejection-section">
                                        <h4><i class="fa-solid fa-times-circle" style="margin-right: 0.5rem;"></i>Appeal Rejected
                                        </h4>
                                        <p><strong>Status:</strong> Rejected</p>
                                        <?php if ($appeal['reviewed_at']): ?>
                                            <p><strong>Decision Date:</strong>
                                                <?php echo date('M d, Y h:i A', strtotime($appeal['reviewed_at'])); ?></p>
                                        <?php endif; ?>
                                        <?php if ($appeal['registrar_comment']): ?>
                                            <p><strong>Registrar's Note:</strong></p>
                                            <p><?php echo nl2br(e($appeal['registrar_comment'])); ?></p>
                                        <?php else: ?>
                                            <p><strong>Registrar's Note:</strong> No note provided.</p>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Action Buttons -->
                        <div class="button-group">
                            <a href="dashboard.php" class="btn btn-secondary">
                                <i class="fa-solid fa-arrow-left" style="margin-right: 0.5rem;"></i>
                                Back to Dashboard
                            </a>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>
    <?php include __DIR__ . '/_footer.php'; ?>

    <script>
        // Auto-refresh for pending appeals
        <?php if ($appeal && $appeal['status'] === 'pending'): ?>
            setTimeout(function () {
                location.reload();
            }, 30000); // Refresh every 30 seconds
        <?php endif; ?>
    </script>
</body>

</html>