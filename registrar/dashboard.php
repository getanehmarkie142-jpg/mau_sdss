<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/security.php';
ensureRole('registrar_officer');
$user = getCurrentUser();
$uploadHistoryMessage = '';
$uploadHistoryError = '';
$metrics = [
  'total_students' => 0,
  'uploaded_records' => 0,
  'pending_verification' => 0,
  'verified_students' => 0,
];
$uploadHistory = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_upload_id'])) {
  if (!verifyCsrfToken()) {
    $uploadHistoryError = 'Invalid request token. Refresh the page and try again.';
  } else {
    $uploadId = filter_var($_POST['delete_upload_id'], FILTER_VALIDATE_INT);
    if ($uploadId === false || $uploadId < 1) {
      $uploadHistoryError = 'Select a valid upload history record.';
    } else {
      $pdo = null;
      try {
        $pdo = getPDO();
        $pdo->beginTransaction();
        $uploadStmt = $pdo->prepare('SELECT file_name, file_hash, uploaded_by FROM student_uploads WHERE id = :id FOR UPDATE');
        $uploadStmt->execute([':id' => $uploadId]);
        $upload = $uploadStmt->fetch(PDO::FETCH_ASSOC);
        if (!$upload) {
          throw new DomainException('That upload history record no longer exists.');
        }

        $resultUploadStmt = $pdo->prepare(
          'SELECT id FROM result_uploads
           WHERE file_name = :file_name AND file_hash = :file_hash AND uploaded_by = :uploaded_by
           ORDER BY id DESC LIMIT 1 FOR UPDATE'
        );
        $resultUploadStmt->execute([
          ':file_name' => $upload['file_name'],
          ':file_hash' => $upload['file_hash'],
          ':uploaded_by' => $upload['uploaded_by'],
        ]);
        $resultUploadId = $resultUploadStmt->fetchColumn();
        if ($resultUploadId !== false) {
          $pdo->prepare('DELETE FROM result_uploads WHERE id = :id')->execute([':id' => (int) $resultUploadId]);
        }

        $pdo->prepare('DELETE FROM student_uploads WHERE id = :id')->execute([':id' => $uploadId]);
        auditLog(
          $pdo,
          'STUDENT_UPLOAD_HISTORY_DELETED',
          'student_uploads',
          $uploadId,
          'Removed the upload history entry and stored file copy; student and academic records were preserved.'
        );
        $pdo->commit();
        header('Location: dashboard.php?upload_deleted=1');
        exit;
      } catch (Throwable $exception) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
          $pdo->rollBack();
        }
        error_log('Unable to delete registrar upload history: ' . $exception->getMessage());
        $uploadHistoryError = $exception instanceof DomainException
          ? $exception->getMessage()
          : 'The uploaded file could not be removed from history.';
      }
    }
  }
}

if (($_GET['upload_deleted'] ?? '') === '1') {
  $uploadHistoryMessage = 'The uploaded file was removed from history. Student and academic records were not changed.';
}

try {
  $pdo = getPDO();
  $metricsStmt = $pdo->query(
    "SELECT
       COUNT(*) AS total_students,
       SUM(account_source = 'freshman_upload') AS uploaded_records,
       SUM(eligibility_status = 'pending') AS pending_verification,
       SUM(eligibility_status = 'eligible') AS verified_students
     FROM students"
  );
  $metrics = array_merge($metrics, $metricsStmt->fetch(PDO::FETCH_ASSOC) ?: []);

  $historyStmt = $pdo->query(
    'SELECT id, file_name, uploaded_at
     FROM student_uploads
     ORDER BY uploaded_at DESC
     LIMIT 10'
  );
  $uploadHistory = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
  error_log('Registrar dashboard data error: ' . $exception->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Registrar Dashboard | MAU SDSS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
    integrity="sha384-..." crossorigin="anonymous">
  <link rel="stylesheet" href="../assets/css/dashboard.css" />
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
    referrerpolicy="no-referrer" />
  <style>
    .history-delete-button {
      display: inline-flex;
      min-height: 36px;
      align-items: center;
      justify-content: center;
      gap: 7px;
      padding: 7px 11px;
      border: 1px solid #efb4b4;
      border-radius: 7px;
      background: #fff;
      color: #a61b1b;
      font: inherit;
      font-size: .82rem;
      font-weight: 700;
      cursor: pointer;
    }

    .history-delete-button:hover {
      background: #fff2f2;
      border-color: #dc7777;
    }

    .history-delete-button:focus-visible {
      outline: 3px solid rgba(220, 38, 38, .2);
      outline-offset: 2px;
    }
  </style>
</head>

<body class="registrar-dashboard-page">
  <div class="layout">
    <?php include __DIR__ . '/_sidebar.php'; ?>
    <main class="main-area">
      <?php $pageTitle = 'Registrar Officer Dashboard';
      $pageEyebrow = 'Admission and eligibility management';
      include __DIR__ . '/includes/header.php'; ?>
      <section class="registrar-call-banner" aria-label="Registrar summary banner">
        <div class="registrar-call-copy">
          <span class="registrar-call-badge"><i class="fa-solid fa-chart-line"></i> Live overview</span>
          <h3>Admission and verification pipeline is running smoothly.</h3>
          <p>Students are being ranked by final merit, tracked for eligibility, and assigned to the next review stage as
            records are uploaded.</p>
        </div>
      </section>

      <section class="stats-grid registrar-dashboard-stats">
        <article class="card stat-card stat-card-primary">
          <div class="card-icon"><i class="fa-solid fa-user-graduate"></i></div>
          <div class="card-meta">Total Students</div>
          <div class="card-value"><?php echo number_format((int) $metrics['total_students']); ?></div>
          <div class="card-foot">Across all admissions records</div>
        </article>
        <article class="card stat-card stat-card-blue">
          <div class="card-icon"><i class="fa-solid fa-file-csv"></i></div>
          <div class="card-meta">Uploaded Records</div>
          <div class="card-value"><?php echo number_format((int) $metrics['uploaded_records']); ?></div>
          <div class="card-foot">Recent upload batches</div>
        </article>
        <article class="card stat-card stat-card-warning">
          <div class="card-icon"><i class="fa-solid fa-hourglass-half"></i></div>
          <div class="card-meta">Pending Verification</div>
          <div class="card-value"><?php echo number_format((int) $metrics['pending_verification']); ?></div>
          <div class="card-foot">Awaiting review</div>
        </article>
        <article class="card stat-card stat-card-success">
          <div class="card-icon"><i class="fa-solid fa-circle-check"></i></div>
          <div class="card-meta">Verified Students</div>
          <div class="card-value"><?php echo number_format((int) $metrics['verified_students']); ?></div>
          <div class="card-foot">Eligible and cleared</div>
        </article>
      </section>
      <section class="section-header">
        <h2>Upload History</h2>
      </section>
      <?php if ($uploadHistoryMessage !== ''): ?>
        <div class="alert alert-success" role="status"><?php echo e($uploadHistoryMessage); ?></div>
      <?php endif; ?>
      <?php if ($uploadHistoryError !== ''): ?>
        <div class="alert alert-danger" role="alert"><?php echo e($uploadHistoryError); ?></div>
      <?php endif; ?>
      <div class="card table-card modern-table-card">
        <table class="table table-borderless mb-0">
          <thead>
            <tr>
              <th>File</th>
              <th>Type</th>
              <th>Records</th>
              <th>Status</th>
              <th>Date</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$uploadHistory): ?>
              <tr>
                <td colspan="6" class="text-muted">No uploads recorded yet.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($uploadHistory as $upload): ?>
                <tr>
                  <td><?php echo e($upload['file_name']); ?></td>
                  <td><span class="table-badge">students</span></td>
                  <td><strong>Recorded</strong></td>
                  <td><span class="status-chip status-success">Completed</span></td>
                  <td><?php echo e(date('M j, Y', strtotime((string) $upload['uploaded_at']))); ?></td>
                  <td>
                    <form method="post"
                      onsubmit="return confirm('Remove this uploaded file from history? Student and academic records will remain unchanged.');">
                      <?php echo csrfField(); ?>
                      <input type="hidden" name="delete_upload_id" value="<?php echo (int) $upload['id']; ?>" />
                      <button class="history-delete-button" type="submit"
                        aria-label="Delete upload history for <?php echo e($upload['file_name']); ?>">
                        <i class="fa-solid fa-trash" aria-hidden="true"></i> Delete
                      </button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </main>
    <?php include __DIR__ . '/includes/footer.php'; ?>
  </div>
  <script src="../assets/js/dashboard.js"></script>
</body>

</html>