// assets/js/login.js
// Login validation and AJAX submission for the MAU SDSS login page.

document.addEventListener('DOMContentLoaded', () => {
  const passwordInput = document.getElementById('password');
  const alertBox = document.getElementById('alertBox');
  const togglePassword = document.getElementById('togglePassword');
  const loginForm = document.getElementById('loginForm');
  const loginButton = document.getElementById('loginButton');
  const forgotBtn = document.getElementById('forgotBtn');
  const resetPasswordPanel = document.getElementById('resetPasswordPanel');
  const backToLoginBtn = document.getElementById('backToLoginBtn');
  const changePasswordBtn = document.getElementById('changePasswordBtn');
  const newPasswordInput = document.getElementById('newPassword');
  const confirmPasswordInput = document.getElementById('confirmPassword');

  const loginText = (key, fallback) => (window.loginContent && window.loginContent[key]) || fallback;

  function showMessage(message, isError = true) {
    if (!alertBox) return;
    alertBox.textContent = message;
    alertBox.className = 'alert ' + (isError ? 'error' : 'success');
    alertBox.style.display = 'flex';
    alertBox.style.alignItems = 'center';
    alertBox.style.gap = '10px';
  }

  function showLoginForm() {
    if (loginForm) loginForm.style.display = 'block';
    if (resetPasswordPanel) resetPasswordPanel.style.display = 'none';
  }

  function showForgotForm() {
    if (loginForm) loginForm.style.display = 'none';
    if (resetPasswordPanel) resetPasswordPanel.style.display = 'block';
  }

  function getQueryParam(name) {
    return new URLSearchParams(window.location.search).get(name);
  }

  const errorMessage = getQueryParam('error');
  if (errorMessage) {
    showMessage(decodeURIComponent(errorMessage), true);
  }

  togglePassword?.addEventListener('click', () => {
    if (!passwordInput) return;
    const isHidden = passwordInput.type === 'password';
    passwordInput.type = isHidden ? 'text' : 'password';
    const icon = togglePassword.querySelector('.password-toggle-icon');
    if (icon) {
      icon.textContent = isHidden ? '🙈' : '👁️';
    }
    togglePassword.setAttribute('aria-label', isHidden ? loginText('login_hide_password', 'Hide password') : loginText('login_show_password', 'Show password'));
  });

  forgotBtn?.addEventListener('click', () => {
    window.location.href = '/mau_sdss/auth/forgot_password.php';
  });

  backToLoginBtn?.addEventListener('click', () => {
    showLoginForm();
  });

  changePasswordBtn?.addEventListener('click', () => {
    const newPassword = newPasswordInput?.value || '';
    const confirmPassword = confirmPasswordInput?.value || '';

    if (!newPassword || !confirmPassword) {
      showMessage(loginText('login_required_fields', 'Please enter both password fields.'), true);
      return;
    }

    if (newPassword.length < 8) {
      showMessage(loginText('login_password_minimum', 'Password must be at least 8 characters long.'), true);
      return;
    }

    if (newPassword !== confirmPassword) {
      showMessage(loginText('login_password_mismatch', 'Passwords do not match.'), true);
      return;
    }

    showMessage(loginText('login_success', 'Password changed successfully. Please log in with your new password.'), false);
    if (newPasswordInput) newPasswordInput.value = '';
    if (confirmPasswordInput) confirmPasswordInput.value = '';
    setTimeout(() => {
      showLoginForm();
    }, 1200);
  });

  if (loginForm) {
    loginForm.addEventListener('submit', async (e) => {
      e.preventDefault();

      const loginIdentifier = document.getElementById('login_identifier')?.value.trim();
      const password = passwordInput?.value;

      if (!loginIdentifier || !password) {
        showMessage(loginText('login_required_fields', 'Please enter both username and password.'), true);
        return;
      }

      loginButton.disabled = true;
      loginButton.textContent = loginText('login_submitting', 'Logging in...');

      try {
        const formData = new FormData();
        formData.append('login_identifier', loginIdentifier);
        formData.append('password', password);

        const response = await fetch('/mau_sdss/auth/login.php', {
          method: 'POST',
          body: formData
        });

        if (response.redirected) {
          showMessage('✓ ' + loginText('login_success', 'Login successful! Redirecting...'), false);
          setTimeout(() => {
            window.location.href = response.url;
          }, 500);
        } else if (response.status === 302 || response.status === 303) {
          showMessage('✓ ' + loginText('login_success', 'Login successful! Redirecting...'), false);
          setTimeout(() => {
            window.location.href = response.headers.get('Location');
          }, 500);
        } else {
          const contentType = response.headers.get('content-type');
          if (contentType?.includes('application/json')) {
            const data = await response.json();
            showMessage(data.message || loginText('login_failed', 'Login failed. Please try again.'), true);
          } else {
            showMessage(loginText('login_failed', 'An error occurred. Please try again.'), true);
          }
        }
      } catch (error) {
        console.error('Login error:', error);
        showMessage(loginText('login_connection_error', 'An error occurred. Please check your connection and try again.'), true);
      } finally {
        loginButton.disabled = false;
        loginButton.textContent = loginText('login_submit', 'Login');
      }
    });
  }
});
