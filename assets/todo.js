/* Each checkbox is saved independently. No private task state is kept in browser storage. */
(() => {
  document.querySelectorAll('[data-todo-config]').forEach(card => {
    if (card.dataset.todoReady) return; card.dataset.todoReady = '1';
    const config = JSON.parse(card.dataset.todoConfig), form = card.querySelector('[data-todo-form]');
    const fieldset = form.querySelector('fieldset'), feedback = form.querySelector('[data-todo-feedback]');
    const retry = form.querySelector('[data-todo-retry]'), toggle = card.querySelector('[data-todo-toggle]'), futureToggle = card.querySelector('[data-todo-future-toggle]');
    const rows = [...form.querySelectorAll('[data-todo-task]')], inputs = new Map(rows.map(r => [r.dataset.todoTask, r.querySelector('[data-todo-done]')]));
    const defaults = Object.fromEntries([...inputs].map(([key, input]) => [key, input.checked]));
    let state = config.state, queue = new Map(), pending = null, saving = false, reading = false, stopped = false, showDone = true, showFuture = true;
    const editable = !fieldset.disabled;
    const syncToggle = (button, shown, showLabel, hideLabel) => {
      button.setAttribute('aria-pressed', String(shown));
      button.title = shown ? hideLabel : showLabel;
      button.querySelector('i').className = shown ? 'bi bi-eye' : 'bi bi-eye-slash';
    };
    const sync = () => {
      const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Zurich', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
      let completed = 0;
      rows.forEach(row => {
        const dates = JSON.parse(row.dataset.taskDates), done = inputs.get(row.dataset.todoTask).checked;
        const overdue = !done && dates.milestone && dates.milestone < today;
        const reminder = !done && !overdue && dates.reminder && dates.reminder <= today;
        completed += Number(done); row.hidden = (!showDone && done) || (!showFuture && !!dates.start && dates.start > today);
        row.classList.toggle('done', done); row.classList.toggle('overdue', !!overdue); row.classList.toggle('reminder', !!reminder);
      });
      card.querySelector('[data-todo-count]').textContent = `${completed} / ${rows.length}`;
      syncToggle(toggle, showDone, config.labels.show, config.labels.hide);
      syncToggle(futureToggle, showFuture, config.labels.showFuture, config.labels.hideFuture);
    };
    toggle.addEventListener('click', () => { showDone = !showDone; sync(); });
    futureToggle.addEventListener('click', () => { showFuture = !showFuture; sync(); }); sync();
    if (!editable) return;
    const merge = next => {
      if (!next || !Number.isInteger(next.revision) || next.revision < state.revision) return;
      state = next;
      inputs.forEach((input, key) => { if (!queue.has(key)) input.checked = next.tasks[key] ?? defaults[key]; }); sync();
    };
    const fail = message => { feedback.textContent = message || config.labels.error; feedback.classList.add('error'); retry.hidden = stopped; };
    const request = async (url, options = {}) => {
      const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 15000);
      try {
        const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...options, signal: controller.signal });
        const body = await response.json().catch(() => ({})); return { response, body };
      } finally { clearTimeout(timer); }
    };
    const save = async () => {
      if (saving || stopped || !queue.size) return;
      if (!pending) {
        const [key, done] = queue.entries().next().value;
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        pending = { key, done, payload: { block: config.block, index: config.index, item: config.item, share: config.share, scope: config.scope,
          fingerprint: config.fingerprint, task_revision: state.task_revisions[key] || 0,
          mutation_id: [...bytes].map(v => v.toString(16).padStart(2, '0')).join(''), tasks: { [key]: done } } };
      }
      saving = true; retry.hidden = true; feedback.textContent = config.labels.saving; feedback.classList.remove('error');
      let proceed = false;
      try {
        const body = new FormData(); body.set('token', form.elements.token.value); body.set('payload', JSON.stringify(pending.payload));
        const result = await request(config.endpoint, { method: 'POST', headers: { Accept: 'application/json' }, body, keepalive: true });
        if (!result.response.ok) {
          if (result.response.status === 409 && result.body.state && !result.body.reload) {
            if (queue.get(pending.key) === pending.done) queue.delete(pending.key);
            pending = null; merge(result.body.state); fail(result.body.error); proceed = queue.size > 0; retry.hidden = !queue.size; return;
          }
          if (result.body.reload || [400, 401, 403].includes(result.response.status)) { stopped = true; fieldset.disabled = true; }
          throw new Error(result.body.error || config.labels.error);
        }
        if (!Number.isInteger(result.body.revision)) throw new Error(config.labels.error);
        if (queue.get(pending.key) === pending.done) queue.delete(pending.key);
        pending = null; merge(result.body); proceed = true;
        feedback.textContent = config.labels.saved;
      } catch (error) { fail(['AbortError', 'TypeError'].includes(error.name) ? config.labels.error : error.message); }
      finally { saving = false; if (proceed && queue.size) void save(); }
    };
    form.addEventListener('change', event => {
      const row = event.target.closest('[data-todo-task]'); if (!row || stopped) return;
      queue.set(row.dataset.todoTask, event.target.checked); sync(); void save();
    });
    form.addEventListener('submit', event => { event.preventDefault(); void save(); });
    const refresh = async () => {
      if (document.hidden || saving || reading || stopped || !navigator.onLine) return;
      if (queue.size) { void save(); return; }
      reading = true;
      try {
        const url = new URL(config.readEndpoint, location.href);
        for (const key of ['block', 'index', 'item', 'share', 'scope', 'fingerprint']) url.searchParams.set(key, config[key]);
        url.searchParams.set('revision', state.revision);
        const result = await request(url);
        if (result.body.reload || [401, 403].includes(result.response.status)) { stopped = true; fieldset.disabled = true; fail(result.body.error); }
        else if (result.response.ok && !result.body.unchanged) merge(result.body);
      } catch (_) { /* A later refresh retries; saved state remains visible. */ }
      finally { reading = false; }
    };
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { sync(); void refresh(); } });
    window.addEventListener('focus', refresh); window.addEventListener('online', () => { void save(); void refresh(); });
    window.addEventListener('beforeunload', event => { if (queue.size && !stopped) { event.preventDefault(); event.returnValue = ''; } });
    if (config.shared) setInterval(refresh, 10000);
    setInterval(() => { if (!document.hidden) sync(); }, 60000);
  });
})();
