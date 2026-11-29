<?php

declare(strict_types=1);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/security.php';

ensureRole('college_dean');

$pdo = getPDO();
$deanId = (int) ($_SESSION['user_id'] ?? 0);

$dean = $pdo->prepare('SELECT full_name, username, email, role, password FROM users WHERE id = :id AND role = :role LIMIT 1');
$dean->execute([':id' => $deanId, ':role' => 'college_dean']);
$currentAccount = $dean->fetch(PDO::FETCH_ASSOC) ?: [];

$errorMessage = trim((string) ($_SESSION['account_change_error'] ?? ''));
unset($_SESSION['account_change_error']);

$formValues = $_SESSION['account_change_form'] ?? [
    'full_name' => (string) ($currentAccount['full_name'] ?? ''),
    'username' => (string) ($currentAccount['username'] ?? ''),
    'email' => (string) ($currentAccount['email'] ?? ''),
];
unset($_SESSION['account_change_form']);

$photo = trim((string) ($_SESSION['profile_photo'] ?? ''));
$photoFile = $photo !== '' ? __DIR__ . '/../' . ltrim($photo, '/\\') : '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Change Account | MAU SDSS</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/account.css">
    <link rel="stylesheet" href="assets/fontawesome/css/all.min.css" crossorigin="anonymous"
        referrerpolicy="no-referrer">
</head>

<body class="college-dean-page">
    <div class="layout">
        <aside class="sidebar">
            <div class="brand">
                <?php if ($photo !== '' && is_file($photoFile)): ?>
                    <img src="../<?= htmlspecialchars($photo, ENT_QUOTES, 'UTF-8') ?>?v=<?= (int) (@filemtime($photoFile) ?: time()) ?>"
                        alt="College Dean profile photo" />
                <?php else: ?>
                    <img src="../image/logo.png" alt="MAU Logo" />
                <?php endif; ?>
                <div>
                    <h2>College Dean</h2>
                </div>
            </div>
            <nav>
                <a href="dashboard.php" class="nav-link"><i class="fa-solid fa-chart-column"></i> Dashboard</a>
                <a href="departments.php" class="nav-link"><i class="fa-solid fa-building"></i> Departments</a>
                <a href="reports.php" class="nav-link"><i class="fa-solid fa-file-invoice"></i> Reports</a>
                <a href="analytics.php" class="nav-link"><i class="fa-solid fa-chart-line"></i> Analytics</a>
                <a href="profile.php" class="nav-link active"><i class="fa-solid fa-user"></i> Profile</a>
            </nav>
        </aside>

        <main class="main-area">
            <header class="topbar">
                <div>
                    <p class="helper-text">Account Management</p>
                    <h1 class="page-title">Change Account</h1>
                </div>
                <div class="header-logout-section">
                    <a class="topbar-logout-btn" href="../logout.php" aria-label="Logout">
                        <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
                        <span>Logout</span>
                    </a>
                </div>
            </header>

            <section class="account-shell">
                <div class="account-card">
                    <div class="account-header">
                        <div>
                            <p class="eyebrow">Secure update</p>
                            <h2>Update your dean account</h2>
                        </div>
                        <a href="profile.php" class="secondary-button"><i class="fa-solid fa-arrow-left"></i> Back to
                            Profile</a>
                    </div>

                    <?php if ($errorMessage !== ''): ?>
                        <div class="alert error" role="alert"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" action="update_account.php" class="account-form" id="changeAccountForm"
                        novalidate>
                        <?php echo csrfField(); ?>
                        <div class="form-grid">
                            <div class="field-group">
                                <label for="full_name">Full Name</label>
                                <input id="full_name" name="full_name" type="text"
                                    value="<?= htmlspecialchars((string) ($formValues['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                    maxlength="150" required>
                            </div>

                            <div class="field-group">
                                <label for="username">Username</label>
                                <input id="username" name="username" type="text"
                                    value="<?= htmlspecialchars((string) ($formValues['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                    minlength="3" maxlength="50"
                                    pattern="(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9@._\-]{3,50}"
                                    title="Use 3-50 characters with at least one letter and one number. Optional special characters: @ . _ -."
                                    required>
                            </div>

                            <div class="field-group">
                                <label for="email">Email Address</label>
                                <input id="email" name="email" type="email"
                                    value="<?= htmlspecialchars((string) ($formValues['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                    maxlength="150" required>
                            </div>

                            <div class="field-group">
                                <label for="current_password">Current Password</label>
                                <div class="password-wrap">
                                    <input id="current_password" name="current_password" type="password"
                                        autocomplete="current-password"
                                        placeholder="Leave blank to keep current password">
                                    <button type="button" class="toggle-password" data-target="current_password"
                                        aria-label="Show current password"><i class="fa-solid fa-eye"></i></button>
                                </div>
                            </div>

                            <div class="field-group">
                                <label for="new_password">New Password</label>
                                <div class="password-wrap">
                                    <input id="new_password" name="new_password" type="password"
                                        autocomplete="new-password" minlength="8"
                                        placeholder="Leave blank to keep current password">
                                    <button type="button" class="toggle-password" data-target="new_password"
                                        aria-label="Show new password"><i class="fa-solid fa-eye"></i></button>
                                </div>
                            </div>

                            <div class="field-group">
                                <label for="confirm_password">Confirm New Password</label>
                                <div class="password-wrap">
                                    <input id="confirm_password" name="confirm_password" type="password"
                                        autocomplete="new-password" minlength="8"
                                        placeholder="Leave blank to keep current password">
                                    <button type="button" class="toggle-password" data-target="confirm_password"
                                        aria-label="Show confirm password"><i class="fa-solid fa-eye"></i></button>
                                </div>
                            </div>
                        </div>

                        <div class="form-help">
                            <p><strong>Note:</strong> Leave password fields empty if you do not want to change your
                                password.</p>
                        </div>

                        <div class="action-row">
                            <button type="submit" class="primary-button"><i class="fa-solid fa-floppy-disk"></i> Save
                                Changes</button>
                            <a href="profile.php" class="secondary-button"><i class="fa-solid fa-xmark"></i> Cancel</a>
                        </div>
                    </form>
                </div>
            </section>
        </main>
    </div>
    <?php require __DIR__ . '/includes/footer.php'; ?>

    <script src="../assets/js/account.js"></script>
</body>

</html>