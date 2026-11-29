<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
ensureRole('student');
$user = getCurrentUser();

$message = '';
$notifications = [];
$announcements = [];
try {
  $pdo = getPDO();
  // Opening the notifications page acknowledges the student's notifications.
  if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare('UPDATE notifications SET status = "read", is_read = 1 WHERE user_id = :uid AND (status = "unread" OR is_read = 0)');
    $stmt->execute([':uid' => (int) $user['id']]);
  }

  if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_read'])) {
    if (!validateCsrfToken($_POST['csrf_token'] ?? null)) {
      $message = 'Invalid request (CSRF).';
    } else {
      $nid = (int) ($_POST['notification_id'] ?? 0);
      if ($nid > 0) {
        $stmt = $pdo->prepare('UPDATE notifications SET status = "read", is_read = 1 WHERE id = :id AND user_id = :uid');
        $stmt->execute([':id' => $nid, ':uid' => (int) $user['id']]);
        if ($stmt->rowCount() > 0) {
          $message = 'Notification marked as read.';
        }
      }
    }
  }

  $stmt = $pdo->prepare('SELECT id, title, message, status, is_read, type, action_url, created_at FROM notifications WHERE user_id = :uid ORDER BY created_at DESC');
  $stmt->execute([':uid' => $user['id']]);
  $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
  error_log('Notifications error: ' . $e->getMessage());
}

try {
  $pdo = getPDO();
  $announcementStmt = $pdo->query("SELECT id, title, message, status, attachment_name, attachment_path, published_at, created_at
    FROM announcements
    WHERE status IN ('published', 'active')
      AND (deadline_date IS NULL OR TIMESTAMP(deadline_date, COALESCE(deadline_time, '23:59:59')) >= NOW())
    ORDER BY COALESCE(published_at, created_at) DESC");
  $announcements = $announcementStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
  error_log('Received announcements error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Notifications - MAU SDSS</title>
  <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal" />
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
    referrerpolicy="no-referrer" />
  <style>
    .notifications-panel,
    .announcements-panel {
      margin-top: 22px;
      padding: 30px;
      border: 1px solid #e3ebf5;
      border-radius: 16px;
      background: rgba(255, 255, 255, .94);
      box-shadow: 0 18px 40px rgba(15, 23, 42, .08);
    }

    .notifications-panel .empty-notification {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 16px;
      min-height: 130px;
      color: #64748b;
      text-align: center;
    }

    .notifications-panel table {
      width: 100%;
      border-collapse: collapse;
    }

    .notifications-panel th {
      padding: 0 14px 12px;
      color: #7890aa;
      font-size: .72rem;
      letter-spacing: .08em;
      text-transform: uppercase;
      text-align: left;
    }

    .notifications-panel td {
      padding: 18px 14px;
      border-top: 1px solid #edf2f7;
      color: #475569;
      vertical-align: top;
    }

    .notifications-panel tr:not(:first-child) {
      transition: background .2s ease;
    }

    .notifications-panel tr:not(:first-child):hover td {
      background: #f8fbff;
    }

    .notifications-panel tr.unread td:first-child {
      border-left: 4px solid #2563eb;
      padding-left: 10px;
    }

    .notifications-panel tr.unread td:first-child,
    .notifications-panel tr.unread td:nth-child(2) {
      color: #123c65;
      font-weight: 700;
    }

    .notifications-panel td:nth-child(1) {
      color: #193b60;
      font-weight: 700;
    }

    .notifications-panel td:nth-child(3) {
      color: #8aa0b7;
      font-size: .86rem;
      white-space: nowrap;
    }

    .notifications-panel td:nth-child(4) {
      color: #64748b;
      font-size: .84rem;
      font-weight: 700;
      white-space: nowrap;
    }

    .notifications-panel td:nth-child(4)::first-letter {
      color: #2563eb;
    }

    .notifications-panel .btn,
    .announcements-panel .btn {
      border-radius: 8px;
      font-weight: 700;
    }

    .notifications-panel button {
      padding: 8px 11px;
      border: 1px solid #d7e2ee;
      border-radius: 8px;
      background: #fff;
      color: #45627e;
      cursor: pointer;
      font-weight: 700;
    }

    .notifications-panel button:hover {
      border-color: #2563eb;
      color: #2563eb;
    }

    .section-heading {
      display: flex;
      align-items: center;
      gap: 12px;
      margin: 0 0 20px;
      color: #14213d;
    }

    .section-heading i {
      display: grid;
      width: 40px;
      height: 40px;
      place-items: center;
      border-radius: 12px;
      background: #eaf3ff;
      color: #2563eb;
    }

    .announcement-item {
      padding: 18px 0;
      border-bottom: 1px solid #e5edf5;
    }

    .announcement-item:last-child {
      border-bottom: 0;
      padding-bottom: 0;
    }

    .announcement-item h3 {
      margin: 0 0 8px;
      color: #123c65;
    }

    .announcement-item p {
      margin: 0 0 9px;
      color: #64748b;
      line-height: 1.6;
    }

    .announcement-copy {
      max-height: 7.2em;
      overflow: hidden;
      position: relative;
      transition: max-height .25s ease;
    }

    .announcement-copy.is-expanded {
      max-height: 1000px;
    }

    .announcement-toggle {
      display: none;
      margin: 2px 0 12px;
      padding: 0;
      border: 0;
      background: transparent;
      color: #2563eb;
      cursor: pointer;
      font: inherit;
      font-size: .9rem;
      font-weight: 700;
    }

    .announcement-toggle:hover {
      color: #123c65;
      text-decoration: underline;
    }

    .announcement-date {
      color: #94a3b8;
      font-size: .85rem;
    }

    .received-file {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      max-width: 100%;
      margin-top: 12px;
      padding: 10px 13px;
      border: 1px solid #b9d7f2;
      border-radius: 9px;
      background: #f1f8ff;
      color: #0f4c81;
      font-weight: 700;
      text-decoration: none;
      overflow-wrap: anywhere;
    }

    .received-file:hover {
      background: #e1f0ff;
      border-color: #2563eb;
    }

    @media (max-width: 760px) {

      .notifications-panel,
      .announcements-panel {
        padding: 18px;
      }

      .notifications-panel {
        overflow-x: auto;
      }

      .notifications-panel table {
        min-width: 0;
      }

      .notifications-panel table,
      .notifications-panel tbody,
      .notifications-panel tr,
      .notifications-panel td {
        display: block;
        width: 100%;
      }

      .notifications-panel tr:first-child {
        display: none;
      }

      .notifications-panel tr:not(:first-child) {
        margin-bottom: 14px;
        border: 1px solid #e3ebf5;
        border-radius: 12px;
        overflow: hidden;
      }

      .notifications-panel td {
        padding: 10px 14px;
        border-top: 0;
      }

      .notifications-panel tr.unread td:first-child {
        border-left: 0;
        border-top: 4px solid #2563eb;
        padding-left: 14px;
      }

      .notifications-panel .empty-notification {
        align-items: flex-start;
        flex-direction: column;
      }
    }
  </style>
</head>

<body>
  <div class="layout">
    <?php include __DIR__ . '/_sidebar.php'; ?>
    <main class="main-area">
      <header class="topbar">
        <div>
          <p class="helper-text">Notifications</p>
          <h1 class="page-title">Your Notifications</h1>
        </div>
      </header>

      <section class="card table-card notifications-panel">
        <?php if ($message): ?>
          <div class="alert"><?php echo htmlspecialchars($message, ENT_QUOTES); ?></div><?php endif; ?>
        <?php if (empty($notifications)): ?>
          <div class="empty-notification">
            <a class="btn btn-primary" href="placement_result.php"><i class="fa-solid fa-chart-line"></i> Notification
              View</a>
          </div>
        <?php else: ?>
          <table>
            <tr>
              <th>Title</th>
              <th>Message</th>
              <th>Date</th>
              <th>Status</th>
              <th>Action</th>
            </tr>
            <?php foreach ($notifications as $n): ?>
              <tr
                class="<?php echo ((string) ($n['status'] ?? 'read')) === 'unread' || (int) ($n['is_read'] ?? 0) === 0 ? 'unread' : 'read'; ?>">
                <td><?php echo htmlspecialchars((string) ($n['title'] ?? ''), ENT_QUOTES); ?></td>
                <td><?php echo nl2br(htmlspecialchars((string) ($n['message'] ?? ''), ENT_QUOTES)); ?></td>
                <td><?php echo htmlspecialchars((string) ($n['created_at'] ?? ''), ENT_QUOTES); ?></td>
                <td>
                  <?php echo htmlspecialchars(((string) ($n['status'] ?? 'read')) === 'unread' ? 'Unread' : 'Read', ENT_QUOTES); ?>
                </td>
                <td>
                  <?php if (((string) ($n['status'] ?? 'read')) === 'unread' || (int) ($n['is_read'] ?? 0) === 0): ?>
                    <?php if (((string) ($n['type'] ?? '')) === 'placement_result' || (string) ($n['action_url'] ?? '') !== ''): ?>
                      <a class="btn btn-primary"
                        href="<?php echo htmlspecialchars((string) ($n['action_url'] ?? '') !== '' ? (string) $n['action_url'] : 'placement_result.php?notification_id=' . (int) $n['id'], ENT_QUOTES); ?>">
                        <i class="fa-solid fa-arrow-up-right-from-square"></i> View Details</a>
                    <?php endif; ?>
                    <form method="post" style="display:inline">
                      <input type="hidden" name="csrf_token"
                        value="<?php echo htmlspecialchars(getCsrfToken(), ENT_QUOTES); ?>" />
                      <input type="hidden" name="notification_id" value="<?php echo (int) $n['id']; ?>" />
                      <button name="mark_read" type="submit">Mark Read</button>
                    </form>
                  <?php else: ?>
                    &mdash;
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>
      </section>

      <section class="card table-card announcements-panel">
        <h2 class="section-heading"><i class="fa-solid fa-bullhorn"></i> Received Announcements</h2>
        <?php if (empty($announcements)): ?>
          <p>No announcements received.</p>
          <a class="btn btn-primary" href="../announcment.html">View Announcements</a>
        <?php else: ?>
          <?php foreach ($announcements as $announcement): ?>
            <article class="announcement-item">
              <h3><?php echo htmlspecialchars((string) $announcement['title'], ENT_QUOTES); ?></h3>
              <div class="announcement-copy">
                <p><?php echo nl2br(htmlspecialchars((string) $announcement['message'], ENT_QUOTES)); ?></p>
              </div>
              <button class="announcement-toggle" type="button" aria-expanded="false">See more</button>
              <small class="announcement-date"><i class="fa-regular fa-clock"></i>
                <?php echo htmlspecialchars((string) ($announcement['published_at'] ?? $announcement['created_at']), ENT_QUOTES); ?></small>
              <?php if (!empty($announcement['attachment_path'])): ?>
                <p><a class="received-file"
                    href="../<?php echo htmlspecialchars((string) $announcement['attachment_path'], ENT_QUOTES); ?>"
                    target="_blank" rel="noopener">
                    <i class="fa-solid fa-download"></i> View attached file:
                    <?php echo htmlspecialchars((string) $announcement['attachment_name'], ENT_QUOTES); ?>
                  </a></p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    </main>
  </div>
  <script>
    document.querySelectorAll('.announcement-item').forEach((item) => {
      const copy = item.querySelector('.announcement-copy');
      const toggle = item.querySelector('.announcement-toggle');
      if (!copy || !toggle || copy.scrollHeight <= copy.clientHeight + 2) return;

      toggle.style.display = 'inline-block';
      toggle.addEventListener('click', () => {
        const expanded = copy.classList.toggle('is-expanded');
        toggle.textContent = expanded ? 'See less' : 'See more';
        toggle.setAttribute('aria-expanded', String(expanded));
      });
    });
  </script>
  <?php include __DIR__ . '/_footer.php'; ?>
</body>

</html>