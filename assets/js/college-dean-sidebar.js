(() => {
  const layout = document.querySelector('.layout');
  const sidebar = document.querySelector('.sidebar');
  if (!layout || !sidebar) return;

  const safeStorage = {
    get(key) {
      try {
        return window.localStorage ? window.localStorage.getItem(key) : null;
      } catch (error) {
        console.warn('Storage access blocked. Sidebar state was not persisted.', error);
        return null;
      }
    },
    set(key, value) {
      try {
        if (window.localStorage) {
          window.localStorage.setItem(key, value);
        }
      } catch (error) {
        console.warn('Storage access blocked. Sidebar state could not be saved.', error);
      }
    }
  };

  const storageKey = 'collegeDeanSidebarCollapsed';
  const navLinks = [...sidebar.querySelectorAll('.nav-link')];
  const toggle = document.createElement('button');
  toggle.type = 'button';
  toggle.className = 'college-dean-sidebar-toggle';
  toggle.setAttribute('aria-controls', 'college-dean-sidebar');
  sidebar.id = 'college-dean-sidebar';
  sidebar.insertBefore(toggle, sidebar.firstChild);

  navLinks.forEach((link) => {
    const icon = link.querySelector('i');
    const label = [...link.childNodes].find((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim());
    if (label) {
      const text = label.textContent.trim();
      label.remove();
      const span = document.createElement('span');
      span.className = 'college-dean-nav-label';
      span.textContent = text;
      link.append(span);
      link.dataset.tooltip = text;
    } else if (link.textContent.trim()) {
      link.dataset.tooltip = link.textContent.trim();
    }
    if (icon) icon.setAttribute('aria-hidden', 'true');
  });

  const setCollapsed = (collapsed) => {
    layout.classList.toggle('college-dean-sidebar-collapsed', collapsed);
    sidebar.classList.toggle('collapsed', collapsed);
    toggle.innerHTML = collapsed ? '<i class="fa-solid fa-chevron-right" aria-hidden="true"></i>' : '<i class="fa-solid fa-chevron-left" aria-hidden="true"></i>';
    toggle.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
    toggle.setAttribute('title', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
  };

  setCollapsed(safeStorage.get(storageKey) === 'true');
  toggle.addEventListener('click', () => {
    const collapsed = !sidebar.classList.contains('collapsed');
    setCollapsed(collapsed);
    safeStorage.set(storageKey, String(collapsed));
  });
})();
