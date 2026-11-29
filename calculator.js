// calculator.js - merit score calculation and UI wiring
'use strict';

/**
 * Calculate the merit score from SGPA and ESSLCE.
 * @param {number} sgpa - SGPA (0.00 - 4.00)
 * @param {number} esslce - ESSLCE score (0 - 100)
 * @returns {{score:string,tier:string,recommendation:string}|{error:string}}
 */
export function calculateMeritScore(sgpa, esslce) {
  if (Number.isNaN(sgpa) || Number.isNaN(esslce)) {
    return { error: 'Please enter valid numeric SGPA and ESSLCE values.' };
  }

  if (sgpa < 0 || sgpa > 4 || esslce < 0 || esslce > 100) {
    return { error: 'SGPA must be between 0.00 and 4.00, and ESSLCE must be between 0 and 100.' };
  }

  const meritScore = (sgpa * 75) / 4 + (esslce * 25) / 100;

  let tier = 'General';
  let recommendation = 'Review the FAQ page for department cut-off details.';

  if (meritScore >= 85) {
    tier = 'High Demand / Computer Science';
    recommendation = 'Strong candidate for Computer Science, Software Engineering, and Health Science departments.';
  } else if (meritScore >= 75) {
    tier = 'Mid Demand / Business';
    recommendation = 'Competitive for Business, Economics, and other mid-range departmental options.';
  }

  return { score: meritScore.toFixed(2), tier, recommendation };
}

export function init() {
  try {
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

      calculatorResult.innerHTML = `\n        <div class="p-3 bg-blue-50 border border-blue-200 rounded-xl space-y-1">\n          <strong class="text-blue-900 text-sm">Merit Score: ${result.score} / 100</strong>\n          <p class="text-xs text-slate-700">Tier: ${result.tier}</p>\n          <p class="text-xs text-slate-700">${result.recommendation}</p>\n        </div>\n      `;
    });
  } catch (err) {
    // eslint-disable-next-line no-console
    console.error('calculator.init error', err);
  }
}
