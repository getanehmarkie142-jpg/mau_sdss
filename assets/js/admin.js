document.addEventListener('DOMContentLoaded', () => {
  const sidebar = document.querySelector('.admin-sidebar');
  const toggle = document.querySelector('.menu-toggle');
  if (sidebar && toggle) {
    if (!sidebar.querySelector('.dashboard-drawer-header')) {
      const drawerHeader = document.createElement('div');
      drawerHeader.className = 'dashboard-drawer-header';
      drawerHeader.innerHTML = '<span class="dashboard-drawer-heading"><small>MAIN MENU</small><strong>Administrator</strong></span>';
      const closeButton = document.createElement('button');
      closeButton.className = 'dashboard-drawer-close';
      closeButton.type = 'button';
      closeButton.setAttribute('aria-label', 'Close navigation');
      closeButton.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
      drawerHeader.append(closeButton);
      sidebar.prepend(drawerHeader);
      closeButton.addEventListener('click', () => setNavigationOpen(false, true));
    }

    const isMobile = () => window.matchMedia('(max-width: 760px)').matches;
    const focusableItems = () => [...sidebar.querySelectorAll('a[href], button:not([disabled])')]
      .filter((element) => !element.hasAttribute('hidden'));
    const setNavigationOpen = (open, returnFocus = false) => {
      const shouldOpen = open && isMobile();
      sidebar.classList.toggle('open', shouldOpen);
      sidebar.setAttribute('aria-hidden', String(isMobile() && !shouldOpen));
      sidebar.inert = isMobile() && !shouldOpen;
      toggle.setAttribute('aria-expanded', String(shouldOpen));
      toggle.setAttribute('aria-label', shouldOpen ? 'Close navigation' : 'Open navigation');
      toggle.innerHTML = `<i class="fa-solid fa-${shouldOpen ? 'xmark' : 'bars'}" aria-hidden="true"></i>`;

      if (shouldOpen) {
        focusableItems().find((element) => !element.classList.contains('dashboard-drawer-close'))?.focus();
      } else if (returnFocus) {
        toggle.focus();
      }
    };

    toggle.addEventListener('click', () => {
      setNavigationOpen(!sidebar.classList.contains('open'));
    });
    document.addEventListener('click', (event) => {
      if (window.innerWidth <= 760 && sidebar.classList.contains('open') && !sidebar.contains(event.target) && !toggle.contains(event.target)) {
        setNavigationOpen(false);
      }
    });
    document.addEventListener('keydown', (event) => {
      if (!sidebar.classList.contains('open')) return;
      if (event.key === 'Escape') {
        setNavigationOpen(false, true);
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
    window.addEventListener('resize', () => setNavigationOpen(false));
    setNavigationOpen(false);
  }
  document.querySelectorAll('[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
  });
  document.querySelectorAll('[data-validate-department]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      const name = form.querySelector('[name="department_name"]');
      const college = form.querySelector('[name="college_id"]');
      name.value = name.value.trim();
      if (!college.value || !name.value || name.value.length > 150) {
        event.preventDefault();
        alert('Select a college and enter a department name of 1 to 150 characters.');
      }
    });
  });

  document.querySelectorAll('[data-modal-open]').forEach((button) => {
    if (button.dataset.modalOpen === 'college-modal') return;
    button.addEventListener('click', () => {
      const modal = document.getElementById(button.dataset.modalOpen);
      if (!modal) return;
      const form = modal.querySelector('form');
      const record = button.dataset.modalRecord ? JSON.parse(button.dataset.modalRecord) : null;
      if (form) {
        form.reset();
        const actionPrefix = button.dataset.modalOpen === 'college-modal' ? 'college' : 'department';
        form.querySelector('[name="action"]').value = record ? `update_${actionPrefix}` : `add_${actionPrefix}`;
        form.querySelector('[name="id"]').value = record?.id || 0;
        if (record) {
          form.querySelector(`[name="${actionPrefix}_name"]`).value = record.name || '';
          form.querySelector(`[name="${actionPrefix}_code"]`).value = record.code || '';
          form.querySelector('[name="description"]').value = record.description || '';
          form.querySelector('[name="status"]').value = record.status || 'active';
          if (actionPrefix === 'department') form.querySelector('[name="college_id"]').value = record.college_id || '';
        }
        modal.querySelector('h2').textContent = record ? `Edit ${button.dataset.modalOpen === 'college-modal' ? 'College' : 'Department'}` : `Add ${button.dataset.modalOpen === 'college-modal' ? 'College' : 'Department'}`;
      }
      modal.hidden = false;
    });
  });
  document.querySelectorAll('.modal form').forEach((form) => {
    if (form.closest('#college-modal')) return;
    form.addEventListener('submit', (event) => {
      const collegeName = form.querySelector('[name="college_name"]');
      const collegeCode = form.querySelector('[name="college_code"]');
      if (collegeName && (collegeName.value.trim().length < 3 || collegeName.value.trim().length > 150)) {
        event.preventDefault();
        window.alert('College name must be between 3 and 150 characters.');
        collegeName.focus();
        return;
      }
      if (collegeCode && !/^[A-Za-z0-9-]{2,50}$/.test(collegeCode.value.trim())) {
        event.preventDefault();
        window.alert('College code must be 2 to 50 letters, numbers, or hyphens.');
        collegeCode.focus();
        return;
      }
      const submit = form.querySelector('button[type="submit"]');
      if (submit) {
        submit.disabled = true;
        submit.dataset.originalText = submit.textContent;
        submit.textContent = 'Saving...';
      }
    });
  });
  document.querySelectorAll('[data-modal-close]').forEach((button) => {
    button.addEventListener('click', () => { button.closest('.modal').hidden = true; });
  });
  document.querySelectorAll('.modal').forEach((modal) => {
    modal.addEventListener('click', (event) => { if (event.target === modal) modal.hidden = true; });
  });
});
