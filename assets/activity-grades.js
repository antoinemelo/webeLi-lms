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
  const sortSelect = form.querySelector('[data-grade-sort-select]');
  const sortDirection = form.querySelector('[data-grade-sort-direction]');
  const sortDirectionAction = sortDirection?.getAttribute('aria-label');
  const collator = new Intl.Collator(document.body.dataset.language || 'fr', { sensitivity: 'base', numeric: true });
  let sortKey = 'first', ascending = true;
  const numericValue = value => {
    const text = value.trim().replace(',', '.');
    return text !== '' && Number.isFinite(Number(text)) ? Number(text) : null;
  };
  const sortValue = row => {
    if (['first', 'last', 'class'].includes(sortKey)) return row.dataset[`grade${sortKey[0].toUpperCase()}${sortKey.slice(1)}`].trim();
    if (sortKey === 'state') return row.querySelector('[data-grade-state]').textContent.trim();
    if (sortKey === 'date') return row.querySelector('[data-grade-date]').dataset.gradeDate;
    if (sortKey === 'score') return numericValue(row.querySelector('[data-grade-score]').value);
    if (sortKey === 'note') return row.querySelector('[data-grade-note]').value.trim();
    const scores = [...row.querySelectorAll('[data-grade-quiz-score]')].map(score => numericValue(score.dataset.gradeQuizScore)).filter(score => score !== null);
    return scores.length ? scores.reduce((total, score) => total + score, 0) / scores.length : null;
  };
  const sortRows = () => {
    if (!elements.length) return;
    const sorted = elements.map(row => ({ row, value: sortValue(row) })).sort((a, b) => {
      const aEmpty = a.value === null || a.value === '', bEmpty = b.value === null || b.value === '';
      // Missing results always follow filled values; zero remains a valid result.
      if (aEmpty !== bEmpty) return aEmpty ? 1 : -1;
      const comparison = aEmpty ? 0 : typeof a.value === 'number' ? a.value - b.value : collator.compare(a.value, b.value);
      return comparison * (ascending ? 1 : -1)
        || collator.compare(a.row.dataset.gradeFirst, b.row.dataset.gradeFirst)
        || collator.compare(a.row.dataset.gradeLast, b.row.dataset.gradeLast)
        || Number(a.row.dataset.gradeRow) - Number(b.row.dataset.gradeRow);
    });
    const parent = elements[0].parentElement, fragment = document.createDocumentFragment();
    sorted.forEach(({ row }) => fragment.append(row));
    parent.append(fragment);
    sortSelect.value = sortKey;
    const directionLabel = ascending ? sortDirection.dataset.ascending : sortDirection.dataset.descending;
    sortDirection.querySelector('span').textContent = directionLabel;
    sortDirection.querySelector('i').className = `bi ${ascending ? 'bi-sort-up' : 'bi-sort-down'}`;
    sortDirection.setAttribute('aria-label', `${directionLabel} · ${sortDirectionAction}`);
    form.querySelectorAll('[data-grade-column]').forEach(column => {
      const active = column.dataset.gradeColumn.split(' ').includes(sortKey);
      if (active) column.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
      else column.removeAttribute('aria-sort');
      column.querySelector('i').className = `bi ${active ? (ascending ? 'bi-arrow-up' : 'bi-arrow-down') : 'bi-arrow-down-up'}`;
    });
  };
  sortSelect?.addEventListener('change', () => { sortKey = sortSelect.value; ascending = true; sortRows(); });
  sortDirection?.addEventListener('click', () => { ascending = !ascending; sortRows(); });
  form.querySelectorAll('[data-grade-sort]').forEach(button => button.addEventListener('click', () => {
    ascending = sortKey === button.dataset.gradeSort ? !ascending : true;
    sortKey = button.dataset.gradeSort; sortRows();
  }));
  // Reorder existing nodes only: inputs, listeners and the canonical save order survive sorting.
  sortRows();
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
        row.querySelector('[data-grade-date]').dataset.gradeDate = value.sort_date || '';
      }
      form.dataset.snapshot = result.snapshot; original = JSON.stringify(rows());
      sortRows();
      status.textContent = form.dataset.savedMessage; status.className = 'alert alert-success';
    } catch (error) {
      status.textContent = error.message === 'Failed to fetch' ? form.dataset.errorMessage : error.message;
      status.className = 'alert alert-danger';
    } finally { saving = false; controls.forEach(control => { control.disabled = false; }); }
  });
})();
