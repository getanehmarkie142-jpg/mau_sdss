<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
ensureRole('department_head');

$user = getCurrentUser();
$pdo = getPDO();

$department = null;
$departmentStmt = $pdo->prepare(
  'SELECT d.id, d.department_name, d.capacity
     FROM department_heads dh
     INNER JOIN departments d ON d.id = dh.department_id
     WHERE dh.user_id = :user_id
     LIMIT 1'
);
$departmentStmt->execute([':user_id' => (int) $user['id']]);
$department = $departmentStmt->fetch(PDO::FETCH_ASSOC);

$capacity = (int) ($department['capacity'] ?? 0);
$pendingRequests = 0;
$reportCount = 0;

if ($department) {
  $pendingStmt = $pdo->prepare(
    'SELECT COUNT(*)
         FROM department_choices
         WHERE department_id = :department_id
           AND LOWER(COALESCE(status, "")) = "submitted"'
  );
  $pendingStmt->execute([':department_id' => (int) $department['id']]);
  $pendingRequests = (int) $pendingStmt->fetchColumn();

  $reportsStmt = $pdo->prepare(
    'SELECT COUNT(*)
         FROM placements
         WHERE department_id = :department_id'
  );
  $reportsStmt->execute([':department_id' => (int) $department['id']]);
  $reportCount = (int) $reportsStmt->fetchColumn();
}

$pageTitle = 'Department Head Dashboard';
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Department Head Dashboard - MAU SDSS</title>
  <link rel="stylesheet" href="../assets/css/dashboard.css" />
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
    referrerpolicy="no-referrer" />
</head>

<body class="department-head-page">
  <div class="layout">
    <?php require __DIR__ . '/includes/sidebar.php'; ?>

    <main class="main-area">
      <?php require __DIR__ . '/includes/header.php'; ?>

      <section class="stats-grid">
        <article class="card">
          <h3>Department Capacity</h3>
          <p>Review available seats for the current placement cycle.</p>
          <div class="card-value"><?= $department ? (int) $capacity : 'Not assigned' ?></div>
        </article>
        <article class="card">
          <h3>Student Requests</h3>
          <p>Approve or review department selection requests.</p>
          <div class="card-value"><?= $department ? ((int) $pendingRequests . ' Pending') : 'Not assigned' ?></div>
        </article>
        <article class="card">
          <h3>Placement Reports</h3>
          <p>Track assignment summaries for your department.</p>
          <div class="card-value"><?= $department ? ((int) $reportCount . ' Reports') : 'Not assigned' ?></div>
        </article>
      </section>

      <section class="section-header">
        <h2>Actions</h2>
      </section>

      <div class="quick-actions">
        <a class="action-link" href="students.php"><i class="fa-solid fa-users"></i><span>View Student
            Requests</span></a>
        <a class="action-link" href="capacity.php"><i class="fa-solid fa-sliders"></i><span>Update Department
            Capacity</span></a>
        <a class="action-link" href="reports.php"><i class="fa-solid fa-file-chart-line"></i><span>Open Placement
            Reports</span></a>
        <a class="action-link" href="profile.php"><i class="fa-solid fa-user"></i><span>View Department
            Profile</span></a>
        <a class="action-link" href="settings.php"><i class="fa-solid fa-gear"></i><span>Account Settings</span></a>
      </div>

    </main>
    <?php require __DIR__ . '/includes/footer.php'; ?>
  </div>

</body>

</html>