<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/db.php';

ensureRole('student');
$user = getCurrentUser();
$sessionStudentId = trim((string) ($_SESSION['student_id'] ?? ''));
$notificationId = (int) ($_GET['notification_id'] ?? 0);
$result = null;
$error = '';

function e(mixed $value): string
{
  return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

try {
  $pdo = getPDO();

  if ($notificationId > 0) {
    $notificationStmt = $pdo->prepare('SELECT id, user_id, status FROM notifications WHERE id = :id AND user_id = :user_id LIMIT 1');
    $notificationStmt->execute([':id' => $notificationId, ':user_id' => (int) $user['id']]);
    $notification = $notificationStmt->fetch(PDO::FETCH_ASSOC);
    if ($notification) {
      $markStmt = $pdo->prepare('UPDATE notifications SET status = "read", is_read = 1 WHERE id = :id AND user_id = :user_id');
      $markStmt->execute([':id' => $notificationId, ':user_id' => (int) $user['id']]);
    } else {
      $error = 'This notification does not belong to your account.';
    }
  }

  $stmt = $pdo->prepare(
    'SELECT
            p.status AS placement_status,
            p.workflow_status,
            p.assigned_at,
            p.preference_rank,
            d.name AS department_name,
            d.code AS department_code,
            c.college_name,
            s.student_id,
            s.profile_photo,
            s.student_type,
            rr.allocation_status AS run_allocation_status,
            rr.academic_stream AS allocation_stream,
            rr.merit_score AS allocation_merit_score,
            rr.female_points,
            rr.disability_points,
            rr.minority_points,
            rr.total_affirmative_action,
            rr.final_merit AS allocation_final_merit,
            rr.preference_rank AS run_preference_rank,
            rr.department_name AS run_department_name,
            rr.college_name AS run_college_name,
            rr.unassigned_reason,
            rr.allocated_at,
            rr.placement_run_id,
            ar.entrance_type,
            ar.first_semester_sgpa,
            ar.other_first_year_gpa,
            ar.esslce_result,
            ar.remedial_result,
            ar.coc_result,
            ar.merit_score,
            ar.calculation_status,
            s.sgpa AS uploaded_sgpa,
            s.cgpa AS uploaded_cgpa,
            s.esslce_score AS uploaded_esslce,
            s.remedial_score AS uploaded_remedial,
            s.coc_score AS uploaded_coc
         FROM students s
         LEFT JOIN placements p ON p.student_id = s.user_id
         LEFT JOIN departments d ON d.id = p.department_id
         LEFT JOIN colleges c ON c.college_id = d.college_id
         LEFT JOIN placement_run_results rr
           ON rr.student_id = s.user_id
          AND rr.id = (SELECT MAX(latest.id) FROM placement_run_results latest WHERE latest.student_id = s.user_id)
         LEFT JOIN student_academic_results ar ON ar.student_id = s.user_id
         WHERE s.user_id = :user_id
         ORDER BY p.assigned_at DESC, p.created_at DESC
         LIMIT 1'
  );
  $stmt->execute([
    ':user_id' => (int) $user['id'],
  ]);
  $result = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $exception) {
  error_log('Student placement result error: ' . $exception->getMessage());
  $error = 'Unable to load your placement result right now.';
}

$isPublished = $result
  && strtolower((string) ($result['placement_status'] ?? '')) === 'assigned'
  && strtolower((string) ($result['workflow_status'] ?? 'published')) === 'published';
$hasAllocationOutcome = $result && !empty($result['run_allocation_status']);
$hasAcademicResult = $result && strtolower((string) ($result['calculation_status'] ?? '')) === 'calculated';
$isFirstSemester = ($result['student_type'] ?? '') === 'first_semester';
$gpaLabel = $isFirstSemester ? 'SGPA' : 'CGPA';
$gpaValue = $isFirstSemester
  ? (($result['first_semester_sgpa'] ?? '') !== '' ? $result['first_semester_sgpa'] : ($result['uploaded_sgpa'] ?? null))
  : (($result['other_first_year_gpa'] ?? '') !== '' ? $result['other_first_year_gpa'] : ($result['uploaded_cgpa'] ?? null));
$entranceType = strtolower((string) ($result['entrance_type'] ?? 'esslce'));
$entranceLabel = $entranceType === 'remedial' ? 'Remedial' : 'Regular';
$entranceValue = $entranceLabel === 'Regular'
  ? (($result['esslce_result'] ?? '') !== '' ? $result['esslce_result'] : ($result['uploaded_esslce'] ?? null))
  : (($result['remedial_result'] ?? '') !== '' ? $result['remedial_result'] : ($result['uploaded_remedial'] ?? null));
$cocValue = ($result['coc_result'] ?? '') !== '' ? $result['coc_result'] : ($result['uploaded_coc'] ?? null);
$hasAcademicResult = $hasAcademicResult || $gpaValue !== null || $entranceValue !== null || $cocValue !== null;
$totalScore = ($result['allocation_merit_score'] ?? '') !== ''
  ? (float) $result['allocation_merit_score']
  : (($result['merit_score'] ?? '') !== '' ? (float) $result['merit_score'] : null);
if ($totalScore === null && $gpaValue !== null && $entranceValue !== null && $cocValue !== null) {
  $totalScore = round(((float) $gpaValue * 12.5) + ((float) $entranceValue * 0.20) + (float) $cocValue, 2);
}

$weightedCgpa = $gpaValue !== null ? round(((float) $gpaValue / 4.0) * 50.0, 2) : 0.0;
$weightedEntrance = $entranceValue !== null ? round(((float) $entranceValue / 100.0) * 20.0, 2) : 0.0;
$weightedCoc = $cocValue !== null ? round(((float) $cocValue / 30.0) * 30.0, 2) : 0.0;
$weightedTotal = round($weightedCgpa + $weightedEntrance + $weightedCoc, 2);
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Placement Result - MAU SDSS</title>
  <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal" />
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
    referrerpolicy="no-referrer" />
  <style>
    /* Modern Placement Result Styling */
    :root {
      --primary-dark: #0f172a;
      --primary-blue: #1e40af;
      --success-green: #16a34a;
      --light-bg: #f0f4f8;
      --card-bg: #ffffff;
      --text-dark: #1e293b;
      --text-muted: #64748b;
      --border-light: #e2e8f0;
      --success-light: #f0fdf4;
      --warning-light: #fef3c7;
      --danger-light: #fee2e2;
      --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
      --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
      --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
    }

    /* Main layout adjustments */
    .student-dashboard .main-area {
      background-color: var(--light-bg);
      padding: 32px 24px;
    }

    /* Page header styling */
    .topbar {
      background-color: transparent;
      padding: 0 0 24px 0;
      border-bottom: none;
      margin-bottom: 24px;
    }

    .topbar h1 {
      display: flex;
      align-items: center;
      gap: 12px;
      color: var(--primary-dark);
      font-size: 28px;
      font-weight: 700;
      margin: 8px 0 0 0;
    }

    .topbar h1::before {
      content: '';
      display: inline-flex;
      width: 32px;
      height: 32px;
      background: linear-gradient(135deg, var(--primary-blue), #3b82f6);
      border-radius: 8px;
      align-items: center;
      justify-content: center;
      color: white;
    }

    .topbar .helper-text {
      color: var(--text-muted);
      font-size: 13px;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      margin: 0;
    }

    /* Alert styling */
    .alert {
      background-color: var(--danger-light);
      border: 1px solid #fca5a5;
      color: #991b1b;
      padding: 16px 20px;
      border-radius: 12px;
      display: flex;
      align-items: center;
      gap: 12px;
      margin-bottom: 24px;
      font-size: 14px;
    }

    .alert::before {
      content: '⚠️';
      flex-shrink: 0;
    }

    /* Card base styling */
    .card {
      background-color: var(--card-bg);
      border-radius: 16px;
      padding: 32px;
      margin-bottom: 24px;
      border: 1px solid var(--border-light);
      box-shadow: var(--shadow-sm);
      transition: all 0.3s ease;
    }

    .card:hover {
      box-shadow: var(--shadow-md);
    }

    /* Empty state card */
    .card h2 {
      color: var(--primary-dark);
      font-size: 20px;
      font-weight: 600;
      margin: 0 0 12px 0;
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .card p {
      color: var(--text-muted);
      font-size: 14px;
      line-height: 1.6;
      margin: 0 0 16px 0;
    }

    .status-warning {
      display: inline-block;
      background-color: var(--warning-light);
      color: #92400e;
      padding: 8px 16px;
      border-radius: 8px;
      font-size: 13px;
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: 0.5px;
    }

    /* Student info and placement card */
    .placement-result-card {
      display: grid;
      grid-template-columns: 1.5fr 180px;
      align-items: center;
      gap: 28px;
      position: relative;
      padding: 28px 30px;
      background: linear-gradient(135deg, #ffffff 0%, #f8fbff 100%);
      border: 1px solid rgba(148, 163, 184, 0.18);
      box-shadow: 0 18px 35px rgba(37, 99, 235, 0.08);
    }

    .placement-result-content {
      flex: 1;
    }

    .placement-result-content .helper-text {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      color: #2563eb;
      font-size: 12px;
      text-transform: uppercase;
      letter-spacing: 0.08em;
      margin-bottom: 8px;
      font-weight: 700;
      background: rgba(37, 99, 235, 0.08);
      padding: 6px 10px;
      border-radius: 999px;
    }

    .placement-result-content .helper-text::before {
      content: '👤';
      font-size: 14px;
    }

    .placement-result-content>h2 {
      color: var(--primary-dark);
      font-size: 24px;
      font-weight: 700;
      margin: 0 0 14px 0;
      font-family: 'Monaco', 'Courier New', monospace;
      letter-spacing: 1px;
    }

    .status-pill {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      min-height: 38px;
      padding: 8px 14px;
      border-radius: 999px;
      background: linear-gradient(135deg, rgba(22, 163, 74, 0.12), rgba(34, 197, 94, 0.08));
      color: #15803d;
      font-size: 12px;
      font-weight: 800;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      border: 1px solid rgba(22, 163, 74, 0.18);
    }

    .status-pill.pending {
      background: linear-gradient(135deg, rgba(251, 191, 36, 0.14), rgba(245, 158, 11, 0.08));
      color: #a16207;
      border-color: rgba(245, 158, 11, 0.2);
    }

    .status-pill.unassigned {
      background: linear-gradient(135deg, rgba(239, 68, 68, 0.12), rgba(248, 113, 113, 0.08));
      color: #b91c1c;
      border-color: rgba(239, 68, 68, 0.18);
    }

    .section-header {
      margin-top: 26px;
      padding-top: 22px;
      border-top: 2px solid rgba(148, 163, 184, 0.18);
      margin-bottom: 16px;
    }

    .section-header h2 {
      color: var(--primary-dark);
      font-size: 18px;
      font-weight: 700;
      margin: 0;
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .section-header h2::before {
      content: '🏢';
      font-size: 20px;
    }

    .placement-result-content>h3 {
      color: var(--primary-dark);
      font-size: 32px;
      font-weight: 800;
      margin: 16px 0 8px 0;
      letter-spacing: -0.05em;
    }

    .placement-result-content>p {
      color: var(--text-muted);
      font-size: 14px;
      margin: 8px 0 0 0;
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }

    .placement-result-content>p::before {
      content: '📋';
      font-size: 16px;
    }

    .preference-badge {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-height: 30px;
      background: linear-gradient(135deg, #1d4ed8, #3b82f6);
      color: white;
      padding: 6px 12px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      margin-left: 8px;
      box-shadow: 0 10px 20px rgba(59, 130, 246, 0.25);
    }

    .placement-result-photo {
      width: 168px;
      height: 168px;
      border-radius: 22px;
      object-fit: cover;
      border: 3px solid rgba(255, 255, 255, 0.8);
      box-shadow: 0 18px 30px rgba(15, 23, 42, 0.18);
      flex-shrink: 0;
      background: linear-gradient(135deg, #eff6ff, #f8fafc);
    }

    .placement-result-photo-placeholder {
      width: 168px;
      height: 168px;
      border-radius: 22px;
      background: linear-gradient(135deg, #eff6ff, #dbeafe);
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 52px;
      color: #2563eb;
      border: 3px solid rgba(255, 255, 255, 0.8);
      box-shadow: 0 18px 30px rgba(15, 23, 42, 0.12);
      flex-shrink: 0;
    }

    .score-breakdown-panel {
      margin-top: 32px;
    }

    .merit-summary-panel {
      background: linear-gradient(135deg, #f8fbff 0%, #ffffff 55%, #f3f6ff 100%);
      border: 1px solid rgba(148, 163, 184, 0.18);
      box-shadow: 0 22px 40px rgba(15, 23, 42, 0.06);
      border-radius: 24px;
      overflow: hidden;
      position: relative;
    }

    .merit-summary-panel::before {
      content: '';
      position: absolute;
      inset: 0 auto auto 0;
      width: 100%;
      height: 6px;
      background: linear-gradient(90deg, #0f172a, #2563eb, #14b8a6);
    }

    .merit-summary-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      padding-bottom: 20px;
      border-bottom: 1px solid rgba(148, 163, 184, 0.2);
      margin-bottom: 20px;
    }

    .panel-kicker {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      background: rgba(37, 99, 235, 0.08);
      color: #1d4ed8;
      font-size: 11px;
      font-weight: 800;
      letter-spacing: 0.12em;
      text-transform: uppercase;
      padding: 7px 10px;
      border-radius: 999px;
      margin-bottom: 8px;
    }

    .merit-summary-header h2 {
      margin: 0;
      font-size: clamp(1.9rem, 2vw, 2.6rem);
      color: var(--primary-dark);
      line-height: 1.1;
    }

    .final-merit-badge {
      min-width: 180px;
      padding: 16px 18px;
      border-radius: 18px;
      background: linear-gradient(135deg, #0f172a 0%, #1e40af 100%);
      color: #fff;
      box-shadow: 0 18px 30px rgba(37, 99, 235, 0.2);
      display: flex;
      flex-direction: column;
      justify-content: center;
      align-items: flex-start;
      gap: 4px;
    }

    .final-merit-badge span {
      font-size: 11px;
      letter-spacing: 0.1em;
      text-transform: uppercase;
      opacity: 0.8;
    }

    .final-merit-badge strong {
      font-size: clamp(1.5rem, 2vw, 2.2rem);
      font-weight: 800;
    }

    .merit-summary-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 18px;
      margin-bottom: 22px;
    }

    .merit-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      background: rgba(255, 255, 255, 0.8);
      border: 1px solid rgba(148, 163, 184, 0.18);
      border-radius: 18px;
      padding: 18px 20px;
    }

    .merit-row.accent-row {
      background: linear-gradient(135deg, rgba(20, 184, 166, 0.12), rgba(59, 130, 246, 0.07));
      border-color: rgba(20, 184, 166, 0.2);
    }

    .merit-label {
      color: var(--text-muted);
      font-size: 0.96rem;
      font-weight: 700;
    }

    .merit-value {
      color: var(--primary-dark);
      font-size: clamp(1.2rem, 1.8vw, 1.8rem);
      font-weight: 800;
    }

    .merit-value.positive {
      color: #0f766e;
    }

    .merit-detail-panel {
      background: rgba(255, 255, 255, 0.7);
      border: 1px solid rgba(148, 163, 184, 0.18);
      border-radius: 18px;
      padding: 20px 22px;
    }

    .merit-detail-panel h3 {
      margin: 0 0 16px 0;
      color: var(--primary-dark);
      font-size: 1.3rem;
    }

    .merit-points-list {
      display: grid;
      gap: 10px;
    }

    .merit-point-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      background: #f8fafc;
      border: 1px solid rgba(148, 163, 184, 0.18);
      border-radius: 12px;
      padding: 12px 14px;
      color: var(--text-dark);
    }

    .merit-point-row.total {
      background: linear-gradient(135deg, rgba(37, 99, 235, 0.08), rgba(20, 184, 166, 0.08));
      border-color: rgba(37, 99, 235, 0.18);
      font-weight: 700;
    }

    .merit-point-row span {
      color: var(--text-dark);
      font-size: 0.96rem;
    }

    .merit-point-row strong {
      color: #0f172a;
      font-size: 1.02rem;
    }

    .merit-neutral-text {
      margin: 0;
      color: var(--text-muted);
      font-weight: 600;
    }

    .score-breakdown-panel::before {
      content: 'Placement Score Breakdown';
      display: block;
      color: var(--primary-dark);
      font-size: 20px;
      font-weight: 700;
      margin: -32px -32px 8px -32px;
      padding: 24px 32px 0 32px;
      border-bottom: 2px solid rgba(148, 163, 184, 0.18);
    }

    .score-breakdown-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
      gap: 20px;
      padding-top: 20px;
    }

    .score-metric {
      background: linear-gradient(135deg, #f8fafc, #ffffff);
      border: 1px solid rgba(148, 163, 184, 0.18);
      border-radius: 16px;
      padding: 24px;
      text-align: center;
      transition: all 0.3s ease;
      position: relative;
      overflow: hidden;
    }

    .score-metric::before {
      content: '';
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      height: 4px;
      background: linear-gradient(90deg, var(--primary-blue), #3b82f6);
    }

    .score-metric:hover {
      box-shadow: 0 12px 28px rgba(37, 99, 235, 0.08);
      transform: translateY(-2px);
    }

    .score-metric h3 {
      color: var(--text-muted);
      font-size: 13px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      margin: 0 0 12px 0;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
    }

    .score-metric-value {
      color: var(--primary-dark);
      font-size: 28px;
      font-weight: 800;
      margin: 12px 0;
      display: flex;
      align-items: baseline;
      justify-content: center;
      gap: 4px;
    }

    .score-metric-value::after {
      content: attr(data-max);
      font-size: 14px;
      color: var(--text-muted);
      font-weight: 400;
    }

    .score-metric p {
      color: var(--text-muted);
      font-size: 12px;
      margin: 12px 0 0 0;
      line-height: 1.5;
    }

    .score-progress {
      width: 100%;
      height: 8px;
      background-color: #e2e8f0;
      border-radius: 999px;
      overflow: hidden;
      margin: 12px 0;
    }

    .score-progress-bar {
      height: 100%;
      background: linear-gradient(90deg, var(--primary-blue), #3b82f6);
      border-radius: 999px;
      transition: width 0.4s ease;
    }

    .score-cgpa::before {
      background: linear-gradient(90deg, #3b82f6, #60a5fa);
    }

    .score-regular::before {
      background: linear-gradient(90deg, #8b5cf6, #a78bfa);
    }

    .score-coc::before {
      background: linear-gradient(90deg, #ec4899, #f472b6);
    }

    .score-total::before {
      background: linear-gradient(90deg, var(--success-green), #4ade80);
    }

    .score-total .score-metric-value {
      color: var(--success-green);
      font-size: 32px;
    }

    @media (max-width: 768px) {
      .student-dashboard .main-area {
        padding: 20px 16px;
      }

      .card {
        padding: 24px;
        margin-bottom: 20px;
      }

      .placement-result-card {
        grid-template-columns: 1fr;
        gap: 20px;
      }

      .placement-result-photo,
      .placement-result-photo-placeholder {
        width: 120px;
        height: 120px;
        margin: 0 auto;
      }

      .placement-result-content>h3 {
        font-size: 24px;
      }

      .topbar h1 {
        font-size: 22px;
      }

      .score-breakdown-grid {
        grid-template-columns: 1fr;
      }

      .score-metric h3 {
        font-size: 12px;
      }

      .score-metric-value {
        font-size: 24px;
      }
    }

    @media (max-width: 480px) {
      .student-dashboard .main-area {
        padding: 16px 12px;
      }

      .card {
        padding: 20px;
      }

      .placement-result-content>h2 {
        font-size: 20px;
      }

      .placement-result-content>h3 {
        font-size: 20px;
      }

      .topbar h1 {
        font-size: 18px;
      }

      .placement-result-photo,
      .placement-result-photo-placeholder {
        width: 100px;
        height: 100px;
      }
    }
  </style>
</head>

<body class="student-dashboard">
  <div class="layout">
    <?php include __DIR__ . '/_sidebar.php'; ?>
    <main class="main-area">
      <header class="topbar">
        <div>
          <p class="helper-text">📊 Student Portal</p>
          <h1>Placement Result</h1>
        </div>
      </header>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
      <?php elseif (!$isPublished && !$hasAcademicResult && !$hasAllocationOutcome): ?>
        <section class="card">
          <h2>⏳ Placement Result Not Published</h2>
          <p>Your department assignment will appear here after the placement process is completed and published.</p>
          <?php if ($result): ?>
            <div class="status-warning">
              <?= e(ucfirst((string) ($result['placement_status'] ?? 'Under review'))) ?>
            </div><?php endif; ?>
        </section>
      <?php else: ?>
        <!-- Student Information and Placement Card -->
        <section class="card placement-result-card">
          <div class="placement-result-content">
            <p class="helper-text">Student ID</p>
            <h2><?= e($result['student_id'] ?? '') ?></h2>
            <div
              class="status-pill <?= (($result['run_allocation_status'] ?? '') === 'unassigned') ? 'unassigned' : (($isPublished || (($result['run_allocation_status'] ?? '') === 'assigned')) ? '' : 'pending') ?>">
              <?= $hasAllocationOutcome
                ? (($result['run_allocation_status'] ?? '') === 'assigned' ? 'Placed' : 'Not Placed')
                : ($isPublished ? 'Placed' : 'Pending') ?>
            </div>
            <div class="section-header">
              <h2>
                <?= ($result['run_allocation_status'] ?? '') === 'unassigned' ? 'Allocation Status' : 'Assigned Department' ?>
              </h2>
            </div>
            <h3>
              <?= e(($result['run_department_name'] ?? '') !== '' ? $result['run_department_name'] : ($result['department_name'] ?? 'Not assigned yet')) ?>
            </h3>
            <p>
              <strong><?= e($result['department_code'] ?? (($result['run_allocation_status'] ?? '') === 'unassigned' ? 'No department assignment' : 'Placement is still being processed')) ?></strong>
              <?php $resultPreferenceRank = (int) ($result['run_preference_rank'] ?? $result['preference_rank'] ?? 0); ?>
              <?php if ($resultPreferenceRank > 0): ?>
                <?php $preferenceLabel = match ($resultPreferenceRank) {
                  1 => '1st Choice',
                  2 => '2nd Choice',
                  3 => '3rd Choice',
                  default => $resultPreferenceRank . 'th Choice',
                }; ?>
                <span class="preference-badge">Preference: <?= e($preferenceLabel) ?></span><?php endif; ?>
            </p>
            <?php if (($result['run_allocation_status'] ?? '') === 'unassigned'): ?>
              <p class="status-warning">Unassigned in the latest allocation run</p>
              <?php if (!empty($result['unassigned_reason'])): ?>
                <p><?= e($result['unassigned_reason']) ?></p>
              <?php endif; ?>
            <?php else: ?>
              <?php $resultCollege = ($result['run_college_name'] ?? '') !== '' ? $result['run_college_name'] : ($result['college_name'] ?? ''); ?>
              <?php if ($resultCollege !== ''): ?>
                <p><strong>College:</strong> <?= e($resultCollege) ?></p><?php endif; ?>
              <?php if (!empty($result['allocated_at'])): ?>
                <p><strong>Allocated:</strong> <?= e($result['allocated_at']) ?></p><?php endif; ?>
            <?php endif; ?>
          </div>
          <?php $placementPhoto = trim((string) ($result['profile_photo'] ?? '')); ?>
          <?php if ($placementPhoto && is_file(__DIR__ . '/../' . ltrim($placementPhoto, '/\\'))): ?>
            <img class="placement-result-photo"
              src="../<?= e($placementPhoto) ?>?v=<?= @filemtime(__DIR__ . '/../' . ltrim($placementPhoto, '/\\')) ?: time() ?>"
              alt="Profile photo">
          <?php else: ?>
            <div class="placement-result-photo placement-result-photo-placeholder" aria-label="No profile photo"><i
                class="fa-solid fa-user" aria-hidden="true"></i></div>
          <?php endif; ?>
        </section>

        <?php if ($hasAcademicResult): ?>
          <!-- Score Breakdown Section -->
          <section class="score-breakdown-panel card">
            <div class="score-breakdown-grid">
              <article class="score-metric score-cgpa">
                <h3><i class="fa-solid fa-graduation-cap"></i> <?= e($gpaLabel) ?></h3>
                <div class="score-metric-value"><?= $gpaValue !== null ? number_format((float) $gpaValue, 2) : 'N/A' ?>
                  <span style="font-size: 14px; color: var(--text-muted);">/ 4.00</span>
                </div>
                <div class="score-progress">
                  <div class="score-progress-bar"
                    style="width: <?= $gpaValue !== null ? min(((float) $gpaValue / 4.0) * 100, 100) : 0 ?>%"></div>
                </div>
                <p>Weighted Score: <strong><?= number_format($weightedCgpa, 2) ?> / 50%</strong></p>
              </article>

              <article class="score-metric score-regular">
                <h3><i class="fa-solid fa-file-lines"></i> <?= e($entranceLabel) ?></h3>
                <div class="score-metric-value">
                  <?= $entranceValue !== null ? number_format((float) $entranceValue, 2) : 'N/A' ?>
                  <span style="font-size: 14px; color: var(--text-muted);">/ 100</span>
                </div>
                <div class="score-progress">
                  <div class="score-progress-bar"
                    style="width: <?= $entranceValue !== null ? min(((float) $entranceValue / 100.0) * 100, 100) : 0 ?>%">
                  </div>
                </div>
                <p>Weighted Score: <strong><?= number_format($weightedEntrance, 2) ?> / 20%</strong></p>
              </article>

              <article class="score-metric score-coc">
                <h3><i class="fa-solid fa-star"></i> CoC</h3>
                <div class="score-metric-value">
                  <?= $cocValue !== null ? number_format((float) $cocValue, 2) : 'N/A' ?>
                  <span style="font-size: 14px; color: var(--text-muted);">/ 30</span>
                </div>
                <div class="score-progress">
                  <div class="score-progress-bar"
                    style="width: <?= $cocValue !== null ? min(((float) $cocValue / 30.0) * 100, 100) : 0 ?>%"></div>
                </div>
                <p>Weighted Score: <strong><?= number_format($weightedCoc, 2) ?> / 30%</strong></p>
              </article>

              <article class="score-metric score-total">
                <h3><i class="fa-solid fa-chart-line"></i> Total Score</h3>
                <div class="score-metric-value">
                  <?= $totalScore !== null ? number_format($totalScore, 2) : number_format($weightedTotal, 2) ?>
                  <span style="font-size: 14px; color: var(--text-muted);">/ 100%</span>
                </div>
                <div class="score-progress">
                  <div class="score-progress-bar"
                    style="width: <?= $totalScore !== null ? min(((float) $totalScore / 100.0) * 100, 100) : min(($weightedTotal / 100.0) * 100, 100) ?>%">
                  </div>
                </div>
                <p>Maximum Score: 100%</p>
              </article>
            </div>
          </section>
        <?php endif; ?>
        <?php if ($hasAllocationOutcome): ?>
          <?php
          $femalePoints = (float) ($result['female_points'] ?? 0);
          $disabilityPoints = (float) ($result['disability_points'] ?? 0);
          $minorityPoints = (float) ($result['minority_points'] ?? 0);
          $totalAffirmativeAction = (float) ($result['total_affirmative_action'] ?? 0);
          $baseMerit = (float) ($result['allocation_merit_score'] ?? 0);
          $finalMerit = (float) ($result['allocation_final_merit'] ?? $baseMerit);
          ?>
          <section class="card merit-summary-panel">
            <div class="merit-summary-header">
              <div>
                <span class="panel-kicker">Merit Summary</span>
                <h2>Placement Merit</h2>
              </div>
              <div class="final-merit-badge">
                <span>Final Merit</span>
                <strong><?= number_format($finalMerit, 2) ?></strong>
              </div>
            </div>

            <div class="merit-summary-grid">
              <div class="merit-row">
                <span class="merit-label">Base Merit Score</span>
                <strong class="merit-value"><?= number_format($baseMerit, 2) ?></strong>
              </div>

              <div class="merit-row accent-row">
                <span class="merit-label">Affirmative Action</span>
                <strong
                  class="merit-value positive"><?= $totalAffirmativeAction > 0 ? '+' . number_format($totalAffirmativeAction, 2) : 'Not Applied' ?></strong>
              </div>
            </div>

            <div class="merit-detail-panel">
              <h3>Affirmative Action Applied</h3>
              <?php if ($totalAffirmativeAction > 0): ?>
                <div class="merit-points-list">
                  <?php if ($femalePoints > 0): ?>
                    <div class="merit-point-row">
                      <span>Female Affirmative Action</span>
                      <strong>+<?= number_format($femalePoints, 2) ?></strong>
                    </div>
                  <?php endif; ?>
                  <?php if ($disabilityPoints > 0): ?>
                    <div class="merit-point-row">
                      <span>Disability Affirmative Action</span>
                      <strong>+<?= number_format($disabilityPoints, 2) ?></strong>
                    </div>
                  <?php endif; ?>
                  <?php if ($minorityPoints > 0): ?>
                    <div class="merit-point-row">
                      <span>Minority Affirmative Action</span>
                      <strong>+<?= number_format($minorityPoints, 2) ?></strong>
                    </div>
                  <?php endif; ?>
                  <div class="merit-point-row total">
                    <span>Total Affirmative Action</span>
                    <strong>+<?= number_format($totalAffirmativeAction, 2) ?></strong>
                  </div>
                </div>
              <?php else: ?>
                <p class="merit-neutral-text">Affirmative Action: Not Applied</p>
              <?php endif; ?>
            </div>
          </section>
        <?php endif; ?>
      <?php endif; ?>
    </main>
  </div>
  <?php include __DIR__ . '/_footer.php'; ?>
</body>

</html>