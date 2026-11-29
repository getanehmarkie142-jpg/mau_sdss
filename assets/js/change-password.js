// assets/js/change-password.js
// Handle change password form with real-time validation for logged-in users

document.addEventListener('DOMContentLoaded', () => {
    const currentPasswordInput = document.getElementById('currentPassword');
    const newPasswordInput = document.getElementById('newPassword');
    const confirmPasswordInput = document.getElementById('confirmPassword');
    const submitChangeBtn = document.getElementById('submitChangeBtn');
    const backBtn = document.getElementById('backBtn');
    const alertBox = document.getElementById('alertBox');
    const changePasswordForm = document.getElementById('changePasswordForm');
    const changePasswordPanel = document.getElementById('changePasswordPanel');
    const successPanel = document.getElementById('successPanel');
    const passwordToggleButtons = document.querySelectorAll('.password-toggle');
    const passwordMatchStatus = document.getElementById('passwordMatchStatus');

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
        if (!submitChangeBtn) return;

        const currentPassword = currentPasswordInput?.value || '';
        const newPassword = newPasswordInput?.value || '';
        const confirmPassword = confirmPasswordInput?.value || '';

        const requirementsMet = checkPasswordRequirements(newPassword);
        const passwordsMatch = newPassword === confirmPassword;

        const canSubmit =
            currentPassword.length > 0 &&
            newPassword.length > 0 &&
            confirmPassword.length > 0 &&
            requirementsMet &&
            passwordsMatch;

        submitChangeBtn.disabled = !canSubmit;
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

    // Handle form submission
    if (changePasswordForm) {
        changePasswordForm.addEventListener('submit', async (e) => {
            e.preventDefault();

            const currentPassword = currentPasswordInput?.value || '';
            const newPassword = newPasswordInput?.value || '';
            const confirmPassword = confirmPasswordInput?.value || '';

            // Client-side validation
            if (!currentPassword || !newPassword || !confirmPassword) {
                showAlert('Please fill in all password fields.', true);
                return;
            }

            if (currentPassword === newPassword) {
                showAlert('New password must be different from current password.', true);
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
            submitChangeBtn.disabled = true;
            const originalText = submitChangeBtn.textContent;
            submitChangeBtn.textContent = 'Changing...';

            try {
                // Submit form using traditional POST (existing backend handles this)
                // The form will be submitted with the original PHP backend
                e.target.submit();

            } catch (error) {
                console.error('Error:', error);
                showAlert('An error occurred. Please try again.', true);
                submitChangeBtn.disabled = false;
                submitChangeBtn.textContent = originalText;
            }
        });
    }

    // Handle back button
    if (backBtn) {
        backBtn.addEventListener('click', (e) => {
            e.preventDefault();
            window.history.back();
        });
    }

    // Listen to password input changes
    if (currentPasswordInput) {
        currentPasswordInput.addEventListener('input', updateSubmitButtonState);
    }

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
});
