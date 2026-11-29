(function () {
  'use strict';

  if (window.location.protocol === 'file:') {
    window.location.replace('http://localhost/mau_sdss/announcment.html');
    return;
  }

  const APP_ROOT = '/mau_sdss/';
  const API = `${APP_ROOT}get-announcements.php`;
  const SETTINGS_API = `${APP_ROOT}get-announcement-settings.php`;
  const perPageDefault = 6;
  let pageText = {};

  const text = (key, fallback) => pageText[key] || fallback;

  async function loadPageText() {
    try {
      const response = await fetch(SETTINGS_API, { cache: 'no-store' });
      const payload = await response.json();
      pageText = payload && payload.success && payload.settings ? payload.settings : {};
    } catch (error) {
      console.warn('Announcement page settings could not be loaded.', error);
    }
    document.querySelectorAll('[data-setting]').forEach((element) => {
      const key = element.dataset.setting;
      if (pageText[key]) element.textContent = pageText[key];
    });
    if (pageText.announcement_document_title) document.title = pageText.announcement_document_title;
    const search = document.getElementById('announcementSearch');
    const cohort = document.getElementById('cohortFilter');
    const close = document.getElementById('closeModal');
    if (search) { search.placeholder = text('announcement_search_placeholder', search.placeholder); search.setAttribute('aria-label', text('announcement_search_aria', search.getAttribute('aria-label'))); }
    if (cohort) cohort.setAttribute('aria-label', text('announcement_cohort_aria', cohort.getAttribute('aria-label')));
    if (close) close.setAttribute('aria-label', text('announcement_modal_close_aria', close.getAttribute('aria-label')));
  }

  function el(tag, opts = {}) {
    const e = document.createElement(tag);
    Object.entries(opts).forEach(([k, v]) => {
      if (k === 'class') e.className = v;
      else if (k === 'text') e.textContent = v;
      else if (k === 'html') e.innerHTML = v;
      else e.setAttribute(k, v);
    });
    return e;
  }

  function formatDate(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    return d.toLocaleString();
  }

  async function fetchAnnouncements({ search = '', cohort = 'all', status = '', page = 1, per_page = perPageDefault } = {}) {
    const params = new URLSearchParams({ search, cohort, status, page: String(page), per_page: String(per_page) });
    try {
      const res = await fetch(API + '?' + params.toString(), { cache: 'no-store' });
      if (!res.ok) {
        throw new Error(`Server returned ${res.status} ${res.statusText}`);
      }
      const data = await res.json();
      if (!data || typeof data !== 'object') {
        throw new Error('Unexpected response format from announcements API');
      }
      return data;
    } catch (error) {
      console.error('Announcement fetch failed:', error);
      return {
        success: false,
        message: error.message || 'Unable to load announcements',
        data: [],
        meta: { page: 1, pages: 1 },
      };
    }
  }

  function renderBannerHighlights(container, announcements) {
    const highlights = container.querySelector('.banner-highlights');
    highlights.innerHTML = '';
    for (let i = 0; i < 2; i++) {
      const ann = announcements[i];
      const pill = el('div', { class: 'highlight-pill' });
      if (ann) {
        const strong = el('strong', { text: ann.title });
        const span = el('span', { text: ann.message ? (ann.message.length > 120 ? ann.message.slice(0, 120) + '...' : ann.message) : '' });
        pill.appendChild(strong);
        pill.appendChild(span);
      } else {
        pill.textContent = i === 0 ? text('announcement_no_recent', 'No recent announcement') : text('announcement_no_reminder', 'No reminder available');
      }
      highlights.appendChild(pill);
    }
  }

  function createCard(ann) {
    const card = el('article', { class: 'announcement-card', 'data-category': ann.category || 'general', 'data-cohort': ann.cohort || 'all' });

    const top = el('div', { class: 'announcement-card-top' });
    const tag = el('span', { class: 'announcement-tag' });
    tag.textContent = (ann.category || 'General').toUpperCase();
    if ((ann.category || '').toLowerCase() === 'important') tag.classList.add('important-tag');
    else tag.classList.add('neutral');

    const status = el('span', { class: 'deadline-badge' });
    let statusText = ann.status ? ann.status.toUpperCase() : text('announcement_active', 'ACTIVE');
    if (ann.expires_at) {
      const now = new Date();
      const exp = new Date(ann.expires_at);
      if (exp < now) statusText = text('announcement_deadline_passed', 'DEADLINE PASSED');
    }
    status.textContent = statusText;
    top.appendChild(tag);
    top.appendChild(status);

    const body = el('div', { class: 'announcement-card-body' });
    const h3 = el('h3', { text: ann.title || 'Untitled' });
    const p = el('p', { class: 'announcement-text is-collapsed', text: (ann.message || '') });
    const publisher = ann.publisher_role ? `${text('announcement_from_prefix', 'From')} ${ann.publisher_role}` : text('announcement_from_admin', 'From University Administration');
    const scope = ann.cohort ? text('announcement_cohort_prefix', 'Cohort') + ' ' + ann.cohort : '';
    const meta = el('div', { class: 'announcement-meta', text: [publisher, scope, formatDate(ann.published_at || ann.created_at)].filter(Boolean).join(' • ') });

    const seeMore = el('button', { class: 'see-more-btn', type: 'button', text: text('announcement_see_more', 'See More') });
    seeMore.addEventListener('click', () => openModal(ann));

    body.appendChild(h3);
    body.appendChild(p);
    if (ann.attachment_path) {
      const fileLink = el('a', { class: 'announcement-file-link', href: ann.attachment_path, target: '_blank', rel: 'noopener', text: `${text('announcement_view_attachment', 'View attached file:')} ${ann.attachment_name || text('announcement_download_file', 'Download file')}` });
      fileLink.dataset.fileLabel = text('announcement_file_label', 'FILE');
      body.appendChild(fileLink);
    }
    body.appendChild(meta);
    body.appendChild(seeMore);

    card.appendChild(top);
    card.appendChild(body);

    return card;
  }

  function openModal(ann) {
    const modal = document.getElementById('noticeModal');
    const modalTitle = document.getElementById('modalTitle');
    const modalBody = document.getElementById('modalBody');
    const modalMeta = document.getElementById('modalMeta');
    modalTitle.textContent = ann.title || '';
    modalBody.textContent = ann.message || '';
    if (ann.attachment_path) {
      const fileLink = el('a', { class: 'announcement-file-link', href: ann.attachment_path, target: '_blank', rel: 'noopener', text: `${text('announcement_view_attachment', 'View attached file:')} ${ann.attachment_name || text('announcement_download_file', 'Download file')}` });
      fileLink.dataset.fileLabel = text('announcement_file_label', 'FILE');
      modalBody.appendChild(document.createElement('br'));
      modalBody.appendChild(fileLink);
    }
    modalMeta.textContent = [ann.publisher_role ? `${text('announcement_from_prefix', 'From')} ${ann.publisher_role}` : text('announcement_from_admin', 'From University Administration'), ann.category || '', ann.cohort ? text('announcement_cohort_prefix', 'Cohort') + ' ' + ann.cohort : '', formatDate(ann.published_at || ann.created_at)].filter(Boolean).join(' • ');
    modal.classList.add('active');
    modal.setAttribute('aria-hidden', 'false');
    modal.querySelector('.modal-close').focus();
  }

  function closeModal() {
    const modal = document.getElementById('noticeModal');
    modal.classList.remove('active');
    modal.setAttribute('aria-hidden', 'true');
  }

  function renderPagination(container, meta, onPage) {
    container.innerHTML = '';
    if (!meta || meta.pages <= 1) return;
    const pag = el('div', { class: 'pagination' });
    const prev = el('button', { class: 'page-btn', text: text('announcement_previous', 'Previous') });
    prev.disabled = meta.page <= 1;
    prev.addEventListener('click', () => onPage(meta.page - 1));
    pag.appendChild(prev);

    for (let i = 1; i <= meta.pages; i++) {
      const b = el('button', { class: 'page-btn', text: String(i) });
      if (i === meta.page) b.classList.add('active');
      b.addEventListener('click', () => onPage(i));
      pag.appendChild(b);
    }

    const next = el('button', { class: 'page-btn', text: text('announcement_next', 'Next') });
    next.disabled = meta.page >= meta.pages;
    next.addEventListener('click', () => onPage(meta.page + 1));
    pag.appendChild(next);

    container.appendChild(pag);
  }

  async function boot() {
    const grid = document.querySelector('.announcement-grid');
    const searchInput = document.getElementById('announcementSearch');
    const cohortSelect = document.getElementById('cohortFilter');
    const highlightsContainer = document.querySelector('.announcement-banner');
    const paginationWrap = document.querySelector('.announcement-pagination');

    let state = { search: '', cohort: 'all', status: '', page: 1, per_page: perPageDefault };

    async function load() {
      grid.innerHTML = `<p>${text('announcement_unable_to_load', 'Loading announcements...')}</p>`;
      const resp = await fetchAnnouncements(state);
      if (!resp.success) {
        grid.innerHTML = `<div class="empty-state"><h3>${text('announcement_unable_to_load', 'Unable to load announcements.')}</h3><p>${resp.message || text('announcement_please_try_again', 'Please try again later.')}</p></div>`;
        renderPagination(paginationWrap, resp.meta || { page: 1, pages: 1 }, (p) => { state.page = p; load(); });
        return;
      }

      const data = Array.isArray(resp.data) ? resp.data : [];
      // populate cohort filter from returned data (only once)
      try {
        const cohorts = new Set();
        data.forEach((a) => { if (a.cohort) cohorts.add(String(a.cohort)); });
        if (cohortSelect && cohortSelect.options.length <= 1) {
          Array.from(cohorts).sort().forEach((c) => {
            const opt = el('option', { value: c, text: c });
            cohortSelect.appendChild(opt);
          });
        }
      } catch (e) {
        // ignore
      }
      renderBannerHighlights(highlightsContainer, data);

      grid.innerHTML = '';
      if (!data.length) {
        grid.innerHTML = `<div class="empty-state"><h3>${text('announcement_no_found', 'No announcements found.')}</h3><p>${text('announcement_try_filter', 'Try changing your search or filter.')}</p></div>`;
        renderPagination(paginationWrap, resp.meta, (p) => { state.page = p; load(); });
        return;
      }

      data.forEach((ann) => {
        const card = createCard(ann);
        grid.appendChild(card);
      });

      renderPagination(paginationWrap, resp.meta, (p) => { state.page = p; load(); });
    }

    searchInput.addEventListener('input', (e) => { state.search = e.target.value; state.page = 1; load(); });
    cohortSelect.addEventListener('change', (e) => { state.cohort = e.target.value; state.page = 1; load(); });

    // Modal controls
    document.getElementById('closeModal').addEventListener('click', closeModal);
    const modal = document.getElementById('noticeModal');
    modal.addEventListener('click', (ev) => { if (ev.target === modal) closeModal(); });
    document.addEventListener('keydown', (ev) => { if (ev.key === 'Escape') closeModal(); });

    await loadPageText();
    await load();
  }

  // Expose boot
  window.announcementBoot = boot;
})();
