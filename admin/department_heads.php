<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';

ensureRole('department_head');
$user = getCurrentUser();

$pdo = getPDO();
$error = '';
$students = [];

// Handle Search Filter
$search = trim((string) ($_GET['search'] ?? ''));

try {
    // Query to fetch students assigned or requesting this department
    $query = "SELECT s.student_id, s.full_name, s.email, s.gpa, s.eligibility_status, 
                     p.preference_rank, p.status as placement_status, p.created_at as submitted_at
              FROM students s
              LEFT JOIN department_choices p ON s.student_id = p.student_id
              WHERE s.eligibility_status = 'verified'";

    $params = [];
    if ($search !== '') {
        $query .= " AND (s.student_id LIKE :search OR s.full_name LIKE :search OR s.email LIKE :search)";
        $params[':search'] = '%' . $search . '%';
    }

    $query .= " ORDER BY s.gpa DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('View Students Error: ' . $e->getMessage());
    $error = 'Failed to load student records for the department.';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Student Requests | Department Head Dashboard | MAU SDSS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
        crossorigin="anonymous">
    <link rel="stylesheet" href="../assets/css/dashboard.css" />
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css"
        crossorigin="anonymous" referrerpolicy="no-referrer" />
</head>

<body>
    <div class="layout">
        <!-- Sidebar Navigation -->
        <aside class="sidebar">
            <div class="brand">
                <img src="../image/logo.png" alt="MAU Logo" />
                <div>
                    <h2>Department Head</h2>
                </div>
            </div>
            <nav>
                <a href="dashboard.php" class="nav-link"><i class="fa-solid fa-chart-line"></i> Dashboard</a>
                <a href="students.php" class="nav-link active"><i class="fa-solid fa-users-viewfinder"></i> View
                    Students</a>
                <a href="manage_capacity.php" class="nav-link"><i class="fa-solid fa-sliders"></i> Manage Capacity</a>
                <a href="placement_reports.php" class="nav-link"><i class="fa-solid fa-file-invoice"></i> Placement
                    Reports</a>
                <a href="department_profile.php" class="nav-link"><i class="fa-solid fa-user-gear"></i> Department
                    Profile</a>
                <a href="../logout.php" class="nav-link"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
            </nav>
        </aside>

        <!-- Main Workspace -->
        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">Department head workspace</p>
                    <h1 class="page-title">Student Requests</h1>
                </div>
                <div class="user-chip">
                    <div>
                        <strong><?php echo htmlspecialchars((string) ($user['full_name'] ?? 'Department Head'), ENT_QUOTES, 'UTF-8'); ?></strong>
                        <p><?php echo htmlspecialchars((string) ($user['role'] ?? 'department_head'), ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                    </div>
                </div>
            </header>

            <section class="section-header">
                <h2>Submitted Student Requests</h2>
                <p>Submitted student department selections for your assigned department.</p>
            </section>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show ms-4 me-4" role="alert">
                    <i
                        class="fa-solid fa-triangle-exclamation me-2"></i><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Search Control -->
            <div class="card ms-4 me-4 mb-3 p-3 border-0 shadow-sm">
                <form method="get" class="row g-2 align-items-center">
                    <div class="col-md-8">
                        <div class="input-group">
                            <span class="input-group-text bg-white"><i
                                    class="fa-solid fa-magnifying-glass text-muted"></i></span>
                            <input type="text" name="search" class="form-control"
                                placeholder="Search by Student ID, Name, or Email..."
                                value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                    </div>
                    <div class="col-md-4 d-flex gap-2">
                        <button type="submit" class="btn btn-primary w-100"><i class="fa-solid fa-filter me-1"></i>
                            Filter</button>
                        <a href="students.php" class="btn btn-outline-secondary"><i
                                class="fa-solid fa-rotate-left"></i></a>
                    </div>
                </form>
            </div>

            <!-- Student Table -->
            <div class="card table-card ms-4 me-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="m-0 fw-bold">Submitted Requests</h5>
                    <span class="badge bg-primary rounded-pill"><?php echo count($students); ?> request(s)</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Student ID</th>
                                <th>Full Name</th>
                                <th>Email</th>
                                <th>GPA</th>
                                <th>Choice Order</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($students)): ?>
                                <tr>
                                    <td colspan="6" class="text-center py-5 text-muted">
                                        <i class="fa-solid fa-inbox fs-2 d-block mb-2"></i>
                                        No submitted student requests found.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($students as $student): ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars($student['student_id'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                        </td>
                                        <td><?php echo htmlspecialchars($student['full_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars($student['email'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?>
                                        </td>
                                        <td><span
                                                class="fw-bold text-primary"><?php echo htmlspecialchars((string) ($student['gpa'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></span>
                                        </td>
                                        <td>
                                            <?php if (!empty($student['preference_rank'])): ?>
                                                <span class="badge bg-info text-dark">Choice
                                                    #<?php echo htmlspecialchars((string) $student['preference_rank'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary">Pending Choice</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (($student['placement_status'] ?? '') === 'placed'): ?>
                                                <span class="badge bg-success">Placed</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark">Pending</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/dashboard.js"></script>
</body>

</html>