// assets/js/merit-calculator.js
const qs = (sel, root = document) => root.querySelector(sel);

function clamp(n, min, max) { return Math.max(min, Math.min(max, n)); }

function setProgress(percent) {
  const fg = qs('.score-progress .fg');
  const text = qs('#scoreText');
  const circumference = 2 * Math.PI * 45;
  const offset = circumference - (percent/100) * circumference;
  if (fg) fg.style.strokeDashoffset = String(offset);
  if (text) text.textContent = `${percent.toFixed(2)}%`;
}

function updateBreakdown(gpaCon, entranceCon, cocScore, total) {
  qs('#gpaCon').textContent = `${gpaCon.toFixed(2)} / 50`;
  qs('#entranceCon').textContent = `${entranceCon.toFixed(2)} / 20`;
  qs('#cocCon').textContent = `${cocScore.toFixed(2)} / 30`;
  qs('#totalCon').textContent = `${total.toFixed(2)} / 100`;
}

document.addEventListener('DOMContentLoaded', () => {
  const studentType = qs('#studentType');
  const gpaInput = qs('#gpaInput');
  const entranceInput = qs('#entranceInput');
  const calcBtn = qs('#calcBtn');
  const checkBtn = qs('#checkBtn');
  const eligibleSection = qs('#eligibleSection');
  const departmentsList = qs('#departmentsList');

  const sgpaLabel = qs('#sgpaLabel');

  function switchGpaLabel() {
    if (studentType.value === 'first_semester') {
      sgpaLabel.firstChild.textContent = 'SGPA\n                ';
      gpaInput.placeholder = '0.00 - 4.00';
    } else {
      sgpaLabel.firstChild.textContent = 'CGPA\n                ';
      gpaInput.placeholder = '0.00 - 4.00';
    }
  }

  studentType.addEventListener('change', switchGpaLabel);
  switchGpaLabel();

  function validateNumber(value, min, max) {
    if (value === null || value === '') return false;
    const n = Number(value);
    return Number.isFinite(n) && n >= min && n <= max;
  }

  calcBtn.addEventListener('click', () => {
    const type = studentType.value;
    const gpa = parseFloat(gpaInput.value);
    const entrance = parseFloat(entranceInput.value);

    if (!validateNumber(gpa, 0, 4) || !validateNumber(entrance, 0, 100)) {
      alert('Please enter valid numeric values within allowed ranges.');
      return;
    }

    // Correct merit formulas: Merit = (GPA × 12.5) + (Entrance × 0.20) + CoC
    // Maximum: 50 + 20 + 30 = 100 points
    const gpaCon = gpa * 12.5;
    const entranceCon = entrance * 0.20;
    const cocScore = 0; // CoC is entered separately on the dashboard
    let total = gpaCon + entranceCon + cocScore;
    total = clamp(total, 0, 100);

    setProgress(total);
    updateBreakdown(gpaCon, entranceCon, cocScore, total);
    checkBtn.disabled = false;
  });

  checkBtn.addEventListener('click', async () => {
    checkBtn.disabled = true;
    departmentsList.innerHTML = '';
    eligibleSection.style.display = 'block';
    try {
      const res = await fetch('/student/get_eligible_departments.php', { credentials: 'same-origin' });
      const data = await res.json();
      if (!data.success) {
        departmentsList.innerHTML = `<div class="error-state">${data.message || 'Unable to load departments'}</div>`;
        return;
      }
      const merit = data.merit_score;
      if (Array.isArray(data.departments) && data.departments.length) {
        for (const d of data.departments) {
          const card = document.createElement('div');
          card.className = 'department-card';
          card.innerHTML = `<h4>${escapeHtml(d.department_name)} <span class="code">${escapeHtml(d.department_code)}</span></h4>
            <div class="meta">College: ${escapeHtml(d.college_name || '')}</div>
            <div class="meta">Minimum Merit: ${Number(d.min_merit_score).toFixed(2)}%</div>
            <div class="meta">Capacity: ${d.capacity}</div>
            <div class="eligibility-badge success">Eligible</div>`;
          departmentsList.appendChild(card);
        }
      } else {
        departmentsList.innerHTML = '<div class="empty-state">No eligible departments found.</div>';
      }
    } catch (err) {
      departmentsList.innerHTML = '<div class="error-state">Unable to load eligible departments.</div>';
    } finally {
      checkBtn.disabled = false;
    }
  });
});

function escapeHtml(str) {
  if (!str) return '';
  return String(str).replace(/[&<>"]+/g, function (s) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[s]); });
}

export {};
