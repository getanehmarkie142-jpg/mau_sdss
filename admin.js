// admin.js - small admin utilities and placeholders
'use strict';

/**
 * Initialize admin helpers (no-op if not on admin pages)
 */
export function init() {
  try {
    // Example: attach quick navigation on admin dashboard cards
    document.querySelectorAll('.admin-quick').forEach(card => {
      card.addEventListener('click', () => {
        const target = card.dataset.target;
        if (target) window.location.href = target;
      });
    });
  } catch (err) {
    // eslint-disable-next-line no-console
    console.error('admin.init error', err);
  }
}

export default { init };
