const LANGUAGE_STORAGE_KEY = 'mau_selected_language';
const DEFAULT_LANGUAGE = 'en';
const DICTIONARY_FILES = {
  en: '/mau_sdss/en.json',
  am: '/mau_sdss/am.json'
};

const safeStorage = {
  get(key) {
    try {
      return window.localStorage ? window.localStorage.getItem(key) : null;
    } catch (error) {
      console.warn('Storage access blocked. Language preference was not loaded.', error);
      return null;
    }
  },
  set(key, value) {
    try {
      if (window.localStorage) {
        window.localStorage.setItem(key, value);
      }
    } catch (error) {
      console.warn('Storage access blocked. Language preference could not be saved.', error);
    }
  }
};

function setActiveLanguageButtons(selectedLang) {
  document.querySelectorAll('.lang-toggle').forEach((button) => {
    const isActive = button.dataset.lang === selectedLang;
    button.classList.toggle('active', isActive);
    button.setAttribute('aria-pressed', String(isActive));
  });
}

function updateLanguageToggleLabels() {
  document.querySelectorAll('.lang-toggle').forEach((button) => {
    if (button.dataset.lang === 'en') {
      button.textContent = 'English';
    } else if (button.dataset.lang === 'am') {
      button.textContent = 'አማርኛ';
    }
  });
}

function updateDocumentLanguage(lang) {
  document.documentElement.lang = lang;
}

function isStudentDashboardPage() {
  return /\/student\//.test(window.location.pathname) || document.body.classList.contains('student-dashboard');
}

function updateTextContent(messages) {
  document.querySelectorAll('[data-i18n]').forEach((element) => {
    const key = element.dataset.i18n;
    const text = messages[key];
    if (!text) {
      return;
    }

    if (element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement) {
      element.placeholder = text;
      return;
    }

    element.innerHTML = text;
  });

  document.querySelectorAll('[data-i18n-placeholder]').forEach((element) => {
    const key = element.dataset.i18nPlaceholder;
    const text = messages[key];
    if (text && element instanceof HTMLInputElement) {
      element.placeholder = text;
    }
  });
}

async function loadDictionary(lang) {
  const path = DICTIONARY_FILES[lang] || DICTIONARY_FILES[DEFAULT_LANGUAGE];
  try {
    const response = await fetch(path, { cache: 'no-store' });
    if (!response.ok) {
      throw new Error(`Dictionary load failed: ${response.status}`);
    }
    return response.json();
  } catch (e) {
    console.warn('Language dictionary could not be loaded:', e);
    if (lang !== DEFAULT_LANGUAGE) {
      return loadDictionary(DEFAULT_LANGUAGE);
    }
    return {};
  }
}

async function syncLanguageWithServer(lang) {
  try {
    await fetch(`/mau_sdss/lang_switch.php?lang=${encodeURIComponent(lang)}`, {
      method: 'GET',
      credentials: 'same-origin'
    });
  } catch (e) {
    console.warn('Could not update server language session:', e);
  }
}

function ensureLanguageSwitcher() {
  document.querySelectorAll('.nav-links').forEach((nav) => {
    if (!nav.querySelector('.lang-switcher')) {
      const switcher = document.createElement('div');
      switcher.className = 'lang-switcher';
      switcher.setAttribute('aria-label', 'Language switcher');
      switcher.innerHTML = `
        <button type="button" class="lang-toggle" data-lang="en">EN</button>
        <button type="button" class="lang-toggle" data-lang="am">AM</button>
      `;
      nav.appendChild(switcher);
    }
  });
}

function attachLanguageSwitcherEvents() {
  document.querySelectorAll('.lang-toggle').forEach((button) => {
    button.addEventListener('click', async () => {
      const selectedLang = button.dataset.lang;
      await setLanguage(selectedLang);
    });
  });
}

async function setLanguage(lang, options = { persist: true, serverSync: true }) {
  if (!DictionaryExists(lang)) {
    lang = DEFAULT_LANGUAGE;
  }

  const messages = await loadDictionary(lang);
  updateTextContent(messages);
  updateDocumentLanguage(lang);
  setActiveLanguageButtons(lang);
  window.currentLanguageMessages = messages;
  document.dispatchEvent(new CustomEvent('languageChanged', { detail: { lang } }));

  if (options.persist) {
    safeStorage.set(LANGUAGE_STORAGE_KEY, lang);
  }

  if (options.serverSync) {
    await syncLanguageWithServer(lang);
  }
}

function DictionaryExists(lang) {
  return Object.prototype.hasOwnProperty.call(DICTIONARY_FILES, lang);
}

async function getServerLanguage() {
  try {
    const response = await fetch('/mau_sdss/lang_switch.php?current=1', {
      method: 'GET',
      credentials: 'same-origin'
    });
    if (!response.ok) {
      throw new Error('Server language check failed');
    }
    const data = await response.json();
    if (data && data.lang) {
      return data.lang;
    }
  } catch (e) {
    console.warn('Server language request failed:', e);
  }
  return null;
}

async function initializeLanguage() {
  ensureLanguageSwitcher();
  attachLanguageSwitcherEvents();

  const urlParams = new URLSearchParams(window.location.search);
  const urlLang = urlParams.get('lang');
  const savedLang = safeStorage.get(LANGUAGE_STORAGE_KEY);
  const serverLang = await getServerLanguage();

  let lang = DEFAULT_LANGUAGE;
  if (isStudentDashboardPage()) {
    safeStorage.set(LANGUAGE_STORAGE_KEY, DEFAULT_LANGUAGE);
    lang = DEFAULT_LANGUAGE;
  } else if (urlLang && DictionaryExists(urlLang)) {
    lang = urlLang;
  } else if (savedLang && DictionaryExists(savedLang)) {
    lang = savedLang;
  } else if (serverLang && DictionaryExists(serverLang)) {
    lang = serverLang;
  }

  updateLanguageToggleLabels();
  await setLanguage(lang, { persist: true, serverSync: Boolean(serverLang) });
}

window.addEventListener('DOMContentLoaded', () => {
  initializeLanguage();
});
