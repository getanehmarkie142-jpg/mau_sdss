// main.js - central initializer for modular frontend logic
'use strict';

/**
 * Entry point that initializes available modules.
 * Modules are imported dynamically to keep initial bundle small.
 */
export async function initMain() {
  try {
    const [{ init: initStatus }, { init: initAuth }, { init: initAnn }, { init: initCalc }, { init: initContact }, adminMod] = await Promise.all([
      import('./status.js'),
      import('./auth.js'),
      import('./announcements.js'),
      import('./calculator.js'),
      import('./contact.js'),
      import('./admin.js')
    ]);

    // initialize modules that expose an init function
    initStatus?.();
    initAuth?.();
    initAnn?.();
    initCalc?.();
    initContact?.();
    adminMod?.init?.();
  } catch (err) {
    // non-fatal: log for debugging
    // eslint-disable-next-line no-console
    console.error('Failed to initialize main modules:', err);
  }
}

// auto-init on DOM ready when loaded as module
if (document.readyState === 'loading') {
  window.addEventListener('DOMContentLoaded', () => initMain());
} else {
  initMain();
}
