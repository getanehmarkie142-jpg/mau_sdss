<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
$user = getCurrentUser();
$pdo = getPDO();
$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        requireValidCsrf();
        $studentUserId = validId($_POST['user_id'] ?? null);
        $status = ($_POST['status'] ?? '') === 'active' ? 'active' : 'inactive';
        $stmt = $pdo->prepare("UPDATE users SET status = :status WHERE id = :id AND role = 'student'");
        $stmt->execute([':status' => $status, ':id' => $studentUserId]);
        auditLog($pdo, $status === 'active' ? 'student_activated' : 'student_deactivated', 'student', $studentUserId, 'Student account status changed.');
        $message = $stmt->rowCount() ? 'Student account updated.' : 'Student account not found.';
        $messageType = $stmt->rowCount() ? 'success' : 'error';
    } catch (Throwable $exception) {
        error_log('Student action error: ' . $exception->getMessage());
        $message = 'Unable to update the student account.';
        $messageType = 'error';
    }
}

$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = in_array($_GET['status'] ?? '', ['active', 'inactive', 'suspended'], true) ? (string) $_GET['status'] : '';
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 15;
$where = ['u.role = \'student\''];
$params = [];
if ($search !== '') {
    $where[] = '(u.username LIKE :search_username OR u.full_name LIKE :search_name OR u.email LIKE :search_email OR s.user_id LIKE :search_id)';
    $searchValue = '%' . $search . '%';
    $params[':search_username'] = $searchValue;
    $params[':search_name'] = $searchValue;
    $params[':search_email'] = $searchValue;
    $params[':search_id'] = $searchValue;
}
if ($statusFilter !== '') {
    $where[] = 'u.status = :status';
    $params[':status'] = $statusFilter;
}
$whereSql = implode(' AND ', $where);

if (($_GET['export'] ?? '') === 'excel') {
    $exportStmt = $pdo->prepare("SELECT u.id AS student_identifier, u.full_name, u.username, u.email, u.status, s.college,
        COALESCE(d.department_name, '') AS department_name, COALESCE(p.status, 'Not submitted') AS placement_status
        FROM users u LEFT JOIN students s ON s.user_id = u.id
        LEFT JOIN placements p ON p.id = (SELECT p2.id FROM placements p2 WHERE p2.student_id = u.id ORDER BY p2.created_at DESC LIMIT 1)
        LEFT JOIN departments d ON d.id = p.department_id WHERE $whereSql ORDER BY u.created_at DESC");
    $exportStmt->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-sdss-students.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['Student ID', 'Full Name', 'Username', 'Email', 'College', 'Department', 'Status', 'Placement']);
    while ($student = $exportStmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, [
            $student['student_identifier'],
            $student['full_name'],
            $student['username'],
            $student['email'],
            $student['college'] ?: 'Not assigned',
            $student['department_name'] ?: 'Not assigned',
            ucfirst((string) $student['status']),
            ucfirst((string) $student['placement_status']),
        ]);
    }
    fclose($output);
    exit;
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u LEFT JOIN students s ON s.user_id = u.id WHERE $whereSql");
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$params[':limit'] = $perPage;
$params[':offset'] = ($page - 1) * $perPage;
$stmt = $pdo->prepare("SELECT u.id, u.id AS student_identifier, u.full_name, u.username, u.email, u.status, s.college,
    COALESCE(d.department_name, '') AS department_name, COALESCE(p.status, 'Not submitted') AS placement_status
    FROM users u LEFT JOIN students s ON s.user_id = u.id
    LEFT JOIN placements p ON p.id = (SELECT p2.id FROM placements p2 WHERE p2.student_id = u.id ORDER BY p2.created_at DESC LIMIT 1)
    LEFT JOIN departments d ON d.id = p.department_id WHERE $whereSql ORDER BY u.created_at DESC LIMIT :limit OFFSET :offset");
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->execute();
$students = $stmt->fetchAll();
$pageTitle = 'Manage Students';
$activePage = 'Manage Students';
require __DIR__ . '/../includes/header.php';
?>
<style>
    @media print {

        .print-hidden,
        aside,
        nav,
        footer {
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
        <p class="eyebrow">Student records</p>
        <h2>Manage Students</h2>
    </div>
    <div class="actions print-hidden">
        <a class="button secondary"
            href="?<?= http_build_query(['search' => $search, 'status' => $statusFilter, 'export' => 'excel']) ?>">
            <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Export Excel
        </a>
        <button class="button secondary" type="button" onclick="window.print()">
            <i class="fa-solid fa-print" aria-hidden="true"></i> Print / PDF
        </button>
    </div>
</section>
<?php if ($message !== ''): ?>
    <div class="alert <?= e($messageType) ?>" role="alert"><?= e($message) ?></div><?php endif; ?>
<section class="panel">
    <form class="filters" method="get"><label>Search students<input type="search" name="search"
                value="<?= e($search) ?>" placeholder="Name, ID, username or email"></label><label>Account status<select
                name="status">
                <option value="">All statuses</option><?php foreach (['active', 'inactive', 'suspended'] as $status): ?>
                    <option value="<?= $status ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= ucfirst($status) ?>
                    </option><?php endforeach; ?>
            </select></label><button class="button secondary" type="submit">Filter</button></form>
</section>
<section class="panel">
    <div class="panel-heading print-hidden">
        <h2>Student directory</h2><span><?= $total ?> result(s)</span>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Student ID</th>
                    <th>Full Name</th>
                    <th>Username</th>
                    <th>College</th>
                    <th>Department</th>
                    <th>Status</th>
                    <th>Placement</th>
                    <th class="print-hidden">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($students as $student): ?>
                    <tr>
                        <td><?= (int) $student['student_identifier'] ?></td>
                        <td><strong><?= e($student['full_name']) ?></strong><br><small><?= e($student['email']) ?></small>
                        </td>
                        <td><?= e($student['username']) ?></td>
                        <td><?= e($student['college'] ?: 'Not assigned') ?></td>
                        <td><?= e($student['department_name'] ?: 'Not assigned') ?></td>
                        <td><span class="status-<?= e($student['status']) ?>"><?= e(ucfirst($student['status'])) ?></span>
                        </td>
                        <td><span
                                class="status-<?= e($student['placement_status']) ?>"><?= e(ucfirst($student['placement_status'])) ?></span>
                        </td>
                        <td class="print-hidden">
                            <div class="actions"><a class="button small subtle"
                                    href="student_edit.php?id=<?= (int) $student['id'] ?>">Edit</a>
                                <form class="inline-form" method="post" data-confirm="Change this student account status?">
                                    <?= csrfField() ?><input type="hidden" name="user_id"
                                        value="<?= (int) $student['id'] ?>"><input type="hidden" name="status"
                                        value="<?= $student['status'] === 'active' ? 'inactive' : 'active' ?>"><button
                                        class="button small <?= $student['status'] === 'active' ? 'danger' : 'secondary' ?>"
                                        type="submit"><?= $student['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                            </div>
                        </td>
                    </tr><?php endforeach; ?>
                <?php if (!$students): ?>
                    <tr>
                        <td colspan="8">No students found.</td>
                    </tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php if ($totalPages > 1): ?>
    <nav class="panel" aria-label="Student pages">
        <div class="actions"><?php for ($number = 1; $number <= $totalPages; $number++): ?><a
                    class="button small <?= $number === $page ? 'primary' : 'subtle' ?>"
                    href="?<?= http_build_query(['search' => $search, 'status' => $statusFilter, 'page' => $number]) ?>"><?= $number ?></a><?php endfor; ?>
        </div>
    </nav><?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>