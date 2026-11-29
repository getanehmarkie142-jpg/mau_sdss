<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/security.php';

ensureRole('registrar_officer');
$user = getCurrentUser();

$appealId = (int) ($_GET['id'] ?? 0);
$appeal = null;
$error = '';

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
    if ($appealId <= 0) {
        $error = 'Invalid appeal ID.';
    } else {
        $pdo = getPDO();

        $stmt = $pdo->prepare(
            'SELECT
                a.id,
                a.student_id,
                a.placement_id,
                a.reason,
                a.other_reason,
                a.explanation,
                a.supporting_document,
                a.status,
                a.registrar_id,
                a.registrar_comment,
                a.submitted_at,
                a.reviewed_at,
                ar.merit_score,
                s.academic_year,
                d.id AS department_id,
                d.name AS department_name,
                d.code AS department_code,
                s.student_id AS student_number,
                s.cgpa,
                s.sgpa,
                s.student_type,
                s.gender,
                u.full_name,
                u.email,
                u.phone
             FROM appeals a
             LEFT JOIN placements p ON p.id = a.placement_id
             LEFT JOIN departments d ON d.id = COALESCE(a.current_department_id, p.department_id)
             LEFT JOIN students s ON s.user_id = a.student_id
             LEFT JOIN student_academic_results ar ON ar.student_id = a.student_id
             LEFT JOIN users u ON u.id = a.student_id
             WHERE a.id = ?
             LIMIT 1'
        );

        $stmt->execute([$appealId]);
        $appeal = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$appeal) {
            $error = 'Appeal not found.';
        }
    }
} catch (Throwable $exception) {
    error_log('Appeal details error: ' . $exception->getMessage());
    $error = 'Unable to load appeal details. Please try again later.';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Appeal Details - MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
    <style>
        .appeal-details-container {
            max-width: 1000px;
            margin: 0 auto;
        }

        .card {
            background-color: white;
            border-radius: 0.5rem;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            padding: 2rem;
            margin-bottom: 2rem;
        }

        .header-section {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 2rem;
            padding-bottom: 1.5rem;
            border-bottom: 2px solid #f0f0f0;
        }

        .header-left h2 {
            font-size: 1.75rem;
            color: #1a1a1a;
            margin-bottom: 0.5rem;
        }

        .header-left p {
            color: #666;
            font-size: 0.95rem;
        }

        .status-badge {
            display: inline-block;
            padding: 0.5rem 1rem;
            border-radius: 0.375rem;
            font-weight: 500;
            font-size: 0.9rem;
        }

        .status-success {
            background-color: #d4edda;
            color: #155724;
        }

        .status-danger {
            background-color: #f8d7da;
            color: #721c24;
        }

        .status-warning {
            background-color: #fff3cd;
            color: #856404;
        }

        .status-info {
            background-color: #d1ecf1;
            color: #0c5460;
        }

        .status-neutral {
            background-color: #e2e3e5;
            color: #383d41;
        }

        .section {
            margin-bottom: 2rem;
        }

        .section-title {
            font-size: 1.1rem;
            font-weight: 600;
            color: #1a1a1a;
            margin-bottom: 1rem;
            padding-bottom: 0.5rem;
            border-bottom: 2px solid #f0f0f0;
        }

        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 1.5rem;
            margin-bottom: 1rem;
        }

        .info-card {
            background-color: #f9f9f9;
            padding: 1.5rem;
            border-radius: 0.375rem;
            border-left: 4px solid #0d6efd;
        }

        .info-card h4 {
            font-size: 0.9rem;
            font-weight: 600;
            color: #999;
            text-transform: uppercase;
            margin-bottom: 0.5rem;
        }

        .info-card p {
            font-size: 1rem;
            color: #333;
            margin: 0;
            word-break: break-word;
        }

        .explanation-box {
            background-color: #f9f9f9;
            border-left: 4px solid #0d6efd;
            padding: 1.5rem;
            border-radius: 0.375rem;
            line-height: 1.6;
            color: #333;
            white-space: pre-wrap;
            word-wrap: break-word;
        }

        .document-section {
            background-color: #e7f3ff;
            border: 1px solid #0d6efd;
            border-radius: 0.375rem;
            padding: 1.5rem;
            margin: 1rem 0;
        }

        .document-link {
            display: inline-block;
            padding: 0.5rem 1rem;
            background-color: #0d6efd;
            border: 1px solid #0d6efd;
            border-radius: 0.375rem;
            color: white;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.2s;
        }

        .document-link:hover {
            background-color: #0b5ed7;
        }

        .no-document {
            color: #999;
            font-style: italic;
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

        .action-section {
            background-color: #f9f9f9;
            border: 2px solid #e0e0e0;
            border-radius: 0.5rem;
            padding: 2rem;
            margin-top: 2rem;
        }

        .action-buttons {
            display: flex;
            gap: 1rem;
            margin-top: 1.5rem;
            flex-wrap: wrap;
        }

        .btn {
            padding: 0.75rem 1.5rem;
            border: none;
            border-radius: 0.375rem;
            font-size: 0.95rem;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.2s;
            text-decoration: none;
            display: inline-block;
        }

        .btn-primary {
            background-color: #0d6efd;
            color: white;
        }

        .btn-primary:hover {
            background-color: #0b5ed7;
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(13, 110, 253, 0.3);
        }

        .btn-success {
            background-color: #28a745;
            color: white;
        }

        .btn-success:hover {
            background-color: #218838;
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(40, 167, 69, 0.3);
        }

        .btn-danger {
            background-color: #dc3545;
            color: white;
        }

        .btn-danger:hover {
            background-color: #c82333;
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(220, 53, 69, 0.3);
        }

        .btn-secondary {
            background-color: #6c757d;
            color: white;
        }

        .btn-secondary:hover {
            background-color: #5a6268;
        }

        .form-group {
            margin-bottom: 1.5rem;
        }

        .form-group label {
            display: block;
            font-weight: 500;
            color: #333;
            margin-bottom: 0.5rem;
            font-size: 0.95rem;
        }

        .required-indicator {
            color: #dc3545;
            font-weight: bold;
        }

        .form-group textarea {
            width: 100%;
            padding: 0.75rem;
            border: 1px solid #ddd;
            border-radius: 0.375rem;
            font-size: 0.95rem;
            font-family: inherit;
            resize: vertical;
            min-height: 150px;
        }

        .form-group textarea:focus {
            outline: none;
            border-color: #0d6efd;
            box-shadow: 0 0 0 3px rgba(13, 110, 253, 0.1);
        }

        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            z-index: 1000;
            justify-content: center;
            align-items: center;
        }

        .modal.visible {
            display: flex;
        }

        .modal-content {
            background-color: white;
            padding: 2rem;
            border-radius: 0.5rem;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2);
            max-width: 500px;
            width: 90%;
        }

        .modal-header {
            font-size: 1.5rem;
            font-weight: 600;
            margin-bottom: 1rem;
            color: #1a1a1a;
        }

        .modal-body {
            margin-bottom: 2rem;
        }

        .modal-footer {
            display: flex;
            gap: 1rem;
            justify-content: flex-end;
        }

        .decision-made {
            background-color: #f0f7ff;
            border: 2px solid #0d6efd;
            border-radius: 0.5rem;
            padding: 2rem;
            margin-bottom: 2rem;
        }

        .decision-made.approved {
            background-color: #d4edda;
            border-color: #28a745;
        }

        .decision-made.rejected {
            background-color: #f8d7da;
            border-color: #dc3545;
        }

        .loading-spinner {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.3);
            z-index: 1001;
            justify-content: center;
            align-items: center;
        }

        .loading-spinner.visible {
            display: flex;
        }

        .spinner {
            border: 4px solid #f3f3f3;
            border-top: 4px solid #0d6efd;
            border-radius: 50%;
            width: 40px;
            height: 40px;
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            0% {
                transform: rotate(0deg);
            }

            100% {
                transform: rotate(360deg);
            }
        }
    </style>
</head>

<body class="registrar-dashboard-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <main class="main-area">
            <?php $pageTitle = 'Appeal Details';
            $pageEyebrow = 'Appeal review';
            include __DIR__ . '/includes/header.php'; ?>

            <div class="appeal-details-container">
                <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <div class="alert-icon"><i class="fa-solid fa-circle-xmark"></i></div>
                        <div><?php echo e($error); ?></div>
                    </div>
                    <div style="margin-bottom: 2rem;">
                        <a href="appeals.php" class="btn btn-secondary">
                            <i class="fa-solid fa-arrow-left" style="margin-right: 0.5rem;"></i>
                            Back to Appeals
                        </a>
                    </div>
                <?php endif; ?>

                <?php if ($appeal): ?>
                    <div class="card">
                        <!-- Header -->
                        <div class="header-section">
                            <div class="header-left">
                                <h2>Appeal #<?php echo str_pad((string) $appeal['id'], 5, '0', STR_PAD_LEFT); ?></h2>
                                <p>Submitted on <?php echo date('M d, Y h:i A', strtotime($appeal['submitted_at'])); ?></p>
                            </div>
                            <div>
                                <?php echo getStatusBadge($appeal['status']); ?>
                            </div>
                        </div>

                        <!-- Student Information -->
                        <div class="section">
                            <h3 class="section-title">Student Information</h3>
                            <div class="info-grid">
                                <div class="info-card">
                                    <h4>Student ID</h4>
                                    <p><?php echo e($appeal['student_number'] ?? 'N/A'); ?></p>
                                </div>
                                <div class="info-card">
                                    <h4>Full Name</h4>
                                    <p><?php echo e($appeal['full_name'] ?? 'N/A'); ?></p>
                                </div>
                                <div class="info-card">
                                    <h4>Email</h4>
                                    <p><?php echo e($appeal['email'] ?? 'N/A'); ?></p>
                                </div>
                                <div class="info-card">
                                    <h4>Phone</h4>
                                    <p><?php echo e($appeal['phone'] ?? 'N/A'); ?></p>
                                </div>
                                <div class="info-card">
                                    <h4>Gender</h4>
                                    <p><?php echo e(ucfirst($appeal['gender'] ?? 'not specified')); ?></p>
                                </div>
                                <div class="info-card">
                                    <h4>Student Type</h4>
                                    <p><?php echo e(str_replace('_', ' ', ucfirst($appeal['student_type'] ?? 'N/A'))); ?>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Placement Information -->
                        <div class="section">
                            <h3 class="section-title">Placement Information</h3>
                            <div class="info-grid">
                                <div class="info-card">
                                    <h4>Allocated Department</h4>
                                    <p>
                                        <?php
                                        if ($appeal['department_name']) {
                                            echo e($appeal['department_name']) . ' (' . e($appeal['department_code'] ?? '') . ')';
                                        } else {
                                            echo 'Not allocated';
                                        }
                                        ?>
                                    </p>
                                </div>
                                <div class="info-card">
                                    <h4>Academic Year</h4>
                                    <p><?php echo e($appeal['academic_year'] ?? 'N/A'); ?></p>
                                </div>
                                <div class="info-card">
                                    <h4>GPA</h4>
                                    <p>
                                        <?php
                                        $gpa = $appeal['cgpa'] ?? $appeal['sgpa'] ?? null;
                                        echo $gpa ? e((string) $gpa) : 'Not available';
                                        ?>
                                    </p>
                                </div>
                                <div class="info-card">
                                    <h4>Merit Score</h4>
                                    <p>
                                        <?php
                                        echo $appeal['merit_score'] ? e((string) $appeal['merit_score']) : 'Calculating...';
                                        ?>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- Appeal Details -->
                        <div class="section">
                            <h3 class="section-title">Appeal Details</h3>
                            <div class="info-grid">
                                <div class="info-card">
                                    <h4>Appeal Reason</h4>
                                    <p>
                                        <?php echo getReasonLabel($appeal['reason']); ?>
                                        <?php if ($appeal['other_reason']): ?>
                                            <br /><small style="color: #666;"><?php echo e($appeal['other_reason']); ?></small>
                                        <?php endif; ?>
                                    </p>
                                </div>
                                <div class="info-card">
                                    <h4>Status</h4>
                                    <p><?php echo ucfirst(str_replace('_', ' ', $appeal['status'])); ?></p>
                                </div>
                            </div>

                            <h4 style="margin-top: 1.5rem; margin-bottom: 1rem; font-weight: 600; color: #1a1a1a;">Student's
                                Explanation</h4>
                            <div class="explanation-box">
                                <?php echo e($appeal['explanation']); ?>
                            </div>
                        </div>

                        <!-- Supporting Document -->
                        <?php if ($appeal['supporting_document']): ?>
                            <div class="section">
                                <h3 class="section-title">Supporting Document</h3>
                                <div class="document-section">
                                    <i class="fa-solid fa-file-pdf"
                                        style="font-size: 1.5rem; color: #0d6efd; margin-right: 0.5rem;"></i>
                                    <a href="../<?php echo e($appeal['supporting_document']); ?>" class="document-link" download
                                        target="_blank">
                                        <i class="fa-solid fa-download" style="margin-right: 0.5rem;"></i>
                                        Download Document
                                    </a>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Decision Section -->
                        <?php if ($appeal['status'] === 'approved' || $appeal['status'] === 'rejected'): ?>
                            <div class="section">
                                <h3 class="section-title">Registrar Decision</h3>
                                <div class="decision-made <?php echo $appeal['status']; ?>">
                                    <h4 style="margin-bottom: 1rem;">
                                        <?php if ($appeal['status'] === 'approved'): ?>
                                            <i class="fa-solid fa-check-circle" style="color: #28a745; margin-right: 0.5rem;"></i>
                                            Appeal Approved
                                        <?php else: ?>
                                            <i class="fa-solid fa-times-circle" style="color: #dc3545; margin-right: 0.5rem;"></i>
                                            Appeal Rejected
                                        <?php endif; ?>
                                    </h4>
                                    <p style="margin-bottom: 0.5rem;"><strong>Decision Date:</strong>
                                        <?php echo date('M d, Y h:i A', strtotime($appeal['reviewed_at'] ?? 'now')); ?></p>
                                    <?php if ($appeal['registrar_comment']): ?>
                                        <p style="margin-top: 1rem;"><strong>Registrar's Note:</strong></p>
                                        <div
                                            style="background-color: rgba(255,255,255,0.5); padding: 1rem; border-radius: 0.375rem; margin-top: 0.5rem;">
                                            <?php echo nl2br(e($appeal['registrar_comment'])); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <!-- Action Section (for pending/under_review appeals) -->
                            <div class="action-section">
                                <h3 style="margin-top: 0; color: #1a1a1a;">Registrar Action</h3>
                                <p style="color: #666; margin-bottom: 1.5rem;">
                                    Review the appeal and make a decision. You may approve or reject the appeal.
                                </p>

                                <div class="action-buttons">
                                    <button type="button" class="btn btn-primary" onclick="markUnderReview()">
                                        <i class="fa-solid fa-eye" style="margin-right: 0.5rem;"></i>
                                        Mark Under Review
                                    </button>
                                    <button type="button" class="btn btn-success" onclick="openApprovalModal()">
                                        <i class="fa-solid fa-check" style="margin-right: 0.5rem;"></i>
                                        Approve Appeal
                                    </button>
                                    <button type="button" class="btn btn-danger" onclick="openRejectionModal()">
                                        <i class="fa-solid fa-times" style="margin-right: 0.5rem;"></i>
                                        Reject Appeal
                                    </button>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Back Button -->
                        <div style="margin-top: 2rem; padding-top: 2rem; border-top: 2px solid #f0f0f0;">
                            <a href="appeals.php" class="btn btn-secondary">
                                <i class="fa-solid fa-arrow-left" style="margin-right: 0.5rem;"></i>
                                Back to Appeals
                            </a>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>

    <!-- Approval Modal -->
    <div class="modal" id="approvalModal">
        <div class="modal-content">
            <div class="modal-header">
                <i class="fa-solid fa-check-circle" style="color: #28a745; margin-right: 0.5rem;"></i>
                Approve Appeal
            </div>
            <div class="modal-body">
                <p>Please provide a note for the student regarding this approval decision.</p>
                <form id="approvalForm" method="POST" action="appeal_action.php">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="appeal_id" value="<?php echo (int) $appeal['id']; ?>">
                    <input type="hidden" name="action" value="approve">

                    <div class="form-group">
                        <label for="approvalComment">Registrar's Note (Optional)</label>
                        <textarea id="approvalComment" name="comment"
                            placeholder="Explain why you approved this appeal..."></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeApprovalModal()">
                    <i class="fa-solid fa-times" style="margin-right: 0.5rem;"></i>
                    Cancel
                </button>
                <button type="button" class="btn btn-success" onclick="submitApprovalForm()">
                    <i class="fa-solid fa-check" style="margin-right: 0.5rem;"></i>
                    Approve
                </button>
            </div>
        </div>
    </div>

    <!-- Rejection Modal -->
    <div class="modal" id="rejectionModal">
        <div class="modal-content">
            <div class="modal-header">
                <i class="fa-solid fa-times-circle" style="color: #dc3545; margin-right: 0.5rem;"></i>
                Reject Appeal
            </div>
            <div class="modal-body">
                <p>Please provide a detailed explanation for rejecting this appeal.</p>
                <form id="rejectionForm" method="POST" action="appeal_action.php">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="appeal_id" value="<?php echo (int) $appeal['id']; ?>">
                    <input type="hidden" name="action" value="reject">

                    <div class="form-group">
                        <label for="rejectionComment">
                            Registrar's Note
                            <span class="required-indicator">*</span>
                        </label>
                        <textarea id="rejectionComment" name="comment" required
                            placeholder="Explain why you rejected this appeal..."></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeRejectionModal()">
                    <i class="fa-solid fa-times" style="margin-right: 0.5rem;"></i>
                    Cancel
                </button>
                <button type="button" class="btn btn-danger" onclick="submitRejectionForm()">
                    <i class="fa-solid fa-check" style="margin-right: 0.5rem;"></i>
                    Reject
                </button>
            </div>
        </div>
    </div>

    <!-- Loading Spinner -->
    <div class="loading-spinner" id="loadingSpinner">
        <div class="spinner"></div>
    </div>

    <script>
        const approvalModal = document.getElementById('approvalModal');
        const rejectionModal = document.getElementById('rejectionModal');
        const loadingSpinner = document.getElementById('loadingSpinner');

        function openApprovalModal() {
            approvalModal.classList.add('visible');
        }

        function closeApprovalModal() {
            approvalModal.classList.remove('visible');
        }

        function openRejectionModal() {
            rejectionModal.classList.add('visible');
        }

        function closeRejectionModal() {
            rejectionModal.classList.remove('visible');
        }

        function submitApprovalForm() {
            const form = document.getElementById('approvalForm');
            const comment = document.getElementById('approvalComment');

            if (comment.value.trim().length > 2000) {
                alert('Comment cannot exceed 2000 characters');
                return;
            }

            loadingSpinner.classList.add('visible');
            form.submit();
        }

        function submitRejectionForm() {
            const form = document.getElementById('rejectionForm');
            const comment = document.getElementById('rejectionComment');

            if (comment.value.trim().length === 0) {
                alert('Please provide a reason for rejection');
                return;
            }

            if (comment.value.trim().length > 2000) {
                alert('Comment cannot exceed 2000 characters');
                return;
            }

            loadingSpinner.classList.add('visible');
            form.submit();
        }

        function markUnderReview() {
            if (confirm('Mark this appeal as Under Review?')) {
                loadingSpinner.classList.add('visible');
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'appeal_action.php';
                form.innerHTML = `
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="appeal_id" value="<?php echo (int) $appeal['id']; ?>">
                    <input type="hidden" name="action" value="mark_under_review">
                `;
                document.body.appendChild(form);
                form.submit();
            }
        }

        // Close modals when clicking outside
        approvalModal.addEventListener('click', function (e) {
            if (e.target === this) closeApprovalModal();
        });

        rejectionModal.addEventListener('click', function (e) {
            if (e.target === this) closeRejectionModal();
        });
    </script>
</body>

</html>