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

function normalizeDepartmentName(?string $value): string
{
    $name = trim((string) $value);
    if ($name === '') {
        return '';
    }

    $aliases = [
        'computersceince' => 'Computer Science',
        'computer science' => 'Computer Science',
        'computer-science' => 'Computer Science',
        'college of business and economics' => 'Business and Economics',
        'business and economics' => 'Business and Economics',
        'natural and computational sciences' => 'Natural and Computational Sciences',
        'college of natural and computational sciences' => 'Natural and Computational Sciences',
        'college of law' => 'College of Law',
        'law' => 'College of Law',
        'health sciences' => 'Health Sciences',
        'agriculture and natural resources' => 'Agriculture and Natural Resources',
        'college of agriculture and natural resources' => 'College of Agriculture and Natural Resources',
    ];

    $normalized = strtolower($name);
    if (isset($aliases[$normalized])) {
        return $aliases[$normalized];
    }

    return trim(ucwords(strtolower(preg_replace('/\s+/', ' ', $name) ?? $name)));
}

function resolveEnrollmentSubquery(PDO $pdo): string
{
    $columns = $pdo->query("SHOW COLUMNS FROM placements")->fetchAll(PDO::FETCH_COLUMN);

    if (in_array('status', $columns, true)) {
        return "(SELECT COUNT(*) FROM placements WHERE department_id = d.id AND status = 'assigned')";
    }

    if (in_array('placement_status', $columns, true)) {
        return "(SELECT COUNT(*) FROM placements WHERE department_id = d.id AND placement_status IN ('assigned', 'published'))";
    }

    return '0';
}

/**
 * Handle POST requests for department CRUD operations
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verifyCsrfToken()) {
            throw new InvalidArgumentException('Invalid request. Please refresh the page and try again.');
        }

        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'edit_department') {
            $action = 'update_department';
        }
        $id = 0;

        // Validate ID for department-specific actions
        if (in_array($action, ['update_department', 'delete_department', 'toggle_status'], true)) {
            $id = validId($_POST['id'] ?? null);
        }

        $collegeId = 0;
        if (in_array($action, ['add_department', 'update_department'], true)) {
            $collegeId = validId($_POST['college_id'] ?? null);
        }

        $departmentName = trim((string) ($_POST['department_name'] ?? ''));
        $departmentCode = strtoupper(trim((string) ($_POST['department_code'] ?? '')));
        $capacity = isset($_POST['capacity']) ? (int) $_POST['capacity'] : 0;
        $status = strtolower(trim((string) ($_POST['status'] ?? 'active')));

        // Validation
        if (in_array($action, ['add_department', 'update_department'], true)) {
            if ($departmentName === '' || mb_strlen($departmentName) < 3 || mb_strlen($departmentName) > 150) {
                throw new InvalidArgumentException('Department name must be between 3 and 150 characters.');
            }
            if ($capacity < 1 || $capacity > 10000) {
                throw new InvalidArgumentException('Capacity must be a positive integer between 1 and 10000.');
            }
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new InvalidArgumentException('Invalid status.');
            }
            if (!$collegeId) {
                throw new InvalidArgumentException('Please select a college.');
            }
        }

        // Verify college exists and is active
        if (in_array($action, ['add_department', 'update_department'], true)) {
            $collegeCheck = $pdo->prepare("SELECT college_id FROM colleges WHERE college_id = :id");
            $collegeCheck->execute([':id' => $collegeId]);
            if (!$collegeCheck->fetchColumn()) {
                throw new InvalidArgumentException('Selected college does not exist.');
            }
        }

        // ADD DEPARTMENT
        if ($action === 'add_department') {
            // Check for duplicate department name within the same college
            $duplicate = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE college_id = :college_id AND LOWER(department_name) = LOWER(:name)');
            $duplicate->execute([':college_id' => $collegeId, ':name' => $departmentName]);
            if ((int) $duplicate->fetchColumn() > 0) {
                throw new InvalidArgumentException('Department name already exists in this college.');
            }

            // Generate code if not provided
            $finalCode = $departmentCode;
            if (!$finalCode) {
                $finalCode = strtoupper(substr(preg_replace('/[^A-Z0-9]/i', '', $departmentName), 0, 12));
            }

            // Check for unique department code
            $codeCheck = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE UPPER(code) = UPPER(:code)');
            $codeCheck->execute([':code' => $finalCode]);
            if ((int) $codeCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException('Department code must be unique.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO departments (code, name, department_name, department_code, college_id, college, capacity, status) 
                 VALUES (:code, :name, :department_name, :department_code, :college_id, :college, :capacity, :status)'
            );

            // Get college name for the college field
            $collegeNameStmt = $pdo->prepare('SELECT college_name FROM colleges WHERE college_id = :id');
            $collegeNameStmt->execute([':id' => $collegeId]);
            $collegeName = $collegeNameStmt->fetchColumn();

            $stmt->execute([
                ':code' => $finalCode,
                ':name' => $departmentName,
                ':department_name' => $departmentName,
                ':department_code' => $departmentCode ?: null,
                ':college_id' => $collegeId,
                ':college' => $collegeName,
                ':capacity' => $capacity,
                ':status' => $status,
            ]);

            $newId = (int) $pdo->lastInsertId();
            auditLog($pdo, 'department_added', 'department', $newId, "Department '{$departmentName}' added to college.");
            $message = 'Department added successfully.';
        }

        // EDIT DEPARTMENT
        elseif ($action === 'update_department') {
            $normalizedName = trim($departmentName);
            if ($normalizedName === '') {
                throw new InvalidArgumentException('Department name is required.');
            }

            $currentDepartmentStmt = $pdo->prepare(
                'SELECT college_id, department_name, name FROM departments WHERE id = :id'
            );
            $currentDepartmentStmt->execute([':id' => $id]);
            $currentDepartment = $currentDepartmentStmt->fetch(PDO::FETCH_ASSOC);
            if (!$currentDepartment) {
                throw new InvalidArgumentException('Department not found.');
            }

            $currentName = trim((string) ($currentDepartment['department_name'] ?? ''));
            if ($currentName === '') {
                $currentName = trim((string) ($currentDepartment['name'] ?? ''));
            }
            $nameUnchanged = (int) $currentDepartment['college_id'] === $collegeId
                && mb_strtolower(normalizeDepartmentName($currentName), 'UTF-8')
                === mb_strtolower(normalizeDepartmentName($normalizedName), 'UTF-8');

            // Check for duplicate department name within the same college (excluding current)
            if (!$nameUnchanged) {
                $duplicate = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE college_id = :college_id AND LOWER(COALESCE(department_name, name)) = LOWER(:name) AND id <> :id');
                $duplicate->execute([':college_id' => $collegeId, ':name' => $normalizedName, ':id' => $id]);
                if ((int) $duplicate->fetchColumn() > 0) {
                    throw new InvalidArgumentException('Department name already exists in this college.');
                }
            }

            // Generate code if not provided
            $finalCode = $departmentCode !== '' ? $departmentCode : strtoupper(substr(preg_replace('/[^A-Z0-9]/i', '', $normalizedName), 0, 12));
            if ($finalCode === '') {
                throw new InvalidArgumentException('Department code could not be generated.');
            }

            // Check for unique department code (excluding current)
            $codeCheck = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE UPPER(COALESCE(department_code, code)) = UPPER(:code) AND id <> :id');
            $codeCheck->execute([':code' => $finalCode, ':id' => $id]);
            if ((int) $codeCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException('Department code must be unique.');
            }

            // Get college name
            $collegeNameStmt = $pdo->prepare('SELECT college_name FROM colleges WHERE college_id = :id');
            $collegeNameStmt->execute([':id' => $collegeId]);
            $collegeName = $collegeNameStmt->fetchColumn();

            $stmt = $pdo->prepare(
                'UPDATE departments SET code = :code, name = :name, department_name = :department_name, 
                 department_code = :department_code, college_id = :college_id, 
                 college = :college, capacity = :capacity, status = :status WHERE id = :id'
            );
            $stmt->execute([
                ':code' => $finalCode,
                ':name' => $normalizedName,
                ':department_name' => $normalizedName,
                ':department_code' => $departmentCode !== '' ? $departmentCode : null,
                ':college_id' => $collegeId,
                ':college' => $collegeName,
                ':capacity' => $capacity,
                ':status' => $status,
                ':id' => $id,
            ]);

            auditLog($pdo, 'department_updated', 'department', $id, "Department '{$normalizedName}' updated.");
            $message = 'Department updated successfully.';
        } elseif ($action === 'toggle_status') {
            $pdo->beginTransaction();
            $departmentCheck = $pdo->prepare('SELECT status, department_name, name FROM departments WHERE id = :id FOR UPDATE');
            $departmentCheck->execute([':id' => $id]);
            $department = $departmentCheck->fetch(PDO::FETCH_ASSOC);
            if (!$department) {
                throw new InvalidArgumentException('Department not found.');
            }

            $newStatus = strtolower((string) $department['status']) === 'active' ? 'inactive' : 'active';
            $updateStatus = $pdo->prepare('UPDATE departments SET status = :status WHERE id = :id');
            $updateStatus->execute([':status' => $newStatus, ':id' => $id]);
            $departmentName = trim((string) ($department['department_name'] ?: $department['name']));
            auditLog($pdo, 'department_status_changed', 'department', $id, "Department '{$departmentName}' set to {$newStatus}.");
            $pdo->commit();
            $message = 'Department status changed to ' . ucfirst($newStatus) . '.';
        } elseif ($action === 'delete_department') {
            $pdo->beginTransaction();
            $departmentCheck = $pdo->prepare('SELECT id FROM departments WHERE id = :id FOR UPDATE');
            $departmentCheck->execute([':id' => $id]);
            if ($departmentCheck->fetchColumn() === false) {
                throw new InvalidArgumentException('Department not found.');
            }

            $pdo->prepare('UPDATE placement_run_results SET department_id = NULL WHERE department_id = :id')
                ->execute([':id' => $id]);
            $deleteDepartment = $pdo->prepare('DELETE FROM departments WHERE id = :id');
            $deleteDepartment->execute([':id' => $id]);
            if ($deleteDepartment->rowCount() !== 1) {
                throw new RuntimeException('Department could not be deleted.');
            }

            auditLog($pdo, 'department_deleted', 'department', $id, 'Department deleted; saved choices were removed and placement references were detached.');
            $pdo->commit();
            $message = 'Department deleted successfully.';
        } else {
            throw new InvalidArgumentException('Invalid action.');
        }

    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = $e->getMessage();
        $messageType = 'error';
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Database error: ' . $e->getMessage());
        $message = 'Database Error: ' . $e->getMessage();
        $messageType = 'error';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Unexpected error: ' . $e->getMessage());
        $message = 'An unexpected error occurred. Please try again.';
        $messageType = 'error';
    }
}

/**
 * Retrieve departments with search/filter
 */
$search = trim((string) ($_GET['search'] ?? ''));
$collegeFilter = (int) ($_GET['college_id'] ?? 0);
$statusFilter = in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? (string) $_GET['status'] : '';

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(d.department_name LIKE :search_name OR d.code LIKE :search_code)';
    $searchValue = '%' . $search . '%';
    $params[':search_name'] = $searchValue;
    $params[':search_code'] = $searchValue;
}

if ($collegeFilter > 0) {
    $where[] = 'd.college_id = :college_id';
    $params[':college_id'] = $collegeFilter;
}

if ($statusFilter !== '') {
    $where[] = 'd.status = :status';
    $params[':status'] = $statusFilter;
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$enrollmentSubquery = resolveEnrollmentSubquery($pdo);

if (($_GET['export'] ?? '') === 'excel') {
    $exportStmt = $pdo->prepare(
        "SELECT
            d.id,
            d.department_name,
            d.department_code,
            d.capacity,
            d.status,
            d.created_at,
            c.college_name,
            {$enrollmentSubquery} AS enrolled_count
         FROM departments d
         INNER JOIN colleges c ON c.college_id = d.college_id
         {$whereClause}
         ORDER BY d.id DESC"
    );
    $exportStmt->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-sdss-departments.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['ID', 'College', 'Department Name', 'Code', 'Capacity', 'Enrolled', 'Available', 'Status', 'Created']);
    while ($department = $exportStmt->fetch(PDO::FETCH_ASSOC)) {
        $capacity = (int) $department['capacity'];
        $enrolled = (int) ($department['enrolled_count'] ?? 0);
        fputcsv($output, [
            $department['id'],
            $department['college_name'],
            normalizeDepartmentName($department['department_name']),
            $department['department_code'],
            $capacity,
            $enrolled,
            max(0, $capacity - $enrolled),
            ucfirst((string) $department['status']),
            $department['created_at'],
        ]);
    }
    fclose($output);
    exit;
}

$stmt = $pdo->prepare(
    "SELECT 
        d.id,
        d.code,
        d.department_name,
        d.department_code,
        d.capacity,
        d.status,
        d.college_id,
        d.created_at,
        c.college_name,
        (SELECT COUNT(*) FROM department_choices WHERE department_id = d.id) as choices_count,
        {$enrollmentSubquery} as enrolled_count
    FROM departments d
    INNER JOIN colleges c ON c.college_id = d.college_id
    {$whereClause}
    ORDER BY d.id DESC"
);
$stmt->execute($params);
$departments = array_map(static function (array $department): array {
    $department['department_name'] = normalizeDepartmentName($department['department_name']);
    return $department;
}, $stmt->fetchAll());

$collegesStmt = $pdo->query("SELECT college_id, college_name FROM colleges ORDER BY college_name ASC");
$colleges = $collegesStmt->fetchAll();

// Get statistics
$totalDepartments = (int) $pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn();
$activeDepartments = (int) $pdo->query("SELECT COUNT(*) FROM departments WHERE status = 'active'")->fetchColumn();
$totalColleges = (int) $pdo->query('SELECT COUNT(*) FROM colleges')->fetchColumn();

$pageTitle = 'Manage Departments';
$activePage = 'Departments';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .department-directory-wrap {
        overflow-x: auto;
        border: 1px solid var(--border);
        border-radius: 8px;
    }

    .department-directory-table {
        width: 100%;
        min-width: 1040px;
        table-layout: fixed;
    }

    .department-directory-table th,
    .department-directory-table td {
        padding: 10px 8px;
        overflow-wrap: anywhere;
    }

    .department-directory-table th:nth-child(1),
    .department-directory-table td:nth-child(1) {
        width: 4%;
        text-align: center;
    }

    .department-directory-table th:nth-child(2),
    .department-directory-table td:nth-child(2) {
        width: 13%;
    }

    .department-directory-table th:nth-child(3),
    .department-directory-table td:nth-child(3) {
        width: 15%;
    }

    .department-directory-table th:nth-child(4),
    .department-directory-table td:nth-child(4) {
        width: 13%;
    }

    .department-directory-table th:nth-child(5),
    .department-directory-table td:nth-child(5) {
        width: 6%;
        text-align: center;
    }

    .department-directory-table th:nth-child(6),
    .department-directory-table td:nth-child(6) {
        width: 6%;
        text-align: center;
    }

    .department-directory-table th:nth-child(7),
    .department-directory-table td:nth-child(7) {
        width: 7%;
        text-align: center;
    }

    .department-directory-table th:nth-child(8),
    .department-directory-table td:nth-child(8) {
        width: 8%;
    }

    .department-directory-table th:nth-child(9),
    .department-directory-table td:nth-child(9) {
        width: 10%;
    }

    .department-directory-table th:nth-child(10),
    .department-directory-table td:nth-child(10) {
        width: 18%;
    }

    .department-directory-table .actions {
        display: flex;
        flex-wrap: nowrap;
        align-items: center;
        justify-content: flex-start;
        gap: 6px;
    }

    .department-directory-table .actions .button {
        min-width: 40px;
        min-height: 36px;
        padding: 6px 8px;
        white-space: nowrap;
        word-break: normal;
        overflow-wrap: normal;
    }

    .department-directory-table .actions .status-toggle-button {
        width: 38px;
        min-width: 38px;
        padding: 6px;
        color: var(--success);
        font-size: 1.05rem;
    }

    .department-directory-table .actions .status-toggle-button.is-inactive {
        color: var(--muted);
    }

    .department-directory-table tbody tr:hover td {
        background: #f7faff;
    }

    @media (max-width: 1100px) {

        .department-directory-table th,
        .department-directory-table td {
            padding: 8px 6px;
            font-size: 0.88rem;
        }
    }

    @media print {
        .department-directory-wrap {
            overflow: visible;
            border: 0;
        }

        .department-directory-table {
            min-width: 0;
        }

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

<section class="page-actions">
    <div>
        <p class="eyebrow">Academic Structure</p>
        <h2>Manage Departments</h2>
    </div>
    <div class="actions print-hidden">
        <button class="button primary" type="button" data-modal-open="department-modal"
            aria-label="Add a new department">
            <i class="fa-solid fa-plus"></i> Add Department
        </button>
        <a class="button secondary"
            href="?<?= http_build_query(['search' => $search, 'college_id' => $collegeFilter, 'status' => $statusFilter, 'export' => 'excel']) ?>">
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

<section class="stats-grid">
    <article class="stat-card">
        <div class="stat-icon"><i class="fa-solid fa-building-columns"></i></div>
        <span>Total Departments</span>
        <strong><?= $totalDepartments ?></strong>
        <p>Departments in the system.</p>
    </article>

    <article class="stat-card">
        <div class="stat-icon"><i class="fa-solid fa-check-circle"></i></div>
        <span>Active Departments</span>
        <strong><?= $activeDepartments ?></strong>
        <p>Departments currently accepting students.</p>
    </article>

    <article class="stat-card">
        <div class="stat-icon"><i class="fa-solid fa-school"></i></div>
        <span>Total Colleges</span>
        <strong><?= $totalColleges ?></strong>
        <p>Colleges managing departments.</p>
    </article>
</section>

<section class="panel">
    <div class="panel-heading print-hidden">
        <h2>Department Directory</h2>
        <span><?= count($departments) ?> result(s)</span>
    </div>

    <form class="filters print-hidden" method="get">
        <label>
            Search department
            <input type="search" name="search" value="<?= e($search) ?>" placeholder="Department name or code">
        </label>
        <label>
            College
            <select name="college_id">
                <option value="0">All colleges</option>
                <?php foreach ($colleges as $college): ?>
                    <option value="<?= (int) $college['college_id'] ?>" <?= $collegeFilter === (int) $college['college_id'] ? 'selected' : '' ?>>
                        <?= e($college['college_name']) ?>
                    </option>
                <?php endforeach; ?>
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
            <a class="button subtle" href="departments.php">Clear</a>
        </div>
    </form>

    <div class="table-wrap department-directory-wrap">
        <table class="department-directory-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>College</th>
                    <th>Department Name</th>
                    <th>Code</th>
                    <th>Capacity</th>
                    <th>Enrolled</th>
                    <th>Available</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th class="print-hidden">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($departments as $department): ?>
                    <tr>
                        <td><?= (int) $department['id'] ?></td>
                        <td><?= e($department['college_name']) ?></td>
                        <td class="print-hidden">
                            <strong><?= e($department['department_name']) ?></strong>
                        </td>
                        <td><?= e($department['department_code'] ?? $department['code'] ?? 'N/A') ?></td>
                        <td><?= (int) $department['capacity'] ?></td>
                        <td><?= (int) ($department['enrolled_count'] ?? 0) ?></td>
                        <td><?= max(0, (int) $department['capacity'] - (int) ($department['enrolled_count'] ?? 0)) ?></td>
                        <td>
                            <span class="status-<?= e($department['status']) ?>">
                                <?= e(ucfirst($department['status'])) ?>
                            </span>
                        </td>
                        <td><?= e($department['created_at']) ?></td>
                        <td>
                            <div class="actions">
                                <button class="button small subtle" type="button" data-modal-open="department-modal"
                                    data-department-id="<?= (int) $department['id'] ?>"
                                    data-college-id="<?= (int) $department['college_id'] ?>"
                                    data-department-name="<?= e($department['department_name']) ?>"
                                    data-department-code="<?= e($department['department_code'] ?? $department['code'] ?? '') ?>"
                                    data-capacity="<?= (int) $department['capacity'] ?>"
                                    data-status="<?= e($department['status']) ?>"
                                    aria-label="Edit <?= e($department['department_name']) ?>">
                                    Edit
                                </button>
                                <form class="inline-form" method="post">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_status">
                                    <input type="hidden" name="id" value="<?= (int) $department['id'] ?>">
                                    <button
                                        class="button small subtle status-toggle-button <?= $department['status'] === 'active' ? '' : 'is-inactive' ?>"
                                        type="submit"
                                        title="<?= e(($department['status'] === 'active' ? 'Deactivate ' : 'Activate ') . $department['department_name']) ?>"
                                        aria-label="Set <?= e($department['department_name']) ?> <?= $department['status'] === 'active' ? 'inactive' : 'active' ?>">
                                        <i class="fa-solid <?= $department['status'] === 'active' ? 'fa-toggle-on' : 'fa-toggle-off' ?>"
                                            aria-hidden="true"></i>
                                    </button>
                                </form>
                                <form class="inline-form" method="post"
                                    onsubmit="return confirm('Permanently delete this department? Saved choices for it will be removed; placement records and department-head links will be retained without this department.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_department">
                                    <input type="hidden" name="id" value="<?= (int) $department['id'] ?>">
                                    <button class="button small danger" type="submit"
                                        aria-label="Delete <?= e($department['department_name']) ?>">
                                        Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$departments): ?>
                    <tr>
                        <td colspan="10" style="text-align: center; padding: 40px 20px; color: var(--muted);">
                            <p>No departments found.</p>
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- Modal: Add/Edit Department -->
<dialog class="modal" id="department-modal" hidden>
    <div class="modal-dialog">
        <button class="modal-close" type="button" data-modal-close aria-label="Close dialog">
            <i class="fa-solid fa-xmark"></i>
        </button>
        <h2>Add Department</h2>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" id="department-form-action" value="add_department">
            <input type="hidden" name="id" value="0">

            <label>
                College *
                <select name="college_id" required>
                    <option value="">Select College</option>
                    <?php foreach ($colleges as $college): ?>
                        <option value="<?= (int) $college['college_id'] ?>">
                            <?= e($college['college_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>
                Department Name *
                <input type="text" name="department_name" maxlength="150" required>
            </label>

            <label>
                Department Code (Optional)
                <input type="text" name="department_code" maxlength="50" placeholder="Auto-generated if empty">
            </label>

            <label>
                Capacity *
                <input type="number" name="capacity" min="1" max="10000" value="1" required>
            </label>

            <label>
                Status
                <select name="status">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </label>

            <div class="form-actions">
                <button class="button primary" type="submit">Save Department</button>
                <button class="button subtle" type="button" data-modal-close>Cancel</button>
            </div>
        </form>
    </div>
</dialog>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        // Modal open
        document.querySelectorAll('[data-modal-open]').forEach((button) => {
            button.addEventListener('click', () => {
                const modal = document.getElementById(button.dataset.modalOpen);
                if (!modal) return;

                const form = modal.querySelector('form');
                const hasDepartmentData = button.dataset.departmentId !== undefined;

                if (form && hasDepartmentData) {
                    form.querySelector('[name="action"]').value = 'update_department';
                    form.querySelector('[name="id"]').value = button.dataset.departmentId || '0';
                    form.querySelector('[name="college_id"]').value = button.dataset.collegeId || '';
                    form.querySelector('[name="department_name"]').value = button.dataset.departmentName || '';
                    form.querySelector('[name="department_code"]').value = button.dataset.departmentCode || '';
                    form.querySelector('[name="capacity"]').value = button.dataset.capacity || '1';
                    form.querySelector('[name="status"]').value = button.dataset.status || 'active';
                    modal.querySelector('h2').textContent = 'Edit Department';
                } else if (form) {
                    form.reset();
                    form.querySelector('[name="action"]').value = 'add_department';
                    form.querySelector('[name="id"]').value = 0;
                    form.querySelector('[name="capacity"]').value = '1';
                    modal.querySelector('h2').textContent = 'Add Department';
                }

                modal.hidden = false;
            });
        });

        // Modal close
        document.querySelectorAll('[data-modal-close]').forEach((button) => {
            button.addEventListener('click', () => {
                button.closest('.modal').hidden = true;
            });
        });

        // Modal backdrop close
        document.querySelectorAll('.modal').forEach((modal) => {
            modal.addEventListener('click', (e) => {
                if (e.target === modal) modal.hidden = true;
            });
        });

    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>