(() => {
  'use strict';
  document.querySelectorAll('[data-questionnaire]').forEach(form => {
    if (form.dataset.bound) return;
    form.dataset.bound = '1';
    form.querySelectorAll('[data-uppercase]').forEach(field => {
      const uppercase = () => {
        const value = field.value, start = field.selectionStart, end = field.selectionEnd;
        const normalized = value.toUpperCase();
        if (normalized === value) return;
        const direction = field.selectionDirection;
        field.value = normalized;
        if (start !== null && end !== null) field.setSelectionRange(value.slice(0, start).toUpperCase().length, value.slice(0, end).toUpperCase().length, direction);
      };
      field.addEventListener('input', event => { if (!event.isComposing) uppercase(); });
      field.addEventListener('compositionend', uppercase);
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const button = form.querySelector('button[type="submit"]');
      if (button.disabled) return;
      for (const group of form.querySelectorAll('[data-required-choices]')) {
        const first = group.querySelector('input');
        first.setCustomValidity(group.querySelector(':checked') ? '' : 'Sélectionnez au moins une réponse');
        group.addEventListener('change', () => first.setCustomValidity(''), { once: true });
        if (!first.reportValidity()) return;
      }
      if (!confirm(form.dataset.confirm)) return;
      const status = form.querySelector('[data-questionnaire-status]');
      button.disabled = true;
      status.textContent = '';
      try {
        const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, cache: 'no-store' });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(result.error || form.dataset.error);
        const message = document.createElement('p');
        message.className = 'alert alert-success'; message.setAttribute('role', 'status');
        message.textContent = result.message;
        form.replaceWith(message);
      } catch (error) { status.textContent = error.message || form.dataset.error; button.disabled = false; }
    });
  });
})();
