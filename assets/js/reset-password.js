// assets/js/reset-password.js
// Handle password reset form with token verification and real-time validation

document.addEventListener('DOMContentLoaded', () => {
    const newPasswordInput = document.getElementById('newPassword');
    const confirmPasswordInput = document.getElementById('confirmPassword');
    const submitResetBtn = document.getElementById('submitResetBtn');
    const alertBox = document.getElementById('alertBox');
    const loadingPanel = document.getElementById('loadingPanel');
    const errorPanel = document.getElementById('errorPanel');
    const resetPasswordPanel = document.getElementById('resetPasswordPanel');
    const successPanel = document.getElementById('successPanel');
    const backToForgotBtn = document.getElementById('backToForgotBtn');
    const loginNowBtn = document.getElementById('loginNowBtn');
    const resetPasswordForm = document.getElementById('resetPasswordForm');
    const passwordMatchStatus = document.getElementById('passwordMatchStatus');
    const passwordToggleButtons = document.querySelectorAll('.password-toggle');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || document.getElementById('reset_csrf_token')?.value || '';

    let resetId = null;
    let token = null;

    // Password requirements map
    const requirements = {
        length: {
            element: document.getElementById('req-length'),
            validate: (pw) => pw.length >= 8,
        },
        upper: {
            element: document.getElementById('req-upper'),
            validate: (pw) => /[A-Z]/.test(pw),
        },
        lower: {
            element: document.getElementById('req-lower'),
            validate: (pw) => /[a-z]/.test(pw),
        },
        number: {
            element: document.getElementById('req-number'),
            validate: (pw) => /[0-9]/.test(pw),
        },
    };

    // Show alert message
    function showAlert(message, isError = true) {
        if (!alertBox) return;
        alertBox.textContent = message;
        alertBox.className = 'alert ' + (isError ? 'error' : 'success');
        alertBox.style.display = 'flex';
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    // Hide alert message
    function hideAlert() {
        if (!alertBox) return;
        alertBox.style.display = 'none';
    }

    // Show specific panel
    function showPanel(panelName) {
        const panels = ['loadingPanel', 'errorPanel', 'resetPasswordPanel', 'successPanel'];
        panels.forEach((panel) => {
            const el = document.getElementById(panel);
            if (el) el.style.display = panel === panelName ? 'block' : 'none';
        });
    }

    // Validate all password requirements
    function checkPasswordRequirements(password) {
        let allMet = true;

        Object.values(requirements).forEach(({ element, validate }) => {
            if (!element) return;

            const isMet = validate(password);
            if (isMet) {
                element.classList.add('met');
                element.classList.remove('unmet');
            } else {
                element.classList.remove('met');
                element.classList.add('unmet');
                allMet = false;
            }
        });

        return allMet;
    }

    // Check if passwords match
    function checkPasswordMatch() {
        if (!passwordMatchStatus) return;

        const newPassword = newPasswordInput?.value || '';
        const confirmPassword = confirmPasswordInput?.value || '';

        if (!confirmPassword) {
            passwordMatchStatus.style.display = 'none';
            return;
        }

        const matches = newPassword === confirmPassword;

        passwordMatchStatus.style.display = 'block';
        passwordMatchStatus.className = 'password-match-status ' + (matches ? 'match' : 'mismatch');
        passwordMatchStatus.textContent = matches ? '✓ Passwords match' : '✗ Passwords do not match';

        return matches;
    }

    // Update submit button state
    function updateSubmitButtonState() {
        if (!submitResetBtn) return;

        const newPassword = newPasswordInput?.value || '';
        const confirmPassword = confirmPasswordInput?.value || '';

        const requirementsMet = checkPasswordRequirements(newPassword);
        const passwordsMatch = newPassword === confirmPassword;

        const canSubmit = requirementsMet && passwordsMatch && newPassword.length > 0;
        submitResetBtn.disabled = !canSubmit;
    }

    // Toggle password visibility
    function setupPasswordToggle() {
        passwordToggleButtons.forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();

                const inputId = btn.parentElement?.querySelector('input')?.id;
                if (!inputId) return;

                const input = document.getElementById(inputId);
                if (!input) return;

                const isPassword = input.type === 'password';
                input.type = isPassword ? 'text' : 'password';

                const icon = btn.querySelector('.password-toggle-icon');
                if (icon) {
                    icon.textContent = isPassword ? '🙈' : '👁️';
                }

                btn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
            });
        });
    }

    // Get token from URL
    function getTokenFromUrl() {
        const params = new URLSearchParams(window.location.search);
        return params.get('token') || null;
    }

    // Verify reset token
    async function verifyToken() {
        token = getTokenFromUrl();

        if (!token) {
            showPanel('errorPanel');
            if (document.getElementById('errorMessage')) {
                document.getElementById('errorMessage').textContent =
                    'No reset token provided. Please check your email for the reset link.';
            }
            return false;
        }

        showPanel('loadingPanel');

        try {
            const response = await fetch('/mau_sdss/api/password/verify_reset.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ token, csrf_token: csrfToken }),
            });

            const data = await response.json();

            if (!response.ok || !data.valid) {
                showPanel('errorPanel');
                if (document.getElementById('errorMessage')) {
                    document.getElementById('errorMessage').textContent =
                        data.error || 'This reset link is invalid or has expired.';
                }
                return false;
            }

            resetId = data.reset_id;
            showPanel('resetPasswordPanel');
            if (newPasswordInput) newPasswordInput.focus();
            return true;

        } catch (error) {
            console.error('Verification error:', error);
            showPanel('errorPanel');
            if (document.getElementById('errorMessage')) {
                document.getElementById('errorMessage').textContent = 'An error occurred. Please try again.';
            }
            return false;
        }
    }

    // Handle form submission
    if (resetPasswordForm) {
        resetPasswordForm.addEventListener('submit', async (e) => {
            e.preventDefault();

            const newPassword = newPasswordInput?.value || '';
            const confirmPassword = confirmPasswordInput?.value || '';

            // Validate
            if (!newPassword || !confirmPassword) {
                showAlert('Please enter both password fields.', true);
                return;
            }

            if (!checkPasswordRequirements(newPassword)) {
                showAlert('Password does not meet all requirements.', true);
                return;
            }

            if (newPassword !== confirmPassword) {
                showAlert('Passwords do not match.', true);
                return;
            }

            // Disable button and show loading state
            submitResetBtn.disabled = true;
            const originalText = submitResetBtn.textContent;
            submitResetBtn.textContent = 'Resetting...';

            try {
                const response = await fetch('/mau_sdss/api/password/reset_password.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        token,
                        password: newPassword,
                        confirm_password: confirmPassword,
                        csrf_token: csrfToken,
                    }),
                });

                const data = await response.json();

                if (!response.ok) {
                    showAlert(data.error || 'An error occurred. Please try again.', true);
                    submitResetBtn.disabled = false;
                    submitResetBtn.textContent = originalText;
                    return;
                }

                // Show success panel
                showPanel('successPanel');
                hideAlert();

                // Redirect to login after 2 seconds
                // Security requirement: PASSWORD RESET → FORCE LOGOUT → LOGIN AGAIN
                const redirectUrl = data.redirect || '../login.html';
                setTimeout(() => {
                    window.location.href = redirectUrl;
                }, 2000);

            } catch (error) {
                console.error('Error:', error);
                showAlert('A network error occurred. Please try again.', true);
                submitResetBtn.disabled = false;
                submitResetBtn.textContent = originalText;
            }
        });
    }

    // Handle back to forgot password button
    if (backToForgotBtn) {
        backToForgotBtn.addEventListener('click', () => {
            window.location.href = './forgot_password.php';
        });
    }

    // Handle login now button
    if (loginNowBtn) {
        loginNowBtn.addEventListener('click', () => {
            window.location.href = '../login.html';
        });
    }

    // Listen to password input changes
    if (newPasswordInput) {
        newPasswordInput.addEventListener('input', () => {
            updateSubmitButtonState();
        });
    }

    if (confirmPasswordInput) {
        confirmPasswordInput.addEventListener('input', () => {
            checkPasswordMatch();
            updateSubmitButtonState();
        });
    }

    // Setup
    setupPasswordToggle();

    // Verify token on page load
    verifyToken();
});
