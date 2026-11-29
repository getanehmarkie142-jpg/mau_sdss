// contact.js - simple support ticket form handling
'use strict';

/**
 * Initialize contact/support ticket form handling.
 * Expects a form with id `contactTicketForm` and element `ticketFeedback` for messages.
 */
export function init() {
  try {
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

      if (!/^([A-Za-z]{2,}|MAU)-?\d{3,}/.test(studentId)) {
        feedback.classList.add('show');
        feedback.textContent = 'Please enter a valid student ID format, e.g. MAU-2026-001.';
        return;
      }

      if (!phone && !email) {
        feedback.classList.add('show');
        feedback.textContent = 'Please provide at least one contact option: phone or email.';
        return;
      }

      // Simulate ticket creation
      const ticketNo = 'MAU-' + Math.floor(1000 + Math.random() * 9000);
      feedback.classList.add('show');
      feedback.textContent = `Ticket ${ticketNo} created for ${office} — your request for “${subject}” has been recorded successfully.`;
      ticketForm.reset();
    });
  } catch (err) {
    // eslint-disable-next-line no-console
    console.error('contact.init error', err);
  }
}
