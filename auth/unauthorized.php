<?php
http_response_code(403);
require_once __DIR__ . '/../auth.php';
ensureSessionStarted();

$dashboardUrl = '../login.html';
if (!empty($_SESSION['role'])) {
  $normalizedRole = normalizeRole((string) $_SESSION['role']);

  if ($normalizedRole === 'student') {
    $dashboardUrl = '../student/dashboard.php';
  } elseif ($normalizedRole !== 'unknown') {
    $dashboardUrl = '../' . ltrim(getDashboardByRole($normalizedRole), '/');
  }
}

if (!empty($_SESSION['authenticated']) && !empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
  $normalizedRole = normalizeRole((string) $_SESSION['role']);

  if ($normalizedRole === 'student') {
    header('Location: ../student/dashboard.php');
    exit;
  }

  $validDashboard = getDashboardByRole($normalizedRole);
  if ($validDashboard !== 'auth/unauthorized.php') {
    header('Location: ../' . ltrim($validDashboard, '/'));
    exit;
  }
}

if (!empty($_SESSION['authenticated']) && !empty($_SESSION['user_id'])) {
  header('Location: ../login.html');
  exit;
}
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Unauthorized | MAU SDSS</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body class="bg-light d-flex align-items-center justify-content-center" style="min-height:100vh;">
  <div class="text-center p-5 bg-white rounded shadow-sm">
    <h1 class="display-4">403</h1>
    <p class="lead">You are not authorized to access this page.</p>
    <p class="text-muted">Your account is not authorized to view this page.</p>
    <div class="d-flex justify-content-center gap-2 mt-4">
      <a class="btn btn-primary" href="<?= htmlspecialchars($dashboardUrl, ENT_QUOTES) ?>">Return to Dashboard</a>
      <a class="btn btn-secondary" href="../login.html">Login Page</a>
    </div>
  </div>
</body>

</html>