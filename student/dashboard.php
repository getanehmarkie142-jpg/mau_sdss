<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
ensureRole('student');
$user = getCurrentUser();

// Fetch dashboard values only for the authenticated student.
$profileStatus = 'Unknown';
$placementProgress = 'Not Started';
$assignedDepartment = null;
$assignedDepartmentCode = null;
$profilePhoto = null;
$unreadNotifications = 0;
$appealId = null;
$appealStatus = null;
$appealDecision = null;
$appealNote = null;
$appealReviewedAt = null;
$studentSidebarDataLoaded = false;

try {
  $pdo = getPDO();

  $stmt = $pdo->prepare('SELECT u.status, s.profile_photo FROM users u LEFT JOIN students s ON s.user_id = u.id WHERE u.id = :id AND u.role = :role LIMIT 1');
  $stmt->execute([':id' => (int) $user['id'], ':role' => 'student']);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if ($row && trim((string) ($row['status'] ?? '')) !== '') {
    $profileStatus = ucfirst(strtolower(trim((string) $row['status'])));
  }
  $profilePhoto = trim((string) ($row['profile_photo'] ?? '')) ?: null;

  $stmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM notifications WHERE user_id = :id AND (status = "unread" OR is_read = 0)');
  $stmt->execute([':id' => (int) $user['id']]);
  $nrow = $stmt->fetch(PDO::FETCH_ASSOC);
  $unreadNotifications = (int) ($nrow['cnt'] ?? 0);

  $appealStmt = $pdo->prepare('SELECT id, status, COALESCE(NULLIF(registrar_comment, ""), NULLIF(response, "")) AS registrar_note, reviewed_at, updated_at FROM appeals WHERE student_id = :id ORDER BY created_at DESC, id DESC LIMIT 1');
  $appealStmt->execute([':id' => (int) $user['id']]);
  $appealRecord = $appealStmt->fetch(PDO::FETCH_ASSOC);
  if ($appealRecord) {
    $appealId = (int) $appealRecord['id'];
    $appealStatus = strtolower(trim((string) ($appealRecord['status'] ?? '')));
    $appealDecision = match ($appealStatus) {
      'approved' => 'Approved',
      'rejected' => 'Rejected',
      'under_review' => 'Under Review',
      default => 'Pending Review',
    };
    $appealNote = trim((string) ($appealRecord['registrar_note'] ?? ''));
    $appealReviewedAt = $appealRecord['reviewed_at'] ?? null;
  }

  $choiceStmt = $pdo->prepare('SELECT status FROM department_choices WHERE student_id = :id ORDER BY submitted_at DESC, id DESC LIMIT 1');
  $choiceStmt->execute([':id' => (int) $user['id']]);
  $choice = $choiceStmt->fetch(PDO::FETCH_ASSOC);
  $placementStmt = $pdo->prepare(
    'SELECT p.status, p.preference_rank, d.name AS department_name, d.code AS department_code
     FROM placements p
     LEFT JOIN departments d ON d.id = p.department_id
     WHERE p.student_id = :id
     ORDER BY p.assigned_at DESC, p.created_at DESC
     LIMIT 1'
  );
  $placementStmt->execute([':id' => (int) $user['id']]);
  $placement = $placementStmt->fetch(PDO::FETCH_ASSOC);

  if ($choice && strtolower((string) ($choice['status'] ?? '')) === 'submitted') {
    if (!$placement) {
      $placementProgress = 'Submitted to Freshman Coordination';
    } else {
      $assignedDepartment = $placement['department_name'] ?? null;
      $assignedDepartmentCode = $placement['department_code'] ?? null;
      $placementProgress = match (strtolower((string) ($placement['status'] ?? ''))) {
        'pending' => 'Pending',
        'approved' => 'Eligible',
        'assigned' => 'Placed',
        'rejected' => 'Rejected',
        default => 'Processing',
      };
    }
  } else {
    if ($placement) {
      $assignedDepartment = $placement['department_name'] ?? null;
      $assignedDepartmentCode = $placement['department_code'] ?? null;
      $placementProgress = match (strtolower((string) ($placement['status'] ?? ''))) {
        'assigned' => 'Placed',
        'pending' => 'Pending',
        'approved' => 'Eligible',
        'rejected' => 'Rejected',
        default => 'Processing',
      };
    }
  }
  $studentSidebarDataLoaded = true;
} catch (Throwable $e) {
  error_log('Dashboard error: ' . $e->getMessage());
}

$statusClass = static function (string $status): string {
  return match (strtolower(trim($status))) {
    'active', 'approved', 'placed' => 'status-success',
    'inactive', 'suspended', 'rejected' => 'status-danger',
    'pending', 'under review' => 'status-warning',
    'submitted', 'submitted to freshman coordination' => 'status-info',
    default => 'status-neutral',
  };
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Student Dashboard - MAU SDSS</title>
  <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal" />
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
    referrerpolicy="no-referrer" />
  <style>
    .registrar-decision-card {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 24px;
      margin-top: 24px;
      border-left: 4px solid #2563eb;
      background: linear-gradient(135deg, #ffffff 0%, #f4f8ff 100%);
    }

    .registrar-decision-card h3 {
      margin: 0 0 8px;
      color: #14213d;
    }

    .registrar-decision-card h3 i {
      margin-right: 8px;
      color: #2563eb;
    }

    .registrar-decision-card p {
      margin: 6px 0;
      color: #64748b;
    }

    .registrar-decision-card .status-success,
    .registrar-decision-card .status-danger,
    .registrar-decision-card .status-warning {
      font-weight: 800;
    }

    .registrar-decision-card .decision-button {
      flex-shrink: 0;
    }

    .registrar-decision-card .decision-button.review {
      background: #2563eb;
    }

    .registrar-decision-card .decision-button.approved {
      background: #16a34a;
    }

    .registrar-decision-card .decision-button.rejected {
      background: #dc2626;
    }

    .decision-date {
      margin-left: 10px;
      color: #94a3b8;
      font-size: .85rem;
    }

    .registrar-note {
      max-width: 720px;
      padding: 12px 14px;
      border-radius: 8px;
      background: #eef5ff;
      color: #36516e !important;
    }

    @media (max-width: 650px) {
      .registrar-decision-card {
        align-items: stretch;
        flex-direction: column;
      }

      .registrar-decision-card .btn {
        text-align: center;
      }

      .decision-date {
        display: block;
        margin: 4px 0 0;
      }
    }
  </style>
</head>

<body class="student-dashboard">
  <div class="layout">
    <?php include __DIR__ . '/_sidebar.php'; ?>

    <main class="main-area">
      <section class="stats-grid">
        <article class="card">
          <div class="dashboard-card-heading">
            <span class="dashboard-card-icon profile-icon" aria-hidden="true"><i class="fa-solid fa-user"></i></span>
            <h3 data-i18n="dashboard_profile_status">Profile Status</h3>
          </div>
          <p>
            <span
              data-i18n="<?php echo strtolower($profileStatus) === 'active' ? 'dashboard_profile_active_text' : 'dashboard_profile_status_text'; ?>"><?php echo strtolower($profileStatus) === 'active' ? 'Your account is active and ready for department selection.' : 'Your account status is shown below.'; ?></span>
          </p>
          <div class="card-value <?php echo $statusClass($profileStatus); ?>">
            <?php echo htmlspecialchars($profileStatus, ENT_QUOTES, 'UTF-8'); ?>
          </div>
        </article>
        <article class="card">
          <div class="dashboard-card-heading">
            <span class="dashboard-card-icon placement-icon" aria-hidden="true"><i
                class="fa-solid fa-location-dot"></i></span>
            <h3 data-i18n="dashboard_placement_progress">Placement Progress</h3>
          </div>
          <p data-i18n="dashboard_placement_text">Track your placement requests and check the assigned department.</p>
          <div class="card-value <?php echo $statusClass($placementProgress); ?>">
            <?php echo htmlspecialchars($placementProgress, ENT_QUOTES, 'UTF-8'); ?>
          </div>
          <?php if (strtolower($placementProgress) === 'submitted to freshman coordination'): ?>
            <p class="dashboard-assignment" data-i18n="dashboard_submitted_text">Your department choices were submitted
              and are waiting for freshman coordination review.</p>
          <?php endif; ?>
          <?php if ($assignedDepartment && strtolower($placementProgress) === 'placed'): ?>
            <p class="dashboard-assignment">
              <strong><?= htmlspecialchars($assignedDepartment, ENT_QUOTES, 'UTF-8') ?></strong><?php if ($assignedDepartmentCode): ?>
                <span>(<?= htmlspecialchars($assignedDepartmentCode, ENT_QUOTES, 'UTF-8') ?>)</span><?php endif; ?>
            </p>
          <?php endif; ?>
        </article>
      </section>

      <section class="card registrar-decision-card">
        <?php if ($appealDecision !== null): ?>
          <div>
            <p class="helper-text">Appeal Update</p>
            <h3><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Registrar Decision</h3>
            <p>
              Status: <strong
                class="<?php echo $statusClass($appealDecision); ?>"><?php echo htmlspecialchars($appealDecision, ENT_QUOTES, 'UTF-8'); ?></strong>
            </p>
            <p class="registrar-note"><strong>Registrar Response:</strong>
              <?php if ($appealNote !== ''): ?>
                <?php echo nl2br(htmlspecialchars($appealNote, ENT_QUOTES, 'UTF-8')); ?>
              <?php else: ?>
                No Registrar response has been provided yet.
              <?php endif; ?>
            </p>
            <?php if ($appealStatus === 'approved' || $appealStatus === 'rejected'): ?>
              <p><strong>Decision Date:</strong>
                <?php if ($appealReviewedAt): ?>
                  <?php echo htmlspecialchars(date('M d, Y h:i A', strtotime($appealReviewedAt)), ENT_QUOTES, 'UTF-8'); ?>
                <?php else: ?>
                  Not available
                <?php endif; ?>
              </p>
            <?php endif; ?>
          </div>
          <?php
          $decisionButton = match ($appealStatus) {
            'under_review' => ['review', 'fa-eye', 'Review in Progress'],
            'approved' => ['approved', 'fa-circle-check', 'View Approved Decision'],
            'rejected' => ['rejected', 'fa-circle-xmark', 'View Rejected Decision'],
            default => ['review', 'fa-arrow-right', 'View Appeal'],
          };
          ?>
          <a class="btn btn-primary decision-button <?php echo $decisionButton[0]; ?>"
            href="appeal_status.php?id=<?php echo (int) $appealId; ?>">
            <i class="fa-solid <?php echo $decisionButton[1]; ?>" aria-hidden="true"></i>
            <?php echo htmlspecialchars($decisionButton[2], ENT_QUOTES, 'UTF-8'); ?>
          </a>
        <?php else: ?>
          <div>
            <p class="helper-text">Appeal Update</p>
            <h3><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Registrar Decision</h3>
            <p>No Appeal Submitted</p>
          </div>
        <?php endif; ?>
      </section>

      <section class="quick-actions" aria-label="Student actions">
        <a class="action-link" href="placement_result.php">
          <i class="fa-solid fa-chart-line" aria-hidden="true"></i>
          <span>
            <strong>Placement Result</strong><br />
            View your assigned department and academic score details.
          </span>
        </a>
        <a class="action-link appeal-action" href="appeal.php">
          <i class="fa-solid fa-file-signature" aria-hidden="true"></i>
          <span>
            <strong>Submit Appeal to Registrar</strong><br />
            Appeal your placement decision to the Registrar.
          </span>
        </a>
        <?php if (in_array($appealStatus, ['under_review', 'approved', 'rejected'], true)): ?>
          <a class="action-link" href="appeal_status.php">
            <i class="fa-solid fa-clipboard-check" aria-hidden="true"></i>
            <span>
              <strong>Registrar Decision Appeal</strong><br />
              View the Registrar's decision and note about your appeal.
            </span>
          </a>
        <?php endif; ?>
      </section>
    </main>
  </div>
  <?php include __DIR__ . '/_footer.php'; ?>
  <script src="../assets/js/dashboard.js"></script>
</body>

</html>