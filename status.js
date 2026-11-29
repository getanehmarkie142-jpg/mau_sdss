// status.js - lightweight overlay and status helpers
'use strict';

/**
 * Show a simple full-page overlay with optional message.
 * @param {string} [message]
 */
export function showOverlay(message = 'Processing…') {
  try {
    let overlay = document.getElementById('loadingOverlay');
    if (!overlay) {
      overlay = document.createElement('div');
      overlay.id = 'loadingOverlay';
      overlay.className = 'loading-overlay';
      overlay.innerHTML = `\n        <div class="loading-card" role="status" aria-live="polite">\n          <div class="spinner"></div>\n          <div><strong></strong><p style="margin-top:8px;color:var(--muted)"></p></div>\n        </div>`;
      document.body.appendChild(overlay);
    }
    overlay.querySelector('strong').textContent = message;
    overlay.setAttribute('aria-hidden', 'false');
    overlay.classList.add('active');
  } catch (err) {
    // eslint-disable-next-line no-console
    console.error('showOverlay error', err);
  }
}

/**
 * Hide the overlay if present
 */
export function hideOverlay() {
  try {
    const overlay = document.getElementById('loadingOverlay');
    if (!overlay) return;
    overlay.classList.remove('active');
    overlay.setAttribute('aria-hidden', 'true');
  } catch (err) {
    // eslint-disable-next-line no-console
    console.error('hideOverlay error', err);
  }
}

/**
 * Initialize status helpers (attach to window for other modules if needed)
 */
export function init() {
  // expose helpers for convenience
  window.MAUStatus = { showOverlay, hideOverlay };
}
