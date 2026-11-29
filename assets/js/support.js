/**
 * Support Center JavaScript
 * 
 * Client-side functionality for support center pages.
 */

document.addEventListener('DOMContentLoaded', function() {
    // Character counter for message textarea
    initializeCharacterCounter();
    
    // Form validation
    initializeFormValidation();
    
    // Quick actions
    initializeQuickActions();
});

/**
 * Character Counter
 * Displays remaining characters for textarea with max length
 */
function initializeCharacterCounter() {
    const messageInputs = document.querySelectorAll('textarea[maxlength="2000"]');
    
    messageInputs.forEach(textarea => {
        const charCount = textarea.parentElement.querySelector('.char-count');
        if (!charCount) return;
        
        // Update count on input
        textarea.addEventListener('input', function() {
            const current = this.value.length;
            const max = this.maxLength;
            charCount.textContent = current + '/' + max + ' characters';
            
            // Change color if approaching limit
            if (current > max * 0.8) {
                charCount.style.color = '#ff9800';
            } else if (current > max * 0.95) {
                charCount.style.color = '#f44336';
            } else {
                charCount.style.color = '#999';
            }
        });
        
        // Initial display
        const current = textarea.value.length;
        const max = textarea.maxLength;
        charCount.textContent = current + '/' + max + ' characters';
    });
}

/**
 * Form Validation
 * Validates form inputs before submission
 */
function initializeFormValidation() {
    const forms = document.querySelectorAll('.support-ticket-form, .response-form');
    
    forms.forEach(form => {
        form.addEventListener('submit', function(e) {
            if (!validateForm(this)) {
                e.preventDefault();
            }
        });
    });
}

function validateForm(form) {
    let isValid = true;
    const errors = [];
    
    // Check required fields
    const requiredFields = form.querySelectorAll('[required]');
    requiredFields.forEach(field => {
        const value = field.value.trim();
        
        if (!value) {
            errors.push(field.labels ? field.labels[0].textContent : 'This field is required');
            isValid = false;
        } else {
            // Specific validation for text fields
            if (field.type === 'text' && field.name === 'subject') {
                if (value.length < 3) {
                    errors.push('Subject must be at least 3 characters');
                    isValid = false;
                }
            }
            
            // Specific validation for textarea
            if (field.tagName === 'TEXTAREA' && field.name === 'message') {
                if (value.length < 10) {
                    errors.push('Message must be at least 10 characters');
                    isValid = false;
                } else if (value.length > 2000) {
                    errors.push('Message cannot exceed 2000 characters');
                    isValid = false;
                }
            }
            
            // Validation for response textarea
            if (field.tagName === 'TEXTAREA' && field.name === 'admin_response') {
                if (value.length < 5) {
                    errors.push('Response must be at least 5 characters');
                    isValid = false;
                }
            }
        }
    });
    
    // Email validation if present
    const emailField = form.querySelector('input[type="email"]');
    if (emailField && emailField.value) {
        if (!isValidEmail(emailField.value)) {
            errors.push('Invalid email address');
            isValid = false;
        }
    }
    
    // Show errors if validation failed
    if (!isValid) {
        const errorMessage = 'Please fix the following errors:\n\n' + 
                           errors.map((e, i) => (i + 1) + '. ' + e).join('\n');
        alert(errorMessage);
    }
    
    return isValid;
}

function isValidEmail(email) {
    const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    return emailRegex.test(email);
}

/**
 * Quick Actions
 * Handle dynamic interactions
 */
function initializeQuickActions() {
    // Phone number click tracking (optional analytics)
    const phoneLinks = document.querySelectorAll('a[href^="tel:"]');
    phoneLinks.forEach(link => {
        link.addEventListener('click', function(e) {
            // Optional: track phone call clicks
            console.log('Calling: ' + this.getAttribute('href'));
        });
    });
    
    // Email links tracking (optional)
    const emailLinks = document.querySelectorAll('a[href^="mailto:"]');
    emailLinks.forEach(link => {
        link.addEventListener('click', function(e) {
            // Optional: track email clicks
            console.log('Emailing: ' + this.getAttribute('href'));
        });
    });
    
    // Form reset button enhancement
    const resetButtons = document.querySelectorAll('button[type="reset"]');
    resetButtons.forEach(button => {
        button.addEventListener('click', function() {
            // Clear character counter
            const form = this.closest('form');
            if (form) {
                const charCounts = form.querySelectorAll('.char-count');
                charCounts.forEach(counter => {
                    const textarea = counter.previousElementSibling;
                    if (textarea && textarea.tagName === 'TEXTAREA') {
                        counter.textContent = '0/' + textarea.maxLength + ' characters';
                        counter.style.color = '#999';
                    }
                });
            }
        });
    });
}

/**
 * Show Alert Message
 * Display alert to user
 */
function showAlert(message, type = 'info') {
    const alertDiv = document.createElement('div');
    alertDiv.className = 'alert alert-' + type;
    alertDiv.setAttribute('role', 'alert');
    alertDiv.innerHTML = '<i class="fas fa-' + 
        (type === 'success' ? 'check-circle' : 
         type === 'danger' ? 'exclamation-circle' : 
         'info-circle') + 
        '"></i> ' + escapeHtml(message);
    
    const mainContent = document.querySelector('main.main-content');
    if (mainContent) {
        mainContent.insertBefore(alertDiv, mainContent.firstChild);
        
        // Auto-close after 5 seconds
        setTimeout(() => {
            alertDiv.remove();
        }, 5000);
    }
}

/**
 * Escape HTML
 * Prevent XSS in JavaScript messages
 */
function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

/**
 * Toggle Priority Level Warning
 * Show warning for urgent priority
 */
function initializePriorityWarning() {
    const prioritySelect = document.querySelector('#priority');
    if (!prioritySelect) return;
    
    prioritySelect.addEventListener('change', function() {
        if (this.value === 'urgent') {
            showAlert('Urgent priority is only for portal lockouts and critical issues.', 'info');
        }
    });
}

// Initialize priority warning when form loads
document.addEventListener('DOMContentLoaded', function() {
    initializePriorityWarning();
});

/**
 * Confirm Delete Actions
 * Global handler for delete confirmations
 */
document.addEventListener('submit', function(e) {
    if (e.target.onsubmit && e.target.onsubmit.toString().includes('confirm')) {
        // Form has built-in confirmation, let it proceed
        return true;
    }
});

/**
 * Real-time Office Selection
 * Could be enhanced with AJAX to show office details
 */
function handleOfficeSelection(officeId) {
    if (officeId) {
        // Could fetch office details via AJAX here
        console.log('Selected office: ' + officeId);
    }
}

/**
 * Support Form Auto-Save to LocalStorage
 * Save form data in case of accidental refresh
 */
function initializeAutoSave() {
    const form = document.querySelector('.support-ticket-form');
    if (!form) return;

    const inputs = form.querySelectorAll('input[type="text"], textarea, select');
    const storageKey = 'support_form_data';
    const safeStorage = {
        get(key) {
            try {
                return window.localStorage ? window.localStorage.getItem(key) : null;
            } catch (error) {
                console.warn('Storage access blocked. Support form draft was not restored.', error);
                return null;
            }
        },
        set(key, value) {
            try {
                if (window.localStorage) {
                    window.localStorage.setItem(key, value);
                }
            } catch (error) {
                console.warn('Storage access blocked. Support form draft was not saved.', error);
            }
        },
        remove(key) {
            try {
                if (window.localStorage) {
                    window.localStorage.removeItem(key);
                }
            } catch (error) {
                console.warn('Storage access blocked. Support form draft could not be cleared.', error);
            }
        }
    };

    // Load saved data
    const savedData = safeStorage.get(storageKey);
    if (savedData) {
        try {
            const data = JSON.parse(savedData);
            Object.keys(data).forEach(fieldName => {
                const field = form.querySelector('[name="' + fieldName + '"]');
                if (field) {
                    field.value = data[fieldName];
                }
            });

            // Trigger character counter update
            const charCounters = form.querySelectorAll('.char-count');
            charCounters.forEach(counter => {
                const textarea = counter.previousElementSibling;
                if (textarea) {
                    textarea.dispatchEvent(new Event('input'));
                }
            });
        } catch (e) {
            console.warn('Failed to restore saved form data:', e);
        }
    }

    // Save form data on input
    inputs.forEach(input => {
        input.addEventListener('input', function() {
            const formData = {};
            inputs.forEach(field => {
                formData[field.name] = field.value;
            });
            safeStorage.set(storageKey, JSON.stringify(formData));
        });
    });

    // Clear saved data on successful submission
    form.addEventListener('submit', function() {
        safeStorage.remove(storageKey);
    });
}

// Initialize auto-save when form loads
document.addEventListener('DOMContentLoaded', function() {
    initializeAutoSave();
});
