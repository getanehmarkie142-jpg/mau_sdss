document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('changeAccountForm');
    if (!form) return;

    const toggleButtons = document.querySelectorAll('.toggle-password');
    toggleButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const input = document.getElementById(button.dataset.target);
            if (!input) return;

            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            const icon = button.querySelector('i');
            if (icon) {
                icon.classList.toggle('fa-eye', !isPassword);
                icon.classList.toggle('fa-eye-slash', isPassword);
            }
            button.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
        });
    });

    form.addEventListener('submit', (event) => {
        const fullName = (document.getElementById('full_name')?.value || '').trim();
        const username = (document.getElementById('username')?.value || '').trim();
        const email = (document.getElementById('email')?.value || '').trim();
        const currentPassword = document.getElementById('current_password')?.value || '';
        const newPassword = document.getElementById('new_password')?.value || '';
        const confirmPassword = document.getElementById('confirm_password')?.value || '';

        if (!fullName || !username || !email) {
            event.preventDefault();
            alert('Please complete your full name, username, and email address.');
            return;
        }

        if (username.length < 3 || username.length > 50 || !/^(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9@._\-]{3,50}$/.test(username)) {
            event.preventDefault();
            alert('Username must be 3-50 characters, include at least one letter and one number, and may use @, period, underscore, or hyphen.');
            return;
        }

        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            event.preventDefault();
            alert('Please enter a valid email address.');
            return;
        }

        const passwordChangeRequested = currentPassword !== '' || newPassword !== '' || confirmPassword !== '';
        if (passwordChangeRequested) {
            if (!currentPassword || !newPassword || !confirmPassword) {
                event.preventDefault();
                alert('Current password, new password, and confirmation are all required when changing your password.');
                return;
            }
            if (newPassword.length < 8) {
                event.preventDefault();
                alert('New password must be at least 8 characters long.');
                return;
            }
            if (newPassword !== confirmPassword) {
                event.preventDefault();
                alert('New password and confirmation do not match.');
                return;
            }
        }
    });
});
