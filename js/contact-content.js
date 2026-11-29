document.addEventListener('DOMContentLoaded', async () => {
  try {
    const response = await fetch('/mau_sdss/get-contact-settings.php', { credentials: 'same-origin', cache: 'no-store' });
    const payload = await response.json();
    if (!payload.success || !payload.settings) return;

    const settings = payload.settings;
    document.querySelectorAll('[data-setting]').forEach((element) => {
      const key = element.dataset.setting;
      if (Object.prototype.hasOwnProperty.call(settings, key)) element.textContent = settings[key];
    });
    document.querySelectorAll('[data-setting-attr]').forEach((element) => {
      const [attribute, key] = element.dataset.settingAttr.split(':');
      if (attribute && key && Object.prototype.hasOwnProperty.call(settings, key)) element.setAttribute(attribute, settings[key]);
    });
    document.querySelectorAll('[data-phone-setting]').forEach((element) => {
      const phone = settings[element.dataset.phoneSetting];
      if (phone) element.dataset.phone = phone;
    });
    if (settings.contact_document_title) document.title = settings.contact_document_title;
  } catch (error) {
    console.warn('Contact content settings could not be loaded.', error);
  }
});
