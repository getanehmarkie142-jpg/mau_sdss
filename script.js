/**
 * Mekdela Amba University (MAU) Placement Portal - Core JavaScript Suite
 * Version: 2.4.0
 * Description: Unified interactive logic covering the main portal views.
 */

const MAUPortal = (() => {
  const studentIdPattern = /^(MAU|mau)-?\d{4}-?\d{3,}$/;

  function initSlider() {
    const slides = Array.from(document.querySelectorAll('.image-slider .slide'));
    if (!slides.length) return;

    let currentIndex = 0;
    setInterval(() => {
      const previousIndex = currentIndex;
      currentIndex = (currentIndex + 1) % slides.length;

      slides[previousIndex].classList.remove('active');
      slides[previousIndex].classList.add('prev');

      slides[currentIndex].classList.add('active');
      slides[currentIndex].classList.remove('prev');

      setTimeout(() => {
        slides[previousIndex].classList.remove('prev');
      }, 850);
    }, 4000);
  }

  function calculateMeritScore(sgpa, esslce) {
    if (Number.isNaN(sgpa) || Number.isNaN(esslce)) {
      return {
        error: 'Please enter valid numeric SGPA and ESSLCE values.'
      };
    }

    if (sgpa < 0 || sgpa > 4 || esslce < 0 || esslce > 100) {
      return {
        error: 'SGPA must be between 0.00 and 4.00, and ESSLCE must be between 0 and 100.'
      };
    }

    const meritScore = (sgpa * 75) / 4 + (esslce * 25) / 100;

    let tier = 'General';
    let recommendation = 'Review the FAQ page for department cut-off details and lower GPA requirements.';

    if (meritScore >= 85) {
      tier = 'High Demand / Computer Science';
      recommendation = 'Strong candidate for Computer Science, Software Engineering, and Health Science departments.';
    } else if (meritScore >= 75) {
      tier = 'Mid Demand / Business';
      recommendation = 'Competitive for Business, Economics, and other mid-range departmental options.';
    }

    return {
      score: meritScore.toFixed(2),
      tier,
      recommendation
    };
  }

  function initMeritCalculator() {
    const calculateBtn = document.getElementById('calculateBtn');
    const sgpaInput = document.getElementById('sgpaInput');
    const esslceInput = document.getElementById('esslceInput');
    const calculatorResult = document.getElementById('calculatorResult');

    if (!calculateBtn || !sgpaInput || !esslceInput || !calculatorResult) return;

    calculateBtn.addEventListener('click', () => {
      const sgpa = parseFloat(sgpaInput.value);
      const esslce = parseFloat(esslceInput.value);
      const result = calculateMeritScore(sgpa, esslce);

      if (result.error) {
        calculatorResult.innerHTML = `<span class="text-rose-600">${result.error}</span>`;
        return;
      }

      calculatorResult.innerHTML = `
        <div class="p-3 bg-blue-50 border border-blue-200 rounded-xl space-y-1">
          <strong class="text-blue-900 text-sm">Merit Score: ${result.score} / 100</strong>
          <p class="text-xs text-slate-700">Tier: ${result.tier}</p>
          <p class="text-xs text-slate-700">${result.recommendation}</p>
        </div>
      `;
    });
  }

  function initLoginHandler() {
    const submitBtn = document.getElementById('submitBtn');
    if (!submitBtn) return;

    const studentTab = document.getElementById('studentTab');
    const adminTab = document.getElementById('adminTab');
    const userIdInput = document.getElementById('userId');
    const passwordInput = document.getElementById('password');
    const idLabel = document.getElementById('idLabel');
    const loginMessage = document.getElementById('loginMessage');
    const loadingOverlay = document.getElementById('loadingOverlay');

    let selectedRole = 'student';

    const updateRole = (role) => {
      selectedRole = role;
      if (studentTab) studentTab.classList.toggle('active', role === 'student');
      if (adminTab) adminTab.classList.toggle('active', role === 'admin');
      if (idLabel) {
        idLabel.textContent = role === 'admin' ? 'Admin ID' : 'Student ID';
      }
      if (submitBtn) {
        submitBtn.textContent = role === 'admin' ? 'Login as Admin' : 'Login as Student';
      }
    };

    if (studentTab) studentTab.addEventListener('click', () => updateRole('student'));
    if (adminTab) adminTab.addEventListener('click', () => updateRole('admin'));

    submitBtn.addEventListener('click', () => {
      const userId = userIdInput?.value.trim();
      const password = passwordInput?.value.trim();

      if (!userId || !password) {
        if (loginMessage) {
          loginMessage.textContent = 'Please enter both ID and Password.';
        }
        return;
      }

      if (loadingOverlay) loadingOverlay.classList.add('active');

      setTimeout(() => {
        window.location.href = selectedRole === 'admin' ? 'admin-dashboard.html' : 'student-dashboard.html';
      }, 900);
    });
  }

  function initAnnouncementFilters() {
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
  }

  function initSupportTicketSystem() {
    const ticketForm = document.getElementById('contactTicketForm');
    const feedback = document.getElementById('ticketFeedback');
    if (!ticketForm || !feedback) return;

    ticketForm.addEventListener('submit', (event) => {
      event.preventDefault();

      const office = document.getElementById('officeCategory')?.value.trim();
      const studentId = document.getElementById('studentId')?.value.trim();
      const phone = document.getElementById('phoneInput')?.value.trim();
      const email = document.getElementById('emailInput')?.value.trim();
      const subject = document.getElementById('subjectOption')?.value.trim();

      if (!office || !studentId || !subject) {
        feedback.classList.add('show');
        feedback.textContent = 'Please complete the required office, student ID, and subject fields.';
        return;
      }

      if (!studentIdPattern.test(studentId)) {
        feedback.classList.add('show');
        feedback.textContent = 'Please enter a valid student ID format, e.g. MAU-2026-001.';
        return;
      }

      if (!phone && !email) {
        feedback.classList.add('show');
        feedback.textContent = 'Please provide at least one contact option: phone or email.';
        return;
      }

      const ticketNo = 'MAU-' + Math.floor(1000 + Math.random() * 9000);
      feedback.classList.add('show');
      feedback.textContent = `Ticket ${ticketNo} created for ${office} — your request for “${subject}” has been recorded successfully.`;
    });
  }

  function initClipboardHelpers() {
    document.querySelectorAll('.copy-btn').forEach((button) => {
      button.dataset.label = button.textContent.trim();
      button.addEventListener('click', async () => {
        const value = button.dataset.copy || '';
        try {
          await navigator.clipboard.writeText(value);
          button.textContent = 'Copied';
          setTimeout(() => {
            button.textContent = button.dataset.label || 'Copy';
          }, 1400);
        } catch (error) {
          button.textContent = 'Copy Failed';
        }
      });
    });
  }

  function initPlacementFormValidation() {
    const selects = Array.from(document.querySelectorAll('.preference-form-grid select'));
    if (selects.length < 2) return;

    selects.forEach((currentSelect) => {
      currentSelect.addEventListener('change', () => {
        const selectedValues = selects.map((select) => select.value).filter(Boolean);
        const duplicates = selectedValues.filter((item, index) => selectedValues.indexOf(item) !== index);

        if (duplicates.length > 0) {
          alert('You cannot choose the same department more than once. Please select distinct departments.');
          currentSelect.value = '';
        }
      });
    });
  }

  function initAll() {
    initSlider();
    initMeritCalculator();
    initLoginHandler();
    initAnnouncementFilters();
    initSupportTicketSystem();
    initClipboardHelpers();
    initPlacementFormValidation();
  }

  return {
    initAll,
    calculateMeritScore,
    initSlider,
    initMeritCalculator,
    initLoginHandler,
    initAnnouncementFilters,
    initSupportTicketSystem,
    initClipboardHelpers,
    initPlacementFormValidation
  };
})();

document.addEventListener('DOMContentLoaded', () => {
  MAUPortal.initAll();
});
