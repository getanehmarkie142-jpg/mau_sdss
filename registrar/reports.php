<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';

ensureRole('registrar_officer');
$user = getCurrentUser();

$pdo = getPDO();
$error = '';

// 1. Fetch Aggregated Statistics for Registrar Analytics
$stats = [
    'total_students' => 0,
    'verified_students' => 0,
    'pending_students' => 0,
    'rejected_students' => 0,
    'avg_gpa' => 0.0
];

try {
    // Total & Status Counts - Fixed ENUM values and removed non-existent gpa column
    $stmt = $pdo->query("SELECT 
        COUNT(*) as total_students,
        SUM(CASE WHEN eligibility_status = 'eligible' THEN 1 ELSE 0 END) as verified_students,
        SUM(CASE WHEN eligibility_status = 'pending' THEN 1 ELSE 0 END) as pending_students,
        SUM(CASE WHEN eligibility_status = 'not_eligible' THEN 1 ELSE 0 END) as rejected_students
        FROM students");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $stats['total_students'] = (int) ($row['total_students'] ?? 0);
        $stats['verified_students'] = (int) ($row['verified_students'] ?? 0);
        $stats['pending_students'] = (int) ($row['pending_students'] ?? 0);
        $stats['rejected_students'] = (int) ($row['rejected_students'] ?? 0);
        $stats['avg_gpa'] = 0.0; // GPA not available in students table
    }
} catch (PDOException $e) {
    error_log('Report Stats Error: ' . $e->getMessage());
    // Silently fail - don't show error alert
}

$studentReportQuery = "SELECT
    s.student_id,
    u.full_name AS full_name,
    s.email,
    s.gender,
    s.college,
    s.department,
    s.academic_year,
    s.phone,
    s.student_type,
    COALESCE(s.disability, ar.disability, 'no') AS disability,
    COALESCE(s.minority, ar.minority, 'no') AS minority,
    COALESCE(s.sgpa, CASE WHEN s.student_type = 'first_semester' THEN ar.first_semester_sgpa ELSE ar.other_first_year_gpa END) AS sgpa,
    s.cgpa,
    COALESCE(s.esslce_score, ar.esslce_result) AS esslce_score,
    COALESCE(s.remedial_score, ar.remedial_result) AS remedial_score,
    COALESCE(s.coc_score, ar.coc_result) AS coc_score,
    ar.merit_score AS total_score
    FROM students s
    LEFT JOIN users u ON u.id = s.user_id
    LEFT JOIN student_academic_results ar ON ar.student_id = s.user_id
    ORDER BY s.student_id ASC";

// 2. CSV Export Logic (opens directly in Excel)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=registrar_student_report_' . date('Y-m-d') . '.csv');

    $output = fopen('php://output', 'w');
    $reportColumns = ['student_id', 'full_name', 'email', 'gender', 'college', 'department', 'academic_year', 'phone', 'student_type', 'disability', 'minority', 'sgpa', 'cgpa', 'esslce_score', 'remedial_score', 'coc_score', 'total_score'];
    fputcsv($output, $reportColumns);

    try {
        $stmt = $pdo->query($studentReportQuery);
        while ($student = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, array_map(static fn($column) => $student[$column] ?? '', $reportColumns));
        }
    } catch (PDOException $e) {
        error_log('Export Error: ' . $e->getMessage());
    }
    fclose($output);
    exit();
}

$students = [];
try {
    $students = $pdo->query($studentReportQuery)->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Student Report Error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Reports | Registrar Dashboard | MAU SDSS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
        crossorigin="anonymous">
    <link rel="stylesheet" href="../assets/css/dashboard.css" />
    <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer" />
    <style>
        @media print {

            .sidebar,
            .topbar,
            .btn-print-group {
                display: none !important;
            }

            .main-area {
                margin: 0 !important;
                padding: 0 !important;
            }
        }
    </style>
</head>

<body class="registrar-dashboard-page">
    <div class="layout">
        <?php include __DIR__ . '/_sidebar.php'; ?>

        <!-- Main Workspace -->
        <main class="main-area">
            <?php $pageTitle = 'Reports';
            $pageEyebrow = 'Registrar reporting';
            include __DIR__ . '/includes/header.php'; ?>

            <section class="section-header d-flex justify-content-between align-items-center">
                <div>
                    <h2>Registrar reports</h2>
                    <p>View registrar analytics, upload history, and student reporting summaries.</p>
                </div>
                <div class="btn-print-group d-flex gap-2">
                    <button onclick="showStudentReport();" class="btn btn-primary">
                        <i class="fa-solid fa-table-list me-1"></i> View Complete Report (<?php echo count($students); ?>)
                    </button>
                    <a href="../manage-announcements.php#announcement-composer" class="btn btn-outline-success">
                        <i class="fa-solid fa-paper-plane me-1"></i> Send File
                    </a>
                    <button onclick="window.print();" class="btn btn-outline-primary">
                        <i class="fa-solid fa-print me-1"></i> Print Summary
                    </button>
                    <button onclick="printStudentReport();" class="btn btn-outline-danger">
                        <i class="fa-solid fa-file-pdf me-1"></i> PDF / Print Students
                    </button>
                    <a href="reports.php?export=csv" class="btn btn-success">
                        <i class="fa-solid fa-file-excel me-1"></i> Excel Export
                    </a>
                </div>
            </section>

            <!-- Analytics Summary Cards -->
            <div class="row g-3 ms-4 me-4 mb-4">
                <div class="col-md-3">
                    <div class="card p-3 border-0 shadow-sm text-center">
                        <h6 class="text-muted mb-1"><i class="fa-solid fa-users me-1 text-primary"></i> Total Registered
                        </h6>
                        <h2 class="fw-bold text-dark mb-0"><?php echo $stats['total_students']; ?></h2>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card p-3 border-0 shadow-sm text-center">
                        <h6 class="text-muted mb-1"><i class="fa-solid fa-circle-check me-1 text-success"></i> Eligible
                        </h6>
                        <h2 class="fw-bold text-success mb-0"><?php echo $stats['verified_students']; ?></h2>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card p-3 border-0 shadow-sm text-center">
                        <h6 class="text-muted mb-1"><i class="fa-solid fa-clock me-1 text-warning"></i> Pending
                            Verification</h6>
                        <h2 class="fw-bold text-warning mb-0"><?php echo $stats['pending_students']; ?></h2>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card p-3 border-0 shadow-sm text-center">
                        <h6 class="text-muted mb-1"><i class="fa-solid fa-graduation-cap me-1 text-info"></i> Records
                            Ready</h6>
                        <h2 class="fw-bold text-info mb-0"><?php echo $stats['verified_students']; ?></h2>
                    </div>
                </div>
            </div>

            <!-- Report Details Card -->
            <div class="card table-card ms-4 me-4 p-4">
                <h4 class="mb-3"><i class="fa-solid fa-chart-pie me-2 text-primary"></i>System Readiness & Data
                    Integrity</h4>
                <p class="text-muted">Below is the current system status regarding registered student records and
                    placement eligibility metrics.</p>
                <ul class="list-group list-group-flush mt-2">
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        <span><i class="fa-solid fa-check text-success me-2"></i>Verified Records Ready for
                            Placement</span>
                        <span class="badge bg-success rounded-pill"><?php echo $stats['verified_students']; ?></span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        <span><i class="fa-solid fa-spinner text-warning me-2"></i>Records Requiring Verification</span>
                        <span
                            class="badge bg-warning text-dark rounded-pill"><?php echo $stats['pending_students']; ?></span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        <span><i class="fa-solid fa-xmark text-danger me-2"></i>Rejected Records</span>
                        <span class="badge bg-danger rounded-pill"><?php echo $stats['rejected_students']; ?></span>
                    </li>
                </ul>
            </div>

            <section class="complete-report card table-card ms-4 me-4 mt-4 p-4 d-none" id="completeStudentReport">
                <div class="d-flex justify-content-between align-items-center mb-3 report-heading">
                    <div>
                        <h4 class="mb-1"><i class="fa-solid fa-users-viewfinder me-2 text-primary"></i>Complete Student Report</h4>
                        <p class="text-muted mb-0">All registered student profiles and academic scores.</p>
                    </div>
                    <span class="badge bg-primary"><?php echo count($students); ?> students</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Student ID</th><th>Full Name</th><th>Email</th><th>Gender</th><th>College</th><th>Department</th>
                                <th>Academic Year</th><th>Phone</th><th>Student Type</th><th>Disability</th><th>Minority</th><th>SGPA</th><th>CGPA</th><th>ESSLCE</th>
                                <th>Remedial</th><th>COC</th><th>Total Score</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($students as $student): ?>
                                <tr>
                                    <?php foreach (['student_id', 'full_name', 'email', 'gender', 'college', 'department', 'academic_year', 'phone', 'student_type', 'disability', 'minority', 'sgpa', 'cgpa', 'esslce_score', 'remedial_score', 'coc_score', 'total_score'] as $column): ?>
                                        <td><?php echo htmlspecialchars((string) ($student[$column] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($students)): ?>
                                <tr><td colspan="17" class="text-center text-muted py-4">No student records found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
        <?php include __DIR__ . '/includes/footer.php'; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/dashboard.js"></script>
    <script>
        function showStudentReport() {
            const report = document.getElementById('completeStudentReport');
            report.classList.remove('d-none');
            report.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        function printStudentReport() {
            const report = document.getElementById('completeStudentReport');
            report.classList.remove('d-none');
            window.print();
            window.setTimeout(() => report.classList.add('d-none'), 500);
        }
    </script>
</body>

</html>