document.addEventListener('DOMContentLoaded', async () => {
  const studentHeader = document.querySelector('.student-portal-header');
  const isAdminDashboard = document.body.classList.contains('admin-shell')
    || document.querySelector('.admin-sidebar');
  const rolePages = [
    'freshman-coordinator-page',
    'department-head-page',
    'registrar-dashboard-page',
    'college-dean-page'
  ];
  const isRoleDashboard = rolePages.some((className) => document.body.classList.contains(className));

  if (!isAdminDashboard && (studentHeader || isRoleDashboard)) {
    const sidebar = document.querySelector('.layout > .sidebar');
    const toggleHost = studentHeader || document.querySelector('.topbar.dashboard-header');

    if (sidebar && toggleHost && !document.querySelector('.dashboard-nav-toggle')) {
      if (!sidebar.id) sidebar.id = 'dashboard-mobile-sidebar';

      const toggle = document.createElement('button');
      toggle.className = 'dashboard-nav-toggle';
      toggle.type = 'button';
      toggle.setAttribute('aria-label', 'Open navigation');
      toggle.setAttribute('aria-controls', sidebar.id);
      toggle.setAttribute('aria-expanded', 'false');
      toggle.innerHTML = '<i class="fa-solid fa-bars" aria-hidden="true"></i>';
      toggleHost.prepend(toggle);

      const drawerHeader = document.createElement('div');
      drawerHeader.className = 'dashboard-drawer-header';
      drawerHeader.innerHTML = '<span class="dashboard-drawer-heading"><small>MAIN MENU</small><strong>Navigation</strong></span>';
      const closeButton = document.createElement('button');
      closeButton.className = 'dashboard-drawer-close';
      closeButton.type = 'button';
      closeButton.setAttribute('aria-label', 'Close navigation');
      closeButton.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
      drawerHeader.append(closeButton);
      sidebar.prepend(drawerHeader);

      const backdrop = document.createElement('button');
      backdrop.className = 'dashboard-nav-backdrop';
      backdrop.type = 'button';
      backdrop.setAttribute('aria-label', 'Close navigation');
      backdrop.hidden = true;
      document.body.append(backdrop);

      const isMobile = () => window.matchMedia('(max-width: 760px)').matches;
      const focusableItems = () => [...sidebar.querySelectorAll('a[href], button:not([disabled])')]
        .filter((element) => !element.hasAttribute('hidden'));
      const setOpen = (open, returnFocus = false) => {
        const shouldOpen = open && isMobile();
        document.body.classList.toggle('dashboard-nav-open', shouldOpen);
        toggle.setAttribute('aria-expanded', String(shouldOpen));
        toggle.setAttribute('aria-label', shouldOpen ? 'Close navigation' : 'Open navigation');
        toggle.innerHTML = `<i class="fa-solid fa-${shouldOpen ? 'xmark' : 'bars'}" aria-hidden="true"></i>`;
        sidebar.setAttribute('aria-hidden', String(isMobile() && !shouldOpen));
        sidebar.inert = isMobile() && !shouldOpen;
        backdrop.hidden = !shouldOpen;

        if (shouldOpen) {
          focusableItems().find((element) => element !== closeButton)?.focus();
        } else if (returnFocus) {
          toggle.focus();
        }
      };

      toggle.addEventListener('click', () => {
        setOpen(toggle.getAttribute('aria-expanded') !== 'true');
      });
      closeButton.addEventListener('click', () => setOpen(false, true));
      backdrop.addEventListener('click', () => setOpen(false, true));
      sidebar.querySelectorAll('a[href]').forEach((link) => {
        link.addEventListener('click', () => setOpen(false));
      });
      document.addEventListener('keydown', (event) => {
        if (!document.body.classList.contains('dashboard-nav-open')) return;
        if (event.key === 'Escape') {
          setOpen(false, true);
          return;
        }
        if (event.key === 'Tab') {
          const items = focusableItems();
          const first = items[0];
          const last = items[items.length - 1];
          if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last?.focus();
          } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first?.focus();
          }
        }
      });
      window.addEventListener('resize', () => setOpen(false));
      setOpen(false);
    }
  }

  try {
    const response = await fetch('/mau_sdss/get-dashboard-settings.php', { credentials: 'same-origin', cache: 'no-store' });
    const payload = await response.json();
    if (!payload.success || !payload.settings) return;
    const path = window.location.pathname.toLowerCase();
    const roleKey = path.includes('/admin/') ? 'dashboard_admin_brand'
      : path.includes('/registrar/') ? 'dashboard_registrar_brand'

          : path.includes('/department_head/') ? 'dashboard_department_head_brand'
            : path.includes('/college_dean/') ? 'dashboard_college_dean_brand'
              : 'dashboard_student_brand';
    const brand = payload.settings[roleKey];
    if (brand) document.querySelectorAll('.sidebar .brand h2, .admin-brand span').forEach((element) => { element.textContent = brand; });
    const copyright = payload.settings.dashboard_copyright_text;
    if (copyright) document.querySelectorAll('.footer-copyright, .login-footer-copyright').forEach((element) => { element.textContent = copyright; });
    const logoPath = payload.settings.dashboard_logo_path;
    if (logoPath === 'image/logo.png' || /^uploads\/branding\/[a-z0-9._-]+\.(png|jpe?g|jfif|webp)$/i.test(logoPath || '')) {
      document.querySelectorAll('img[src$="image/logo.png"]').forEach((element) => { element.src = `/mau_sdss/${logoPath}`; });
    }
    const developerCredit = payload.settings.dashboard_footer_text;
    if (developerCredit) document.querySelectorAll('.footer-developer-credit').forEach((element) => { element.textContent = developerCredit; });
  } catch (error) {
    console.warn('Dashboard content settings could not be loaded.', error);
  }
});