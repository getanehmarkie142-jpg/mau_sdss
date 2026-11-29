document.addEventListener('DOMContentLoaded', () => {
  const form = document.getElementById('placementForm');
  const modal = document.getElementById('placementModal');
  const openBtn = document.getElementById('openPlacementModal');
  const cancelBtn = document.getElementById('cancelPlacement');
  const closeBtn = document.getElementById('closePlacementModal');
  const confirmBtn = document.getElementById('confirmPlacement');

  if (!form || !modal || !openBtn || !cancelBtn || !closeBtn || !confirmBtn) return;

  const closeModal = (event) => {
    event?.preventDefault();
    event?.stopPropagation();
    modal.hidden = true;
    modal.setAttribute('aria-hidden', 'true');
    openBtn.focus();
  };

  openBtn.addEventListener('click', () => {
    modal.hidden = false;
    modal.setAttribute('aria-hidden', 'false');
    confirmBtn.focus();
  });
  cancelBtn.addEventListener('click', closeModal);
  closeBtn.addEventListener('click', closeModal);
  modal.addEventListener('click', (event) => {
    if (event.target === modal) closeModal(event);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !modal.hidden) closeModal(event);
  });
  form.addEventListener('submit', () => {
    confirmBtn.disabled = true;
    openBtn.disabled = true;
    confirmBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Running Placement...';
  });
});
