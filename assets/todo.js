/* Personal checklist: one explicit save, no polling and no browser persistence. */
(() => {
  document.querySelectorAll('[data-todo-config]').forEach(card => {
    if (card.dataset.todoReady) return;
    card.dataset.todoReady = '1';
    const config = JSON.parse(card.dataset.todoConfig), form = card.querySelector('[data-todo-form]');
    const fieldset = form.querySelector('fieldset'), feedback = form.querySelector('[data-todo-feedback]');
    const rows = [...form.querySelectorAll('[data-todo-task]')];
    let dirty = false, pending = null, busy = false;
    const dateLabel = value => value ? value.split('-').reverse().join('.') : '';
    const today = () => new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Zurich', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
    const sync = () => {
      let completed = 0;
      const currentDate = today();
      rows.forEach(row => {
        const template = JSON.parse(row.dataset.taskDates), done = row.querySelector('[data-todo-done]').checked;
        completed += Number(done);
        const dates = template;
        const overdue = !done && dates.milestone && dates.milestone < currentDate;
        const reminder = !done && !overdue && dates.reminder && dates.reminder <= currentDate;
        row.classList.toggle('done', done); row.classList.toggle('overdue', !!overdue); row.classList.toggle('reminder', !!reminder);
        row.querySelector('[data-todo-date-status]').textContent = done ? config.labels.done
          : overdue ? `${config.labels.overdue} · ${dateLabel(dates.milestone)}`
          : reminder ? `${config.labels.reminder} · ${dateLabel(dates.reminder)}`
          : dateLabel(dates.milestone || dates.reminder || dates.start);
      });
      card.querySelector('[data-todo-count]').textContent = `${completed} / ${rows.length}`;
    };
    sync();
    if (fieldset.disabled) return;
    form.addEventListener('input', event => {
      dirty = true; pending = null; feedback.textContent = config.labels.dirty; feedback.classList.remove('error'); sync();
    });
    form.addEventListener('submit', async event => {
      event.preventDefault(); if (busy) return;
      if (!pending) {
        const tasks = Object.fromEntries(rows.map(row => [row.dataset.todoTask, row.querySelector('[data-todo-done]').checked]));
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        pending = { block: config.block, index: config.index, item: config.item, share: config.share,
          fingerprint: config.fingerprint, revision: config.revision, mutation_id: [...bytes].map(v => v.toString(16).padStart(2, '0')).join(''), tasks };
      }
      busy = true; fieldset.disabled = true;
      const button = form.querySelector('[type=submit]'); button.disabled = true;
      feedback.textContent = config.labels.saving; feedback.classList.remove('error');
      try {
        const body = new FormData(); body.set('token', form.elements.token.value); body.set('payload', JSON.stringify(pending));
        const response = await fetch(config.endpoint, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' }, body });
        const result = await response.json().catch(() => ({}));
        if (!response.ok || !Number.isInteger(result.revision)) throw new Error(result.error || config.labels.error);
        config.revision = result.revision; pending = null; dirty = false; feedback.textContent = config.labels.saved;
      } catch (error) { feedback.textContent = error.message === 'Failed to fetch' ? config.labels.error : (error.message || config.labels.error); feedback.classList.add('error'); }
      finally { busy = false; fieldset.disabled = false; button.disabled = false; }
    });
    window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) sync(); });
    setInterval(() => { if (!document.hidden) sync(); }, 60000);
  });
})();
