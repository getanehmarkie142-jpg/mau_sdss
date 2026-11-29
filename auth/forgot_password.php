<?php
require_once __DIR__ . '/../auth/session.php';
ensureSessionStarted();
$forgotPasswordPhone = '+251 91 234 5678';
$forgotPasswordText = [
    'forgot_document_title' => 'Forgot Password - Mekdela Amba University SDSS',
    'forgot_brand' => 'Mekdela Amba University SDSS',
    'forgot_title' => 'Forgot Password?',
    'forgot_subtitle' => 'Enter your registered username, email address, or phone number. We will send a 6-digit verification code to your registered Gmail inbox.',
    'forgot_identifier_label' => 'Username, Email, or Phone Number',
    'forgot_identifier_placeholder' => 'Enter your username, email, or phone number',
    'forgot_send_code' => 'Send Verification Code',
    'forgot_help_prompt' => "Don't have an account?",
    'forgot_contact_prefix' => 'Contact your administrator:',
    'forgot_contact_phone' => '+251 91 234 5678',
];
try {
    $settingsStmt = getPDO()->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'forgot_%'");
    foreach ($settingsStmt->fetchAll(PDO::FETCH_ASSOC) as $setting) {
        $key = (string) ($setting['setting_key'] ?? '');
        if (array_key_exists($key, $forgotPasswordText) && trim((string) ($setting['setting_value'] ?? '')) !== '') {
            $forgotPasswordText[$key] = trim((string) $setting['setting_value']);
        }
    }
} catch (Throwable $exception) {
}
$forgotPasswordPhone = $forgotPasswordText['forgot_contact_phone'];
$forgotPasswordPhoneHref = 'tel:' . preg_replace('/[^0-9+]/', '', $forgotPasswordPhone);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= htmlspecialchars($forgotPasswordText['forgot_document_title'], ENT_QUOTES, 'UTF-8'); ?></title>
    <link rel="stylesheet" href="../assets/css/login.css?v=7" />
    <link rel="stylesheet" href="../assets/css/forgot-password.css?v=2" />
    <script>
        const xamppHosts = ['localhost', '127.0.0.1', '::1'];
        const isXamppHost = xamppHosts.includes(location.hostname);
        const isXamppPath = location.pathname.startsWith('/mau_sdss/');
        if (location.protocol === 'file:' || !isXamppHost || !isXamppPath) {
            window.location.replace('http://localhost/mau_sdss/auth/forgot_password.php');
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
                    <h1><?= htmlspecialchars($forgotPasswordText['forgot_brand'], ENT_QUOTES, 'UTF-8'); ?></h1>
                </div>
            </div>

            <div id="alertBox" class="alert" style="display: none;"></div>

            <div id="forgotPasswordPanel">
                <h2><?= htmlspecialchars($forgotPasswordText['forgot_title'], ENT_QUOTES, 'UTF-8'); ?></h2>
                <p class="form-subtitle">
                    <?= htmlspecialchars($forgotPasswordText['forgot_subtitle'], ENT_QUOTES, 'UTF-8'); ?>
                </p>

                <form id="forgotPasswordForm">
                    <input type="hidden" name="csrf_token" id="csrf_token"
                        value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>" />
                    <div class="form-group">
                        <label
                            for="identifier"><?= htmlspecialchars($forgotPasswordText['forgot_identifier_label'], ENT_QUOTES, 'UTF-8'); ?></label>
                        <input id="identifier" name="identifier" type="text"
                            placeholder="<?= htmlspecialchars($forgotPasswordText['forgot_identifier_placeholder'], ENT_QUOTES, 'UTF-8'); ?>"
                            autocomplete="username" required />
                    </div>

                    <button id="sendResetBtn" type="submit"
                        class="primary-btn"><?= htmlspecialchars($forgotPasswordText['forgot_send_code'], ENT_QUOTES, 'UTF-8'); ?></button>
                </form>

                <div id="verificationSection" style="display:none; margin-top: 1.5rem;">
                    <h3>Verify Your Gmail</h3>
                    <p class="form-subtitle">Enter the 6-digit code sent to your registered Gmail inbox.</p>
                    <form id="verificationCodeForm">
                        <input type="hidden" name="csrf_token" id="verification_csrf_token"
                            value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>" />
                        <div class="form-group">
                            <label for="verificationCode">Verification Code</label>
                            <input id="verificationCode" name="verificationCode" type="text" inputmode="numeric"
                                maxlength="6" pattern="[0-9]{6}" placeholder="Enter 6-digit code"
                                autocomplete="one-time-code" required />
                        </div>
                        <button id="verifyCodeBtn" type="submit" class="primary-btn">Verify Code</button>
                    </form>
                    <button id="resendCodeBtn" type="button" class="secondary-btn" disabled>Resend Code</button>
                    <p id="resendCountdown" class="form-subtitle" aria-live="polite"></p>
                </div>

                <div id="passwordResetSection" style="display:none; margin-top: 1.5rem;">
                    <h3>Create New Password</h3>
                    <form id="resetPasswordForm">
                        <input type="hidden" name="csrf_token" id="reset_csrf_token"
                            value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>" />
                        <div class="form-group">
                            <label for="newPassword">New Password</label>
                            <input id="newPassword" name="newPassword" type="password" placeholder="Enter new password"
                                autocomplete="new-password" required />
                        </div>
                        <div class="form-group">
                            <label for="confirmPassword">Confirm New Password</label>
                            <input id="confirmPassword" name="confirmPassword" type="password"
                                placeholder="Confirm new password" autocomplete="new-password" required />
                        </div>
                        <button id="submitResetBtn" type="submit" class="primary-btn">Update Password</button>
                    </form>
                </div>

                <div class="help-text">
                    <p><?= htmlspecialchars($forgotPasswordText['forgot_help_prompt'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <a href="<?= htmlspecialchars($forgotPasswordPhoneHref, ENT_QUOTES, 'UTF-8'); ?>"
                        class="admin-contact-btn" aria-label="Call administrator hotline">
                        <?= htmlspecialchars($forgotPasswordText['forgot_contact_prefix'], ENT_QUOTES, 'UTF-8'); ?>
                        <?= htmlspecialchars($forgotPasswordPhone, ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                </div>
            </div>

            <div id="successPanel" style="display: none;">
                <div class="success-icon">✓</div>
                <h2>Password Updated Successfully</h2>
                <p>Your password has been changed successfully.</p>
                <p>You can now log in using your new password.</p>
                <p class="security-note"><strong>Security Tip:</strong> If you did not request this, you can safely
                    ignore the email. Your password will remain unchanged.</p>

                <button id="backToLoginBtn" class="primary-btn" style="margin-top: 20px;">Back to Login</button>
            </div>
        </section>
    </div>

    <script src="../assets/js/forgot-password.js?v=3"></script>
</body>

</html>