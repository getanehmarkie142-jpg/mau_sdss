<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/security.php';

ensureRole('student');
$user = getCurrentUser();
$sessionStudentId = trim((string) ($_SESSION['student_id'] ?? ''));

$error = '';
$warning = '';
$placement = null;
$existingAppeal = null;
$maxFileSize = 5 * 1024 * 1024; // 5 MB

if (!empty($_SESSION['appeal_error'])) {
    $error = (string) $_SESSION['appeal_error'];
    unset($_SESSION['appeal_error']);
}

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function getIpAddress(): string
{
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        return $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $_SERVER['HTTP_X_FORWARDED_FOR'];
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

try {
    $pdo = getPDO();

    // Fetch student's current placement
    $stmt = $pdo->prepare(
        'SELECT
            p.id AS placement_id,
            ar.merit_score,
            s.academic_year,
            d.id AS department_id,
            d.name AS department_name,
            d.code AS department_code,
            s.cgpa,
            s.sgpa,
            s.student_id
         FROM placements p
         LEFT JOIN departments d ON d.id = p.department_id
         LEFT JOIN students s ON s.user_id = p.student_id
                 LEFT JOIN student_academic_results ar ON ar.student_id = p.student_id
                 WHERE p.student_id = :user_id
                       AND p.status = \'assigned\'
                     AND p.department_id IS NOT NULL
         ORDER BY p.assigned_at DESC, p.created_at DESC
         LIMIT 1'
    );
    $stmt->execute([
        ':user_id' => (int) $user['id'],
    ]);
    $placement = $stmt->fetch(PDO::FETCH_ASSOC);

    // Check if student already has an active appeal.
    if ($user['id']) {
        $appealStmt = $pdo->prepare(
            'SELECT id, status, created_at AS submitted_at FROM appeals
                         WHERE student_id = :student_id
                             AND status IN (:pending_status, :review_status)
             ORDER BY submitted_at DESC
             LIMIT 1'
        );
        $appealStmt->execute([
            ':student_id' => (int) $user['id'],
            ':pending_status' => 'pending',
            ':review_status' => 'under_review',
        ]);
        $existingAppeal = $appealStmt->fetch(PDO::FETCH_ASSOC);

    }
    if ($existingAppeal) {
        $warning = 'You already have an active appeal under review. You can view the status below.';
    }
} catch (Throwable $exception) {
    error_log('Appeal form error: ' . $exception->getMessage());
    $error = 'Unable to load your placement information. Please try again later.';
}

$appealReasons = [
    'incorrect_placement' => 'Incorrect placement',
    'academic_record_issue' => 'Academic record issue',
    'department_allocation_issue' => 'Department allocation issue',
    'eligibility_issue' => 'Eligibility issue',
    'gpa_academic_score_issue' => 'GPA/academic score issue',
    'other' => 'Other',
];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Student Appeal - MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
    <style>
        .appeal-form-container {
            max-width: 700px;
            margin: 0 auto;
        }

        .form-section {
            margin-bottom: 2rem;
        }

        .form-section h4 {
            font-weight: 600;
            color: #1a1a1a;
            margin-bottom: 1rem;
            border-bottom: 2px solid #f0f0f0;
            padding-bottom: 0.5rem;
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

        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 0.75rem;
            border: 1px solid #ddd;
            border-radius: 0.375rem;
            font-size: 0.95rem;
            font-family: inherit;
            transition: border-color 0.2s;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: #0d6efd;
            box-shadow: 0 0 0 3px rgba(13, 110, 253, 0.1);
        }

        .form-group textarea {
            resize: vertical;
            min-height: 150px;
        }

        .char-counter {
            font-size: 0.85rem;
            color: #666;
            margin-top: 0.5rem;
            text-align: right;
        }

        .char-counter.warning {
            color: #ff6b6b;
            font-weight: 500;
        }

        .file-input-wrapper {
            position: relative;
            display: inline-block;
            width: 100%;
        }

        .file-input-label {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            padding: 2rem;
            border: 2px dashed #ddd;
            border-radius: 0.375rem;
            background-color: #f9f9f9;
            cursor: pointer;
            transition: all 0.3s;
            text-align: center;
        }

        .file-input-label:hover {
            border-color: #0d6efd;
            background-color: #f0f7ff;
        }

        .file-input-label input[type="file"] {
            display: none;
        }

        .file-name {
            font-size: 0.9rem;
            color: #666;
            margin-top: 0.5rem;
        }

        .file-size-info {
            font-size: 0.85rem;
            color: #999;
            margin-top: 0.5rem;
        }

        .student-info-section {
            background-color: #f9f9f9;
            padding: 1.5rem;
            border-radius: 0.375rem;
            margin-bottom: 2rem;
            border-left: 4px solid #0d6efd;
        }

        .student-info-row {
            display: flex;
            justify-content: space-between;
            padding: 0.5rem 0;
            font-size: 0.95rem;
        }

        .student-info-row .label {
            font-weight: 500;
            color: #333;
        }

        .student-info-row .value {
            color: #666;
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

        .alert-info {
            background-color: #e7f3ff;
            color: #124b73;
            border: 1px solid #b9dcf5;
        }

        .alert-warning {
            background-color: #fff3cd;
            color: #856404;
            border: 1px solid #ffeeba;
        }

        .alert-success {
            background-color: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .alert-icon {
            font-size: 1.25rem;
            flex-shrink: 0;
            margin-top: 0.125rem;
        }

        .button-group {
            display: flex;
            gap: 1rem;
            margin-top: 2rem;
            justify-content: flex-end;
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

        .btn-primary:disabled {
            background-color: #6c757d;
            cursor: not-allowed;
            opacity: 0.65;
        }

        .btn-secondary {
            background-color: #6c757d;
            color: white;
        }

        .btn-secondary:hover {
            background-color: #5a6268;
        }

        .conditional-field {
            display: none;
        }

        .conditional-field.visible {
            display: block;
        }

        .confirmation-modal {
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

        .confirmation-modal.visible {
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
            color: #666;
            margin-bottom: 2rem;
            line-height: 1.6;
        }

        .modal-footer {
            display: flex;
            gap: 1rem;
            justify-content: flex-end;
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

        .appeal-view-link {
            display: inline-block;
            margin-top: 1rem;
        }

        .card {
            background-color: white;
            border-radius: 0.5rem;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            padding: 2rem;
        }
    </style>
</head>

<body class="student-dashboard">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">Student Appeal</p>
                    <h1 class="page-title">Submit Appeal to Registrar</h1>
                </div>
                <a class="user-chip" href="profile.php" aria-label="Open profile">
                    <span class="dashboard-profile-photo dashboard-profile-placeholder">
                        <i class="fa-solid fa-user"></i>
                    </span>
                </a>
            </header>

            <div class="appeal-form-container">
                <?php if ($error): ?>
                    <div class="alert alert-info">
                        <div class="alert-icon"><i class="fa-solid fa-circle-info"></i></div>
                        <div><?php echo e($error); ?></div>
                    </div>
                <?php endif; ?>

                <?php if ($warning): ?>
                    <div class="alert alert-warning">
                        <div class="alert-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
                        <div>
                            <div><?php echo e($warning); ?></div>
                            <a href="appeal_status.php" class="appeal-view-link" style="color: #856404; font-weight: 500;">
                                View Your Appeal Status →
                            </a>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!$existingAppeal && !$placement): ?>
                    <div class="alert alert-warning">
                        <div class="alert-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
                        <div>You can submit an appeal only after a department has been assigned to you.</div>
                    </div>
                <?php endif; ?>

                <?php if (!$existingAppeal && $placement): ?>
                    <div class="card">
                        <!-- Student Information Section -->
                        <div class="form-section">
                            <h3 style="font-size: 1.25rem; color: #1a1a1a; margin-bottom: 1.5rem;">
                                Your Placement Information
                            </h3>
                            <div class="student-info-section">
                                <?php if ($placement): ?>
                                    <div class="student-info-row">
                                        <span class="label">Student ID:</span>
                                        <span class="value"><?php echo e($placement['student_id'] ?? 'N/A'); ?></span>
                                    </div>
                                <?php else: ?>
                                    <div class="student-info-row">
                                        <span class="label">Placement:</span>
                                        <span class="value">Not yet assigned</span>
                                    </div>
                                <?php endif; ?>
                                <div class="student-info-row">
                                    <span class="label">Full Name:</span>
                                    <span class="value"><?php echo e($user['full_name'] ?? 'N/A'); ?></span>
                                </div>
                                <div class="student-info-row">
                                    <span class="label">Allocated Department:</span>
                                    <span class="value">
                                        <?php
                                        if ($placement && !empty($placement['department_name'])) {
                                            echo e($placement['department_name']) . ' (' . e($placement['department_code'] ?? '') . ')';
                                        } else {
                                            echo 'Not yet allocated';
                                        }
                                        ?>
                                    </span>
                                </div>
                                <div class="student-info-row">
                                    <span class="label">GPA:</span>
                                    <span class="value">
                                        <?php
                                        $gpa = $placement['cgpa'] ?? $placement['sgpa'] ?? null;
                                        echo $gpa ? e((string) $gpa) : 'Not available';
                                        ?>
                                    </span>
                                </div>
                                <div class="student-info-row">
                                    <span class="label">Merit Score:</span>
                                    <span class="value">
                                        <?php
                                        $meritScore = $placement['merit_score'] ?? null;
                                        echo $meritScore !== null && $meritScore !== ''
                                            ? e((string) $meritScore)
                                            : ($placement ? 'Calculating...' : 'Not available');
                                        ?>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Appeal Form -->
                        <form id="appealForm" method="POST" action="submit_appeal.php" enctype="multipart/form-data">
                            <!-- CSRF Token -->
                            <?php echo csrfField(); ?>

                            <!-- Placement ID (hidden) -->
                            <input type="hidden" name="placement_id"
                                value="<?php echo (int) ($placement['placement_id'] ?? 0); ?>">

                            <!-- Appeal Reason Section -->
                            <div class="form-section">
                                <h4>Appeal Details</h4>

                                <div class="form-group">
                                    <label for="reason">
                                        Appeal Reason
                                        <span class="required-indicator">*</span>
                                    </label>
                                    <select id="reason" name="reason" required>
                                        <option value="">-- Select reason --</option>
                                        <?php foreach ($appealReasons as $key => $label): ?>
                                            <option value="<?php echo e($key); ?>">
                                                <?php echo e($label); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <!-- Conditional Other Reason Field -->
                                <div class="form-group conditional-field" id="otherReasonField">
                                    <label for="other_reason">
                                        Specify Other Reason
                                        <span class="required-indicator">*</span>
                                    </label>
                                    <input type="text" id="other_reason" name="other_reason"
                                        placeholder="Please specify your appeal reason" maxlength="255" />
                                </div>

                                <!-- Explanation Section -->
                                <div class="form-group">
                                    <label for="explanation">
                                        Detailed Explanation
                                        <span class="required-indicator">*</span>
                                    </label>
                                    <textarea id="explanation" name="explanation"
                                        placeholder="Explain your appeal clearly and provide relevant details..." required
                                        minlength="20" maxlength="2000"></textarea>
                                    <div class="char-counter">
                                        <span id="charCount">0</span> / 2000 characters
                                    </div>
                                </div>
                            </div>

                            <!-- Form Actions -->
                            <div class="button-group">
                                <a href="dashboard.php" class="btn btn-secondary">
                                    <i class="fa-solid fa-arrow-left" style="margin-right: 0.5rem;"></i>
                                    Cancel
                                </a>
                                <button type="submit" id="submitBtn" class="btn btn-primary">
                                    <i class="fa-solid fa-paper-plane" style="margin-right: 0.5rem;"></i>
                                    Submit Appeal
                                </button>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Confirmation Modal -->
            <div class="confirmation-modal" id="confirmationModal">
                <div class="modal-content">
                    <div class="modal-header">
                        <i class="fa-solid fa-question-circle" style="color: #ff9800; margin-right: 0.5rem;"></i>
                        Confirm Appeal Submission
                    </div>
                    <div class="modal-body">
                        <p>Are you sure you want to submit this appeal to the Registrar?</p>
                        <p>After submission, you may not be able to edit or submit another appeal while this appeal is
                            under review.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" onclick="closeConfirmationModal()">
                            <i class="fa-solid fa-times" style="margin-right: 0.5rem;"></i>
                            Cancel
                        </button>
                        <button type="button" class="btn btn-primary" onclick="submitAppeal()">
                            <i class="fa-solid fa-check" style="margin-right: 0.5rem;"></i>
                            Submit Appeal
                        </button>
                    </div>
                </div>
            </div>

            <!-- Loading Spinner -->
            <div class="loading-spinner" id="loadingSpinner">
                <div class="spinner"></div>
            </div>
        </main>
    </div>

    <script>
        const form = document.getElementById('appealForm');
        const reasonSelect = document.getElementById('reason');
        const otherReasonField = document.getElementById('otherReasonField');
        const otherReasonInput = document.getElementById('other_reason');
        const explanationTextarea = document.getElementById('explanation');
        const charCount = document.getElementById('charCount');
        const fileInput = document.getElementById('supporting_document');
        const fileName = document.getElementById('fileName');
        const submitBtn = document.getElementById('submitBtn');
        const confirmationModal = document.getElementById('confirmationModal');
        const loadingSpinner = document.getElementById('loadingSpinner');

        if (reasonSelect && otherReasonField && otherReasonInput) {
            reasonSelect.addEventListener('change', function () {
                if (this.value === 'other') {
                    otherReasonField.classList.add('visible');
                    otherReasonInput.required = true;
                } else {
                    otherReasonField.classList.remove('visible');
                    otherReasonInput.required = false;
                    otherReasonInput.value = '';
                }
            });
        }

        if (explanationTextarea && charCount) {
            explanationTextarea.addEventListener('input', function () {
                charCount.textContent = this.value.length;
                if (this.value.length >= 1900) {
                    const counterWrapper = charCount.parentElement;
                    if (counterWrapper) {
                        counterWrapper.classList.add('warning');
                    }
                } else {
                    const counterWrapper = charCount.parentElement;
                    if (counterWrapper) {
                        counterWrapper.classList.remove('warning');
                    }
                }
            });
        }

        if (fileInput && fileName) {
            fileInput.addEventListener('change', function () {
                if (this.files && this.files.length > 0) {
                    const file = this.files[0];
                    const maxSize = 5 * 1024 * 1024;

                    if (file.size > maxSize) {
                        fileName.textContent = '❌ File size exceeds 5 MB limit';
                        fileName.style.color = '#dc3545';
                        this.value = '';
                        return;
                    }

                    fileName.textContent = '✓ ' + file.name + ' (' + (file.size / 1024).toFixed(2) + ' KB)';
                    fileName.style.color = '#198754';
                } else {
                    fileName.textContent = '';
                }
            });
        }

        const fileLabel = document.querySelector('.file-input-label');
        if (fileLabel && fileInput) {
            ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
                fileLabel.addEventListener(eventName, preventDefaults, false);
            });

            function preventDefaults(e) {
                e.preventDefault();
                e.stopPropagation();
            }

            ['dragenter', 'dragover'].forEach(eventName => {
                fileLabel.addEventListener(eventName, () => {
                    fileLabel.style.borderColor = '#0d6efd';
                    fileLabel.style.backgroundColor = '#f0f7ff';
                });
            });

            ['dragleave', 'drop'].forEach(eventName => {
                fileLabel.addEventListener(eventName, () => {
                    fileLabel.style.borderColor = '#ddd';
                    fileLabel.style.backgroundColor = '#f9f9f9';
                });
            });

            fileLabel.addEventListener('drop', (e) => {
                const dt = e.dataTransfer;
                const files = dt.files;
                fileInput.files = files;

                const event = new Event('change', { bubbles: true });
                fileInput.dispatchEvent(event);
            });
        }

        if (form && confirmationModal && loadingSpinner && submitBtn) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();

                if (!form.checkValidity()) {
                    form.reportValidity();
                    return;
                }

                confirmationModal.classList.add('visible');
            });
        }

        function closeConfirmationModal() {
            if (confirmationModal) {
                confirmationModal.classList.remove('visible');
            }
        }

        function submitAppeal() {
            if (!form || !confirmationModal || !loadingSpinner || !submitBtn) {
                return;
            }

            confirmationModal.classList.remove('visible');
            loadingSpinner.classList.add('visible');
            submitBtn.disabled = true;
            form.submit();
        }

        if (confirmationModal) {
            confirmationModal.addEventListener('click', function (e) {
                if (e.target === this) {
                    closeConfirmationModal();
                }
            });
        }
    </script>
    <?php include __DIR__ . '/_footer.php'; ?>
</body>

</html>