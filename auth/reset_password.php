<?php
require_once __DIR__ . '/../auth/session.php';
ensureSessionStarted();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Reset Password - Mekdela Amba University SDSS</title>
    <link rel="stylesheet" href="../assets/css/login.css?v=5" />
    <link rel="stylesheet" href="../assets/css/reset-password.css?v=1" />
    <script>
        const xamppHosts = ['localhost', '127.0.0.1', '::1'];
        const isXamppHost = xamppHosts.includes(location.hostname);
        const isXamppPath = location.pathname.startsWith('/mau_sdss/');
        if (location.protocol === 'file:' || !isXamppHost || !isXamppPath) {
            window.location.replace('http://localhost/mau_sdss/auth/reset_password.php');
        }
    </script>
</head>

<body>
    <div class="page-shell">
        <div class="login-topbar">
            <a href="../login.html" class="back-home-link" aria-label="Back to Login">&larr; Back to Login</a>
        </div>

        <section class="auth-card">
            <div class="brand-header">
                <img src="../image/logo.png" alt="MAU Logo" />
                <div>
                    <h1>Mekdela Amba University SDSS</h1>
                </div>
            </div>

            <div id="alertBox" class="alert" style="display: none;"></div>

            <!-- Loading State -->
            <div id="loadingPanel" style="display: none; text-align: center;">
                <div class="spinner"></div>
                <p>Verifying your reset link...</p>
            </div>

            <!-- Verification Failed -->
            <div id="errorPanel" style="display: none;">
                <h2>Reset Link Invalid or Expired</h2>
                <p id="errorMessage"></p>
                <button id="backToForgotBtn" class="primary-btn" style="margin-top: 20px;">Request Another Reset
                    Link</button>
            </div>

            <!-- Reset Form -->
            <div id="resetPasswordPanel" style="display: none;">
                <h2>Reset Your Password</h2>
                <p class="form-subtitle">Create a new secure password for your account.</p>

                <form id="resetPasswordForm">
                    <input type="hidden" name="csrf_token" id="reset_csrf_token"
                        value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>" />
                    <div class="form-group">
                        <label for="newPassword">New Password</label>
                        <div class="password-wrapper">
                            <input id="newPassword" name="password" type="password"
                                placeholder="Enter your new password" autocomplete="new-password" required />
                            <button type="button" class="password-toggle" aria-label="Show password">
                                <span class="password-toggle-icon">👁️</span>
                            </button>
                        </div>
                        <div class="password-requirements" id="passwordRequirements">
                            <div class="requirement" id="req-length">
                                <span class="icon">○</span> At least 8 characters
                            </div>
                            <div class="requirement" id="req-upper">
                                <span class="icon">○</span> At least one uppercase letter (A-Z)
                            </div>
                            <div class="requirement" id="req-lower">
                                <span class="icon">○</span> At least one lowercase letter (a-z)
                            </div>
                            <div class="requirement" id="req-number">
                                <span class="icon">○</span> At least one number (0-9)
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="confirmPassword">Confirm Password</label>
                        <div class="password-wrapper">
                            <input id="confirmPassword" name="confirm_password" type="password"
                                placeholder="Confirm your new password" autocomplete="new-password" required />
                            <button type="button" class="password-toggle" aria-label="Show password">
                                <span class="password-toggle-icon">👁️</span>
                            </button>
                        </div>
                    </div>

                    <div id="passwordMatchStatus" class="password-match-status" style="display: none;"></div>

                    <button id="submitResetBtn" type="submit" class="primary-btn" disabled>Reset Password</button>
                </form>

                <div class="help-text">
                    <p><strong>Security:</strong> Your password is never stored or transmitted in plain text. Use a
                        strong, unique password.</p>
                </div>
            </div>

            <!-- Success Panel -->
            <div id="successPanel" style="display: none;">
                <div class="success-icon">✓</div>
                <h2>Password Reset Successfully</h2>
                <p>Your password has been changed successfully.</p>
                <p><strong>For your security:</strong> You will be automatically redirected to the login page in a
                    moment. Please log in again with your new password.</p>
                <p class="security-note"
                    style="margin-top: 1.5rem; padding: 1rem; background: #f0f7ff; border-left: 3px solid #2563eb; border-radius: 4px; font-size: 0.85rem; color: #0f172a;">
                    <strong>Why?</strong> When you reset your password, all active sessions are automatically cleared
                    for security reasons. This ensures that only you can access your account with the new password.
                </p>

                <button id="loginNowBtn" class="primary-btn" style="margin-top: 20px;">Go to Login Now</button>
            </div>
        </section>
    </div>

    <script src="../assets/js/reset-password.js?v=1"></script>
</body>

</html>