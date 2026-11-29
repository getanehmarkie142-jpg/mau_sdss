<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
ensureRole('student');
$user = getCurrentUser();

$message = '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!validateCsrfToken($_POST['csrf_token'] ?? null)) {
    $errors[] = 'Invalid request (CSRF).';
  } else {
    $current = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if ($new !== $confirm) {
      $errors[] = 'New password and confirmation do not match.';
    }
    if (strlen($new) < 8) {
      $errors[] = 'New password must be at least 8 characters.';
    }

    if (empty($errors)) {
      try {
        $pdo = getPDO();
        $stmt = $pdo->prepare('SELECT password FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $user['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !password_verify($current, $row['password'])) {
          $errors[] = 'Current password is incorrect.';
        } else {
          $hash = password_hash($new, PASSWORD_DEFAULT);
          $upd = $pdo->prepare('UPDATE users SET password = :pw WHERE id = :id');
          $upd->execute([':pw' => $hash, ':id' => $user['id']]);
          clearUserSession();
          header('Location: /mau_sdss/login.html?success=' . urlencode('Password changed successfully. Please login again using your new password.'));
          exit;
        }
      } catch (Throwable $e) {
        error_log('Change password error: ' . $e->getMessage());
        $errors[] = 'An error occurred while changing your password.';
      }
    }
  }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Change Password - MAU SDSS</title>
  <link rel="stylesheet" href="../assets/css/dashboard.css?v=20260923-student-portal" />
  <link rel="stylesheet" href="../assets/fontawesome/css/all.min.css" crossorigin="anonymous"
    referrerpolicy="no-referrer" />
  <style>
    .student-change-password-page .password-card {
      max-width: 980px;
      border: 1px solid rgba(148, 163, 184, 0.25);
      border-radius: 22px;
      background: #ffffff;
      box-shadow: 0 14px 30px rgba(15, 23, 42, 0.08);
      padding: 28px 26px;
    }

    .student-change-password-page .password-form {
      display: grid;
      gap: 18px;
      margin-top: 10px;
    }

    .student-change-password-page .field-row {
      display: grid;
      grid-template-columns: minmax(180px, 220px) minmax(0, 1fr);
      align-items: center;
      gap: 18px;
    }

    .student-change-password-page .field-row label {
      margin: 0;
      color: #475569;
      font-size: 0.98rem;
      font-weight: 700;
    }

    .student-change-password-page .input-wrap {
      position: relative;
      width: 100%;
    }

    .student-change-password-page .modern-input {
      width: 100%;
      padding: 14px 46px 14px 16px;
      border: 1px solid #dfe7f2;
      border-radius: 12px;
      background: #f8fafc;
      color: #0f172a;
      font-size: 1rem;
      line-height: 1.4;
      transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    }

    .student-change-password-page .modern-input:focus {
      outline: none;
      border-color: rgba(37, 99, 235, 0.7);
      background: #ffffff;
      box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.10);
    }

    .student-change-password-page .password-toggle {
      position: absolute;
      top: 50%;
      right: 12px;
      transform: translateY(-50%);
      border: none;
      background: transparent;
      color: #64748b;
      width: 30px;
      height: 30px;
      border-radius: 50%;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 0;
      font-size: 1rem;
      transition: background 0.2s ease, color 0.2s ease;
    }

    .student-change-password-page .password-toggle:hover {
      background: rgba(37, 99, 235, 0.08);
      color: #1d4ed8;
    }

    .student-change-password-page .form-actions {
      display: flex;
      justify-content: flex-start;
      padding-top: 8px;
    }

    .student-change-password-page .primary-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-width: 190px;
      padding: 14px 22px;
      border: none;
      border-radius: 12px;
      background: linear-gradient(135deg, #1d4ed8 0%, #2563eb 100%);
      color: #ffffff;
      font-size: 1rem;
      font-weight: 700;
      cursor: pointer;
      box-shadow: 0 14px 24px rgba(37, 99, 235, 0.22);
      transition: transform 0.2s ease, box-shadow 0.2s ease, filter 0.2s ease;
    }

    .student-change-password-page .primary-btn:hover {
      transform: translateY(-1px);
      box-shadow: 0 18px 30px rgba(37, 99, 235, 0.28);
      filter: brightness(1.02);
    }

    .student-change-password-page .alert {
      margin: 0 0 18px;
      padding: 14px 16px;
      border-radius: 12px;
      font-weight: 600;
      line-height: 1.5;
    }

    .student-change-password-page .alert.success {
      background: #ecfdf5;
      color: #166534;
      border: 1px solid #bbf7d0;
    }

    .student-change-password-page .alert.error {
      background: #fef2f2;
      color: #991b1b;
      border: 1px solid #fecaca;
    }

    @media (max-width: 760px) {
      .student-change-password-page .field-row {
        grid-template-columns: 1fr;
        gap: 10px;
      }

      .student-change-password-page .primary-btn {
        width: 100%;
      }
    }
  </style>
</head>

<body>
  <div class="layout student-change-password-page">
    <?php include __DIR__ . '/_sidebar.php'; ?>
    <main class="main-area">
      <header class="topbar">
        <div>
          <p class="helper-text">Change Password</p>
          <h1 class="page-title">Update Your Password</h1>
        </div>
      </header>

      <section class="card password-card">
        <?php if ($message): ?>
          <div class="alert success"><?php echo htmlspecialchars($message, ENT_QUOTES); ?></div><?php endif; ?>
        <?php if ($errors):
          foreach ($errors as $err): ?>
            <div class="alert error"><?php echo htmlspecialchars($err, ENT_QUOTES); ?></div><?php endforeach; endif; ?>

        <form method="post" action="" class="password-form">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(getCsrfToken(), ENT_QUOTES); ?>" />

          <div class="field-row">
            <label for="current_password">Current Password</label>
            <div class="input-wrap">
              <input id="current_password" class="modern-input" type="password" name="current_password"
                placeholder="Enter your current password" autocomplete="current-password" required />
              <button type="button" class="password-toggle" data-target="current_password"
                aria-label="Show current password">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
          </div>

          <div class="field-row">
            <label for="new_password">New Password</label>
            <div class="input-wrap">
              <input id="new_password" class="modern-input" type="password" name="new_password"
                placeholder="Enter a new password" autocomplete="new-password" required />
              <button type="button" class="password-toggle" data-target="new_password" aria-label="Show new password">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
          </div>

          <div class="field-row">
            <label for="confirm_password">Confirm New Password</label>
            <div class="input-wrap">
              <input id="confirm_password" class="modern-input" type="password" name="confirm_password"
                placeholder="Re-enter your new password" autocomplete="new-password" required />
              <button type="button" class="password-toggle" data-target="confirm_password"
                aria-label="Show confirm password">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
          </div>

          <div class="form-actions">
            <button type="submit" class="primary-btn"><i class="fa-solid fa-key"></i> Change Password</button>
          </div>
        </form>
      </section>
    </main>
  </div>

  <script>
    document.addEventListener('DOMContentLoaded', function () {
      document.querySelectorAll('.password-toggle').forEach(function (button) {
        button.addEventListener('click', function () {
          const targetId = this.getAttribute('data-target');
          const input = document.getElementById(targetId);
          const icon = this.querySelector('i');

          if (!input || !icon) return;

          const isPassword = input.type === 'password';
          input.type = isPassword ? 'text' : 'password';
          icon.classList.toggle('fa-eye', !isPassword);
          icon.classList.toggle('fa-eye-slash', isPassword);
          this.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
        });
      });
    });
  </script>
  <?php include __DIR__ . '/_footer.php'; ?>
</body>

</html>