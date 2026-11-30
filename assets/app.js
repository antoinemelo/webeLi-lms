const enhanceBootstrap = (root = document) => {
  root.querySelectorAll('.button').forEach((button) => {
    button.classList.add('btn');
    if (button.classList.contains('primary')) button.classList.add('btn-dark');
    if (button.classList.contains('secondary')) button.classList.add('btn-outline-secondary');
  });

  root.querySelectorAll('select').forEach((select) => select.classList.add('form-select'));
  root.querySelectorAll('textarea').forEach((textarea) => textarea.classList.add('form-control'));
  root.querySelectorAll('input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not(.title-input):not(.summary-input):not(.pathway-position-input)')
    .forEach((input) => input.classList.add('form-control'));
};

let i18n = {};
try {
  i18n = JSON.parse(document.body.dataset.i18n || '{}');
} catch (_) {
  i18n = {};
}
const ui = (key, fallback) => i18n[key] || fallback;
const locale = document.body.dataset.language || 'fr';

enhanceBootstrap();

// Native POST navigation stays in charge; ignore repeated clicks while it runs.
const releaseActions = document.querySelector('[data-release-actions]');
if (releaseActions) {
  let pending = false;
  const status = document.createElement('span');
  status.className = 'small text-secondary';
  status.setAttribute('role', 'status');
  releaseActions.append(status);
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!form.matches?.('[data-release-form]') || event.defaultPrevented) return;
    if (pending) { event.preventDefault(); return; }
    pending = true;
    form.setAttribute('aria-busy', 'true');
    status.textContent = form.elements.action.value === 'superadmin_check_update'
      ? ui('release_checking', 'Vérification de la version…') : ui('release_installing', 'Installation de la mise à jour…');
    releaseActions.querySelectorAll('button:not(:disabled)').forEach((button) => {
      button.dataset.releaseDisabled = '1'; button.disabled = true;
    });
  });
  window.addEventListener('pageshow', () => {
    pending = false; status.textContent = '';
    releaseActions.querySelectorAll('[aria-busy]').forEach((form) => form.removeAttribute('aria-busy'));
    releaseActions.querySelectorAll('[data-release-disabled]').forEach((button) => {
      button.disabled = false; delete button.dataset.releaseDisabled;
    });
  });
}

const studentProgress = document.querySelector('[data-student-progress]');
if (studentProgress) {
  const toggle = studentProgress.querySelector('[data-student-progress-toggle]');
  const content = document.getElementById(toggle.getAttribute('aria-controls'));
  // Remember one choice per account and installation, across all courses.
  const storageKey = `liike:student-progress:${location.pathname}:${document.body.dataset.userId}`;
  const setOpen = (open) => {
    toggle.setAttribute('aria-expanded', String(open));
    content.hidden = !open;
  };
  const restore = () => {
    try { setOpen(localStorage.getItem(storageKey) === 'open'); }
    catch (_) { /* Keep the current state when browser storage is unavailable. */ }
  };
  toggle.addEventListener('click', () => {
    const open = toggle.getAttribute('aria-expanded') !== 'true';
    setOpen(open);
    try { localStorage.setItem(storageKey, open ? 'open' : 'closed'); } catch (_) {}
  });
  restore();
  window.addEventListener('pageshow', restore);
  window.addEventListener('storage', (event) => {
    if (event.key === storageKey || event.key === null) restore();
  });
}

const installedPwa = window.matchMedia('(display-mode: standalone)').matches
  || window.matchMedia('(display-mode: fullscreen)').matches
  || window.navigator.standalone === true;

// Only installed applications request remembered login. The cookie itself is HttpOnly.
const sessionRequest = async (url, options = {}, allowCsrfRefresh = false) => {
  const controller = new AbortController();
  const timeout = window.setTimeout(() => controller.abort(), 10000);
  try {
    const response = await fetch(url, { ...options, signal: controller.signal });
    if (allowCsrfRefresh && response.status === 403) return { response, result: null };
    return { response, result: await response.json() };
  } finally { window.clearTimeout(timeout); }
};
let pwaResumePromise = null;
const resumePwaSession = (expectedUserId = 0, suppliedStatus = null) => {
  if (!installedPwa) return Promise.resolve(null);
  if (pwaResumePromise) return pwaResumePromise;
  pwaResumePromise = (async () => {
    try {
      let status = suppliedStatus;
      for (let attempt = 0; attempt < 2; attempt++) {
        status ||= (await sessionRequest('?view=session-status', {
          credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
        })).result;
        if (status.authenticated) return !expectedUserId || status.user_id === expectedUserId ? status : null;
        if (!status.resume_csrf) return null;
        const { response, result } = await sessionRequest('.', {
          method: 'POST', credentials: 'same-origin', cache: 'no-store',
          headers: { Accept: 'application/json' },
          body: new URLSearchParams({ action: 'pwa_resume', pwa_mode: '1', token: status.resume_csrf, expected_user_id: String(expectedUserId) }),
        }, true);
        // Concurrent polls can create a newer PHP session while an expired one is resumed.
        // Obtain its CSRF token once, retaining the expected person and every server check.
        if (response.status === 403 && attempt === 0) { status = null;continue; }
        if (!response.ok) return null;
        return result.authenticated === true ? result : null;
      }
      return null;
    } catch (_) { return null; }
    finally { pwaResumePromise = null; }
  })();
  return pwaResumePromise;
};

if (installedPwa) {
  document.querySelectorAll('[data-pwa-login-option]').forEach((option) => {
    option.hidden = false;
    option.querySelectorAll('input').forEach((input) => { input.disabled = false; });
  });
  const loginForm = document.querySelector('[data-pwa-login="identifier"]');
  if (loginForm && !new URLSearchParams(location.search).has('restart_login')) {
    // A pending teacher-password step or a person already entering credentials takes precedence.
    let interacting = false, resuming = false, retryRequested = false, navigating = false;
    loginForm.addEventListener('input', () => { interacting = true; });
    loginForm.addEventListener('submit', () => { interacting = true; });
    const resumeOnArrival = async () => {
      if (interacting || navigating) return;
      if (resuming) { retryRequested = true; return; }
      resuming = true;
      try {
        const result = await resumePwaSession();
        if (!result) return;
        if (result.csrf) loginForm.querySelectorAll('input[name=token]').forEach((input) => { input.value = result.csrf; });
        if (interacting) return;
        navigating = true;
        const view = new URLSearchParams(location.search).get('view');
        if (view && !['login', 'session-status'].includes(view)) location.reload();
        else location.replace(result.location || '?view=login');
      } finally {
        resuming = false;
        if (retryRequested) { retryRequested = false; void resumeOnArrival(); }
      }
    };
    // A mobile app may reopen a suspended page before its network is ready.
    // Retry when the page or connection returns, without interrupting manual login.
    window.addEventListener('pageshow', resumeOnArrival);
    window.addEventListener('focus', resumeOnArrival);
    window.addEventListener('online', resumeOnArrival);
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) void resumeOnArrival();
    });
    void resumeOnArrival();
  }
}

// Uploaded PDFs use the same closable reader as generated PDFs on phones/tablets and in the PWA.
{
  const pdfLinks = Array.from(document.querySelectorAll('.reader-pdf-download, .file-card[href], .reader a[href]')).filter((link) => {
    if (link.matches('.reader-pdf-download')) return true;
    try { return /\.pdf$/i.test(new URL(link.href, document.baseURI).pathname); } catch (_) { return false; }
  });
  if (pdfLinks.length > 0) {
    let pdfJsPromise = null;
    let overlay = null;
    let pages = null;
    let loading = null;
    let message = null;
    let status = null;
    let title = null;
    let closeButton = null;
    let shareButton = null;
    let downloadLink = null;
    let retryButton = null;
    let currentLink = null;
    let currentFile = null;
    let objectUrl = null;
    let loadingTask = null;
    let pdfDocument = null;
    let fetchController = null;
    let requestNumber = 0;
    let viewerHistoryActive = false;

    const progressLabel = (current, total) => ui('pdf_progress', 'Page :current sur :total')
      .replace(':current', String(current))
      .replace(':total', String(total));

    const loadPdfJs = () => {
      if (!pdfJsPromise) {
        pdfJsPromise = import('./vendor/pdfjs/pdf.min.mjs').then((pdfjs) => {
          pdfjs.GlobalWorkerOptions.workerSrc = new URL('assets/vendor/pdfjs/pdf.worker.min.mjs', document.baseURI).href;
          return pdfjs;
        });
      }
      return pdfJsPromise;
    };

    const releasePdf = () => {
      fetchController?.abort();
      fetchController = null;
      try {
        if (pdfDocument) pdfDocument.destroy();
        else loadingTask?.destroy();
      } catch (_) {
        // The viewer is already closing; PDF.js may have released the worker first.
      }
      loadingTask = null;
      pdfDocument = null;
      currentFile = null;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
      objectUrl = null;
      pages?.replaceChildren();
    };

    const closeViewer = () => {
      if (!overlay || overlay.hidden) return;
      requestNumber++;
      releasePdf();
      overlay.hidden = true;
      document.documentElement.classList.remove('pwa-pdf-open');
      const link = currentLink;
      currentLink = null;
      link?.focus({ preventScroll: true });
    };

    const requestClose = () => {
      const goBack = viewerHistoryActive && window.history.state?.pwaPdfViewer;
      viewerHistoryActive = false;
      closeViewer(); // Close immediately, even if the browser delays its history event.
      if (goBack) window.history.back();
    };

    const createViewer = () => {
      overlay = document.createElement('section');
      overlay.className = 'pwa-pdf-viewer';
      overlay.hidden = true;
      overlay.setAttribute('role', 'dialog');
      overlay.setAttribute('aria-modal', 'true');
      overlay.setAttribute('aria-labelledby', 'pwa-pdf-title');

      const toolbar = document.createElement('header');
      toolbar.className = 'pwa-pdf-toolbar';

      closeButton = document.createElement('button');
      closeButton.className = 'pwa-pdf-close';
      closeButton.type = 'button';
      closeButton.setAttribute('aria-label', ui('pdf_close', 'Fermer l’aperçu PDF'));
      closeButton.title = ui('pdf_close', 'Fermer l’aperçu PDF');
      // The cross stays visible even if the icon font has not loaded.
      const closeIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      closeIcon.setAttribute('viewBox', '0 0 24 24'); closeIcon.setAttribute('aria-hidden', 'true');
      const cross = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      cross.setAttribute('d', 'M6 6l12 12M18 6L6 18'); cross.setAttribute('fill', 'none');
      cross.setAttribute('stroke', 'currentColor'); cross.setAttribute('stroke-width', '2'); cross.setAttribute('stroke-linecap', 'round');
      closeIcon.append(cross); closeButton.append(closeIcon);

      const heading = document.createElement('div');
      heading.className = 'pwa-pdf-heading';
      const eyebrow = document.createElement('span');
      eyebrow.textContent = ui('pdf_preview', 'Aperçu PDF');
      title = document.createElement('h2');
      title.id = 'pwa-pdf-title';
      status = document.createElement('small');
      status.setAttribute('role', 'status');
      status.setAttribute('aria-live', 'polite');
      heading.append(eyebrow, title, status);

      const actions = document.createElement('div');
      actions.className = 'pwa-pdf-actions';
      shareButton = document.createElement('button');
      shareButton.className = 'pwa-pdf-action';
      shareButton.type = 'button';
      shareButton.hidden = true;
      shareButton.setAttribute('aria-label', ui('pdf_share', 'Partager ou enregistrer'));
      shareButton.title = ui('pdf_share', 'Partager ou enregistrer');
      const shareIcon = document.createElement('i');
      shareIcon.className = 'bi bi-share';
      shareIcon.setAttribute('aria-hidden', 'true');
      shareButton.append(shareIcon);

      downloadLink = document.createElement('a');
      downloadLink.className = 'pwa-pdf-action';
      downloadLink.hidden = true;
      downloadLink.setAttribute('aria-label', ui('pdf_download', 'Télécharger le PDF'));
      downloadLink.title = ui('pdf_download', 'Télécharger le PDF');
      const downloadIcon = document.createElement('i');
      downloadIcon.className = 'bi bi-download';
      downloadIcon.setAttribute('aria-hidden', 'true');
      downloadLink.append(downloadIcon);
      actions.append(shareButton, downloadLink);
      toolbar.append(closeButton, heading, actions);

      const viewport = document.createElement('div');
      viewport.className = 'pwa-pdf-viewport';
      viewport.dataset.noPullRefresh = '1';
      loading = document.createElement('div');
      loading.className = 'pwa-pdf-loading';
      loading.setAttribute('role', 'status');
      const spinner = document.createElement('span');
      spinner.setAttribute('aria-hidden', 'true');
      const loadingText = document.createElement('b');
      loadingText.textContent = ui('pdf_loading', 'Chargement du PDF…');
      loading.append(spinner, loadingText);
      message = document.createElement('div');
      message.className = 'pwa-pdf-message';
      message.hidden = true;
      const errorIcon = document.createElement('i');
      errorIcon.className = 'bi bi-file-earmark-x';
      errorIcon.setAttribute('aria-hidden', 'true');
      const errorText = document.createElement('p');
      errorText.textContent = ui('pdf_error', 'Impossible d’afficher le PDF.');
      retryButton = document.createElement('button');
      retryButton.className = 'btn btn-outline-secondary';
      retryButton.type = 'button';
      retryButton.textContent = ui('retry', 'Réessayer');
      message.append(errorIcon, errorText, retryButton);
      pages = document.createElement('div');
      pages.className = 'pwa-pdf-pages';
      viewport.append(loading, message, pages);
      overlay.append(toolbar, viewport);
      document.body.append(overlay);

      closeButton.addEventListener('click', requestClose);
      retryButton.addEventListener('click', () => { if (currentLink) openPdf(currentLink, false); });
      shareButton.addEventListener('click', async () => {
        if (!currentFile || !navigator.share) return;
        try {
          await navigator.share({ files: [currentFile], title: title.textContent || currentFile.name });
        } catch (error) {
          if (error?.name !== 'AbortError') downloadLink.click();
        }
      });
    };

    const responseFilename = (response, fallback) => {
      const disposition = response.headers.get('Content-Disposition') || '';
      const utf8 = disposition.match(/filename\*=UTF-8''([^;]+)/i);
      if (utf8) {
        try { return decodeURIComponent(utf8[1]); } catch (_) { /* Use the regular filename. */ }
      }
      const regular = disposition.match(/filename="?([^";]+)"?/i);
      return regular?.[1] || fallback;
    };

    const renderPdf = async (blob, ownRequest) => {
      const pdfjs = await loadPdfJs();
      if (ownRequest !== requestNumber) return;
      loadingTask = pdfjs.getDocument({ data: new Uint8Array(await blob.arrayBuffer()) });
      pdfDocument = await loadingTask.promise;
      const total = pdfDocument.numPages;
      await new Promise((resolve) => window.requestAnimationFrame(resolve));
      for (let number = 1; number <= total; number++) {
        if (ownRequest !== requestNumber) return;
        status.textContent = progressLabel(number, total);
        const page = await pdfDocument.getPage(number);
        const original = page.getViewport({ scale: 1 });
        const availableWidth = Math.max(280, Math.min(920, pages.clientWidth - 24));
        const viewport = page.getViewport({ scale: availableWidth / original.width });
        const outputScale = Math.min(window.devicePixelRatio || 1, 2.5);
        const sheet = document.createElement('figure');
        sheet.className = 'pwa-pdf-page';
        const canvas = document.createElement('canvas');
        canvas.width = Math.floor(viewport.width * outputScale);
        canvas.height = Math.floor(viewport.height * outputScale);
        canvas.style.width = `${Math.floor(viewport.width)}px`;
        canvas.style.height = `${Math.floor(viewport.height)}px`;
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label', progressLabel(number, total));
        sheet.append(canvas);
        pages.append(sheet);
        await page.render({
          canvasContext: canvas.getContext('2d', { alpha: false }),
          transform: outputScale === 1 ? null : [outputScale, 0, 0, outputScale, 0, 0],
          viewport,
        }).promise;
        page.cleanup();
        if (number === 1 && ownRequest === requestNumber) loading.hidden = true;
      }
      if (ownRequest === requestNumber) loading.hidden = true;
    };

    const openPdf = async (link, addHistory = true) => {
      if (!overlay) createViewer();
      releasePdf();
      const ownRequest = ++requestNumber;
      currentLink = link;
      title.textContent = link.dataset.pdfTitle || link.querySelector('b')?.textContent || ui('pdf_preview', 'Aperçu PDF');
      status.textContent = '';
      pages.replaceChildren();
      message.hidden = true;
      loading.hidden = false;
      shareButton.hidden = true;
      downloadLink.href = link.href; downloadLink.target = '_blank'; downloadLink.rel = 'noopener';
      downloadLink.download = ''; downloadLink.hidden = false;
      overlay.hidden = false;
      document.documentElement.classList.add('pwa-pdf-open');
      closeButton.focus({ preventScroll: true });
      if (addHistory && !viewerHistoryActive) {
        const previous = window.history.state && typeof window.history.state === 'object' ? window.history.state : {};
        try {
          window.history.pushState({ ...previous, pwaPdfViewer: true }, '', window.location.href);
          viewerHistoryActive = true;
        } catch (_) { viewerHistoryActive = false; }
      }
      fetchController = new AbortController();
      try {
        const response = await fetch(link.href, {
          credentials: 'same-origin',
          cache: 'no-store',
          headers: { Accept: 'application/pdf' },
          signal: fetchController.signal,
        });
        if (!response.ok) throw new Error(`PDF ${response.status}`);
        const blob = await response.blob();
        if (ownRequest !== requestNumber) return;
        const filename = responseFilename(response, 'etape.pdf');
        objectUrl = URL.createObjectURL(blob);
        downloadLink.href = objectUrl;
        downloadLink.download = filename;
        downloadLink.hidden = false;
        currentFile = new File([blob], filename, { type: 'application/pdf' });
        shareButton.hidden = !(navigator.share && navigator.canShare?.({ files: [currentFile] }));
        await renderPdf(blob, ownRequest);
      } catch (error) {
        if (ownRequest !== requestNumber || error?.name === 'AbortError') return;
        loading.hidden = true;
        status.textContent = '';
        message.hidden = false;
      }
    };

    pdfLinks.forEach((link) => link.addEventListener('click', (event) => {
      if (!installedPwa && !window.matchMedia('(max-width:850px)').matches) return;
      if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      openPdf(link);
    }));
    window.addEventListener('popstate', () => {
      if (!overlay || overlay.hidden || !viewerHistoryActive) return;
      viewerHistoryActive = false;
      closeViewer();
    });
    document.addEventListener('keydown', (event) => {
      if (!overlay || overlay.hidden) return;
      if (event.key === 'Escape') { event.preventDefault(); requestClose(); }
      if (event.key === 'Tab') {
        const controls = [...overlay.querySelectorAll('button, a[href]')].filter(el => !el.disabled && el.getClientRects().length);
        const first = controls[0], last = controls.at(-1);
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
      }
    });
  }
}

if (installedPwa && window.navigator.maxTouchPoints > 0) {
  const PULL_REFRESH_THRESHOLD = 96;
  let pullStartX = 0;
  let pullStartY = 0;
  let pullDistance = 0;
  let pullTracking = false;

  const pageIsAtTop = () => (document.scrollingElement?.scrollTop || window.scrollY || 0) <= 0;
  const hasScrollableParent = (target) => {
    let element = target instanceof Element ? target : null;
    while (element && element !== document.body) {
      const overflowY = window.getComputedStyle(element).overflowY;
      if ((overflowY === 'auto' || overflowY === 'scroll') && element.scrollHeight > element.clientHeight + 1) return true;
      element = element.parentElement;
    }
    return false;
  };
  const cancelPull = () => {
    pullTracking = false;
    pullDistance = 0;
  };

  document.addEventListener('touchstart', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (event.touches.length !== 1 || !pageIsAtTop() || document.querySelector('.modal.show,.offcanvas.show')) return;
    if (target?.closest('input,textarea,select,button,a,summary,label,[contenteditable],[data-no-pull-refresh]')) return;
    if (hasScrollableParent(target)) return;
    pullStartX = event.touches[0].clientX;
    pullStartY = event.touches[0].clientY;
    pullDistance = 0;
    pullTracking = true;
  }, { passive: true });

  document.addEventListener('touchmove', (event) => {
    if (!pullTracking || event.touches.length !== 1) return;
    const deltaX = Math.abs(event.touches[0].clientX - pullStartX);
    const deltaY = event.touches[0].clientY - pullStartY;
    if (!pageIsAtTop() || deltaY <= 0 || deltaX > deltaY * 0.6) { cancelPull(); return; }
    pullDistance = deltaY;
  }, { passive: true });

  document.addEventListener('touchend', () => {
    if (!pullTracking) return;
    const shouldRefresh = pageIsAtTop() && pullDistance >= PULL_REFRESH_THRESHOLD;
    cancelPull();
    if (shouldRefresh) window.location.reload();
  }, { passive: true });
  document.addEventListener('touchcancel', cancelPull, { passive: true });
}

document.querySelector('.announcement-admin .section-title > button')?.remove();

const sessionGuardEnabled = Boolean(document.body.dataset.csrf);
if (sessionGuardEnabled) {
  const SESSION_CHECK_URL = '?view=session-status';
  const SESSION_CHECK_FRESHNESS = 300000;
  let sessionState = 'valid';
  let sessionCheckedAt = Date.now();
  let sessionCheckPromise = null;
  const approvedForms = new WeakSet();
  const approvedActions = new WeakSet();
  const pendingForms = new WeakSet();
  const pendingActions = new WeakSet();
  const sessionIsFresh = () => sessionState === 'valid' && Date.now() - sessionCheckedAt < SESSION_CHECK_FRESHNESS;
  const pendingStatus = document.createElement('div');
  pendingStatus.className = 'session-check-status';
  pendingStatus.hidden = true;
  pendingStatus.setAttribute('role', 'status');
  pendingStatus.textContent = ui('session_checking', 'Vérification de la session…');
  document.body.append(pendingStatus);
  let waitingActions = 0;
  const markPending = (element) => {
    const previous = element.getAttribute('aria-busy');
    element.setAttribute('aria-busy', 'true');
    element.dataset.sessionPending = '1';
    waitingActions++;
    pendingStatus.hidden = false;
    let cleared = false;
    return () => {
      if (cleared) return;
      cleared = true;
      delete element.dataset.sessionPending;
      if (previous === null) element.removeAttribute('aria-busy');
      else element.setAttribute('aria-busy', previous);
      pendingStatus.hidden = --waitingActions === 0;
    };
  };

  const overlay = document.createElement('div');
  overlay.className = 'session-guard-overlay';
  overlay.hidden = true;
  overlay.setAttribute('role', 'dialog');
  overlay.setAttribute('aria-modal', 'true');
  overlay.setAttribute('aria-labelledby', 'session-guard-title');
  const card = document.createElement('section');
  card.className = 'session-guard-card';
  const icon = document.createElement('i');
  icon.className = 'bi bi-shield-lock';
  icon.setAttribute('aria-hidden', 'true');
  const title = document.createElement('h2');
  title.id = 'session-guard-title';
  const explanation = document.createElement('p');
  explanation.textContent = ui('session_preserved', 'Votre saisie reste affichée sur cette page. Reconnectez-vous dans un nouvel onglet, puis revenez ici pour reprendre sans perdre votre travail.');
  const actions = document.createElement('div');
  actions.className = 'session-guard-actions';
  const reconnect = document.createElement('a');
  reconnect.className = 'btn btn-dark';
  reconnect.href = '?view=login';
  reconnect.target = '_blank';
  reconnect.rel = 'noopener';
  reconnect.textContent = ui('session_reconnect', 'Se reconnecter dans un nouvel onglet');
  const recheck = document.createElement('button');
  recheck.className = 'btn btn-outline-secondary';
  recheck.type = 'button';
  recheck.dataset.sessionRecheck = '1';
  recheck.textContent = ui('session_recheck', 'J’ai rétabli ma session');
  const status = document.createElement('small');
  status.className = 'session-guard-status';
  status.setAttribute('role', 'status');
  actions.append(reconnect, recheck);
  card.append(icon, title, explanation, actions, status);
  overlay.append(card);
  document.body.append(overlay);

  const showSessionGuard = (unavailable = false) => {
    sessionState = unavailable ? 'unavailable' : 'expired';
    title.textContent = unavailable
      ? ui('session_unavailable', 'La validité de la session ne peut pas être vérifiée pour le moment.')
      : ui('session_expired', 'Votre session a expiré');
    status.textContent = '';
    overlay.hidden = false;
    recheck.focus();
  };
  const hideSessionGuard = () => {
    overlay.hidden = true;
    status.textContent = '';
  };
  const checkSession = async (force = false) => {
    if (sessionCheckPromise) return sessionCheckPromise;
    if (!force && sessionIsFresh()) return true;
    sessionCheckPromise = (async () => {
      try {
        const checked = await sessionRequest(SESSION_CHECK_URL, {
          headers: { Accept: 'application/json' },
          credentials: 'same-origin',
          cache: 'no-store',
        });
        const response = checked.response;
        let result = checked.result;
        const expectedUserId = Number(document.body.dataset.userId || 0);
        if (response.status === 401 && installedPwa) result = await resumePwaSession(expectedUserId, result) || result;
        if (result.authenticated !== true || (expectedUserId && result.user_id !== expectedUserId)) {
          showSessionGuard(false);
          return false;
        }
        if (typeof result.csrf === 'string' && result.csrf) {
          document.body.dataset.csrf = result.csrf;
          document.querySelectorAll('form[method="post"] input[name="token"]').forEach((token) => { token.value = result.csrf; });
        }
        sessionState = 'valid';
        sessionCheckedAt = Date.now();
        hideSessionGuard();
        return true;
      } catch (_) {
        showSessionGuard(true);
        return false;
      } finally {
        sessionCheckPromise = null;
      }
    })();
    return sessionCheckPromise;
  };
  const isSensitiveAction = (element) => element?.matches?.(
    '[data-bs-toggle="modal"],a[href*="view=page-edit"],a[href*="&edit="],a[href*="?edit="]',
  );
  const openApprovedModal = (action) => {
    const selector = action.dataset.bsTarget || action.getAttribute('href');
    if (!selector?.startsWith('#')) return false;
    const modal = document.querySelector(selector);
    if (!modal || !window.bootstrap?.Modal) return false;
    window.bootstrap.Modal.getOrCreateInstance(modal).show(action);
    return true;
  };

  recheck.addEventListener('click', async () => {
    recheck.disabled = true;
    status.textContent = ui('session_checking', 'Vérification de la session…');
    await checkSession(true);
    recheck.disabled = false;
  });
  document.addEventListener('focusin', (event) => {
    if (!event.target.closest('form[method="post"]')) return;
    if (sessionState === 'expired' || sessionState === 'unavailable') {
      event.target.blur();
      showSessionGuard(sessionState === 'unavailable');
      return;
    }
    checkSession();
  }, true);
  document.addEventListener('click', async (event) => {
    const action = event.target.closest('[data-bs-toggle="modal"],a[href*="view=page-edit"],a[href*="&edit="],a[href*="?edit="]');
    if (!isSensitiveAction(action)) return;
    if (approvedActions.has(action)) {
      approvedActions.delete(action);
      return;
    }
    // Opening a local dialog or following a link needs no extra round trip
    // while this page's session is fresh. The destination still checks access.
    if (!sessionCheckPromise && sessionIsFresh()) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    if (pendingActions.has(action)) return;
    pendingActions.add(action);
    const clearPending = markPending(action);
    try {
      if (await checkSession()) {
        clearPending();
        if (action.matches('[data-bs-toggle="modal"]') && openApprovedModal(action)) return;
        approvedActions.add(action);
        action.click();
      }
    } finally { clearPending(); pendingActions.delete(action); }
  }, true);
  document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!form.matches?.('form[method="post"]')) return;
    if (approvedForms.has(form)) {
      approvedForms.delete(form);
      return;
    }
    // The server still checks authentication, CSRF and permissions for every POST.
    if (!sessionCheckPromise && sessionIsFresh()) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    if (pendingForms.has(form)) return;
    pendingForms.add(form);
    const clearPending = markPending(form);
    const submitter = event.submitter;
    try {
      if (await checkSession()) {
        clearPending();
        approvedForms.add(form);
        if (submitter && !submitter.disabled) form.requestSubmit(submitter);
        else form.requestSubmit();
      }
    } finally { clearPending(); pendingForms.delete(form); }
  }, true);
  const checkVisibleSession = () => {
    if (document.visibilityState === 'visible') checkSession(installedPwa && Date.now() - sessionCheckedAt >= 5000);
  };
  window.addEventListener('focus', checkVisibleSession);
  document.addEventListener('visibilitychange', checkVisibleSession);
  window.addEventListener('online', checkVisibleSession);
  window.addEventListener('pageshow', (event) => { if (event.persisted) checkSession(true); });
}


document.addEventListener('click', (event) => {
  const add = event.target.closest('[data-add-block]');
  if (add) {
    const template = document.querySelector('#block-template');
    const clone = template.content.cloneNode(true);
    clone.querySelectorAll('[name]').forEach((element) => {
      if (element.name === 'block_body[]') element.value = '';
    });
    enhanceBootstrap(clone);
    document.querySelector('#blocks').append(clone);
  }

  const remove = event.target.closest('[data-remove-block]');
  if (remove && document.querySelectorAll('.block-editor').length > 1) {
    const block = remove.closest('.block-editor');
    const id = block.querySelector('[name="block_id[]"]')?.value;
    const revision = block.querySelector('[name="block_revision[]"]')?.value;
    if (id && id !== '0') {
      const form = block.closest('form');
      [['deleted_block_id[]', id], ['deleted_block_revision[]', revision || '0']].forEach(([name, value]) => {
        const marker = document.createElement('input');
        marker.type = 'hidden'; marker.name = name; marker.value = value; form.append(marker);
      });
    }
    block.remove();
  }

  const addObjective = event.target.closest('[data-add-page-objective]');
  if (addObjective) {
    const template = document.querySelector('#page-objective-template');
    const target = document.querySelector('[data-page-objectives]');
    if (template && target) {
      const clone = template.content.cloneNode(true);
      enhanceBootstrap(clone);
      target.append(clone);
      target.lastElementChild?.querySelector('input')?.focus();
    }
  }

  const removeObjective = event.target.closest('[data-remove-page-objective]');
  if (removeObjective) removeObjective.closest('.page-objective-editor')?.remove();

  const profile = document.querySelector('.profile-menu[open]');
  if (profile && !event.target.closest('.profile-menu')) profile.removeAttribute('open');
  const announcements = document.querySelector('.global-announcement-menu[open]');
  if (announcements && !event.target.closest('.global-announcement-menu')) announcements.removeAttribute('open');
});

let lockSubmissionInProgress = false;
document.addEventListener('submit', (event) => {
  if (event.target.matches?.('[data-edit-lock]') || event.target.querySelector?.('[data-edit-lock]')) lockSubmissionInProgress = true;
});

const heldEditLocks = new Map();
const lockKey = (scope) => `${scope.dataset.lockType}:${scope.dataset.lockId}`;
const lockScopes = (key) => Array.from(document.querySelectorAll('[data-edit-lock]')).filter((scope) => lockKey(scope) === key);
const setLockState = (key, state, owner = '') => {
  lockScopes(key).forEach((scope) => {
    scope.querySelectorAll('[data-lock-status]').forEach((status) => {
      const isPrimary = status.hasAttribute('data-lock-status-primary');
      status.textContent = state === 'held' ? (isPrimary ? ui('lock_active', 'Zone réservée') : '')
        : state === 'blocked' ? ui('locked_by', 'Modification en cours par :name').replace(':name', owner || '—')
          : state === 'released' && isPrimary ? ui('lock_released', 'Zone libérée') : '';
      status.classList.toggle('blocked', state === 'blocked');
    });
    scope.querySelectorAll('[data-release-edit-lock]').forEach((button) => {
      button.dataset.releaseHtml ||= button.innerHTML;
      button.hidden = state !== 'held' && state !== 'released';
      if (state === 'released') button.textContent = ui('lock_resume', 'Reprendre la modification');
      else button.innerHTML = button.dataset.releaseHtml;
    });
    scope.querySelectorAll('input:not([type="hidden"]),textarea,select,button').forEach((control) => {
      const mustDisable = state === 'blocked' || state === 'released';
      if (mustDisable && !control.disabled && !control.matches('[data-release-edit-lock]')) { control.disabled = true; control.dataset.collaborationDisabled = '1'; }
      if (!mustDisable && control.dataset.collaborationDisabled) { control.disabled = false; delete control.dataset.collaborationDisabled; }
    });
  });
};
const pendingEditLocks = new Map();
const editLockRetries = new Map();
const editLockRequest = (scope) => {
  const key = lockKey(scope);
  if (pendingEditLocks.has(key)) return pendingEditLocks.get(key);
  clearTimeout(editLockRetries.get(key));
  editLockRetries.delete(key);
  const request = (async () => {
    const data = new FormData();
    data.set('token', document.body.dataset.csrf || '');
    data.set('action', 'acquire_edit_lock');
    data.set('entity_type', scope.dataset.lockType);
    data.set('entity_id', scope.dataset.lockId);
    try {
      const response = await fetch(window.location.href, { method: 'POST', body: data, credentials: 'same-origin' });
      const result = await response.json();
      if (response.ok && result.ok) { heldEditLocks.set(key, scope); setLockState(key, 'held'); return; }
      setLockState(key, 'blocked', result.owner);
      editLockRetries.set(key, window.setTimeout(() => editLockRequest(scope), 15000));
    } catch (_) {
      lockScopes(key).forEach((part) => part.querySelectorAll('[data-lock-status]').forEach((status) => { status.textContent = ui('lock_error', 'Impossible de réserver cette zone'); }));
    } finally { pendingEditLocks.delete(key); }
  })();
  pendingEditLocks.set(key, request);
  return request;
};
document.querySelectorAll('[data-edit-lock]').forEach((scope) => scope.addEventListener('focusin', (event) => {
  if (event.target.closest('[data-no-edit-lock]')) return;
  if (!heldEditLocks.has(lockKey(scope))) editLockRequest(scope);
}));
document.querySelectorAll('[data-release-edit-lock]').forEach((button) => button.addEventListener('click', async () => {
  const scope = button.closest('[data-edit-lock]');
  if (!scope) return;
  const key = lockKey(scope);
  if (!heldEditLocks.has(key)) { editLockRequest(scope); return; }
  const data = new FormData();
  data.set('token', document.body.dataset.csrf || '');
  data.set('action', 'release_edit_lock');
  data.set('entity_type', scope.dataset.lockType);
  data.set('entity_id', scope.dataset.lockId);
  try {
    const response = await fetch(window.location.href, { method: 'POST', body: data, credentials: 'same-origin' });
    if (!response.ok) throw new Error('release failed');
    heldEditLocks.delete(key);
    setLockState(key, 'released');
    button.blur();
  } catch (_) {
    lockScopes(key).forEach((part) => part.querySelectorAll('[data-lock-status]').forEach((status) => { status.textContent = ui('lock_error', 'Impossible de réserver cette zone'); }));
  }
}));
if (document.querySelector('[data-edit-lock]')) window.setInterval(() => heldEditLocks.forEach((scope) => editLockRequest(scope)), 45000);
window.addEventListener('pagehide', () => { if (!lockSubmissionInProgress) heldEditLocks.forEach((scope) => {
  const data = new FormData();data.set('token', document.body.dataset.csrf || '');data.set('action', 'release_edit_lock');data.set('entity_type', scope.dataset.lockType);data.set('entity_id', scope.dataset.lockId);navigator.sendBeacon(window.location.href, data);
}); });

document.querySelectorAll('.reward-select').forEach((select) => select.addEventListener('change', () => {
  const option = select.selectedOptions[0];
  const points = select.closest('form').querySelector('[name="points"]');
  if (option?.dataset.points) points.value = option.dataset.points;
}));

const filterMemory = (view) => {
  const key = `liike:filters:${location.pathname}:${document.body.dataset.userId}:${view}`;
  return {
    read: () => { try { const value = JSON.parse(localStorage.getItem(key)); return value && typeof value === 'object' && !Array.isArray(value) ? value : {}; } catch (_) { return {}; } },
    write: (value) => { try { localStorage.setItem(key, JSON.stringify(value)); } catch (_) { /* Filters still work without browser storage. */ } },
  };
};
const restoreFilterValue = (control, value) => {
  if (typeof value !== 'string') return;
  control.value = control.tagName !== 'SELECT' || [...control.options].some(option => option.value === value) ? value : '';
};
const libraryFilters = document.querySelector('[data-library-filters]');
if (libraryFilters) {
  const memory = filterMemory('library');
  const singles = { search: '[data-page-search]', status: '[data-page-status]', tag: '[data-page-tag]', objective: '[data-page-objective]' };
  const grid = document.querySelector('[data-library-grid]');
  const pagination = document.querySelector('[data-library-pagination]');
  const more = pagination.querySelector('[data-library-more]');
  const loadStatus = pagination.querySelector('[data-library-load-status]');
  const batchSize = Number(libraryFilters.dataset.batchSize) || 24;
  let entries = new Map(JSON.parse(document.querySelector('[data-library-index]').textContent).map(entry => [entry.id, entry]));
  const cards = new Map([...grid.querySelectorAll('[data-page-card]')].map(card => [card.dataset.pageId, card]));
  let visibleLimit = batchSize, generation = 0, controller = null, failed = false;
  const restore = () => {
    const saved = memory.read();
    for (const [key, selector] of Object.entries(singles)) restoreFilterValue(libraryFilters.querySelector(selector), saved[key]);
    for (const [key, selector] of [['owners', '[data-page-owner]'], ['sharing', '[data-page-sharing]']]) {
      if (!Array.isArray(saved[key])) continue;
      const controls = [...libraryFilters.querySelectorAll(selector)];
      let values = saved[key].filter(value => typeof value === 'string' && controls.some(control => control.value === value));
      if (key === 'owners' && saved[key].length && !values.length) values = [document.body.dataset.userId];
      controls.forEach(control => { control.checked = values.includes(control.value); });
    }
  };
  const updateSharing = (card, entry) => {
    for (const name of ['page-card-shared-out', 'page-card-shared-in']) card.classList.toggle(name, entry.cardClass === name);
    card.dataset.sharing = ` ${entry.sharing.join(' ')} `;
    const marks = card.querySelector('.library-sharing-marks');
    if (marks) marks.replaceChildren(...entry.marks.map(mark => {
      const dot = document.createElement('span');
      dot.className = `sharing-dot sharing-dot-${mark.kind}`;
      dot.setAttribute('role', 'img');dot.setAttribute('aria-label', mark.label);dot.title = mark.label;
      return dot;
    }));
  };
  const applyLibraryFilters = (reset = true) => {
    if (reset) visibleLimit = batchSize;
    const ownGeneration = ++generation;
    controller?.abort();controller = null;failed = false;
    const values = Object.fromEntries(Object.entries(singles).map(([key, selector]) => [key, libraryFilters.querySelector(selector).value]));
    const search = values.search.toLocaleLowerCase(locale).trim();
    const owners = [...libraryFilters.querySelectorAll('[data-page-owner]:checked')];
    const sharing = [...libraryFilters.querySelectorAll('[data-page-sharing]:checked')];
    memory.write({ ...values, owners: owners.map(control => control.value), sharing: sharing.map(control => control.value) });
    for (const [selected, selector, all] of [[owners, '[data-origin-summary]', '[data-origin-all]'], [sharing, '[data-sharing-summary]', '[data-sharing-all]']]) {
      const summary = libraryFilters.querySelector(selector);
      if (summary) { summary.textContent = selected.length ? selected.map(control => control.dataset.label).join(', ') : libraryFilters.querySelector(all).textContent;summary.title = summary.textContent; }
    }
    const matches = [...entries.values()].filter(entry => (!search || entry.search.includes(search))
      && (!values.status || entry.status === values.status)
      && (!values.tag || entry.tags.includes(values.tag))
      && (!values.objective || entry.objectives.includes(values.objective))
      && (!owners.length || owners.some(control => control.value === entry.ownerId))
      && (!sharing.length || sharing.some(control => entry.sharing.includes(control.value))));
    const shown = matches.slice(0, visibleLimit).map(entry => entry.id);
    const visible = new Set(shown);
    cards.forEach((card, id) => { card.hidden = !visible.has(id); });
    libraryFilters.querySelector('[data-page-count]').textContent = ui('pages', ':count page(s)').replace(':count', String(matches.length));
    document.querySelector('[data-library-empty]').hidden = matches.length !== 0;
    more.hidden = matches.length <= visibleLimit;
    more.disabled = false;more.textContent = pagination.dataset.more;loadStatus.textContent = '';
    const missing = shown.filter(id => !cards.has(id));
    if (!missing.length) { grid.removeAttribute('aria-busy');return; }
    controller = new AbortController();const activeController = controller;const signal = controller.signal;
    const timeout = window.setTimeout(() => activeController.abort(), 15000);
    grid.setAttribute('aria-busy', 'true');more.disabled = true;loadStatus.textContent = pagination.dataset.loading;
    void (async () => {
      try {
        // Typing several characters quickly should request only the latest matching batch.
        await new Promise(resolve => window.setTimeout(resolve, 120));
        if (ownGeneration !== generation) return;
        for (let offset = 0; offset < missing.length; offset += batchSize) {
          const requested = missing.slice(offset, offset + batchSize);
          const response = await fetch(`?view=library-cards&ids=${requested.join(',')}`, { credentials: 'same-origin', cache: 'no-store', signal, headers: { Accept: 'application/json' } });
          const result = await response.json();
          if (!response.ok || result.user_id !== Number(document.body.dataset.userId) || !Array.isArray(result.entries) || typeof result.html !== 'string') throw new Error('Library unavailable');
          if (ownGeneration !== generation) return;
          const received = new Set(result.entries.map(entry => entry.id));
          requested.forEach(id => { if (!received.has(id)) entries.delete(id); });
          result.entries.forEach(entry => entries.set(entry.id, entry));
          const template = document.createElement('template');template.innerHTML = result.html;
          initializeLibraryCards(template.content);
          const order = new Map([...entries.keys()].map((id, rank) => [id, rank]));
          template.content.querySelectorAll('[data-page-card]').forEach(card => {
            const id = card.dataset.pageId;
            if (!received.has(id) || cards.has(id)) return;
            card.hidden = !visible.has(id);
            const position = order.get(id);
            const next = [...grid.children].find(existing => order.get(existing.dataset.pageId) > position);
            grid.insertBefore(card, next || null);cards.set(id, card);
          });
        }
        if (ownGeneration === generation) applyLibraryFilters(false);
      } catch (error) {
        if (ownGeneration !== generation) return;
        failed = true;loadStatus.textContent = pagination.dataset.error;
        more.textContent = pagination.dataset.retry;more.hidden = false;more.disabled = false;
      } finally { window.clearTimeout(timeout);if (ownGeneration === generation) grid.removeAttribute('aria-busy'); }
    })();
  };
  libraryFilters.querySelectorAll('input,select').forEach(control => {
    control.addEventListener(control.tagName === 'SELECT' || control.type === 'checkbox' ? 'change' : 'input', () => applyLibraryFilters());
  });
  for (const [button, controls] of [['[data-origin-all]', '[data-page-owner]'], ['[data-sharing-all]', '[data-page-sharing]']]) {
    libraryFilters.querySelector(button)?.addEventListener('click', () => {
      libraryFilters.querySelectorAll(controls).forEach(control => { control.checked = false; });applyLibraryFilters();
    });
  }
  more.addEventListener('click', () => { if (!failed) visibleLimit += batchSize;applyLibraryFilters(false); });
  document.addEventListener('library:field-saved', event => {
    const card = event.target.closest('[data-page-card]');
    if (card && entries.has(card.dataset.pageId)) entries.get(card.dataset.pageId).search = card.dataset.search;
  });
  restore();applyLibraryFilters();
  let sharingRefresh = 0;
  const refreshLibrarySharing = async () => {
    const refresh = ++sharingRefresh;
    try {
      const response = await fetch('?view=library-index', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
      if (!response.ok) return;
      const result = await response.json();
      if (refresh !== sharingRefresh || result.user_id !== Number(document.body.dataset.userId) || !Array.isArray(result.entries)) return;
      entries = new Map(result.entries.map(entry => [entry.id, entry]));
      cards.forEach((card, id) => {
        const entry = entries.get(id);
        if (!entry) return;
        updateSharing(card, entry);
        // Keep the search in sync with an open editor, without discarding its input.
        if ([...card.querySelectorAll('[data-library-field-form]')].some(form => !form.hidden)) entry.search = card.dataset.search;
      });
      applyLibraryFilters(false);
    } catch (_) { /* Keep current cards and inline edits while offline. */ }
  };
  window.addEventListener('pageshow', event => {
    if (event.persisted) { restore();void refreshLibrarySharing(); }
    applyLibraryFilters(false);
  });
}

function initializeLibraryCards(root = document) {
root.querySelectorAll('[data-page-card]').forEach((card) => {
  if (card.dataset.inlineInitialized) return;
  card.dataset.inlineInitialized = '1';
  let saving = false;
  card.querySelectorAll('[data-library-inline]').forEach((field) => {
    const button = field.querySelector('[data-edit-library-field]');
    const form = field.querySelector('[data-library-field-form]');
    const input = form.elements.value;
    const status = field.querySelector('[data-library-field-status]');
    const reload = field.querySelector('[data-reload-library]');
    const show = (open) => {
      form.hidden = !open;
      button.hidden = open;
      button.setAttribute('aria-expanded', String(open));
      if (open) { input.focus(); if (input.tagName === 'INPUT') input.select(); }
      else button.focus({ preventScroll: true });
    };
    const cancel = () => {
      if (saving) return;
      input.value = input.defaultValue;
      status.textContent = '';
      reload.hidden = true;
      show(false);
    };
    button.addEventListener('click', () => { status.textContent = ''; show(true); });
    form.querySelector('[data-cancel-library-field]').addEventListener('click', cancel);
    reload.addEventListener('click', () => location.reload());
    input.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') { event.preventDefault(); cancel(); }
      if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); form.requestSubmit(); }
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (saving || !form.reportValidity()) return;
      const data = new FormData(form);
      data.set('action', 'update_library_field');
      data.set('token', document.body.dataset.csrf || '');
      data.set('page_id', card.dataset.pageId);
      data.set('revision', card.dataset.pageRevision);
      data.set('field', field.dataset.field);
      saving = true;
      card.setAttribute('aria-busy', 'true');
      const controls = [...card.querySelectorAll('[data-library-inline] button,[data-library-inline] input,[data-library-inline] textarea')];
      controls.forEach(control => { control.disabled = true; });
      status.textContent = '';
      status.classList.remove('is-error');
      reload.hidden = true;
      let saved = false;
      try {
        const response = await fetch(window.location.href, {
          method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' },
        });
        const result = await response.json();
        if (!response.ok || result.status !== 'saved') {
          reload.hidden = result.status !== 'conflict';
          throw new Error(result.message || field.dataset.errorMessage);
        }
        input.value = input.defaultValue = result.value;
        field.querySelector('[data-library-field-value]').textContent = result.value || field.dataset.emptyText;
        button.setAttribute('aria-label', `${field.dataset.editLabel} : ${result.value || field.dataset.emptyText}`);
        card.dataset.pageRevision = String(result.revision);
        // Search saved values, including the complete objectives, without resetting filters.
        const values = [...card.querySelectorAll('[data-library-field-form] [name="value"]')].map(control => control.defaultValue);
        card.dataset.search = [...values, card.dataset.searchExtra].join(' ').toLocaleLowerCase(locale);
        card.dispatchEvent(new CustomEvent('library:field-saved', { bubbles: true }));
        status.textContent = result.message;
        saved = true;
      } catch (error) {
        status.textContent = error instanceof SyntaxError || error instanceof TypeError ? field.dataset.errorMessage : error.message;
        status.classList.add('is-error');
      } finally {
        saving = false;
        card.removeAttribute('aria-busy');
        controls.forEach(control => { control.disabled = false; });
        if (saved) show(false);
      }
    });
  });
});
}
initializeLibraryCards();

if (libraryFilters) window.addEventListener('beforeunload', (event) => {
  if ([...document.querySelectorAll('[data-library-field-form] [name="value"]')].some(input => input.value !== input.defaultValue)) {
    event.preventDefault(); event.returnValue = '';
  }
});

document.querySelectorAll('[data-library-share-form]').forEach((form) => {
  const panel = form.closest('.library-sharing');
  const link = panel.querySelector('[data-library-share-link]');
  const modes = [...form.querySelectorAll('[name="modes[]"]')];
  const status = form.querySelector('[data-library-share-status]');
  const save = form.querySelector('[data-library-share-save]');
  const stop = form.elements.stop_sharing;
  const reload = form.querySelector('[data-library-share-reload]');
  let saving = false;
  save.hidden = true;
  form.querySelector('[data-library-share-hint]').hidden = false;
  reload.addEventListener('click', () => location.reload());
  modes.forEach(control => control.addEventListener('change', () => form.requestSubmit()));
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (saving) return;
    const data = new FormData(form);
    if (event.submitter === stop) data.set('stop_sharing', '1');
    saving = true;
    form.setAttribute('aria-busy', 'true');
    const controls = [...modes, save, stop, reload];
    controls.forEach(control => { control.disabled = true; });
    status.textContent = form.dataset.savingMessage;
    status.classList.remove('text-danger');
    reload.hidden = true;
    try {
      const response = await fetch(window.location.href, {
        method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' },
      });
      const result = await response.json();
      if (!response.ok || result.status !== 'saved') throw new Error(result.message || form.dataset.errorMessage);
      form.elements.share_revision.value = result.revision;
      modes.forEach(control => { control.checked = result.modes.includes(control.value); });
      link.querySelector('input').value = result.url;
      link.querySelector('a').href = result.url;
      link.hidden = !result.enabled;
      stop.hidden = !result.enabled;
      save.hidden = true;
      status.textContent = result.message;
    } catch (error) {
      status.textContent = error instanceof SyntaxError || error instanceof TypeError ? form.dataset.errorMessage : error.message;
      status.classList.add('text-danger');
      save.hidden = false;
      reload.hidden = false;
    } finally {
      saving = false;
      form.removeAttribute('aria-busy');
      controls.forEach(control => { control.disabled = false; });
    }
  });
});

const studentFilters = document.querySelector('[data-student-filters]');
if (studentFilters) {
  const memory = filterMemory('students');
  const controls = { search: studentFilters.querySelector('[data-student-search]'), group: studentFilters.querySelector('[data-student-group]'), course_filter: studentFilters.querySelector('[data-student-course]') };
  const restore = (fromUrl = false) => {
    const saved = memory.read(), params = new URLSearchParams(location.search);
    for (const [key, control] of Object.entries(controls)) restoreFilterValue(control, fromUrl && params.has(key) ? params.get(key) : saved[key]);
  };
  const fold = (value) => String(value || '').toLocaleLowerCase(locale).normalize('NFD').replace(/\p{Diacritic}/gu, '').trim();
  const applyStudentFilters = () => {
    const values = Object.fromEntries(Object.entries(controls).map(([key, control]) => [key, control.value]));
    memory.write(values);
    // Keep browser Back/Forward and explicit return links consistent with the last choices.
    const url = new URL(location.href);
    for (const [key, value] of Object.entries(values)) { if (value) url.searchParams.set(key, value); else url.searchParams.delete(key); }
    if (url.href !== location.href) history.replaceState(history.state, '', url);
    const search = fold(studentFilters.querySelector('[data-student-search]').value);
    const group = studentFilters.querySelector('[data-student-group]').value;
    const course = studentFilters.querySelector('[data-student-course]').value;
    let visible = 0;
    document.querySelectorAll('[data-student-card]').forEach((card) => {
      const matches = (!search || fold(card.dataset.search).includes(search))
        && (!group || card.dataset.group === group)
        && (!course || card.dataset.courses.includes(` ${course} `));
      card.hidden = !matches;
      if (matches) visible++;
    });
    const count = document.querySelector('[data-student-count]');
    if (count) count.textContent = ui('students', ':count apprenant(s) sur la plateforme').replace(':count', String(visible));
    const empty = document.querySelector('[data-student-empty]');
    if (empty) empty.hidden = visible !== 0;
  };
  studentFilters.querySelectorAll('input,select').forEach((control) => control.addEventListener(control.tagName === 'SELECT' ? 'change' : 'input', applyStudentFilters));
  document.querySelectorAll('[data-student-card] form').forEach((form) => form.addEventListener('submit', () => {
    const values = {
      return_search: studentFilters.querySelector('[data-student-search]').value,
      return_group: studentFilters.querySelector('[data-student-group]').value,
      return_course: studentFilters.querySelector('[data-student-course]').value,
    };
    Object.entries(values).forEach(([name, value]) => {
      let input = form.querySelector(`input[name="${name}"]`);
      if (!input) {
        input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        form.append(input);
      }
      input.value = value;
    });
  }));
  restore(true); applyStudentFilters();
  window.addEventListener('pageshow', (event) => { if (event.persisted) restore(); applyStudentFilters(); });
  document.addEventListener('student-identity-updated', applyStudentFilters);
  const selectedStudent = document.querySelector('[data-student-card-selected]');
  if (selectedStudent) requestAnimationFrame(() => selectedStudent.scrollIntoView({ block: 'center' }));
}

document.querySelectorAll('[data-course-invitation]').forEach((invitation) => {
  const select = invitation.querySelector('[data-invitation-course]');
  const code = invitation.querySelector('[data-invitation-code]');
  const link = invitation.querySelector('[data-invitation-link]');
  const sync = () => {
    const option = select?.selectedOptions[0];
    if (code) code.value = option?.dataset.code || '';
    if (link) link.value = option?.dataset.link || '';
  };
  select?.addEventListener('change', sync);
  sync();
});

const pageEditor = document.querySelector('.editor-form');
if (pageEditor) {
  let dirty = false;
  let submitting = false;
  const unsavedIndicator = pageEditor.querySelector('[data-unsaved-indicator]');
  const setDirty = (value) => {
    dirty = value;
    if (unsavedIndicator) unsavedIndicator.classList.toggle('visible', value);
  };
  const markDirty = () => setDirty(true);
  pageEditor.addEventListener('input', markDirty);
  pageEditor.addEventListener('change', markDirty);
  pageEditor.addEventListener('click', (event) => {
    if (event.target.closest('[data-add-block],[data-remove-block],[data-add-page-objective],[data-remove-page-objective]')) markDirty();
  });
  pageEditor.querySelectorAll('[data-comment-jump]').forEach((link) => link.addEventListener('click', (event) => {
    const target = document.querySelector(link.getAttribute('href'));
    if (!target) return;
    event.preventDefault();
    target.scrollIntoView({ block: 'start' });
  }));
  pageEditor.addEventListener('submit', () => {
    if (window.location.hash.startsWith('#collaboration-comments-')) {
      window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}`);
    }
    submitting = true;
    setDirty(false);
  });
  window.addEventListener('beforeunload', (event) => {
    if (!dirty || submitting) return;
    event.preventDefault();
    event.returnValue = '';
  });
}

document.querySelectorAll('[data-group-state-key]').forEach((group) => {
  const key = `liike:pathway-group:${group.dataset.groupStateKey}`;
  const content = group.querySelector('.pathway-group-content');
  const toggle = group.querySelector('.pathway-group-toggle');
  const editing = !!group.querySelector('.item-settings');
  const anchor = window.location.hash && document.getElementById(window.location.hash.slice(1));
  let open = true;
  try { open = editing || (anchor && anchor !== group && group.contains(anchor)) || sessionStorage.getItem(key) !== 'closed'; } catch (_) { /* storage optional */ }
  content.classList.toggle('show', !!open);
  toggle.classList.toggle('collapsed', !open);
  toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  toggle.addEventListener('click', () => bootstrap.Collapse.getOrCreateInstance(content, { toggle: false }).toggle());
  content.addEventListener('show.bs.collapse', () => { toggle.classList.remove('collapsed');toggle.setAttribute('aria-expanded', 'true'); });
  content.addEventListener('hide.bs.collapse', () => { toggle.classList.add('collapsed');toggle.setAttribute('aria-expanded', 'false'); });
  const remember = () => {
    try { sessionStorage.setItem(key, content.classList.contains('show') ? 'open' : 'closed'); } catch (_) { /* storage optional */ }
  };
  content.addEventListener('shown.bs.collapse', remember);
  content.addEventListener('hidden.bs.collapse', remember);
  remember(); // Keep an opening forced by a step anchor when navigating again.
});

const pathwaySortable = document.querySelector('[data-pathway-sortable]');
if (pathwaySortable) {
  const rows = () => Array.from(pathwaySortable.querySelectorAll('[data-pathway-row]'));
  const clearDropMarkers = () => pathwaySortable.querySelectorAll('.pathway-drop-before,.pathway-drop-after,.pathway-group-drop').forEach((element) => element.classList.remove('pathway-drop-before', 'pathway-drop-after', 'pathway-group-drop'));

  // Move a whole group as a top-level block, including when it is empty or collapsed.
  pathwaySortable.querySelectorAll('[data-group-drag-handle]').forEach((handle) => {
    const group = handle.closest('[data-pathway-group]');
    const form = group.querySelector('[data-group-order-form]');
    let gesture = null;
    let suppressClick = false;
    const roots = () => Array.from(pathwaySortable.children).filter((element) => element.matches('[data-pathway-group],[data-pathway-row]') && element !== group);
    const clear = () => pathwaySortable.querySelectorAll('.pathway-root-before,.pathway-root-after').forEach((element) => element.classList.remove('pathway-root-before', 'pathway-root-after'));
    handle.addEventListener('pointerdown', (event) => {
      if (event.button !== 0 || event.target.closest('[data-group-actions]')) return;
      suppressClick = false;
      gesture = { id: event.pointerId, y: event.clientY, active: false, target: null, after: false };
    });
    handle.addEventListener('pointermove', (event) => {
      if (!gesture || gesture.id !== event.pointerId) return;
      if (!gesture.active && Math.abs(event.clientY - gesture.y) < 8) return;
      if (!gesture.active) { gesture.active = true; handle.setPointerCapture?.(event.pointerId); group.classList.add('pathway-group-dragging'); }
      suppressClick = true;
      event.preventDefault();clear();
      const hit = document.elementFromPoint(event.clientX, event.clientY);
      const target = hit?.closest('[data-pathway-group]') || hit?.closest('[data-pathway-row]');
      gesture.target = null;
      if (target && roots().includes(target)) {
        gesture.target = target.dataset.pathwayGroup ? `g${target.dataset.pathwayGroup}` : `i${target.dataset.itemId}`;
        const bounds = target.getBoundingClientRect();
        gesture.after = event.clientY >= bounds.top + bounds.height / 2;
        target.classList.add(gesture.after ? 'pathway-root-after' : 'pathway-root-before');
      }
      if (event.clientY < 85) window.scrollBy({ top: -18, behavior: 'instant' });
      else if (event.clientY > innerHeight - 85) window.scrollBy({ top: 18, behavior: 'instant' });
    });
    const finish = (event, cancelled = false) => {
      if (!gesture || gesture.id !== event.pointerId) return;
      const move = gesture;gesture = null;clear();group.classList.remove('pathway-group-dragging');
      try { handle.releasePointerCapture?.(event.pointerId); } catch (_) { /* already released */ }
      if (!cancelled && move.active && move.target) { form.elements.target.value = move.target;form.elements.after.value = move.after ? '1' : '0';form.requestSubmit(); }
    };
    handle.addEventListener('pointerup', (event) => finish(event));
    handle.addEventListener('pointercancel', (event) => finish(event, true));
    handle.addEventListener('click', (event) => { if (suppressClick) { event.preventDefault();event.stopPropagation();suppressClick = false; } }, true);
    handle.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && gesture) finish({ pointerId: gesture.id }, true);
      if (event.target === handle && ['ArrowUp', 'ArrowDown'].includes(event.key)) { event.preventDefault();form.elements.target.value = event.key === 'ArrowUp' ? 'previous' : 'next';form.requestSubmit(); }
    });
  });

  pathwaySortable.querySelectorAll('[data-pathway-position-form]').forEach((form) => {
    const handle = form.querySelector('[data-pathway-drag-handle]');
    const displayInput = form.querySelector('[data-pathway-display-input]');
    const orderTarget = form.querySelector('[data-pathway-order-target]');
    const groupInput = form.querySelector('[data-pathway-group-input]');
    const row = form.closest('[data-pathway-row]');
    if (!handle || !orderTarget || !row) return;
    const initialPosition = Number(row.dataset.position || orderTarget.value);
    const initialDisplayPosition = Number(row.dataset.displayPosition || 0);

    displayInput?.addEventListener('change', () => {
      const target = Number.parseInt(displayInput.value, 10);
      const maximum = Number.parseInt(displayInput.max, 10);
      if (!Number.isInteger(target) || target < 1 || target > maximum) { displayInput.value = String(initialDisplayPosition); return; }
      if (target === initialDisplayPosition) return;
      const candidates = rows().filter((candidate) => candidate !== row);
      const visibleCandidates = candidates.filter((candidate) => candidate.dataset.displayPosition !== '');
      const anchor = target <= visibleCandidates.length ? visibleCandidates[target - 1] : visibleCandidates[visibleCandidates.length - 1];
      orderTarget.value = String(anchor ? candidates.indexOf(anchor) + (target <= visibleCandidates.length ? 1 : 2) : 1);
      if (groupInput) groupInput.value = '';
      form.requestSubmit();
    });

    let gesture = null;
    handle.addEventListener('pointerdown', (event) => {
      if (event.button !== 0) return;
      gesture = { pointerId: event.pointerId, startY: event.clientY, target: initialPosition, groupId: Number(row.dataset.groupId || 0), valid: false, active: false };
      handle.setPointerCapture?.(event.pointerId);
    });
    handle.addEventListener('pointermove', (event) => {
      if (!gesture || gesture.pointerId !== event.pointerId) return;
      if (!gesture.active && Math.abs(event.clientY - gesture.startY) < 8) return;
      if (!gesture.active) {
        gesture.active = true;
        row.classList.add('pathway-dragging');
        pathwaySortable.classList.add('pathway-sorting');
      }
      event.preventDefault();
      clearDropMarkers();
      const candidates = rows().filter((candidate) => candidate !== row);
      const hit = document.elementFromPoint(event.clientX, event.clientY);
      const groupTarget = hit?.closest('[data-pathway-group-target]');
      const targetRow = hit?.closest('[data-pathway-row]');
      gesture.valid = false;
      if (groupTarget && pathwaySortable.contains(groupTarget)) {
        gesture.target = 0;
        gesture.groupId = Number(groupTarget.dataset.pathwayGroupTarget);
        gesture.valid = true;
        groupTarget.classList.add('pathway-group-drop');
      } else if (targetRow && targetRow !== row && pathwaySortable.contains(targetRow)) {
        const bounds = targetRow.getBoundingClientRect();
        const after = event.clientY >= bounds.top + bounds.height / 2;
        gesture.target = candidates.indexOf(targetRow) + (after ? 2 : 1);
        gesture.groupId = Number(targetRow.dataset.groupId || 0);
        gesture.valid = true;
        targetRow.classList.add(after ? 'pathway-drop-after' : 'pathway-drop-before');
      }
      if (event.clientY < 72) window.scrollBy(0, -14);
      else if (event.clientY > window.innerHeight - 72) window.scrollBy(0, 14);
    });
    const finishGesture = (event, cancelled = false) => {
      if (!gesture || gesture.pointerId !== event.pointerId) return;
      const target = gesture.target;
      const active = gesture.active;
      const groupId = gesture.groupId;
      const valid = gesture.valid;
      gesture = null;
      row.classList.remove('pathway-dragging');
      pathwaySortable.classList.remove('pathway-sorting');
      clearDropMarkers();
      try { handle.releasePointerCapture?.(event.pointerId); } catch (_) { /* already released */ }
      if (!cancelled && active && valid && (target !== initialPosition || groupId !== Number(row.dataset.groupId || 0))) {
        orderTarget.value = String(target);
        if (groupInput) groupInput.value = String(groupId);
        form.requestSubmit();
      }
    };
    handle.addEventListener('pointerup', (event) => finishGesture(event));
    handle.addEventListener('pointercancel', (event) => finishGesture(event, true));
    handle.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && gesture) finishGesture({ pointerId: gesture.pointerId }, true);
    });
  });
}

document.querySelector('[data-print-pdf]')?.addEventListener('click', () => {
  const frame = document.querySelector('[data-pdf-frame]');
  frame?.contentWindow?.focus();
  frame?.contentWindow?.print();
});

document.querySelectorAll('.student-access').forEach((section) => {
  const students = section.querySelector('[data-allowed-students]');
  const radios = section.querySelectorAll('input[name="access_mode"]');
  if (!students || !radios.length) return;
  const syncStudentSelection = () => {
    const restricted = section.querySelector('input[name="access_mode"]:checked')?.value === 'restricted';
    students.hidden = !restricted;
    students.querySelectorAll('input').forEach((input) => { input.disabled = !restricted; });
  };
  radios.forEach((radio) => radio.addEventListener('change', syncStudentSelection));
  syncStudentSelection();
});

const frameworkPanel = document.querySelector('.pathway-side-column .framework-panel');
if (frameworkPanel) {
  const courseId = frameworkPanel.querySelector('input[name="course_id"]')?.value;
  const headings = Array.from(frameworkPanel.children).filter((element) => element.tagName === 'H2');
  const definitions = [
    { kind: 'objectives', exportLabel: ui('csv_export_objectives', 'Exporter les objectifs en CSV') },
    { kind: 'skills', exportLabel: ui('csv_export_skills', 'Exporter les compétences en CSV'), importLabel: ui('csv_import_skills', 'Importer les compétences depuis un CSV') },
    { kind: 'rewards', exportLabel: ui('csv_export_rewards', 'Exporter les encouragements en CSV'), importLabel: ui('csv_import_rewards', 'Importer les encouragements depuis un CSV') },
  ];
  const hiddenInput = (name, value) => { const input = document.createElement('input'); input.type = 'hidden'; input.name = name; input.value = value; return input; };
  if (courseId) definitions.forEach((definition, index) => {
    const heading = headings[index]; if (!heading) return;
    const actions = document.createElement('span'); actions.className = 'framework-csv-actions';
    const exportForm = document.createElement('form'); exportForm.method = 'post'; exportForm.className = 'framework-csv-action';
    exportForm.append(hiddenInput('token', document.body.dataset.csrf || ''), hiddenInput('action', 'export_framework_csv'), hiddenInput('course_id', courseId), hiddenInput('kind', definition.kind));
    const exportButton = document.createElement('button'); exportButton.type = 'submit'; exportButton.className = 'framework-icon-button'; exportButton.title = definition.exportLabel; exportButton.setAttribute('aria-label', definition.exportLabel); exportButton.innerHTML = '<i class="bi bi-cloud-arrow-down" aria-hidden="true"></i>'; exportForm.append(exportButton); actions.append(exportForm);
    if (definition.importLabel) {
      const importForm = document.createElement('form'); importForm.method = 'post'; importForm.enctype = 'multipart/form-data'; importForm.className = 'framework-csv-action';
      importForm.append(hiddenInput('token', document.body.dataset.csrf || ''), hiddenInput('action', 'import_framework_csv'), hiddenInput('course_id', courseId), hiddenInput('kind', definition.kind));
      const file = document.createElement('input'); file.type = 'file'; file.name = 'framework_csv'; file.accept = '.csv,text/csv'; file.required = true; file.className = 'framework-csv-file'; file.id = `framework-csv-${definition.kind}`; file.addEventListener('change', () => { if (file.files?.length) importForm.requestSubmit(); }); importForm.append(file);
      const label = document.createElement('label'); label.className = 'framework-icon-button'; label.htmlFor = file.id; label.title = definition.importLabel; label.setAttribute('aria-label', definition.importLabel); label.innerHTML = '<i class="bi bi-cloud-arrow-up" aria-hidden="true"></i>'; importForm.append(label); actions.append(importForm);
    }
    heading.append(actions);
  });
  frameworkPanel.querySelectorAll('.framework-item input[name="skill_id"]').forEach((input) => {
    const item = input.closest('.framework-item'); const removeForm = input.closest('form'); if (!item || !removeForm) return;
    const button = document.createElement('button'); button.type = 'button'; button.className = 'framework-edit-trigger'; button.dataset.bsToggle = 'modal'; button.dataset.bsTarget = `#skill-edit-modal-${input.value}`; button.title = ui('edit_skill', 'Modifier cette compétence'); button.setAttribute('aria-label', button.title); button.innerHTML = '<i class="bi bi-pencil" aria-hidden="true"></i>'; item.insertBefore(button, removeForm);
  });
  frameworkPanel.querySelectorAll('.reward-type input[name="reward_type_id"]').forEach((input) => {
    const item = input.closest('.reward-type'); const removeForm = input.closest('form'); if (!item || !removeForm) return;
    const button = document.createElement('button'); button.type = 'button'; button.className = 'framework-edit-trigger'; button.dataset.bsToggle = 'modal'; button.dataset.bsTarget = `#reward-edit-modal-${input.value}`; button.title = ui('edit_reward', 'Modifier cet encouragement'); button.setAttribute('aria-label', button.title); button.innerHTML = '<i class="bi bi-pencil" aria-hidden="true"></i>'; item.insertBefore(button, removeForm);
  });
}

document.querySelectorAll('[data-pathway-type]').forEach((toggle) => {
  const form = toggle.closest('form');
  const weight = form?.querySelector('[data-evaluation-weight]');
  const typeWarning = form?.querySelector('[data-pathway-type-warning]');
  const eventFields = form?.querySelector('[data-event-fields]');
  const allDay = form?.querySelector('[data-event-all-day]');
  const syncType = () => {
    if (weight) weight.hidden = toggle.value !== 'evaluation';
    if (typeWarning) {
      const original = typeWarning.dataset.originalType;
      const evaluationChanged = (original === 'evaluation') !== (toggle.value === 'evaluation');
      const selfEvaluationRemoved = ['self', 'binary'].includes(original) && toggle.value !== original;
      const teacherDataRemoved = (evaluationChanged || (selfEvaluationRemoved && toggle.value !== 'evaluation'))
        && typeWarning.dataset.hasTeacherData === '1';
      const studentDataRemoved = selfEvaluationRemoved && typeWarning.dataset.hasStudentData === '1';
      typeWarning.hidden = !(original === 'evaluation' && toggle.value !== original) && !teacherDataRemoved && !studentDataRemoved;
      const confirmation = typeWarning.querySelector('[data-confirm-type-reset]');
      if (confirmation) { confirmation.disabled = typeWarning.hidden; confirmation.required = !typeWarning.hidden; if (typeWarning.hidden) confirmation.checked = false; }
    }
    const skills = form?.querySelector('[data-pathway-skills]');
    if (skills) { skills.hidden = ['event', 'binary'].includes(toggle.value); skills.querySelectorAll('input').forEach(input => { input.disabled = skills.hidden; }); }
    const isEvent = toggle.value === 'event';
    if (eventFields) eventFields.hidden = !isEvent;
    eventFields?.querySelectorAll('[data-event-date]').forEach((input) => { input.required = isEvent; });
    eventFields?.querySelectorAll('[data-event-time]').forEach((input) => { input.required = isEvent && !allDay.checked; });
    eventFields?.querySelectorAll('[data-event-time-field]').forEach((field) => { field.hidden = allDay.checked; });
  };
  toggle.addEventListener('change', syncType);
  allDay?.addEventListener('change', syncType);
  syncType();
});

document.querySelectorAll('[data-page-picker]').forEach((picker) => {
  const select = picker.querySelector('[data-page-picker-select]');
  const fallback = picker.querySelector('.page-picker-fallback');
  const enhanced = picker.querySelector('[data-page-picker-enhanced]');
  const search = picker.querySelector('[data-page-picker-search]');
  const empty = picker.querySelector('[data-page-picker-empty]');
  const results = Array.from(picker.querySelectorAll('[data-page-picker-result]'));
  if (!select || !enhanced || !search) return;
  fallback.hidden = true;
  enhanced.hidden = false;
  const fold = (value) => String(value || '').toLocaleLowerCase(locale).normalize('NFD').replace(/\p{Diacritic}/gu, '').trim();
  let chosenPageId = '';
  const selectPage = (id, collapse = false) => {
    select.value = String(id);
    results.forEach((result) => {
      const selected = result.dataset.pageId === String(id);
      result.classList.toggle('selected', selected);
      result.setAttribute('aria-pressed', selected ? 'true' : 'false');
      if (collapse) result.hidden = !selected;
    });
    if (collapse) {
      chosenPageId = String(id);
      search.value = '';
      if (empty) empty.hidden = true;
    }
  };
  const filterPages = () => {
    const query = fold(search.value);
    let visible = 0;
    results.forEach((result) => {
      const matches = chosenPageId !== ''
        ? result.dataset.pageId === chosenPageId
        : query !== '' && fold(result.dataset.pageSearchText).includes(query);
      result.hidden = !matches;
      if (matches) visible++;
    });
    if (empty) empty.hidden = chosenPageId !== '' || query === '' || visible !== 0;
  };
  results.forEach((result) => result.addEventListener('click', () => selectPage(result.dataset.pageId, true)));
  search.addEventListener('input', () => { chosenPageId = ''; filterPages(); });
  selectPage(select.value);
  filterPages();
});

if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => navigator.serviceWorker.register('sw.js'));
}

document.querySelectorAll('[data-copy-target]').forEach((button) => button.addEventListener('click', async () => {
  const input = document.getElementById(button.dataset.copyTarget);
  if (!input) return;
  try {
    if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(input.value);
    else {
      input.select();
      document.execCommand('copy');
      input.setSelectionRange(0, 0);
    }
    const label = button.querySelector('span');
    const previous = label?.textContent;
    if (label) label.textContent = button.dataset.copyLabel || 'Copié !';
    window.setTimeout(() => { if (label) label.textContent = previous; }, 1600);
  } catch (_) {
    input.focus();
    input.select();
  }
}));

document.querySelectorAll('form[method="post"]').forEach((form) => {
  if (!form.querySelector('[name="token"]') && document.body.dataset.csrf) {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'token';
    input.value = document.body.dataset.csrf;
    form.prepend(input);
  }
});

document.querySelectorAll('form[method="post"]').forEach((form) => form.addEventListener('submit', (event) => {
  const action = form.querySelector('[name="action"]')?.value;
  const overwrite = form.querySelector('[name="mode"]')?.value === 'overwrite';
  if (!overwrite || !['import_page', 'import_course', 'import_students'].includes(action)) return;
  const messages = {
    import_page: ui('confirm_page', 'Écraser cette page et remplacer tous ses blocs et tags ?'),
    import_course: ui('confirm_course', 'Écraser ce parcours ? Ses anciennes étapes, progressions et encouragements liés seront supprimés.'),
    import_students: ui('confirm_students', 'Écraser, pour les apprenants importés, leurs inscriptions à vos parcours ?'),
  };
  if (!window.confirm(messages[action])) event.preventDefault();
}));

document.querySelectorAll('[data-student-import]').forEach((form) => form.addEventListener('submit', (event) => {
  if (event.defaultPrevented) return;
  if (form.querySelector('[name="account_activation"]')?.value !== 'immediate') return;
  if (!window.confirm(form.dataset.immediateConfirm || '')) event.preventDefault();
}));

document.querySelectorAll('[data-password-toggle]').forEach((button) => button.addEventListener('click', () => {
  const input = button.closest('.password-input')?.querySelector('input');
  if (!input) return;
  const visible = input.type === 'text';
  input.type = visible ? 'password' : 'text';
  const label = visible ? button.dataset.showLabel : button.dataset.hideLabel;
  button.setAttribute('aria-label', label || '');
  button.title = label || '';
  const icon = button.querySelector('i');
  icon?.classList.toggle('bi-eye', visible);
  icon?.classList.toggle('bi-eye-slash', !visible);
  input.focus();
}));

const firstName = document.querySelector('[name="first_name"]');
const lastName = document.querySelector('[name="last_name"]');
const preview = document.querySelector('[data-code-preview] b');
const updateCode = () => {
  if (!preview) return;
  const first = Array.from((firstName?.value || '').replace(/\s/gu, '')).slice(0, 2).join('');
  const last = Array.from((lastName?.value || '').replace(/\s/gu, '')).slice(0, 3).join('');
  preview.textContent = (first + last).toLocaleUpperCase(locale) || '— — — — —';
};
[firstName, lastName].forEach((input) => input?.addEventListener('input', () => {
  if (input === lastName) input.value = input.value.toLocaleUpperCase(locale);
  updateCode();
}));

document.querySelectorAll('[data-uppercase]').forEach((input) => input.addEventListener('blur', () => {
  input.value = input.value.toLocaleUpperCase(locale);
}));

const learningTracker = document.querySelector('[data-learning-tracker]');
if (learningTracker && document.body.dataset.csrf) {
  const visitToken = globalThis.crypto?.randomUUID
    ? globalThis.crypto.randomUUID().replaceAll('-', '')
    : (String(Date.now()) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2));
  let activeSeconds = 0;
  let lastTick = Date.now();
  let lastSent = -1;

  const updateActiveTime = () => {
    const now = Date.now();
    if (!document.hidden) activeSeconds += Math.min(30, Math.max(0, (now - lastTick) / 1000));
    lastTick = now;
  };
  const sendActivity = () => {
    updateActiveTime();
    const rounded = Math.floor(activeSeconds);
    if (rounded === lastSent) return;
    const data = new FormData();
    data.set('token', document.body.dataset.csrf);
    data.set('action', 'track_learning_activity');
    data.set('item_id', learningTracker.dataset.itemId);
    data.set('visit_token', visitToken);
    data.set('active_seconds', String(rounded));
    navigator.sendBeacon(window.location.href, data);
    lastSent = rounded;
  };

  sendActivity();
  const heartbeat = window.setInterval(sendActivity, 60000);
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) sendActivity();
    else lastTick = Date.now();
  });
  window.addEventListener('pagehide', () => {
    sendActivity();
    window.clearInterval(heartbeat);
  });
}

// QCM drafts: only an explicit form submission grades the quiz.
document.querySelectorAll('[data-qcm-storage]').forEach((card) => {
  const storageKey = `liike:qcm:${window.location.pathname}:${card.dataset.qcmStorage}`;
  const form = card.querySelector('[data-qcm-form]');
  const removeLocal = () => { try { localStorage.removeItem(storageKey); } catch (_) { /* Storage may be unavailable. */ } };
  if (!form) { removeLocal(); return; }
  const inputs = Array.from(form.querySelectorAll('.qcm-options input'));
  const status = form.querySelector('[data-qcm-status]');
  let revision = Number(form.dataset.revision);
  const attemptCount = Number(form.dataset.attemptCount);
  let dirty = false;
  let saving = false;
  let submitting = false;
  let conflict = false;
  let sent = null;
  const answers = () => {
    const result = {};
    inputs.forEach((input) => {
      const name = input.name.match(/^answers\[(q\d+)\]\[\]$/)?.[1];
      if (!name) return;
      result[name] ||= [];
      if (input.checked) result[name].push(Number(input.value));
    });
    Object.values(result).forEach((values) => values.sort((a, b) => a - b));
    return result;
  };
  const snapshot = () => JSON.stringify(answers());
  const persist = () => {
    try { localStorage.setItem(storageKey, JSON.stringify({ answers: answers(), revision, attemptCount, sent })); }
    catch (_) { /* Server autosave still works when browser storage is disabled. */ }
  };
  try {
    const local = JSON.parse(localStorage.getItem(storageKey) || 'null');
    // A response may have been lost while the server successfully saved the request.
    if (local && local.attemptCount === attemptCount
      && (local.revision === revision || (local.revision + 1 === revision && local.sent === snapshot()))) {
      inputs.forEach((input) => {
        const name = input.name.match(/^answers\[(q\d+)\]\[\]$/)?.[1];
        input.checked = Array.isArray(local.answers?.[name]) && local.answers[name].includes(Number(input.value));
      });
      dirty = true;
    } else if (local) removeLocal();
  } catch (_) { removeLocal(); }

  const save = async () => {
    if (!dirty || saving || submitting || conflict) return;
    saving = true;
    sent = snapshot();
    persist();
    status.textContent = status.dataset.saving;
    const data = new FormData(form);
    data.set('action', 'save_qcm_draft');
    data.set('revision', String(revision));
    data.set('attempt_count', String(attemptCount));
    let saved = false;
    try {
      const response = await fetch(form.getAttribute('action') || window.location.href, { method: 'POST', body: data, headers: { Accept: 'application/json' }, keepalive: true });
      const result = await response.json();
      if (!response.ok || result.status !== 'saved') {
        if (['conflict', 'changed', 'forbidden', 'invalid'].includes(result.status)) {
          conflict = true;
          status.textContent = status.dataset.conflict;
        }
        throw new Error('Draft save failed');
      }
      revision = result.revision;
      dirty = snapshot() !== sent;
      sent = null;
      if (dirty) persist(); else removeLocal();
      status.textContent = status.dataset.saved;
      saved = true;
    } catch (_) {
      if (!conflict) status.textContent = status.dataset.error;
    } finally {
      saving = false;
    }
    if (saved && dirty) void save();
  };
  form.addEventListener('change', () => {
    dirty = true;
    persist();
    void save();
  });
  form.addEventListener('submit', (event) => {
    if (event.defaultPrevented) return;
    if (conflict || (form.dataset.qcmConfirm && !window.confirm(form.dataset.qcmConfirm))) {
      event.preventDefault();
      return;
    }
    // Keep the local copy until a subsequent page confirms the submission.
    persist();
    submitting = true;
  });
  window.addEventListener('beforeunload', (event) => {
    if (!dirty || submitting) return;
    persist();
    event.preventDefault();
    event.returnValue = '';
  });
  document.addEventListener('visibilitychange', () => { if (document.hidden) void save(); });
  window.addEventListener('pagehide', () => { if (dirty && !submitting) { persist(); void save(); } });
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) window.location.reload();
  });
  window.addEventListener('online', () => { void save(); });
  window.setInterval(() => { void save(); }, 15000);
  if (dirty) void save();
});

// Work submissions: a private draft is distinct from an explicit, locked hand-in.
document.querySelectorAll('[data-work-storage]').forEach((card) => {
  const key = `liike:work:${location.pathname}:${card.dataset.workStorage}`;
  const form = card.querySelector('[data-work-form]');
  const removeLocal = () => { try { localStorage.removeItem(key); } catch (_) {} };
  if (!form) { removeLocal(); return; }
  const messages = JSON.parse(form.dataset.workMessages);
  const text = form.querySelector('[data-work-text]');
  const url = form.querySelector('[data-work-url]');
  const status = form.querySelector('[data-work-status]');
  const revisionInput = form.querySelector('[name=revision]');
  const blockRevision = Number(form.querySelector('[name=block_revision]').value);
  let revision = Number(revisionInput.value), dirty = false, submitting = false, conflict = false;
  let pending = null, timer = null, sent = null;
  const values = () => ({ url: url?.value || '', body: text?.value || '' });
  const snapshot = () => JSON.stringify(values());
  const persist = () => {
    try { localStorage.setItem(key, JSON.stringify({ values: values(), revision, blockRevision, sent })); } catch (_) {}
  };
  const count = () => {
    if (!text) return true;
    const length = Array.from(text.value.replace(/\r\n?/g, '\n')).length;
    form.querySelector('[data-work-counter]').textContent = `${length} / 512`;
    text.setCustomValidity(length > 512 ? messages.limit : '');
    return length <= 512;
  };
  const reportConflict = () => {
    conflict = true; status.textContent = messages.conflict;
    form.querySelector('[data-work-reload]').hidden = false;
  };
  try {
    const local = JSON.parse(localStorage.getItem(key) || 'null');
    if (local?.values && typeof local.values.body === 'string' && typeof local.values.url === 'string') {
      const matches = local.blockRevision === blockRevision &&
        (local.revision === revision || (local.revision + 1 === revision && local.sent === snapshot()));
      if (text) text.value = local.values.body;
      if (url) url.value = local.values.url;
      dirty = true;
      if (!matches) reportConflict();
    }
  } catch (_) { removeLocal(); }
  count();
  form.querySelector('[data-work-reload]').addEventListener('click', () => { removeLocal(); dirty = false; location.reload(); });
  const request = async (submit) => {
    sent = snapshot(); persist();
    const data = new FormData(form);
    data.set('action', submit ? 'submit_work' : 'save_work');
    data.set('revision', String(revision));
    const response = await fetch(form.getAttribute('action') || location.href, {
      method: 'POST', body: data, headers: { Accept: 'application/json' }, keepalive: true,
    });
    const result = await response.json();
    if (result.status === 'already_submitted' || result.status === 'submitted') {
      dirty = false; removeLocal(); location.reload(); return true;
    }
    if (!response.ok || result.status !== 'saved') {
      if (['conflict', 'changed', 'forbidden'].includes(result.status)) reportConflict();
      else status.textContent = result.message || messages.error;
      return false;
    }
    revision = result.revision; revisionInput.value = String(revision);
    dirty = snapshot() !== sent; sent = null;
    if (dirty) persist(); else removeLocal();
    status.textContent = messages.saved;
    return true;
  };
  const save = () => {
    if (!dirty || pending || submitting || conflict || !count()) return pending || Promise.resolve(false);
    status.textContent = messages.saving;
    pending = request(false).catch(() => { status.textContent = messages.error; return false; });
    const active = pending;
    active.then((saved) => { pending = null; if (saved && dirty) void save(); });
    return active;
  };
  form.addEventListener('input', () => {
    dirty = true; persist();
    const valid = count();
    if (!conflict) status.textContent = valid ? messages.saving : messages.limit;
    clearTimeout(timer); timer = setTimeout(() => { void save(); }, 450);
  });
  form.addEventListener('change', () => { dirty = true; persist(); void save(); });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const draft = !!event.submitter?.matches('[data-work-save]');
    if (submitting || conflict || !count()) { if (!count()) form.reportValidity(); return; }
    if (draft) { dirty = true; await save(); return; }
    if (!form.reportValidity() || !window.confirm(messages.confirm)) return;
    submitting = true; clearTimeout(timer); persist();
    form.querySelectorAll('button').forEach((button) => { button.disabled = true; });
    try {
      if (pending) await pending;
      if (!conflict) await request(true);
    } catch (_) { status.textContent = messages.error; }
    finally { submitting = false; form.querySelectorAll('button').forEach((button) => { button.disabled = false; }); }
  });
  window.addEventListener('beforeunload', (event) => {
    if (dirty && !submitting) { persist(); event.preventDefault(); event.returnValue = ''; }
  });
  window.addEventListener('pagehide', () => { if (dirty) { persist(); void save(); } });
  document.addEventListener('visibilitychange', () => { if (document.hidden) void save(); });
  window.addEventListener('pageshow', (event) => { if (event.persisted) location.reload(); });
  window.addEventListener('online', () => { void save(); });
  setInterval(() => { void save(); }, 15000);
  if (dirty) void save();
});

// Return to the sharing dialog after saving its settings, in the same context.
if (/^#page-share-\d+$/.test(location.hash)) {
  const shareDialog = document.getElementById(location.hash.slice(1));
  if (shareDialog) bootstrap.Modal.getOrCreateInstance(shareDialog).show();
}
