<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
ensureRole('college_dean');
$user = getCurrentUser();
$pdo = getPDO();
$sidebarPhoto = trim((string) ($user['profile_photo'] ?? ''));
$sidebarPhotoFile = $sidebarPhoto !== '' ? __DIR__ . '/../' . ltrim($sidebarPhoto, '/\\') : '';

$collegeRow = $pdo->prepare('SELECT college_id, college_name FROM colleges WHERE LOWER(TRIM(COALESCE(dean_email, ""))) = LOWER(TRIM(COALESCE(:email, ""))) OR LOWER(TRIM(COALESCE(dean_name, ""))) = LOWER(TRIM(COALESCE(:full_name, ""))) LIMIT 1');
$collegeRow->execute([
  ':email' => $user['email'] ?? '',
  ':full_name' => $user['full_name'] ?? '',
]);
$college = $collegeRow->fetch(PDO::FETCH_ASSOC);
$collegeId = $college ? (int) $college['college_id'] : 0;
$collegeName = $college ? trim((string) $college['college_name']) : '';

$registrarPhone = '+251 91 234 5678';
$registrarPhoneSetting = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'contact_office_1_phone' LIMIT 1")->fetchColumn();
if (is_string($registrarPhoneSetting) && trim($registrarPhoneSetting) !== '') {
  $registrarPhone = trim($registrarPhoneSetting);
}
$registrarPhoneHref = 'tel:' . preg_replace('/[^0-9+]/', '', $registrarPhone);

$stats = [
  'departments' => 0,
  'students' => 0,
  'assigned' => 0,
  'capacity' => 0,
  'remaining' => 0,
];

if ($collegeId > 0) {
  $stats['departments'] = (int) $pdo->query('SELECT COUNT(*) FROM departments WHERE college_id = ' . (int) $collegeId)->fetchColumn();

  $studentsStmt = $pdo->prepare('SELECT COUNT(*) FROM students WHERE LOWER(TRIM(COALESCE(college, ""))) = LOWER(TRIM(:college_name))');
  $studentsStmt->execute([':college_name' => $collegeName]);
  $stats['students'] = (int) $studentsStmt->fetchColumn();

  $capacityStmt = $pdo->prepare('SELECT COALESCE(SUM(capacity), 0) FROM departments WHERE college_id = :college_id');
  $capacityStmt->execute([':college_id' => $collegeId]);
  $stats['capacity'] = (int) $capacityStmt->fetchColumn();

  $assignedStmt = $pdo->prepare('SELECT COUNT(DISTINCT p.student_id) FROM placements p INNER JOIN departments d ON d.id = p.department_id WHERE p.status = "assigned" AND d.college_id = :college_id');
  $assignedStmt->execute([':college_id' => $collegeId]);
  $stats['assigned'] = (int) $assignedStmt->fetchColumn();

  $stats['remaining'] = max(0, $stats['capacity'] - $stats['assigned']);
}

$detailType = in_array($_GET['detail'] ?? '', ['departments', 'students', 'assigned', 'capacity'], true)
  ? (string) $_GET['detail']
  : '';
$detailRows = [];
if ($collegeId > 0 && $detailType !== '') {
  if ($detailType === 'departments') {
    $detailStmt = $pdo->prepare('SELECT name AS department_name, code AS department_code, capacity, status FROM departments WHERE college_id = :college_id ORDER BY name');
    $detailStmt->execute([':college_id' => $collegeId]);
    $detailRows = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
  } elseif ($detailType === 'students') {
    $detailStmt = $pdo->prepare('SELECT s.student_id, u.full_name, u.email, s.academic_year, s.eligibility_status FROM students s INNER JOIN users u ON u.id = s.user_id WHERE LOWER(TRIM(COALESCE(s.college, ""))) = LOWER(TRIM(:college_name)) ORDER BY u.full_name');
    $detailStmt->execute([':college_name' => $collegeName]);
    $detailRows = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
  } elseif ($detailType === 'assigned') {
    $detailStmt = $pdo->prepare('SELECT s.student_id, u.full_name, d.name AS department_name, p.assigned_at FROM placements p INNER JOIN departments d ON d.id = p.department_id INNER JOIN users u ON u.id = p.student_id LEFT JOIN students s ON s.user_id = p.student_id WHERE p.status = "assigned" AND d.college_id = :college_id ORDER BY u.full_name');
    $detailStmt->execute([':college_id' => $collegeId]);
    $detailRows = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
  } else {
    $detailStmt = $pdo->prepare('SELECT name AS department_name, capacity, (SELECT COUNT(DISTINCT p.student_id) FROM placements p WHERE p.department_id = d.id AND p.status = "assigned") AS assigned_count FROM departments d WHERE d.college_id = :college_id ORDER BY name');
    $detailStmt->execute([':college_id' => $collegeId]);
    $detailRows = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
  }
}

$detailTitles = [
  'departments' => 'Department List',
  'students' => 'Student List',
  'assigned' => 'Assigned Student List',
  'capacity' => 'Remaining Capacity by Department',
];

if (($_GET['export'] ?? '') === 'excel') {
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="mau-sdss-college-dean-dashboard.csv"');
  $output = fopen('php://output', 'wb');
  fputcsv($output, ['College Dean Dashboard', $collegeName]);
  fputcsv($output, []);
  fputcsv($output, ['Metric', 'Value']);
  fputcsv($output, ['Total Departments', $stats['departments']]);
  fputcsv($output, ['Total Students', $stats['students']]);
  fputcsv($output, ['Total Assigned Students', $stats['assigned']]);
  fputcsv($output, ['Remaining Capacity', $stats['remaining']]);
  fputcsv($output, []);
  fputcsv($output, ['Department', 'Capacity', 'Assigned', 'Remaining']);
  $capacityStmt = $pdo->prepare('SELECT name AS department_name, capacity, (SELECT COUNT(DISTINCT p.student_id) FROM placements p WHERE p.department_id = d.id AND p.status = "assigned") AS assigned_count FROM departments d WHERE d.college_id = :college_id ORDER BY name');
  $capacityStmt->execute([':college_id' => $collegeId]);
  while ($row = $capacityStmt->fetch(PDO::FETCH_ASSOC)) {
    $capacity = (int) $row['capacity'];
    $assigned = (int) $row['assigned_count'];
    fputcsv($output, [$row['department_name'], $capacity, $assigned, max(0, $capacity - $assigned)]);
  }
  fclose($output);
  exit;
}

$chartAssigned = max(0, $stats['assigned']);
$chartRemaining = max(0, $stats['remaining']);
if ($chartAssigned === 0 && $chartRemaining === 0) {
  $chartAssigned = 0;
  $chartRemaining = 1;
}

function formatRelativeTime(?string $timestamp): string
{
  if ($timestamp === null || $timestamp === '') {
    return 'Recently';
  }

  try {
    $date = new DateTimeImmutable($timestamp, new DateTimeZone(date_default_timezone_get()));
    $diff = $date->diff(new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())));

    if ($diff->days === 0 && $diff->h === 0) {
      return $diff->i . ' minutes ago';
    }

    if ($diff->days === 0) {
      return $diff->h . ' hours ago';
    }
    if ($diff->days === 1) {
      return 'Yesterday';
    }

    if ($diff->days < 7) {
      return $diff->days . ' days ago';
    }

    return $date->format('M j, Y');
  } catch (Throwable $e) {
    return 'Recently';
  }
}

$recentActivity = [];
if ($collegeId > 0) {
  try {
    $activityStmt = $pdo->prepare('
      SELECT CONCAT(u.full_name, " placed in ", d.name) AS title,
             "Completed" AS status,
             p.assigned_at AS activity_time
      FROM placements p
      INNER JOIN departments d ON d.id = p.department_id
      INNER JOIN users u ON u.id = p.student_id
      WHERE p.status = "assigned" AND d.college_id = :college_id
      ORDER BY p.assigned_at DESC
      LIMIT 3
    ');
    $activityStmt->execute([':college_id' => $collegeId]);
    $recentActivity = array_merge($recentActivity, $activityStmt->fetchAll(PDO::FETCH_ASSOC));

    $departmentActivityStmt = $pdo->prepare('
      SELECT CONCAT("Reviewed department capacity for ", d.name) AS title,
             "Updated" AS status,
             d.updated_at AS activity_time
      FROM departments d
      WHERE d.college_id = :college_id
      ORDER BY d.updated_at DESC
      LIMIT 2
    ');
    $departmentActivityStmt->execute([':college_id' => $collegeId]);
    $recentActivity = array_merge($recentActivity, $departmentActivityStmt->fetchAll(PDO::FETCH_ASSOC));

    usort($recentActivity, static function ($left, $right) {
      $leftTime = (string) ($left['activity_time'] ?? '');
      $rightTime = (string) ($right['activity_time'] ?? '');
      return strcmp($rightTime, $leftTime);
    });
    $recentActivity = array_slice($recentActivity, 0, 5);
  } catch (Throwable $e) {
    error_log('Dean activity load failed: ' . $e->getMessage());
    $recentActivity = [];
  }
}

if (empty($recentActivity)) {
  $recentActivity = [
    ['title' => 'Reviewed department capacity summary', 'status' => 'Completed', 'activity_time' => date('Y-m-d H:i:s', strtotime('-5 hours'))],
    ['title' => 'Approved exceptional placement request', 'status' => 'Completed', 'activity_time' => date('Y-m-d H:i:s', strtotime('-2 hours'))],
    ['title' => 'Downloaded college summary report', 'status' => 'Completed', 'activity_time' => date('Y-m-d H:i:s', strtotime('-1 day'))],
  ];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>College Dean Dashboard | MAU SDSS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
    integrity="sha384-..." crossorigin="anonymous">
  <link rel="stylesheet" href="../assets/css/dashboard.css" />
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
    referrerpolicy="no-referrer" />
  <style>
    .college-dean-dashboard .layout {
      grid-template-columns: 248px minmax(0, 1fr);
    }

    .college-dean-dashboard.college-dean-sidebar-collapsed .layout,
    .college-dean-dashboard .college-dean-sidebar-collapsed {
      grid-template-columns: 248px minmax(0, 1fr) !important;
    }

    .college-dean-dashboard.college-dean-sidebar-collapsed .sidebar,
    .college-dean-dashboard .college-dean-sidebar-collapsed .sidebar {
      width: 268px !important;
      min-width: 268px !important;
      padding-left: 14px !important;
      padding-right: 14px !important;
    }

    .college-dean-dashboard .college-dean-sidebar-collapsed .college-dean-sidebar-toggle {
      display: none !important;
    }

    .college-dean-dashboard .college-dean-sidebar-collapsed .brand {
      justify-content: flex-start !important;
    }

    .college-dean-dashboard .college-dean-sidebar-collapsed .brand>div,
    .college-dean-dashboard .college-dean-sidebar-collapsed .college-dean-nav-label {
      display: block !important;
    }

    .college-dean-dashboard .college-dean-sidebar-collapsed .nav-link {
      justify-content: flex-start !important;
      padding-left: 14px !important;
      padding-right: 14px !important;
    }

    .college-dean-dashboard .sidebar {
      width: 248px;
      min-width: 248px;
      padding: 20px 14px 18px;
      background: linear-gradient(180deg, #0b1830 0%, #122746 52%, #0d1b32 100%);
    }

    .college-dean-dashboard .sidebar .brand {
      padding: 10px 8px 16px;
    }

    .college-dean-dashboard .sidebar nav {
      gap: 9px;
    }

    .college-dean-dashboard .nav-link {
      min-height: 48px;
      border-radius: 12px;
      letter-spacing: .01em;
    }

    .college-dean-dashboard .nav-link.active {
      background: linear-gradient(100deg, #2563eb, #1d4ed8);
      border-color: rgba(147, 197, 253, .5);
      box-shadow: 0 12px 24px rgba(29, 78, 216, .28);
    }

    .college-dean-dashboard .main-area {
      max-width: 1380px;
      padding-top: 32px;
    }

    .college-dean-dashboard .dashboard-header {
      border-radius: 18px;
      margin-bottom: 28px;
      box-shadow: 0 12px 30px rgba(15, 23, 42, .07);
    }

    .college-dean-dashboard .dashboard-export-actions {
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .college-dean-dashboard .header-identity {
      display: flex;
      align-items: center;
      gap: 10px;
      min-width: 0;
      padding-right: 14px;
      border-right: 1px solid rgba(148, 163, 184, .35);
    }

    .college-dean-dashboard .header-identity-photo {
      width: 42px;
      height: 42px;
      flex: 0 0 42px;
      border: 2px solid #dbeafe;
      border-radius: 50%;
      object-fit: cover;
      box-shadow: 0 6px 14px rgba(15, 23, 42, .12);
    }

    .college-dean-dashboard .header-identity-copy {
      min-width: 0;
    }

    .college-dean-dashboard .header-identity-name,
    .college-dean-dashboard .header-identity-role {
      display: block;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }

    .college-dean-dashboard .header-identity-name {
      max-width: 180px;
      color: #102a43;
      font-size: .9rem;
      font-weight: 800;
    }

    .college-dean-dashboard .header-identity-role {
      color: #64748b;
      font-size: .74rem;
      font-weight: 700;
      letter-spacing: .04em;
      text-transform: uppercase;
    }

    .college-dean-dashboard .topbar-logout-btn {
      min-height: 42px;
      padding: 10px 15px;
    }

    .college-dean-dashboard .layout {
      display: block;
      min-height: 100vh;
    }

    .college-dean-dashboard .sidebar {
      position: fixed;
      z-index: 1100;
      inset: 0 auto 0 0;
      width: 268px !important;
      min-width: 268px !important;
      height: 100vh;
      overflow: hidden;
    }

    .college-dean-dashboard .main-area {
      width: calc(100% - 268px);
      max-width: none;
      min-height: 100vh;
      margin-left: 268px;
      padding: 96px 28px 44px !important;
    }

    .college-dean-global-header {
      position: fixed;
      z-index: 1200;
      top: 0;
      right: 0;
      left: 268px;
      height: 72px;
      display: flex;
      align-items: center;
      justify-content: flex-end;
      padding: 10px 28px;
      color: #fff;
      background: linear-gradient(105deg, #075985 0%, #0784a5 52%, #14b8a6 100%);
      box-shadow: 0 5px 18px rgba(4, 72, 116, .2);
    }

    .college-dean-global-identity {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .college-dean-global-identity img {
      width: 42px !important;
      height: 42px !important;
      max-width: 42px !important;
      max-height: 42px !important;
      border: 2px solid rgba(255, 255, 255, .85);
      border-radius: 50%;
      object-fit: cover;
    }

    .college-dean-global-identity span {
      display: grid;
      gap: 2px;
      line-height: 1.1;
    }

    .college-dean-global-identity small {
      color: #c7f2f0;
      font-size: .68rem;
    }

    .college-dean-global-identity strong {
      font-size: .88rem;
    }

    .college-dean-global-logout {
      margin-left: 22px;
      padding: 10px 18px;
      border: 0;
      background: #ef476f;
      color: #fff;
    }

    .college-dean-dashboard .dashboard-header {
      position: relative;
      top: auto;
      margin: 0 0 24px;
    }

    .college-dean-dashboard .dashboard-export-actions .button {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 9px 12px;
      border-radius: 8px;
      background: #eaf3ff;
      color: #1d5faa;
      font-size: .82rem;
      font-weight: 800;
      text-decoration: none;
      border: 0;
      cursor: pointer;
    }

    .college-dean-dashboard .dashboard-export-actions .button:hover {
      background: #dbeafe;
      color: #174b87;
    }

    @media print {

      .college-dean-dashboard .print-hidden,
      .college-dean-dashboard aside,
      .college-dean-dashboard nav,
      .college-dean-dashboard footer {
        display: none !important;
      }

      .college-dean-dashboard .main-area {
        width: 100% !important;
        max-width: none !important;
        margin: 0 !important;
      }
    }

    @media (max-width: 720px) {
      .college-dean-dashboard .header-logout-section {
        flex-wrap: wrap;
        justify-content: flex-start;
      }

      .college-dean-dashboard .header-identity {
        width: 100%;
        padding: 0 0 10px;
        border-right: 0;
        border-bottom: 1px solid rgba(148, 163, 184, .35);
      }

      .college-dean-dashboard .header-identity-name {
        max-width: 220px;
      }
    }

    .college-dean-dashboard .stats-grid .card {
      min-height: 150px;
      border-top: 4px solid #2563eb;
      transition: transform .2s ease, box-shadow .2s ease;
    }

    .college-dean-dashboard .metric-card {
      display: block;
      color: inherit;
      text-decoration: none;
      cursor: pointer;
    }

    .college-dean-dashboard .metric-card h3 {
      display: flex;
      align-items: center;
      gap: 9px;
    }

    .college-dean-dashboard .metric-card h3 i,
    .college-dean-dashboard .nav-link i {
      display: inline-grid;
      width: 30px;
      height: 30px;
      place-items: center;
      border-radius: 8px;
      background: #eaf3ff;
      color: #2563eb;
      font-size: .9rem;
    }

    .college-dean-dashboard .metric-card-link {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      margin-top: 14px;
      color: #2563eb;
      font-size: .8rem;
      font-weight: 800;
    }

    .college-dean-dashboard .capacity-card-label {
      display: block;
      margin-top: -8px;
      color: #b45309;
      font-size: .78rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: .04em;
    }

    .college-dean-dashboard .detail-panel {
      margin: 26px 0 8px;
      overflow: hidden;
    }

    .college-dean-dashboard .detail-panel-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 10px;
    }

    .college-dean-dashboard .detail-panel-header h2 {
      margin: 0;
    }

    .college-dean-dashboard .detail-total {
      display: flex;
      align-items: baseline;
      gap: 8px;
      margin: 0 0 16px;
      padding: 12px 14px;
      border-left: 4px solid #f59e0b;
      border-radius: 8px;
      background: #fff8e7;
      color: #92400e;
      font-size: 1rem;
    }

    .college-dean-dashboard .detail-total strong {
      color: #78350f;
    }

    .college-dean-dashboard .detail-total-value {
      font-size: 1.45rem;
      font-weight: 900;
      color: #b45309;
    }

    .college-dean-dashboard .detail-close {
      color: #2563eb;
      font-size: .85rem;
      font-weight: 800;
      text-decoration: none;
    }

    .college-dean-dashboard .detail-panel table {
      width: 100%;
      border-collapse: collapse;
    }

    .college-dean-dashboard .detail-panel th,
    .college-dean-dashboard .detail-panel td {
      padding: 11px 10px;
      border-bottom: 1px solid #e5e7eb;
      text-align: left;
    }

    .college-dean-dashboard .detail-panel th {
      color: #64748b;
      font-size: .78rem;
      text-transform: uppercase;
    }

    .college-dean-dashboard .detail-empty {
      color: #64748b;
      padding: 12px 0;
    }

    .college-dean-dashboard .metric-card:hover .metric-card-link,
    .college-dean-dashboard .metric-card:focus-visible .metric-card-link {
      color: #174b87;
    }

    .college-dean-dashboard .metric-card:focus-visible {
      outline: 3px solid rgba(37, 99, 235, .3);
      outline-offset: 3px;
    }

    .college-dean-dashboard .nav-link.active i {
      background: rgba(255, 255, 255, .16);
      color: #fff;
    }

    .college-dean-dashboard .stats-grid .card:nth-child(2) {
      border-top-color: #0ea5e9;
    }

    .college-dean-dashboard .stats-grid .card:nth-child(3) {
      border-top-color: #16a34a;
    }

    .college-dean-dashboard .stats-grid .card:nth-child(4) {
      border-top-color: #f59e0b;
    }

    .college-dean-dashboard .stats-grid .card:hover {
      transform: translateY(-3px);
      box-shadow: 0 20px 38px rgba(15, 23, 42, .13);
    }

    .college-dean-dashboard .chart-card,
    .college-dean-dashboard .activity-card {
      border: 1px solid rgba(148, 163, 184, .2);
    }

    .college-dean-dashboard .chart-card {
      padding: 20px;
    }

    .college-dean-dashboard .activity-card {
      overflow: hidden;
    }

    .college-dean-dashboard .activity-card tbody tr:hover {
      background: #f8fbff;
    }

    @media (max-width: 980px) {
      .college-dean-dashboard .layout {
        grid-template-columns: 1fr;
      }

      .college-dean-dashboard .sidebar {
        width: 100%;
        min-width: 0;
        flex-direction: column;
        overflow: visible;
      }

      .college-dean-dashboard .sidebar nav {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        min-width: 0;
      }
    }

    @media (max-width: 520px) {
      .college-dean-dashboard .sidebar nav {
        grid-template-columns: 1fr;
      }
    }

    .department-list-button {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      margin-top: 16px;
      padding: 8px 12px;
      border-radius: 7px;
      background: #eaf3ff;
      color: #1d5faa;
      font-size: .85rem;
      font-weight: 700;
      text-decoration: none;
    }

    .department-list-button:hover {
      background: #dbeafe;
      color: #174b87;
    }

    .registrar-call-banner {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 24px;
      margin: 0 0 28px;
      padding: 26px 28px;
      border-radius: 24px;
      background: linear-gradient(135deg, rgba(224, 239, 255, 0.8), rgba(244, 250, 255, 0.95));
      border: 1px solid rgba(96, 165, 250, 0.18);
      box-shadow: 0 16px 32px rgba(37, 99, 235, 0.08);
    }

    .registrar-call-header-wrap {
      display: flex;
      align-items: center;
      min-width: 260px;
    }

    .registrar-call-badge {
      display: inline-flex;
      align-items: center;
      gap: 10px;
      padding: 10px 18px;
      border-radius: 999px;
      background: rgba(37, 99, 235, 0.08);
      border: 1px solid rgba(59, 130, 246, 0.18);
      color: #1d4ed8;
      font-size: 1.05rem;
      font-weight: 800;
      letter-spacing: 0.02em;
      text-transform: uppercase;
      white-space: nowrap;
    }

    .registrar-call-copy {
      flex: 1;
      min-width: 0;
    }

    .registrar-call-copy h2 {
      margin: 0 0 10px;
      color: #0f172a;
      font-size: clamp(2.2rem, 3vw, 4rem);
      line-height: 1.08;
      letter-spacing: -0.04em;
      font-weight: 900;
    }

    .registrar-call-copy p {
      margin: 0;
      color: #475569;
      font-size: 1.15rem;
      line-height: 1.7;
    }

    .registrar-call-button {
      display: inline-flex;
      align-items: center;
      gap: 18px;
      padding: 18px 22px 18px 18px;
      border-radius: 22px;
      background: linear-gradient(135deg, #1d4ed8, #2563eb 60%, #3b82f6 100%);
      color: #fff;
      text-decoration: none;
      box-shadow: 0 18px 32px rgba(37, 99, 235, 0.24);
      transition: transform 0.2s ease, box-shadow 0.2s ease;
      flex-shrink: 0;
    }

    .registrar-call-button:hover,
    .registrar-call-button:focus-visible {
      transform: translateY(-2px);
      box-shadow: 0 24px 36px rgba(37, 99, 235, 0.3);
      text-decoration: none;
    }

    .registrar-call-icon {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 68px;
      height: 68px;
      border-radius: 18px;
      background: rgba(255, 255, 255, 0.14);
      border: 1px solid rgba(255, 255, 255, 0.2);
      font-size: 1.8rem;
    }

    .registrar-call-text {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      line-height: 1.1;
    }

    .registrar-call-text small {
      display: block;
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      opacity: 0.9;
    }

    .registrar-call-text strong {
      display: block;
      margin-top: 6px;
      font-size: 1.1rem;
      letter-spacing: 0.02em;
    }

    @media (max-width: 900px) {
      .registrar-call-banner {
        flex-direction: column;
        align-items: flex-start;
      }

      .registrar-call-button {
        width: 100%;
        justify-content: center;
      }
    }

    @media (max-width: 560px) {
      .registrar-call-banner {
        padding: 20px 18px;
      }

      .registrar-call-badge {
        font-size: 0.82rem;
        padding: 8px 12px;
      }

      .registrar-call-copy h2 {
        font-size: 2.2rem;
      }

      .registrar-call-copy p {
        font-size: 1rem;
      }
    }
  </style>
</head>

<body class="college-dean-dashboard college-dean-page">
  <script src="/mau_sdss/js/dashboard-content.js"></script>
  <div class="layout">
    <aside class="sidebar">
      <div class="brand">
        <?php if ($sidebarPhoto !== '' && is_file($sidebarPhotoFile)): ?><img
            src="../<?= htmlspecialchars($sidebarPhoto, ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) (@filemtime($sidebarPhotoFile) ?: time()) ?>"
            alt="College Dean profile photo" /><?php else: ?><img src="../image/logo.png" alt="MAU Logo" /><?php endif; ?>
        <div>
          <h2>College Dean</h2>
        </div>
      </div>
      <nav>
        <a href="dashboard.php" class="nav-link active"><i class="fa-solid fa-chart-column"></i> Dashboard</a>
        <a href="profile.php" class="nav-link"><i class="fa-solid fa-user"></i> Profile</a>
        <a href="departments.php" class="nav-link"><i class="fa-solid fa-building"></i> Departments</a>
        <a href="reports.php" class="nav-link"><i class="fa-solid fa-file-invoice"></i> Reports</a>
        <a href="analytics.php" class="nav-link"><i class="fa-solid fa-chart-line"></i> Analytics</a>
      </nav>
    </aside>

    <main class="main-area">
      <header class="college-dean-global-header" data-role="college-dean">
        <div class="college-dean-global-identity">
          <?php if ($sidebarPhoto !== '' && is_file($sidebarPhotoFile)): ?><img
              src="../<?= htmlspecialchars($sidebarPhoto, ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) (@filemtime($sidebarPhotoFile) ?: time()) ?>"
              alt="College Dean profile photo" /><?php else: ?><img src="../image/logo.png"
              alt="MAU logo" /><?php endif; ?>
          <span><small>Welcome
              Back</small><strong><?= htmlspecialchars((string) ($user['full_name'] ?? 'College Dean'), ENT_QUOTES, 'UTF-8') ?></strong></span>
        </div>
        <a class="topbar-logout-btn logout-btn college-dean-global-logout" href="../logout.php" aria-label="Logout">
          <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i><span>Logout</span>
        </a>
      </header>
      <header class="topbar dashboard-header" data-role="college-dean">
        <div class="page-title-area">
          <span class="header-mark" aria-hidden="true"><i class="fa-solid fa-building-columns"></i></span>
          <div class="page-title-text">
            <p class="helper-text">College-level oversight</p>
            <h1 class="page-title">College Dean Dashboard</h1>
          </div>
        </div>
        <div class="header-logout-section header-actions">
          <div class="dashboard-export-actions print-hidden">
            <a class="button" href="?export=excel" title="Export dashboard to Excel">
              <i class="fa-solid fa-file-excel" aria-hidden="true"></i> Excel
            </a>
            <button class="button" type="button" onclick="window.print()" title="Print or save as PDF">
              <i class="fa-solid fa-print" aria-hidden="true"></i> PDF
            </button>
          </div>
        </div>
      </header>

      <section class="stats-grid">
        <a class="card metric-card" href="?detail=departments">
          <h3><i class="fa-solid fa-building" aria-hidden="true"></i> Total Departments</h3>
          <div class="card-value"><?= number_format($stats['departments']) ?></div>
          <span class="metric-card-link">View details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
        </a>
        <a class="card metric-card" href="?detail=students">
          <h3><i class="fa-solid fa-users" aria-hidden="true"></i> Total Students</h3>
          <div class="card-value"><?= number_format($stats['students']) ?></div>
          <span class="metric-card-link">View details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
        </a>
        <a class="card metric-card" href="?detail=assigned">
          <h3><i class="fa-solid fa-user-check" aria-hidden="true"></i> Total Assigned Students</h3>
          <div class="card-value"><?= number_format($stats['assigned']) ?></div>
          <span class="metric-card-link">View details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
        </a>
        <a class="card metric-card" href="?detail=capacity">
          <h3><i class="fa-solid fa-chart-pie" aria-hidden="true"></i> Remaining Capacity</h3>
          <div class="card-value"><?= number_format($stats['remaining']) ?></div>
          <span class="capacity-card-label">seats available</span>
          <span class="metric-card-link">View details <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
        </a>
      </section>

      <?php if ($detailType !== ''): ?>
        <section class="card detail-panel" id="details">
          <div class="detail-panel-header">
            <h2><?= htmlspecialchars($detailTitles[$detailType], ENT_QUOTES, 'UTF-8') ?></h2>
            <a class="detail-close" href="dashboard.php">Close</a>
          </div>
          <?php if ($detailType === 'capacity'): ?>
            <p class="detail-total"><strong>Total Remaining Capacity:</strong> <span
                class="detail-total-value"><?= number_format($stats['remaining']) ?></span> seats available</p>
          <?php endif; ?>
          <?php if (!$detailRows): ?>
            <p class="detail-empty">No records found for this section.</p>
          <?php elseif ($detailType === 'departments'): ?>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Department</th>
                    <th>Code</th>
                    <th>Capacity</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($detailRows as $row): ?>
                    <tr>
                      <td><?= htmlspecialchars((string) $row['department_name'], ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= htmlspecialchars((string) $row['department_code'], ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= (int) $row['capacity'] ?></td>
                      <td><?= htmlspecialchars(ucfirst((string) $row['status']), ENT_QUOTES, 'UTF-8') ?></td>
                    </tr><?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php elseif ($detailType === 'students'): ?>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Student ID</th>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Year</th>
                    <th>Eligibility</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($detailRows as $row): ?>
                    <tr>
                      <td><?= htmlspecialchars((string) $row['student_id'], ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= htmlspecialchars((string) $row['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= htmlspecialchars((string) $row['email'], ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= htmlspecialchars((string) ($row['academic_year'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></td>
                      <td>
                        <?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string) $row['eligibility_status'])), ENT_QUOTES, 'UTF-8') ?>
                      </td>
                    </tr><?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php elseif ($detailType === 'assigned'): ?>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Student ID</th>
                    <th>Name</th>
                    <th>Department</th>
                    <th>Assigned Date</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($detailRows as $row): ?>
                    <tr>
                      <td><?= htmlspecialchars((string) ($row['student_id'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= htmlspecialchars((string) $row['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= htmlspecialchars((string) $row['department_name'], ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= htmlspecialchars((string) ($row['assigned_at'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></td>
                    </tr><?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php else: ?>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Department</th>
                    <th>Capacity</th>
                    <th>Assigned</th>
                    <th>Remaining</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($detailRows as $row): ?>
                    <tr>
                      <td><?= htmlspecialchars((string) $row['department_name'], ENT_QUOTES, 'UTF-8') ?></td>
                      <td><?= (int) $row['capacity'] ?></td>
                      <td><?= (int) $row['assigned_count'] ?></td>
                      <td><?= max(0, (int) $row['capacity'] - (int) $row['assigned_count']) ?></td>
                    </tr><?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <section class="section-header">
        <h2>Placement Completion</h2>
      </section>
      <div class="card chart-card">
        <canvas id="deanCompletionChart" height="140"></canvas>
      </div>

      <section class="section-header" style="margin-top: 2rem;">
        <h2>Recent Activity</h2>
      </section>
      <div class="card table-card activity-card">
        <table class="table table-borderless mb-0">
          <thead>
            <tr>
              <th>Activity</th>
              <th>Status</th>
              <th>Time</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentActivity as $activity): ?>
              <?php $activityTitle = trim((string) ($activity['title'] ?? 'System activity')); ?>
              <?php $activityStatus = trim((string) ($activity['status'] ?? 'Completed')); ?>
              <?php $activityTime = trim((string) ($activity['activity_time'] ?? '')); ?>
              <tr>
                <td><?= htmlspecialchars($activityTitle, ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($activityStatus, ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars(formatRelativeTime($activityTime), ENT_QUOTES, 'UTF-8') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </main>
  </div>
  <?php require __DIR__ . '/includes/footer.php'; ?>

  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <script>
    const ctx = document.getElementById('deanCompletionChart');
    if (ctx) {
      new Chart(ctx, {
        type: 'doughnut',
        data: {
          labels: ['Assigned', 'Remaining'],
          datasets: [{
            data: [<?= (int) $chartAssigned ?>, <?= (int) $chartRemaining ?>],
            backgroundColor: ['#1d4ed8', '#93c5fd'],
          }],
        },
      });
    }
  </script>
  <script src="../assets/js/dashboard.js"></script>
</body>

</html>