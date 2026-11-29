<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
ensureRole('department_head');

$user = getCurrentUser();
$pdo = getPDO();
$sidebarPhoto = trim((string) ($user['profile_photo'] ?? ''));
$sidebarPhotoFile = $sidebarPhoto !== '' ? __DIR__ . '/../' . ltrim($sidebarPhoto, '/\\') : '';
$departmentStmt = $pdo->prepare('SELECT d.id, d.department_name AS department_name FROM department_heads dh INNER JOIN departments d ON d.id = dh.department_id WHERE dh.user_id = :user_id LIMIT 1');
$departmentStmt->execute([':user_id' => (int) $user['id']]);
$department = $departmentStmt->fetch();
$requests = [];
if ($department) {
  $requestStmt = $pdo->prepare("SELECT u.id AS student_id, u.full_name, u.username, u.email,
    dc.choice_order,
    dc.status AS selection_status, dc.submitted_at
    FROM department_choices dc
    INNER JOIN users u ON u.id = dc.student_id
    WHERE dc.department_id = :department_id
      AND LOWER(COALESCE(dc.status, '')) = 'submitted'
    ORDER BY dc.submitted_at DESC, u.full_name ASC");
  $departmentId = (int) $department['id'];
  $requestStmt->execute([
    ':department_id' => $departmentId,
  ]);
  $requests = $requestStmt->fetchAll();
}
function departmentHeadEscape(mixed $value): string
{
  return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Student Requests | MAU SDSS</title>
  <link rel="stylesheet" href="../assets/css/dashboard.css">
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
    referrerpolicy="no-referrer">
</head>

<body class="department-head-page">
  <div class="layout">
    <?php require __DIR__ . '/includes/sidebar.php'; ?>
    <main class="main-area">
      <?php $pageTitle = 'Student Requests';
      require __DIR__ . '/includes/header.php'; ?>
      <section class="card">
        <h2><?= departmentHeadEscape($department['department_name'] ?? 'Department not assigned') ?></h2>
        <p>Submitted student department selections for your assigned department.</p>
      </section>
      <section class="card table-card">
        <div class="section-header">
          <h2>Submitted Requests</h2><span><?= count($requests) ?> request(s)</span>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Student</th>
                <th>Username</th>
                <th>Email</th>
                <th>Choice Order</th>
                <th>Submitted</th>
              </tr>
            </thead>
            <tbody><?php foreach ($requests as $request): ?>
                <tr>
                  <td><?= departmentHeadEscape($request['full_name']) ?></td>
                  <td><?= departmentHeadEscape($request['username']) ?></td>
                  <td><?= departmentHeadEscape($request['email']) ?></td>
                  <td><?= (int) $request['choice_order'] ?></td>
                  <td><?= departmentHeadEscape($request['submitted_at'] ?: 'Not available') ?></td>
                </tr><?php endforeach; ?><?php if (!$requests): ?>
                <tr>
                  <td colspan="5">No submitted student requests found.</td>
                </tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
    <?php require __DIR__ . '/includes/footer.php'; ?>
  </div>
</body>

</html>