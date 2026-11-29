document.addEventListener('DOMContentLoaded', async function () {
  const navToggle = document.querySelector('.nav-toggle');
  const navLinks = document.querySelector('.nav-links');
  if (navToggle && navLinks) {
    navToggle.addEventListener('click', function () {
      const isOpen = navLinks.classList.toggle('open');
      navToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
    navLinks.querySelectorAll('a').forEach((link) => {
      link.addEventListener('click', function () {
        if (navLinks.classList.contains('open')) {
          navLinks.classList.remove('open');
          navToggle.setAttribute('aria-expanded', 'false');
        }
      });
    });
  }

  const APP_ROOT = '/mau_sdss/';
  const SETTINGS_API = `${APP_ROOT}get-faq-settings.php`;
  const pageText = {};

  async function loadPageText() {
    try {
      const response = await fetch(SETTINGS_API, { cache: 'no-store' });
      const payload = await response.json();
      const settings = payload && payload.success && payload.settings ? payload.settings : {};
      Object.assign(pageText, settings);
      document.querySelectorAll('[data-setting]').forEach((element) => {
        const key = element.dataset.setting;
        if (pageText[key]) {
          if (element.tagName === 'INPUT') {
            if (element.type === 'submit' || element.type === 'button') {
              element.value = pageText[key];
            } else {
              element.placeholder = pageText[key];
            }
          } else {
            element.textContent = pageText[key];
          }
        }
      });

      const searchInput = document.getElementById('faqSearch');
      if (searchInput) {
        searchInput.placeholder = pageText.faq_search_placeholder || searchInput.placeholder;
        searchInput.setAttribute('aria-label', pageText.faq_search_aria || searchInput.getAttribute('aria-label'));
      }
      const faqForm = document.getElementById('faqSearchForm');
      if (faqForm) faqForm.setAttribute('aria-label', pageText.faq_search_aria || faqForm.getAttribute('aria-label'));
      const title = document.getElementById('faqHeroTitle');
      if (title && pageText.faq_title) title.textContent = pageText.faq_title;
      const emptyMessage = document.getElementById('faqEmptyMessage');
      if (emptyMessage && pageText.faq_empty_message) emptyMessage.textContent = pageText.faq_empty_message;
      const panelTitle = document.getElementById('faqPanelTitle');
      if (panelTitle && pageText.faq_panel_title) panelTitle.textContent = pageText.faq_panel_title;
      const tagLabels = document.querySelectorAll('.faq-tag');
      tagLabels.forEach((tag) => {
        const key = `faq_tag_${tag.dataset.category}`;
        if (pageText[key]) tag.textContent = pageText[key];
      });
      document.title = pageText.faq_title ? `${pageText.faq_title} | MAU Placement Portal` : document.title;
    } catch (error) {
      console.warn('FAQ page settings could not be loaded.', error);
    }
  }

  function applyFaqContent() {
    const faqItems = Array.from(document.querySelectorAll('.faq-item'));
    faqItems.forEach((item) => {
      const questionKey = item.dataset.faqQuestionKey;
      const answerKey = item.dataset.faqAnswerKey;
      const questionNode = item.querySelector('.faq-question > span');
      const answerNode = item.querySelector('.faq-answer > p');
      if (questionKey && pageText[questionKey] && questionNode) questionNode.textContent = pageText[questionKey];
      if (answerKey && pageText[answerKey] && answerNode) answerNode.textContent = pageText[answerKey];
    });
  }

  const faqSearch = document.getElementById('faqSearch');
  const categoryButtons = document.querySelectorAll('.faq-tag');
  const faqItems = Array.from(document.querySelectorAll('.faq-item'));
  const emptyMessage = document.getElementById('faqEmptyMessage');
  const faqForm = document.getElementById('faqSearchForm');
  const searchTrigger = document.querySelector('.search-icon');
  const resetTrigger = document.getElementById('resetCalculator');

  let activeCategory = 'all';

  function normalize(text) {
    return text.trim().toLowerCase();
  }

  function updateEmptyState(visibleCount) {
    if (visibleCount === 0) {
      emptyMessage.classList.remove('hidden');
    } else {
      emptyMessage.classList.add('hidden');
    }
  }

  function filterFaqs() {
    const query = normalize(faqSearch.value);
    let visibleCount = 0;

    faqItems.forEach((item) => {
      const itemCategory = item.dataset.category;
      const searchText = normalize(`${item.dataset.keywords} ${item.querySelector('.faq-question').textContent} ${item.querySelector('.faq-answer').textContent}`);
      const matchesCategory = activeCategory === 'all' || itemCategory === activeCategory;
      const matchesSearch = query === '' || searchText.includes(query);
      const shouldShow = matchesCategory && matchesSearch;

      item.classList.toggle('hidden', !shouldShow);
      if (shouldShow) {
        visibleCount += 1;
      }
    });

    updateEmptyState(visibleCount);
  }

  faqForm.addEventListener('submit', function (event) {
    event.preventDefault();
    filterFaqs();
  });

  faqSearch.addEventListener('input', filterFaqs);

  if (searchTrigger) {
    searchTrigger.addEventListener('click', filterFaqs);
    searchTrigger.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        filterFaqs();
      }
    });
  }

  categoryButtons.forEach((button) => {
    function activateCategory() {
      activeCategory = button.dataset.category;
      categoryButtons.forEach((btn) => {
        const isSelected = btn === button;
        btn.classList.toggle('active', isSelected);
        btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
      });
      filterFaqs();
    }

    button.addEventListener('click', activateCategory);
    button.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        activateCategory();
      }
    });
  });

  function closeAllFaqs() {
    faqItems.forEach((item) => {
      const trigger = item.querySelector('.faq-question');
      item.classList.remove('open');
      trigger.setAttribute('aria-expanded', 'false');
    });
  }

  document.querySelectorAll('.faq-question').forEach((trigger) => {
    function toggleFaq() {
      const faqItem = trigger.closest('.faq-item');
      const isOpen = trigger.getAttribute('aria-expanded') === 'true';
      closeAllFaqs();
      if (!isOpen) {
        faqItem.classList.add('open');
        trigger.setAttribute('aria-expanded', 'true');
      }
    }

    trigger.addEventListener('click', toggleFaq);
    trigger.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        toggleFaq();
      }
    });
  });

  const WEIGHTS = {
    firstSemesterSGPA: 12.5,
    otherFirstYearGPA: 12.5,
    esslce: 0.20,
    remedial: 0.20,
  };

  const MAX_VALUES = {
    sgpa: 4.0,
    gpa: 4.0,
    percentage: 100,
  };

  const meritForm = document.getElementById('meritForm');
  const firstSemesterInput = document.getElementById('firstSemesterSGPA');
  const otherGpaInput = document.getElementById('otherFirstYearGPA');
  const esslceInput = document.getElementById('esslceResult');
  const remedialInput = document.getElementById('remedialResult');
  const cocInput = document.getElementById('cocResult');
  const calculatorFeedback = document.getElementById('calculatorFeedback');
  const calculatorResultCard = document.getElementById('calculatorResultCard');

  function createContribution(value, weight) {
    return value * weight;
  }

  function validateInput(input, min, max) {
    const value = parseFloat(input.value);
    if (Number.isNaN(value) || value < min || value > max) {
      input.classList.add('invalid');
      return false;
    }
    input.classList.remove('invalid');
    return true;
  }

  meritForm.addEventListener('submit', function (event) {
    event.preventDefault();
    calculatorFeedback.textContent = '';
    calculatorResultCard.classList.add('hidden');

    const validFirst = validateInput(firstSemesterInput, 0, MAX_VALUES.sgpa);
    const validOther = validateInput(otherGpaInput, 0, MAX_VALUES.gpa);
    const validEsslce = validateInput(esslceInput, 0, MAX_VALUES.percentage);
    const validRemedial = validateInput(remedialInput, 0, MAX_VALUES.percentage);

    if (!validFirst || !validOther || !validEsslce || !validRemedial) {
      calculatorFeedback.textContent = 'Please enter valid numeric values in all fields. Range limits are shown below each field.';
      return;
    }

    // Official merit formulas (WITH CoC)
    // First-Semester: Merit = (SGPA × 12.5) + (ESSLCE × 0.20) + CoC
    // Full First-Year: Merit = (CGPA × 12.5) + (Remedial × 0.20) + CoC
    // Maximum: 50 + 20 + 30 = 100 points
    
    const firstSemesterScore = createContribution(parseFloat(firstSemesterInput.value), WEIGHTS.firstSemesterSGPA);
    const otherFirstScore = createContribution(parseFloat(otherGpaInput.value), WEIGHTS.otherFirstYearGPA);
    const esslceScore = createContribution(parseFloat(esslceInput.value), WEIGHTS.esslce);
    const remedialScore = createContribution(parseFloat(remedialInput.value), WEIGHTS.remedial);
    const cocValue = parseFloat(cocInput.value) || 0;
    
    const totalPreviewScore = Math.min(firstSemesterScore + otherFirstScore + esslceScore + remedialScore + cocValue, 100);

    // CoC is now part of the merit calculation

    calculatorResultCard.innerHTML = `
      <div class="result-summary">
        <div class="result-metric">
          <span>Estimated Merit Preview Score</span>
          <strong>${totalPreviewScore.toFixed(2)}</strong>
        </div>

        <div class="result-details">
          <div class="result-row"><span>First Semester SGPA (× 12.5)</span><strong>${firstSemesterScore.toFixed(2)}</strong></div>
          <div class="result-row"><span>Other First-Year GPA (× 12.5)</span><strong>${otherFirstScore.toFixed(2)}</strong></div>
          <div class="result-row"><span>ESSLCE (× 0.20)</span><strong>${esslceScore.toFixed(2)}</strong></div>
          <div class="result-row"><span>Remedial (× 0.20)</span><strong>${remedialScore.toFixed(2)}</strong></div>
          <div class="result-row"><span>CoC Score</span><strong>${cocValue.toFixed(2)}/30</strong></div>
        </div>

        <p class="result-note">This calculator is a preview only. Official eligibility and placement results are calculated and verified by the university system; do not treat this estimate as a final score.</p>
      </div>
    `;
    calculatorResultCard.classList.remove('hidden');
  });

  document.getElementById('resetCalculator').addEventListener('click', function () {
    meritForm.reset();
    calculatorFeedback.textContent = '';
    calculatorResultCard.classList.add('hidden');
    [firstSemesterInput, otherGpaInput, esslceInput, remedialInput, cocInput].forEach((input) => {
      input.classList.remove('invalid');
    });
  });

  [firstSemesterInput, otherGpaInput, esslceInput, remedialInput, cocInput].forEach((input) => {
    input.addEventListener('input', function () {
      if (input.classList.contains('invalid')) {
        validateInput(input, parseFloat(input.min), parseFloat(input.max));
      }
    });
  });

  await loadPageText();
  applyFaqContent();
  filterFaqs();
});