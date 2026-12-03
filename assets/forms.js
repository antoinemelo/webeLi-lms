(() => {
  'use strict';
  const cleanNumberText = value => value.replace(/[\u00a0\u202f]/g, ' ').trim();
  const digits = value => value.replace(/[^0-9]/g, '');
  const maskedNumber = (value, mask) => {
    const count = [...mask].filter(c => c === '#').length;
    let number;
    if (/^[0-9]+$/.test(value) && value.length === count) number = value;
    else {
      const pattern = new RegExp('^' + mask.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/#/g, '([0-9])') + '$');
      const match = value.match(pattern);
      if (!match || match[0].length !== value.length) return null;
      number = match.slice(1).join('');
    }
    let position = 0;
    return mask.replace(/#/g, () => number[position++]);
  };
  // Shared, local-only autocomplete for phone prefixes and email domains.
  const autocomplete = (input, list, options, matches, choose, label = null) => {
    if (!list) return () => {};
    let visible = [], active = -1;
    const hide = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); active = -1; };
    const highlight = () => {
      options.forEach(option => option.setAttribute('aria-selected', String(option === visible[active])));
      if (visible[active]) { input.setAttribute('aria-activedescendant', visible[active].id); visible[active].scrollIntoView({ block: 'nearest' }); }
      else input.removeAttribute('aria-activedescendant');
    };
    const suggest = () => {
      visible = options.filter(matches);
      options.forEach(option => { option.hidden = !visible.includes(option); if (label) option.textContent = label(option); });
      active = -1; highlight(); list.hidden = !visible.length; input.setAttribute('aria-expanded', String(visible.length > 0));
    };
    const pick = option => { choose(option); hide(); };
    input.addEventListener('input', event => { if (!event.isComposing) suggest(); });
    input.addEventListener('compositionend', suggest);
    input.addEventListener('focus', suggest); input.addEventListener('blur', hide);
    input.addEventListener('keydown', event => {
      if (event.isComposing) return;
      if (event.key === 'Escape') { event.preventDefault(); hide(); }
      else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault(); if (list.hidden) suggest();
        if (visible.length) { active = active < 0 ? (event.key === 'ArrowDown' ? 0 : visible.length - 1) : (active + (event.key === 'ArrowDown' ? 1 : -1) + visible.length) % visible.length; highlight(); }
      } else if (event.key === 'Enter' && !list.hidden && visible.length) { event.preventDefault(); pick(visible[active < 0 ? 0 : active]); }
    });
    options.forEach(option => { option.addEventListener('pointerdown', event => event.preventDefault()); option.addEventListener('click', () => pick(option)); });
    return hide;
  };
  document.querySelectorAll('[data-questionnaire]').forEach(form => {
    if (form.dataset.bound) return;
    form.dataset.bound = '1';
    const scalarFields = [...form.querySelectorAll('[data-scalar-precision]')].map(field => {
      const normalize = () => {
        field.setCustomValidity('');
        if (!field.value) return field.checkValidity();
        // Count significant decimal places, including scientific notation, without float rounding.
        const value = field.value.replace(',', '.').replace(/^([+-]?)\./, (_, sign) => sign + '0.').replace(/\.(?=[eE]|$)/, '');
        const match = value.match(/^[+-]?([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/);
        if (match) {
          const fraction = match[2] || '', exponent = Number(match[3] || 0);
          const trailingZeros = (match[1] + fraction).match(/0*$/)[0].length;
          const places = /^0+$/.test(match[1] + fraction) ? 0 : Math.max(0, fraction.length - exponent - trailingZeros);
          if (places > Number(field.dataset.scalarPrecision)) field.setCustomValidity(field.dataset.precisionError);
        } else field.setCustomValidity(field.dataset.precisionError);
        return field.checkValidity();
      };
      field.addEventListener('input', normalize); field.addEventListener('blur', normalize);
      return { normalize, field };
    });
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
    const numberFields = [...form.querySelectorAll('[data-number-field]')].map(group => {
      const field = group.querySelector('[data-number-value]'), prefixInput = group.querySelector('[data-affix-input]');
      const options = [...group.querySelectorAll('[data-affix-option]')], list = group.querySelector('[role=listbox]');
      const phone = group.dataset.numberKind === 'telephone', mask = group.dataset.numberMask;
      const prefixes = options.length ? options.map(option => option.dataset.affixOption) : [group.dataset.numberPrefix];
      const hint = () => {
        const target = group.querySelector('[data-number-hint]');
        if (!target) return;
        const prefix = phone && prefixes.includes(prefixInput.value) ? prefixInput.value : group.dataset.numberPrefix;
        const example = prefix + (phone ? ' ' : '') + mask.replace(/#/g, '0');
        target.textContent = group.dataset.numberExampleLabel.replace(':example', example);
      };
      const hide = autocomplete(prefixInput, list, options,
        option => option.dataset.affixOption.replace(/\s/g, '').startsWith(prefixInput.value.replace(/\s/g, '')),
        option => { prefixInput.value = option.dataset.affixOption; prefixInput.setCustomValidity(''); field.setCustomValidity(''); hint(); field.focus(); });
      prefixInput?.addEventListener('input', () => { prefixInput.setCustomValidity(''); field.setCustomValidity(''); hint(); });
      const normalize = () => {
        field.setCustomValidity(''); prefixInput?.setCustomValidity('');
        let value = cleanNumberText(field.value), prefix = phone ? cleanNumberText(prefixInput.value).replace(/\s+/g, ' ') : group.dataset.numberPrefix;
        if (value === '') {
          field.value = ''; if (phone) prefixInput.value = prefix;
          if (!field.required && (!phone || prefix === '' || prefixes.includes(prefix))) return true;
          if (field.required) return field.checkValidity();
        }
        if (phone) {
          if (value.startsWith('+') && /^\+[0-9 .()/\-]+$/.test(value)) {
            const full = digits(value);
            const match = [...prefixes].sort((a, b) => digits(b).length - digits(a).length).find(option => full.startsWith(digits(option)));
            if (match) { prefix = match; prefixInput.value = match; value = full.slice(digits(match).length); hide(); }
          }
          if (!prefixes.includes(prefix)) {
            prefixInput.setCustomValidity(group.dataset.prefixError); return false;
          }
          prefixInput.value = prefix;
          if (value.startsWith('+')) value = ''; // An unrecognised international prefix is never silently removed.
          value = mask ? maskedNumber(value, mask) : (/^[0-9(][0-9 .()/\-]*$/.test(value) ? digits(value) : null);
          if (!value || digits(prefix).length + digits(value).length > 15) value = null;
        } else {
          const formatted = maskedNumber(value, mask);
          value = formatted ?? (prefix && value.startsWith(prefix) ? maskedNumber(value.slice(prefix.length), mask) : null);
        }
        if (value === null) { field.setCustomValidity(group.dataset.numberError); return false; }
        field.value = value; hint(); return true;
      };
      field.addEventListener('input', () => { field.setCustomValidity(''); prefixInput?.setCustomValidity(''); });
      field.addEventListener('blur', normalize);
      return { normalize, field, prefixInput };
    });
    const emailFields = [...form.querySelectorAll('[data-email-field]')].map(group => {
      const field = group.querySelector('[data-email-value]'), list = group.querySelector('[role=listbox]');
      const options = [...group.querySelectorAll('[data-email-domain]')], domains = options.map(option => option.dataset.emailDomain);
      const freeLabel = options.find(option => option.dataset.emailDomain === '@')?.textContent;
      autocomplete(field, list, options, option => {
        const at = field.value.lastIndexOf('@');
        return at >= 0 && option.dataset.emailDomain.startsWith(field.value.slice(at).toLowerCase());
      }, option => {
        if (option.dataset.emailDomain !== '@') field.value = field.value.slice(0, field.value.lastIndexOf('@')) + option.dataset.emailDomain;
        field.setCustomValidity(''); field.focus();
      }, option => option.dataset.emailDomain === '@' ? freeLabel : field.value.slice(0, Math.max(0, field.value.lastIndexOf('@'))) + option.dataset.emailDomain);
      const normalize = () => {
        field.setCustomValidity(''); field.value = field.value.trim();
        if (!field.value && !field.required) return true;
        if (!field.checkValidity()) return false;
        const at = field.value.lastIndexOf('@'), domain = field.value.slice(at).toLowerCase();
        if (at < 1 || (!domains.includes('@') && !domains.includes(domain))) { field.setCustomValidity(group.dataset.emailError); return false; }
        field.value = field.value.slice(0, at) + domain; return true;
      };
      field.addEventListener('input', () => field.setCustomValidity('')); field.addEventListener('blur', normalize);
      return { normalize, field };
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const button = form.querySelector('button[type="submit"]');
      if (button.disabled) return;
      for (const group of [...numberFields, ...emailFields, ...scalarFields]) {
        if (!group.normalize()) { (group.prefixInput && !group.prefixInput.checkValidity() ? group.prefixInput : group.field).reportValidity(); return; }
      }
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
