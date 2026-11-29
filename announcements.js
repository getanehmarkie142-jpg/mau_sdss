// announcements.js - announcement list filtering and search
'use strict';

/**
 * Initialize announcement filters and search.
 * Expects elements: #announcementSearch and .announcement-card with data-category
 */
export function init() {
  try {
    const searchInput = document.getElementById('announcementSearch');
    const cards = Array.from(document.querySelectorAll('.announcement-card'));
    if (!cards.length) return;

    const applyFilters = () => {
      const query = searchInput ? searchInput.value.trim().toLowerCase() : '';
      const activePill = document.querySelector('.filter-pill.active')?.dataset.filter || 'all';

      cards.forEach((card) => {
        const category = card.dataset.category || '';
        const text = card.textContent.toLowerCase();
        const matchesSearch = !query || text.includes(query);
        const matchesCategory = activePill === 'all' || category === activePill;
        card.style.display = matchesSearch && matchesCategory ? 'block' : 'none';
      });
    };

    if (searchInput) searchInput.addEventListener('input', applyFilters);

    document.querySelectorAll('.filter-pill').forEach((pill) => {
      pill.addEventListener('click', (event) => {
        document.querySelectorAll('.filter-pill').forEach((item) => item.classList.remove('active'));
        event.currentTarget.classList.add('active');
        applyFilters();
      });
    });
  } catch (err) {
    // eslint-disable-next-line no-console
    console.error('announcements.init error', err);
  }
}
