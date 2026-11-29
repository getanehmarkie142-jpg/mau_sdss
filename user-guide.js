document.addEventListener('DOMContentLoaded', () => {
  const navButtons = document.querySelectorAll('.guide-nav-button');
  const sections = document.querySelectorAll('.guide-section');
  const faqItems = document.querySelectorAll('.guide-faq-item');

  navButtons.forEach((button) => {
    button.addEventListener('click', () => {
      const targetId = button.dataset.target;
      if (!targetId) return;

      navButtons.forEach((btn) => btn.classList.toggle('active', btn === button));
      sections.forEach((section) => {
        section.classList.toggle('guide-section-active', section.id === targetId);
      });

      const section = document.getElementById(targetId);
      if (section) {
        section.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    });
  });

  if (faqItems.length) {
    faqItems.forEach((item) => {
      const button = item.querySelector('.faq-question');
      const answer = item.querySelector('.faq-answer');
      if (!button || !answer) return;

      button.addEventListener('click', () => {
        const expanded = button.getAttribute('aria-expanded') === 'true';
        button.setAttribute('aria-expanded', String(!expanded));
        item.classList.toggle('open', !expanded);
      });
    });
  }
});
