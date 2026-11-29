<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/auth.php';

requireAdmin();
$user = getCurrentUser();
$pdo = getPDO();
$message = '';
$messageType = 'success';

function normalizeCollegeName(?string $value): string
{
    $text = trim((string) $value);
    if ($text === '') {
        return '';
    }

    $aliases = [
        'busiess' => 'Business and Economics',
        'business' => 'Business and Economics',
        'natural and computational science' => 'Natural and Computational Sciences',
        'natural and computational sciences' => 'Natural and Computational Sciences',
        'college of law' => 'College of Law',
        'law' => 'College of Law',
        'agriculture and natural resource' => 'Agriculture and Natural Resources',
        'agriculture and natural resources' => 'Agriculture and Natural Resources',
        'health science' => 'Health Sciences',
        'health sciences' => 'Health Sciences',
        'college of agriculture and natural resources' => 'College of Agriculture and Natural Resources',
        'college of business and economics' => 'College of Business and Economics',
        'college of natural and computational sciences' => 'College of Natural and Computational Sciences',
    ];

    $normalized = strtolower($text);
    if (isset($aliases[$normalized])) {
        return $aliases[$normalized];
    }

    $formatted = preg_replace('/\s+/', ' ', $text);
    $formatted = preg_replace_callback('/\b(And|Of)\b/i', static function ($matches) {
        return strtolower($matches[0]);
    }, $formatted);

    return trim(ucwords(strtolower($formatted)));
}

function getCollegeResponseRecord(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare(
        'SELECT c.college_id, c.stream, c.college_name, c.college_code, c.status, c.created_at,
                COUNT(d.id) AS department_count
         FROM colleges c
         LEFT JOIN departments d ON d.college_id = c.college_id
         WHERE c.college_id = :id
         GROUP BY c.college_id, c.stream, c.college_name, c.college_code, c.status, c.created_at'
    );
    $stmt->execute([':id' => $id]);
    $college = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$college) {
        throw new RuntimeException('The saved college could not be loaded.');
    }

    return [
        'id' => (int) $college['college_id'],
        'stream' => $college['stream'],
        'name' => normalizeCollegeName($college['college_name']),
        'code' => $college['college_code'],
        'departments' => (int) $college['department_count'],
        'status' => $college['status'],
        'created_at' => $college['created_at'],
    ];
}

/**
 * Handle POST requests for college CRUD operations
 */
$isAjaxRequest = (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') || isset($_POST['_ajax']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verifyCsrfToken()) {
            throw new InvalidArgumentException('Invalid request. Please refresh the page and try again.');
        }

        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'edit_college') {
            $action = 'update_college';
        }
        $id = 0;

        // Validate ID for edit/delete actions
        if (in_array($action, ['update_college', 'delete_college'], true)) {
            $id = validId($_POST['id'] ?? null);
        }

        $existingCollegeStream = null;
        if ($action === 'update_college') {
            $existingCollege = $pdo->prepare('SELECT stream FROM colleges WHERE college_id = :id');
            $existingCollege->execute([':id' => $id]);
            $existingCollegeStream = $existingCollege->fetchColumn();
            if ($existingCollegeStream === false) {
                throw new InvalidArgumentException('College not found.');
            }
        }

        $collegeName = normalizeCollegeName((string) ($_POST['college_name'] ?? ''));
        $collegeCode = strtoupper(trim((string) ($_POST['college_code'] ?? '')));
        $stream = trim((string) ($_POST['stream'] ?? ''));
        $status = strtolower(trim((string) ($_POST['status'] ?? 'active')));

        // Validation
        if ($action !== 'delete_college') {
            if ($collegeName === '' || mb_strlen($collegeName) < 3 || mb_strlen($collegeName) > 255) {
                throw new InvalidArgumentException('College name must be between 3 and 255 characters.');
            }
            $streamIsValid = in_array($stream, ['Natural Science', 'Social Science'], true);
            $canKeepStreamUnassigned = $action === 'update_college'
                && $stream === ''
                && ($existingCollegeStream === null || $existingCollegeStream === '');
            if (!$streamIsValid && !$canKeepStreamUnassigned) {
                throw new InvalidArgumentException('Select a valid stream/category.');
            }
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new InvalidArgumentException('Invalid status.');
            }
        }

        // ADD COLLEGE
        if ($action === 'add_college') {
            if ($collegeCode === '' || mb_strlen($collegeCode) < 2 || mb_strlen($collegeCode) > 16 || !preg_match('/^[A-Z0-9-]+$/', $collegeCode)) {
                throw new InvalidArgumentException('College code must be 2 to 16 characters using only uppercase letters, numbers, or hyphens.');
            }

            // Check for duplicate college name or code
            $duplicate = $pdo->prepare('SELECT COUNT(*) FROM colleges WHERE LOWER(college_name) = LOWER(:name) OR UPPER(college_code) = UPPER(:code)');
            $duplicate->execute([':name' => $collegeName, ':code' => $collegeCode]);
            if ((int) $duplicate->fetchColumn() > 0) {
                throw new InvalidArgumentException('College name or code already exists.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO colleges (stream, college_name, college_code, status) VALUES (:stream, :name, :code, :status)'
            );
            $stmt->execute([
                ':stream' => $stream === '' ? null : $stream,
                ':name' => $collegeName,
                ':code' => $collegeCode,
                ':status' => $status,
            ]);

            $newId = (int) $pdo->lastInsertId();
            auditLog($pdo, 'college_added', 'college', $newId, "College '{$collegeName}' added.");

            if ($isAjaxRequest) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'message' => 'College added successfully.',
                    'college' => getCollegeResponseRecord($pdo, $newId),
                ], JSON_THROW_ON_ERROR);
                exit;
            }

            header('Location: colleges.php?success=' . urlencode('College added successfully.'));
            exit;
        }

        // EDIT COLLEGE
        elseif ($action === 'update_college') {
            if ($collegeCode === '' || mb_strlen($collegeCode) < 2 || mb_strlen($collegeCode) > 16 || !preg_match('/^[A-Z0-9-]+$/', $collegeCode)) {
                throw new InvalidArgumentException('College code must be 2 to 16 characters using only uppercase letters, numbers, or hyphens.');
            }

            // Check for duplicate (excluding current record)
            $duplicate = $pdo->prepare('SELECT COUNT(*) FROM colleges WHERE (LOWER(college_name) = LOWER(:name) OR UPPER(college_code) = UPPER(:code)) AND college_id <> :id');
            $duplicate->execute([':name' => $collegeName, ':code' => $collegeCode, ':id' => $id]);
            if ((int) $duplicate->fetchColumn() > 0) {
                throw new InvalidArgumentException('College name or code already exists.');
            }

            $exists = $pdo->prepare('SELECT 1 FROM colleges WHERE college_id = :id');
            $exists->execute([':id' => $id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('College not found.');
            }

            $stmt = $pdo->prepare(
                'UPDATE colleges SET stream = :stream, college_name = :name, college_code = :code, status = :status WHERE college_id = :id'
            );
            $stmt->execute([
                ':stream' => $stream,
                ':name' => $collegeName,
                ':code' => $collegeCode,
                ':status' => $status,
                ':id' => $id,
            ]);

            auditLog($pdo, 'college_updated', 'college', $id, "College '{$collegeName}' updated.");
            if ($isAjaxRequest) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'message' => 'College updated successfully.',
                    'college' => getCollegeResponseRecord($pdo, $id),
                ], JSON_THROW_ON_ERROR);
                exit;
            }
            header('Location: colleges.php?success=' . urlencode('College updated successfully.'));
            exit;
        }

        // DELETE COLLEGE
        elseif ($action === 'delete_college') {
            $collegeStmt = $pdo->prepare('SELECT college_name FROM colleges WHERE college_id = :college_id');
            $collegeStmt->execute([':college_id' => $id]);
            $collegeNameForDelete = $collegeStmt->fetchColumn();
            if ($collegeNameForDelete === false) {
                throw new InvalidArgumentException('College not found.');
            }

            $studentDependency = $pdo->prepare(
                'SELECT COUNT(*) FROM students
                 WHERE LOWER(TRIM(COALESCE(college, ""))) = LOWER(TRIM(:college_name))'
            );
            $studentDependency->execute([
                ':college_name' => $collegeNameForDelete,
            ]);
            $studentCount = (int) $studentDependency->fetchColumn();

            if ($studentCount > 0) {
                throw new InvalidArgumentException(
                    "Unable to delete \"{$collegeNameForDelete}\". It is referenced by {$studentCount} student record(s). " .
                    'Reassign those records before deleting the college.'
                );
            }

            $stmt = $pdo->prepare('DELETE FROM colleges WHERE college_id = :id');
            $stmt->execute([':id' => $id]);

            if ($stmt->rowCount() === 0) {
                throw new InvalidArgumentException('College not found.');
            }

            auditLog($pdo, 'college_deleted', 'college', $id, 'College deleted.');
            if ($isAjaxRequest) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'message' => 'College deleted successfully.',
                    'id' => $id,
                ], JSON_THROW_ON_ERROR);
                exit;
            }
            header('Location: colleges.php?success=' . urlencode('College deleted successfully.'));
            exit;
        } else {
            throw new InvalidArgumentException('Invalid action.');
        }

    } catch (InvalidArgumentException $e) {
        if ($isAjaxRequest) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_THROW_ON_ERROR);
            exit;
        }

        header('Location: colleges.php?error=' . urlencode($e->getMessage()));
        exit;
    } catch (PDOException $e) {
        error_log('Database error: ' . $e->getMessage());
        if ($isAjaxRequest) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Unable to complete the requested operation. Please try again.'], JSON_THROW_ON_ERROR);
            exit;
        }
        header('Location: colleges.php?error=' . urlencode('Unable to complete the requested operation. Please try again.'));
        exit;
    } catch (Throwable $e) {
        error_log('Unexpected error: ' . $e->getMessage());
        if ($isAjaxRequest) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'An unexpected error occurred. Please try again.'], JSON_THROW_ON_ERROR);
            exit;
        }
        header('Location: colleges.php?error=' . urlencode('An unexpected error occurred. Please try again.'));
        exit;
    }
}

/**
 * Retrieve colleges with search/filter
 */
$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? (string) $_GET['status'] : '';
$streamFilter = in_array($_GET['stream'] ?? '', ['Natural Science', 'Social Science'], true) ? (string) $_GET['stream'] : '';

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(c.college_name LIKE :search_name OR c.college_code LIKE :search_code OR c.stream LIKE :search_stream)';
    $searchValue = '%' . $search . '%';
    $params[':search_name'] = $searchValue;
    $params[':search_code'] = $searchValue;
    $params[':search_stream'] = $searchValue;
}

if ($statusFilter !== '') {
    $where[] = 'c.status = :status';
    $params[':status'] = $statusFilter;
}

if ($streamFilter !== '') {
    $where[] = 'c.stream = :stream';
    $params[':stream'] = $streamFilter;
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

if (($_GET['export'] ?? '') === 'excel') {
    $exportStmt = $pdo->prepare(
        "SELECT c.college_id, c.stream, c.college_name, c.college_code, c.status, c.created_at,
                COUNT(d.id) AS department_count
         FROM colleges c
         LEFT JOIN departments d ON d.college_id = c.college_id
         {$whereClause}
         GROUP BY c.college_id, c.stream, c.college_name, c.college_code, c.status, c.created_at
         ORDER BY c.college_id DESC"
    );
    $exportStmt->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-sdss-colleges.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['ID', 'Stream / Category', 'College Name', 'College Code', 'Departments', 'Status', 'Created Date']);
    while ($college = $exportStmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, [
            $college['college_id'],
            $college['stream'] ?? '',
            normalizeCollegeName($college['college_name']),
            $college['college_code'],
            $college['department_count'],
            ucfirst((string) $college['status']),
            $college['created_at'],
        ]);
    }
    fclose($output);
    exit;
}

// Get colleges with department counts
$stmt = $pdo->prepare(
    "SELECT 
        c.college_id,
        c.stream,
        c.college_name,
        c.college_code,
        c.description,
        c.status,
        c.created_at,
        COUNT(d.id) AS department_count
    FROM colleges c
    LEFT JOIN departments d ON d.college_id = c.college_id
    {$whereClause}
    GROUP BY c.college_id, c.stream, c.college_name, c.college_code, c.description, c.status, c.created_at
    ORDER BY c.college_id DESC"
);
$stmt->execute($params);
$colleges = array_map(static function (array $college): array {
    $college['college_name'] = normalizeCollegeName($college['college_name']);
    return $college;
}, $stmt->fetchAll());

// Get statistics
$totalColleges = (int) $pdo->query('SELECT COUNT(*) FROM colleges')->fetchColumn();
$activeColleges = (int) $pdo->query("SELECT COUNT(*) FROM colleges WHERE status = 'active'")->fetchColumn();
$totalDepartments = (int) $pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn();

$pageTitle = 'Manage Colleges';
$activePage = 'Colleges';
require __DIR__ . '/../includes/header.php';
?>
<style>
    @media print {

        .print-hidden,
        aside,
        nav,
        footer,
        dialog {
            display: none !important;
        }

        .main-content,
        .content,
        main {
            margin: 0 !important;
            width: 100% !important;
        }
    }
</style>

<section class="page-actions college-page-actions">
    <div>
        <p class="eyebrow">Academic Structure</p>
        <h2>Manage Colleges</h2>
    </div>
    <div class="actions print-hidden">
        <button class="button primary" type="button" data-modal-open="college-modal" aria-label="Add a new college">
            <i class="fa-solid fa-plus"></i> Add College
        </button>
        <a class="button secondary"
            href="?<?= http_build_query(['search' => $search, 'status' => $statusFilter, 'stream' => $streamFilter, 'export' => 'excel']) ?>">
            <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Export Excel
        </a>
        <button class="button secondary" type="button" onclick="window.print()">
            <i class="fa-solid fa-print" aria-hidden="true"></i> Print / PDF
        </button>
    </div>
</section>

<?php if ($message !== ''): ?>
    <div class="alert <?= e($messageType) ?>" role="alert">
        <?= e($message) ?>
    </div>
<?php endif; ?>

<section class="stats-grid college-stats-grid">
    <article class="stat-card">
        <div class="stat-icon"><i class="fa-solid fa-school"></i></div>
        <span>Total Colleges</span>
        <strong id="total-colleges-count"><?= $totalColleges ?></strong>
        <p>Colleges in the university.</p>
    </article>

    <article class="stat-card">
        <div class="stat-icon"><i class="fa-solid fa-check-circle"></i></div>
        <span>Active Colleges</span>
        <strong id="active-colleges-count"><?= $activeColleges ?></strong>
        <p>Colleges currently accepting students.</p>
    </article>

    <article class="stat-card">
        <div class="stat-icon"><i class="fa-solid fa-building-columns"></i></div>
        <span>Total Departments</span>
        <strong><?= $totalDepartments ?></strong>
        <p>Departments across all colleges.</p>
    </article>
</section>

<section class="panel college-directory-panel">
    <div class="panel-heading print-hidden">
        <h2>College Directory</h2>
        <span id="college-result-count"><?= count($colleges) ?> result(s)</span>
    </div>

    <form class="filters print-hidden college-filters" method="get">
        <label>
            Search college
            <input type="search" name="search" value="<?= e($search) ?>" placeholder="Name, code, or stream">
        </label>
        <label>
            Stream / Category
            <select name="stream">
                <option value="">All streams</option>
                <option value="Natural Science" <?= $streamFilter === 'Natural Science' ? 'selected' : '' ?>>Natural
                    Science</option>
                <option value="Social Science" <?= $streamFilter === 'Social Science' ? 'selected' : '' ?>>Social Science
                </option>
            </select>
        </label>
        <label>
            Status
            <select name="status">
                <option value="">All statuses</option>
                <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
            </select>
        </label>
        <div>
            <button class="button secondary" type="submit">Filter</button>
            <a class="button subtle" href="colleges.php">Clear</a>
        </div>
    </form>

    <div class="table-wrap college-directory-wrap">
        <table class="college-directory-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Stream / Category</th>
                    <th>College Name</th>
                    <th>College Code</th>
                    <th>Departments</th>
                    <th>Status</th>
                    <th>Created Date</th>
                    <th class="print-hidden">Actions</th>
                </tr>
            </thead>
            <tbody id="college-directory-body">
                <?php foreach ($colleges as $college): ?>
                    <tr data-college-id="<?= (int) $college['college_id'] ?>"
                        data-college-name="<?= e($college['college_name']) ?>" data-status="<?= e($college['status']) ?>">
                        <td><?= (int) $college['college_id'] ?></td>
                        <td><?= e($college['stream'] ?? 'Not set') ?></td>
                        <td>
                            <strong><?= e($college['college_name']) ?></strong>
                        </td>
                        <td><?= e($college['college_code'] ?? 'N/A') ?></td>
                        <td><?= (int) $college['department_count'] ?></td>
                        <td>
                            <span class="status-<?= e($college['status']) ?>">
                                <?= e(ucfirst($college['status'])) ?>
                            </span>
                        </td>
                        <td><?= e($college['created_at']) ?></td>
                        <td class="print-hidden">
                            <div class="actions">
                                <button class="button college-action-button subtle" type="button"
                                    data-modal-open="college-modal" data-modal-record='<?= e(json_encode([
                                        'id' => $college['college_id'],
                                        'stream' => $college['stream'],
                                        'name' => $college['college_name'],
                                        'code' => $college['college_code'],
                                        'status' => $college['status'],
                                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>'
                                    aria-label="Edit <?= e($college['college_name']) ?>" title="Edit college">
                                    <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
                                </button>
                                <form class="inline-form" method="post">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_college">
                                    <input type="hidden" name="id" value="<?= (int) $college['college_id'] ?>">
                                    <button class="button college-action-button danger" type="submit" data-college-delete
                                        aria-label="Delete <?= e($college['college_name']) ?>" title="Delete college">
                                        <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$colleges): ?>
                    <tr data-empty-colleges>
                        <td colspan="8" style="text-align: center; padding: 40px 20px; color: var(--muted);">
                            <p>No colleges found.</p>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- Modal: Add/Edit College -->
<div id="college-toast" class="college-toast" role="status" aria-live="polite" hidden></div>

<dialog class="modal college-modal" id="college-modal" aria-labelledby="college-modal-title">
    <div class="modal-dialog">
        <button class="modal-close" type="button" data-modal-close aria-label="Close dialog">
            <i class="fa-solid fa-xmark"></i>
        </button>
        <h2 id="college-modal-title">Add College</h2>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" id="college-form-action" value="add_college">
            <input type="hidden" name="id" value="0">

            <label for="college-stream">
                Stream / Category <span id="college-stream-required" aria-hidden="true">*</span>
                <select id="college-stream" name="stream" required aria-describedby="college-stream-error">
                    <option value="">Select a stream/category</option>
                    <option value="Natural Science">Natural Science</option>
                    <option value="Social Science">Social Science</option>
                </select>
                <span id="college-stream-error" class="college-field-error" hidden>Please select a
                    stream/category.</span>
            </label>

            <label for="college-name">
                College Name <span aria-hidden="true">*</span>
                <input id="college-name" type="text" name="college_name" maxlength="255" minlength="3"
                    placeholder="Enter college name" required>
            </label>

            <label for="college-code">
                College Code <span aria-hidden="true">*</span>
                <input id="college-code" type="text" name="college_code" maxlength="16" minlength="2"
                    placeholder="e.g., CCI" required>
            </label>

            <label for="college-status">
                Status <span aria-hidden="true">*</span>
                <select id="college-status" name="status" required>
                    <option value="active" selected>Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </label>

            <div class="form-actions">
                <button class="button primary" type="submit">
                    <i class="fa-solid fa-spinner fa-spin" aria-hidden="true" hidden></i>
                    <span>Save College</span>
                </button>
                <button class="button subtle" type="button" data-modal-close>Cancel</button>
            </div>
        </form>
    </div>
</dialog>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const modal = document.getElementById('college-modal');
        const collegeForm = modal?.querySelector('form');
        const directoryBody = document.getElementById('college-directory-body');
        const toast = document.getElementById('college-toast');
        const streamField = collegeForm?.querySelector('[name="stream"]');
        const streamError = document.getElementById('college-stream-error');
        const streamRequiredMarker = document.getElementById('college-stream-required');
        let toastTimer;
        let closeTimer;
        let isSubmitting = false;
        let isDeleting = false;

        const showToast = (message, type = 'success') => {
            toast.textContent = message;
            toast.className = `college-toast ${type}`;
            toast.hidden = false;
            clearTimeout(toastTimer);
            toastTimer = setTimeout(() => {
                toast.hidden = true;
            }, 4500);
        };

        const closeModal = () => {
            if (!modal?.open) return;
            modal.classList.add('is-closing');
            clearTimeout(closeTimer);
            closeTimer = setTimeout(() => {
                if (modal.open) modal.close();
                modal.classList.remove('is-closing');
            }, 130);
        };

        const openModal = (button) => {
            if (!modal || !collegeForm) return;
            if (modal.open) modal.close();
            clearTimeout(closeTimer);
            modal.classList.remove('is-closing');

            const record = button.dataset.modalRecord ? JSON.parse(button.dataset.modalRecord) : null;
            collegeForm.reset();
            collegeForm.querySelector('[name="action"]').value = record ? 'update_college' : 'add_college';
            collegeForm.querySelector('[name="id"]').value = record?.id || 0;
            collegeForm.querySelector('[name="stream"]').value = record?.stream || '';
            const streamIsRequired = !record || Boolean(record.stream);
            streamField.required = streamIsRequired;
            streamRequiredMarker.hidden = !streamIsRequired;
            collegeForm.querySelector('[name="college_name"]').value = record?.name || '';
            collegeForm.querySelector('[name="college_code"]').value = record?.code || '';
            collegeForm.querySelector('[name="status"]').value = record?.status || 'active';
            modal.querySelector('h2').textContent = record ? 'Edit College' : 'Add College';
            collegeForm.querySelector('.form-actions button[type="submit"] span').textContent = record ? 'Save Changes' : 'Save College';
            streamError.hidden = true;
            modal.showModal();
            streamField.focus();
        };

        document.addEventListener('click', async (event) => {
            const openButton = event.target.closest('[data-modal-open]');
            if (openButton) {
                openModal(openButton);
                return;
            }

            const deleteButton = event.target.closest('[data-college-delete]');
            if (deleteButton) {
                event.preventDefault();
                if (isDeleting || deleteButton.disabled) return;
                const deleteForm = deleteButton.closest('form');
                const row = deleteButton.closest('tr[data-college-id]');
                if (modal.open) {
                    clearTimeout(closeTimer);
                    modal.close();
                    modal.classList.remove('is-closing');
                }
                const collegeName = row?.dataset.collegeName?.trim() || row?.cells[2]?.textContent.trim() || 'this college';
                const departmentCount = Number.parseInt(row?.cells[4]?.textContent.trim() || '0', 10) || 0;
                const departmentWarning = departmentCount > 0
                    ? ` Its ${departmentCount} department(s) and their choices will also be deleted; placements and department-head assignments will be unlinked.`
                    : '';
                if (!window.confirm(`Delete "${collegeName}"?${departmentWarning} This action cannot be undone.`)) return;

                isDeleting = true;
                const wasActive = row?.dataset.status === 'active';
                deleteButton.disabled = true;
                deleteButton.dataset.originalLabel = deleteButton.getAttribute('aria-label');
                deleteButton.setAttribute('aria-label', `Deleting ${collegeName}`);
                deleteButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>';
                const formData = new FormData(deleteForm);
                formData.append('_ajax', '1');

                try {
                    const response = await fetch(window.location.pathname, {
                        method: 'POST',
                        body: formData,
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    const payload = await response.json().catch(() => null);
                    if (!response.ok || !payload?.success) {
                        throw new Error(payload?.message || 'Unable to delete the college.');
                    }

                    row?.remove();
                    const total = document.getElementById('total-colleges-count');
                    total.textContent = String(Math.max(0, Number(total.textContent) - 1));
                    if (wasActive) {
                        const activeCount = document.getElementById('active-colleges-count');
                        activeCount.textContent = String(Math.max(0, Number(activeCount.textContent) - 1));
                    }
                    syncCollegeDirectorySummary();
                    showToast(payload.message || 'College deleted successfully.', 'success');
                } catch (error) {
                    showToast(error.message || 'Unable to delete the college.', 'error');
                    deleteButton.disabled = false;
                    deleteButton.setAttribute('aria-label', deleteButton.dataset.originalLabel || `Delete ${collegeName}`);
                    deleteButton.innerHTML = '<i class="fa-solid fa-trash-can" aria-hidden="true"></i>';
                } finally {
                    isDeleting = false;
                }
                return;
            }

            const closeButton = event.target.closest('[data-modal-close]');
            if (closeButton) {
                closeModal();
                return;
            }

            if (event.target === modal) closeModal();
        });

        streamField?.addEventListener('invalid', () => {
            streamError.hidden = false;
        });
        streamField?.addEventListener('change', () => {
            streamError.hidden = streamField.value !== '';
        });

        const syncCollegeOptions = (college) => {
            const selects = document.querySelectorAll('select[name="college_id"], select[name="college"], select#college_id, select#college');
            selects.forEach((select) => {
                const existingValues = Array.from(select.options).map((option) => String(option.value));
                const usesNumericValues = existingValues.some((value) => /^\d+$/.test(value.trim()));
                const optionValue = usesNumericValues ? String(college.id) : String(college.name);
                const optionText = String(college.name);
                const hasOption = Array.from(select.options).some((option) => String(option.value) === optionValue || option.textContent.trim() === optionText);

                if (!hasOption) {
                    select.add(new Option(optionText, optionValue));
                }

                if (!select.value || String(select.value) === '0' || String(select.value).trim() === '') {
                    select.value = optionValue;
                }
            });
        };

        if (collegeForm) {
            collegeForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (isSubmitting) return;

                isSubmitting = true;
                const submitButton = collegeForm.querySelector('button[type="submit"]');
                const spinner = submitButton.querySelector('.fa-spinner');
                const submitText = submitButton.querySelector('span');
                const isCreate = collegeForm.querySelector('[name="action"]').value === 'add_college';
                const collegeId = collegeForm.querySelector('[name="id"]').value;
                const currentRow = directoryBody.querySelector(`[data-college-id="${CSS.escape(String(collegeId))}"]`);
                const previousStatus = currentRow?.dataset.status || '';
                submitButton.disabled = true;
                spinner.hidden = false;
                submitText.textContent = 'Saving...';

                const formData = new FormData(collegeForm);
                formData.append('_ajax', '1');

                try {
                    const response = await fetch(window.location.pathname, {
                        method: 'POST',
                        body: formData,
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    const payload = await response.json().catch(() => null);
                    if (!response.ok || !payload || !payload.success) {
                        throw new Error(payload?.message || 'Unable to save the college.');
                    }

                    syncCollegeOptions(payload.college);
                    updateCollegeDirectory(payload.college, isCreate, previousStatus);
                    collegeForm.reset();
                    collegeForm.querySelector('[name="action"]').value = 'add_college';
                    collegeForm.querySelector('[name="id"]').value = '0';
                    closeModal();
                    showToast(payload.message || 'College saved successfully.', 'success');
                } catch (error) {
                    showToast(error.message || 'Unable to save the college.', 'error');
                } finally {
                    isSubmitting = false;
                    submitButton.disabled = false;
                    spinner.hidden = true;
                    submitText.textContent = isCreate ? 'Save College' : 'Save Changes';
                }
            });
        }

        function updateCollegeDirectory(college, isCreate, previousStatus) {
            const existingRow = directoryBody.querySelector(`[data-college-id="${CSS.escape(String(college.id))}"]`);
            const filters = new FormData(document.querySelector('.filters'));
            const search = String(filters.get('search') || '').trim().toLocaleLowerCase();
            const category = String(filters.get('stream') || '');
            const status = String(filters.get('status') || '');
            const matches = (!search || `${college.name} ${college.code} ${college.stream}`.toLocaleLowerCase().includes(search))
                && (!category || college.stream === category)
                && (!status || college.status === status);

            if (existingRow && !matches) {
                existingRow.remove();
            } else if (matches) {
                const row = createCollegeRow(college);
                if (existingRow) existingRow.replaceWith(row);
                else directoryBody.prepend(row);
            }

            if (isCreate) {
                const total = document.getElementById('total-colleges-count');
                total.textContent = String(Number(total.textContent) + 1);
            }

            const activeCount = document.getElementById('active-colleges-count');
            if (isCreate && college.status === 'active') {
                activeCount.textContent = String(Number(activeCount.textContent) + 1);
            } else if (!isCreate && previousStatus !== college.status) {
                const delta = college.status === 'active' ? 1 : -1;
                activeCount.textContent = String(Math.max(0, Number(activeCount.textContent) + delta));
            }

            syncCollegeDirectorySummary();
        }

        function syncCollegeDirectorySummary() {
            const visibleRows = directoryBody.querySelectorAll('tr[data-college-id]');
            directoryBody.querySelector('tr[data-empty-colleges]')?.remove();
            if (visibleRows.length === 0) {
                const emptyRow = document.createElement('tr');
                emptyRow.dataset.emptyColleges = 'true';
                const cell = document.createElement('td');
                cell.colSpan = 8;
                cell.className = 'college-empty-state';
                cell.textContent = 'No colleges found.';
                emptyRow.append(cell);
                directoryBody.append(emptyRow);
            }

            document.getElementById('college-result-count').textContent = `${visibleRows.length} result(s)`;
        }

        function createCollegeRow(college) {
            const row = document.createElement('tr');
            row.dataset.collegeId = college.id;
            row.dataset.collegeName = college.name;
            row.dataset.status = college.status;

            const addCell = (text, className = '') => {
                const cell = document.createElement('td');
                cell.textContent = text;
                if (className) cell.className = className;
                row.append(cell);
                return cell;
            };

            addCell(String(college.id));
            addCell(college.stream || 'Not set');
            const nameCell = addCell('');
            const name = document.createElement('strong');
            name.textContent = college.name;
            nameCell.append(name);
            addCell(college.code || 'N/A');
            addCell(String(college.departments));
            const statusCell = addCell('');
            const statusBadge = document.createElement('span');
            statusBadge.className = `status-${college.status}`;
            statusBadge.textContent = college.status.charAt(0).toUpperCase() + college.status.slice(1);
            statusCell.append(statusBadge);
            addCell(college.created_at || '');

            const actionsCell = addCell('', 'print-hidden');
            const actions = document.createElement('div');
            actions.className = 'actions';
            const editButton = document.createElement('button');
            editButton.type = 'button';
            editButton.className = 'button college-action-button subtle';
            editButton.dataset.modalOpen = 'college-modal';
            editButton.dataset.modalRecord = JSON.stringify(college);
            editButton.setAttribute('aria-label', `Edit ${college.name}`);
            editButton.title = 'Edit college';
            editButton.innerHTML = '<i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>';
            actions.append(editButton);

            const deleteForm = document.createElement('form');
            deleteForm.className = 'inline-form';
            deleteForm.method = 'post';
            deleteForm.action = window.location.pathname + window.location.search;
            const csrfInput = collegeForm.querySelector('[name="csrf_token"]').cloneNode(true);
            deleteForm.append(csrfInput);
            for (const [name, value] of [['action', 'delete_college'], ['id', String(college.id)]]) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                input.value = value;
                deleteForm.append(input);
            }
            const deleteButton = document.createElement('button');
            deleteButton.type = 'submit';
            deleteButton.className = 'button college-action-button danger';
            deleteButton.dataset.collegeDelete = '';
            deleteButton.setAttribute('aria-label', `Delete ${college.name}`);
            deleteButton.title = 'Delete college';
            deleteButton.innerHTML = '<i class="fa-solid fa-trash-can" aria-hidden="true"></i>';
            deleteForm.append(deleteButton);
            actions.append(deleteForm);
            actionsCell.append(actions);
            return row;
        }
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>