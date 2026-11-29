// assets/js/forgot-password.js
// Handle forgot password form submission and UI logic

document.addEventListener('DOMContentLoaded', () => {
    const forgotForm = document.getElementById('forgotPasswordForm');
    const verificationForm = document.getElementById('verificationCodeForm');
    const passwordForm = document.getElementById('resetPasswordForm');
    const identifierInput = document.getElementById('identifier');
    const codeInput = document.getElementById('verificationCode');
    const newPasswordInput = document.getElementById('newPassword');
    const confirmPasswordInput = document.getElementById('confirmPassword');
    const sendResetBtn = document.getElementById('sendResetBtn');
    const verifyCodeBtn = document.getElementById('verifyCodeBtn');
    const resendCodeBtn = document.getElementById('resendCodeBtn');
    const resendCountdown = document.getElementById('resendCountdown');
    const submitResetBtn = document.getElementById('submitResetBtn');
    const alertBox = document.getElementById('alertBox');
    const forgotPasswordPanel = document.getElementById('forgotPasswordPanel');
    const verificationSection = document.getElementById('verificationSection');
    const passwordResetSection = document.getElementById('passwordResetSection');
    const successPanel = document.getElementById('successPanel');
    const backToLoginBtn = document.getElementById('backToLoginBtn');
    const csrfToken = document.getElementById('csrf_token')?.value || '';
    const verificationCsrfToken = document.getElementById('verification_csrf_token')?.value || '';
    const resetCsrfToken = document.getElementById('reset_csrf_token')?.value || '';
    let resetToken = null;
    let resendTimer = null;

    function showAlert(message, isError = true) {
        if (!alertBox) return;
        alertBox.textContent = message;
        alertBox.className = 'alert ' + (isError ? 'error' : 'success');
        alertBox.style.display = 'flex';
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function hideAlert() {
        if (!alertBox) return;
        alertBox.style.display = 'none';
    }

    function showSuccessPanel() {
        if (forgotPasswordPanel) forgotPasswordPanel.style.display = 'none';
        if (successPanel) successPanel.style.display = 'block';
    }

    function showVerificationSection() {
        if (verificationSection) verificationSection.style.display = 'block';
        if (passwordResetSection) passwordResetSection.style.display = 'none';
    }

    function showPasswordSection() {
        if (verificationSection) verificationSection.style.display = 'none';
        if (passwordResetSection) passwordResetSection.style.display = 'block';
    }

    function startResendCountdown(seconds = 60) {
        if (!resendCodeBtn || !resendCountdown) return;
        window.clearInterval(resendTimer);
        let remaining = seconds;
        resendCodeBtn.disabled = true;
        resendCountdown.textContent = `You can request another code in ${remaining} seconds.`;
        resendTimer = window.setInterval(() => {
            remaining -= 1;
            if (remaining <= 0) {
                window.clearInterval(resendTimer);
                resendCodeBtn.disabled = false;
                resendCountdown.textContent = 'You can request a new verification code now.';
                return;
            }
            resendCountdown.textContent = `You can request another code in ${remaining} seconds.`;
        }, 1000);
    }

    if (backToLoginBtn) {
        backToLoginBtn.addEventListener('click', () => {
            window.location.href = '../login.html';
        });
    }

    if (forgotForm) {
        forgotForm.addEventListener('submit', async (e) => {
            e.preventDefault();

            const identifier = (identifierInput?.value ?? '').trim();
            if (!identifier) {
                showAlert('Please enter your username, email address, or phone number.', true);
                return;
            }

            const isEmail = identifier.includes('@');
            if (isEmail) {
                const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                if (!emailRegex.test(identifier)) {
                        showAlert('Please enter a valid email address.', true);
                    return;
                }
            }

            sendResetBtn.disabled = true;
            sendResetBtn.textContent = 'Sending...';

            try {
                const response = await fetch('/mau_sdss/api/password/request_reset.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ identifier, csrf_token: csrfToken })
                });

                const text = await response.text();
                let data = {};
                if (text) {
                    try {
                        data = JSON.parse(text);
                    } catch (parseError) {
                        console.error('Invalid JSON response from request_reset:', parseError, text);
                        throw new Error('Server returned an invalid response.');
                    }
                }

                if (!response.ok) {
                    showAlert((data && data.error) || 'An error occurred. Please try again.', true);
                    sendResetBtn.disabled = false;
                    sendResetBtn.textContent = 'Send Verification Code';
                    return;
                }

                const successMessage = (data && data.message) || 'If your account matches the information provided, a verification code will be sent to your registered email. Check your inbox and spam folder.';
                showAlert(successMessage, false);
                startResendCountdown();
                setTimeout(() => {
                    hideAlert();
                    showVerificationSection();
                }, 400);
                if (codeInput) codeInput.focus();
                sendResetBtn.disabled = false;
                sendResetBtn.textContent = 'Send Verification Code';
            } catch (error) {
                console.error('Error:', error);
                showAlert('A network error occurred. Please try again.', true);
                sendResetBtn.disabled = false;
                sendResetBtn.textContent = 'Send Verification Code';
            }
        });
    }

    if (resendCodeBtn) {
        resendCodeBtn.addEventListener('click', () => {
            if (forgotForm) forgotForm.requestSubmit();
        });
    }

    if (verificationForm) {
        verificationForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const code = (codeInput?.value ?? '').trim();
            const identifier = (identifierInput?.value ?? '').trim();

            if (!/^[0-9]{6}$/.test(code)) {
                showAlert('Please enter the 6-digit verification code sent to your registered Gmail inbox.', true);
                return;
            }

            if (!identifier) {
                showAlert('Please enter your username or email again before verifying the code.', true);
                return;
            }

            verifyCodeBtn.disabled = true;
            verifyCodeBtn.textContent = 'Verifying...';

            try {
                const response = await fetch('/mau_sdss/api/password/verify_reset.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ code, identifier, csrf_token: verificationCsrfToken })
                });

                const text = await response.text();
                let data = {};
                if (text) {
                    try {
                        data = JSON.parse(text);
                    } catch (parseError) {
                        console.error('Invalid JSON response from verify_reset:', parseError, text);
                        throw new Error('Server returned an invalid response.');
                    }
                }

                if (!response.ok || !data.valid) {
                    showAlert((data && data.error) || 'The verification code is invalid or expired.', true);
                    verifyCodeBtn.disabled = false;
                    verifyCodeBtn.textContent = 'Verify Code';
                    return;
                }

                resetToken = data.reset_id ? String(data.reset_id) : null;
                showAlert('Gmail code verified successfully. Please create your new password.', false);
                setTimeout(() => {
                    hideAlert();
                    showPasswordSection();
                }, 400);
                verifyCodeBtn.disabled = false;
                verifyCodeBtn.textContent = 'Verify Code';
            } catch (error) {
                console.error('Verification error:', error);
                showAlert('A network error occurred while verifying the code.', true);
                verifyCodeBtn.disabled = false;
                verifyCodeBtn.textContent = 'Verify Code';
            }
        });
    }

    if (passwordForm) {
        passwordForm.addEventListener('submit', async (e) => {
            e.preventDefault();

            const newPassword = newPasswordInput?.value ?? '';
            const confirmPassword = confirmPasswordInput?.value ?? '';

            if (!newPassword || !confirmPassword) {
                showAlert('Please enter and confirm your new password.', true);
                return;
            }

            if (newPassword.length < 8 || !/[A-Z]/.test(newPassword) || !/[a-z]/.test(newPassword) || !/[0-9]/.test(newPassword)) {
                showAlert('Password must be at least 8 characters with an uppercase letter, lowercase letter, and number.', true);
                return;
            }

            if (newPassword !== confirmPassword) {
                showAlert('Passwords do not match.', true);
                return;
            }

            submitResetBtn.disabled = true;
            submitResetBtn.textContent = 'Updating...';

            try {
                const response = await fetch('/mau_sdss/api/password/reset_password.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        code: codeInput?.value.trim() || '',
                        password: newPassword,
                        confirm_password: confirmPassword,
                        csrf_token: resetCsrfToken
                    })
                });

                const text = await response.text();
                let data = {};
                if (text) {
                    try {
                        data = JSON.parse(text);
                    } catch (parseError) {
                        console.error('Invalid JSON response from reset_password:', parseError, text);
                        showAlert(`Password reset endpoint returned HTTP ${response.status}. Check the PHP/Apache error log for the server-side cause.`, true);
                        submitResetBtn.disabled = false;
                        submitResetBtn.textContent = 'Update Password';
                        return;
                    }
                }

                if (!response.ok) {
                    showAlert((data && data.error) || `Password reset failed with HTTP ${response.status}. Please try again.`, true);
                    submitResetBtn.disabled = false;
                    submitResetBtn.textContent = 'Update Password';
                    return;
                }

                showAlert((data && data.message) || 'Password updated successfully.', false);
                setTimeout(() => {
                    hideAlert();
                    showSuccessPanel();
                }, 400);
                submitResetBtn.disabled = false;
                submitResetBtn.textContent = 'Update Password';
            } catch (error) {
                console.error('Reset error:', error);
                showAlert('A network error occurred while updating the password.', true);
                submitResetBtn.disabled = false;
                submitResetBtn.textContent = 'Update Password';
            }
        });
    }

    const params = new URLSearchParams(window.location.search);
    const prefillIdentifier = params.get('email') || params.get('username');
    if (prefillIdentifier && identifierInput) {
        identifierInput.value = prefillIdentifier;
        identifierInput.focus();
    }
});
