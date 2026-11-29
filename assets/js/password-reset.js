document.addEventListener('DOMContentLoaded', () => {
  const form = document.getElementById('passwordForm');
  const message = document.getElementById('message');
  const successPanel = document.getElementById('successPanel');
  const submitButton = document.getElementById('submitButton');
  const newPassword = document.getElementById('new_password');
  const confirmPassword = document.getElementById('confirm_password');

  const showMessage = (text, type = 'error') => {
    message.textContent = text;
    message.className = `message ${type}`;
    message.hidden = false;
  };

  document.querySelectorAll('.password-toggle').forEach((button) => {
    button.addEventListener('click', () => {
      const input = document.getElementById(button.dataset.target);
      const icon = button.querySelector('i');
      const isHidden = input.type === 'password';
      input.type = isHidden ? 'text' : 'password';
      icon.classList.toggle('fa-eye', !isHidden);
      icon.classList.toggle('fa-eye-slash', isHidden);
      button.setAttribute('aria-label', `${isHidden ? 'Hide' : 'Show'} ${input.id.replaceAll('_', ' ')}`);
    });
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const formData = new FormData(form);
    const current = formData.get('current_password');
    const next = newPassword.value;
    const confirmation = confirmPassword.value;

    if (!current) return showMessage('Please enter your current password.');
    if (!next) return showMessage('Please enter a new password.');
    if (!confirmation) return showMessage('Please confirm your password.');
    if (next.length < 8) return showMessage('Password must contain at least 8 characters.');
    if (next !== confirmation) return showMessage('Passwords do not match.');

    submitButton.disabled = true;
    submitButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Updating...';
    try {
      const response = await fetch(form.action, { method: 'POST', body: formData, credentials: 'same-origin' });
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.message || 'Unable to update password. Please try again.');
      form.hidden = true;
      message.hidden = true;
      successPanel.hidden = false;
    } catch (error) {
      showMessage(error.message || 'Unable to update password. Please try again.');
      submitButton.disabled = false;
      submitButton.innerHTML = '<i class="fa-solid fa-key" aria-hidden="true"></i> Change Password';
    }
  });
});
