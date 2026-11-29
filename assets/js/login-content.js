document.addEventListener('DOMContentLoaded', async () => {
  try {
    const response = await fetch('/mau_sdss/get-login-settings.php', { credentials: 'same-origin', cache: 'no-store' });
    const payload = await response.json();
    if (!payload.success || !payload.settings) return;

    const settings = payload.settings;
    window.loginContent = settings;
    document.querySelectorAll('[data-setting]').forEach((element) => {
      const key = element.dataset.setting;
      if (Object.prototype.hasOwnProperty.call(settings, key)) element.textContent = settings[key];
    });
    document.querySelectorAll('[data-setting-attr]').forEach((element) => {
      const [attribute, key] = element.dataset.settingAttr.split(':');
      if (attribute && key && Object.prototype.hasOwnProperty.call(settings, key)) element.setAttribute(attribute, settings[key]);
    });
    if (settings.login_document_title) document.title = settings.login_document_title;
  } catch (error) {
    console.warn('Login content settings could not be loaded.', error);
  }
});
