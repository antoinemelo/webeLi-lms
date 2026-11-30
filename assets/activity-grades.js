(() => {
  const form = document.querySelector('[data-activity-grades]');
  if (!form) return;
  const status = form.querySelector('[data-grade-status]');
  const elements = [...form.querySelectorAll('[data-grade-row]')];
  const rows = () => elements.map(row => ({
    enrollment: Number(row.dataset.gradeRow),
    score: row.querySelector('[data-grade-score]').value,
    note: row.querySelector('[data-grade-note]').value,
    included: row.querySelector('[data-grade-included]')?.checked ?? true,
  }));
  let original = JSON.stringify(rows()), saving = false;
  const dirty = () => JSON.stringify(rows()) !== original;
  const setScore = (row, value) => {
    row.querySelector('[data-grade-score]').value = value;
    row.querySelectorAll('[data-grade-choice]').forEach(choice => { choice.checked = choice.value === value; });
  };
  const clearStatus = () => { status.textContent = ''; status.className = ''; };
  elements.forEach(row => {
    row.querySelectorAll('[data-grade-choice]').forEach(choice => {
      choice.addEventListener('change', () => {
        if (saving || !choice.checked) return;
        setScore(row, choice.value); clearStatus();
      });
    });
    row.querySelector('[data-grade-clear]')?.addEventListener('click', () => {
      if (saving || row.querySelector('[data-grade-score]').disabled) return;
      setScore(row, ''); clearStatus();
    });
  });
  form.querySelectorAll('[data-grade-all]').forEach(button => {
    button.addEventListener('click', () => {
      if (saving) return;
      elements.forEach(row => {
        const input = row.querySelector('[data-grade-score]');
        if (!input.disabled) setScore(row, button.dataset.gradeAll);
      });
      clearStatus();
    });
  });
  window.addEventListener('beforeunload', event => {
    if (dirty() || saving) { event.preventDefault(); event.returnValue = ''; }
  });
  document.addEventListener('click', event => {
    const link = event.target.closest('a[href]');
    if (!link || link.target === '_blank' || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const url = new URL(link.href, location.href);
    if (url.pathname === location.pathname && url.search === location.search && url.hash) return;
    if (saving || (dirty() && !window.confirm(form.dataset.leaveMessage))) { event.preventDefault(); event.stopImmediatePropagation(); }
    else if (dirty()) original = JSON.stringify(rows());
  }, true);
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (saving || !form.reportValidity()) return;
    const data = new FormData(form);
    data.set('snapshot', form.dataset.snapshot);
    data.set('rows', JSON.stringify(rows()));
    saving = true; status.textContent = '';
    const controls = [...form.querySelectorAll('input,textarea,select,button')].filter(control => !control.disabled);
    controls.forEach(control => { control.disabled = true; });
    try {
      const response = await fetch(location.href, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (!response.ok || !result.snapshot || !Array.isArray(result.rows)) throw new Error(result.error || form.dataset.errorMessage);
      const saved = new Map(result.rows.map(row => [row.enrollment, row]));
      for (const row of elements) {
        const value = saved.get(Number(row.dataset.gradeRow));
        setScore(row, value.score);
        row.querySelector('[data-grade-note]').value = value.note;
        const inclusion = row.querySelector('[data-grade-included]');
        if (inclusion) inclusion.checked = value.included;
        if (value.state !== null) row.querySelector('[data-grade-state]').textContent = value.state;
        row.querySelector('[data-grade-date]').textContent = value.date;
      }
      form.dataset.snapshot = result.snapshot; original = JSON.stringify(rows());
      status.textContent = form.dataset.savedMessage; status.className = 'alert alert-success';
    } catch (error) {
      status.textContent = error.message === 'Failed to fetch' ? form.dataset.errorMessage : error.message;
      status.className = 'alert alert-danger';
    } finally { saving = false; controls.forEach(control => { control.disabled = false; }); }
  });
})();
