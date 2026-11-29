// auth.js - handles simple client-side login interactions
'use strict';

import { showOverlay, hideOverlay } from './status.js';

/**
 * Initialize authentication UI handlers.
 * Looks for a form with id `loginForm` or buttons with `.login-btn`.
 */
export function init() {
  try {
    document.querySelectorAll('.login-btn').forEach(btn => {
      btn.addEventListener('click', (e) => {
        // navigate to login page or show overlay
        showOverlay('Redirecting to login…');
        setTimeout(() => {
          hideOverlay();
          window.location.href = 'login.html?show=1';
        }, 700);
      });
    });

    const form = document.getElementById('loginForm');
    if (!form) return;

    form.addEventListener('submit', (ev) => {
      ev.preventDefault();
      const idInput = form.querySelector('#userId');
      const pwdInput = form.querySelector('#password');
      const id = idInput?.value?.trim();
      const pwd = pwdInput?.value?.trim();
      if (!id || !pwd) {
        alert('Please enter both ID and password.');
        return;
      }
      showOverlay('Logging in…');
      // simulate authentication (replace with real request)
      setTimeout(() => {
        hideOverlay();
        // naive routing for demo
        const isAdmin = id.toLowerCase().startsWith('admin');
        window.location.href = isAdmin ? 'admin-dashboard.html' : 'student-dashboard.html';
      }, 900);
    });
  } catch (err) {
    // eslint-disable-next-line no-console
    console.error('auth.init error', err);
  }
}
