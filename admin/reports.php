<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
$user = getCurrentUser();
$pdo = getPDO();

function normalizeDepartmentDisplayName(?string $value): string
{
    $name = trim((string) $value);
    if ($name === '') {
        return 'No Department';
    }

    $aliases = [
        'computersceince' => 'Computer Science',
        'computer science' => 'Computer Science',
        'computer-science' => 'Computer Science',
        'business and economics' => 'Business and Economics',
        'college of business and economics' => 'College of Business and Economics',
        'natural and computational sciences' => 'Natural and Computational Sciences',
        'college of natural and computational sciences' => 'College of Natural and Computational Sciences',
        'law' => 'College of Law',
        'college of law' => 'College of Law',
        'health sciences' => 'Health Sciences',
        'college of health sciences' => 'College of Health Sciences',
    ];

    $key = strtolower(str_replace(['-', '_'], ' ', $name));
    if (isset($aliases[$key])) {
        return $aliases[$key];
    }

    $safe = preg_replace('/\s+/', ' ', $name) ?? $name;
    return trim(ucwords(strtolower($safe)));
}

$metrics = ['Total Students' => "SELECT COUNT(*) FROM users WHERE role = 'student'", 'Active Students' => "SELECT COUNT(*) FROM users WHERE role = 'student' AND status = 'ACTIVE'", 'Inactive Students' => "SELECT COUNT(*) FROM users WHERE role = 'student' AND status <> 'ACTIVE'", 'Total Departments' => 'SELECT COUNT(*) FROM departments', 'Total Colleges' => 'SELECT COUNT(*) FROM colleges', 'Students Submitted Selections' => "SELECT COUNT(DISTINCT student_id) FROM department_choices WHERE status = 'submitted'", 'Pending Selections' => "SELECT COUNT(*) FROM placements WHERE status = 'pending'", 'Approved Placements' => "SELECT COUNT(*) FROM placements WHERE status IN ('approved','assigned')", 'Completed Placements' => "SELECT COUNT(*) FROM placements WHERE status = 'assigned'"];
$values = [];
foreach ($metrics as $label => $query) {
    $values[$label] = (int) $pdo->query($query)->fetchColumn();
}

$departmentColumns = $pdo->query('SHOW COLUMNS FROM departments')->fetchAll(PDO::FETCH_COLUMN);
$departmentColumn = in_array('department_name', $departmentColumns, true) ? 'department_name' : (in_array('name', $departmentColumns, true) ? 'name' : null);

if ($departmentColumn === null) {
    $departmentRows = [];
} else {
    $departmentSql = sprintf(
        "SELECT c.college_name, COALESCE(d.%s, 'No Department') AS department_name, COUNT(DISTINCT p.student_id) AS student_count FROM colleges c LEFT JOIN departments d ON d.college_id = c.college_id LEFT JOIN placements p ON p.department_id = d.id AND p.status IN ('approved','assigned') GROUP BY c.college_id, d.id, c.college_name, d.%s ORDER BY c.college_name ASC, department_name ASC",
        $departmentColumn,
        $departmentColumn
    );
    $departmentRows = $pdo->query($departmentSql)->fetchAll();
}

$pageTitle = 'Reports';
$activePage = 'Reports';
require __DIR__ . '/../includes/header.php';
?>
<style>
    @media print {

        .admin-sidebar,
        .admin-topbar,
        .menu-toggle,
        .button,
        .admin-user,
        .page-actions button {
            display: none !important;
        }

        body {
            background: #fff !important;
            color: #000 !important;
        }

        .admin-main {
            margin: 0 !important;
            padding: 0 !important;
            width: 100% !important;
            max-width: 100% !important;
        }

        .stats-grid {
            grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
        }

        .panel,
        .stat-card {
            box-shadow: none !important;
            border: 1px solid #dfe7f1 !important;
        }
    }
</style>
<section class="page-actions">
    <div>
        <p class="eyebrow">Live reporting</p>
        <h2>Reports</h2>
    </div><button class="button secondary" type="button" onclick="window.print()"><i class="fa-solid fa-print"></i>
        Print report</button>
</section>
<section class="stats-grid"><?php foreach ($values as $label => $value): ?>
        <article class="stat-card"><span><?= e($label) ?></span><strong><?= $value ?></strong></article><?php endforeach; ?>
</section>
<section class="panel">
    <div class="panel-heading">
        <h2>Department-wise placement counts</h2>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>College</th>
                    <th>Department</th>
                    <th>Students</th>
                </tr>
            </thead>
            <tbody><?php foreach ($departmentRows as $row): ?>
                    <tr>
                        <td><?= e($row['college_name']) ?></td>
                        <td><?= e(normalizeDepartmentDisplayName((string) $row['department_name'])) ?></td>
                        <td><?= (int) $row['student_count'] ?></td>
                    </tr><?php endforeach; ?><?php if (!$departmentRows): ?>
                    <tr>
                        <td colspan="3">No department data found.</td>
                    </tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>