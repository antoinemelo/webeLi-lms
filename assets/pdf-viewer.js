/* Shared PDF reader for uploaded documents and private report exports. No PDF is cached. */
(() => {
  let labels = {};
  try { labels = JSON.parse(document.body.dataset.i18n || '{}'); } catch (_) { /* French fallback. */ }
  const ui = (key, fallback) => labels[key] || fallback;
  const useViewer = () => window.matchMedia('(display-mode: standalone)').matches
    || window.navigator.standalone === true || window.matchMedia('(max-width:850px)').matches;

  const pdfLinks = Array.from(document.querySelectorAll('[data-pdf-viewer], .reader-pdf-download, .file-card[href], .reader a[href]')).filter((link) => {
    if (link.matches('[data-pdf-viewer], .reader-pdf-download')) return true;
    try { return /\.pdf$/i.test(new URL(link.href, document.baseURI).pathname); } catch (_) { return false; }
  });
  const pdfForms = [...document.querySelectorAll('form[data-pdf-export]')];
  if (pdfLinks.length > 0 || pdfForms.length > 0) {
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
    let currentRequest = null;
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
      const target = currentRequest?.returnFocus;
      currentRequest = null;
      const visibleTarget = target?.getClientRects().length ? target : target?.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]');
      visibleTarget?.focus({ preventScroll: true });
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
      retryButton.addEventListener('click', () => { if (currentRequest) openPdf(currentRequest, false); });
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
      const data = new Uint8Array(await blob.arrayBuffer());
      if (ownRequest !== requestNumber) return;
      const task = pdfjs.getDocument({ data });
      loadingTask = task;
      const reader = await task.promise;
      if (ownRequest !== requestNumber) { await reader.destroy(); return; }
      pdfDocument = reader;
      const total = reader.numPages;
      await new Promise((resolve) => window.requestAnimationFrame(resolve));
      for (let number = 1; number <= total; number++) {
        if (ownRequest !== requestNumber) return;
        status.textContent = progressLabel(number, total);
        const page = await reader.getPage(number);
        if (ownRequest !== requestNumber) return;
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

    const openPdf = async (request, addHistory = true) => {
      if (!overlay) createViewer();
      releasePdf();
      const ownRequest = ++requestNumber;
      currentRequest = request;
      title.textContent = request.title || ui('pdf_preview', 'Aperçu PDF');
      status.textContent = '';
      pages.replaceChildren();
      message.hidden = true;
      loading.hidden = false;
      shareButton.hidden = true;
      downloadLink.removeAttribute('href'); downloadLink.target = '_blank'; downloadLink.rel = 'noopener';
      if (!request.body) downloadLink.href = request.url;
      downloadLink.download = ''; downloadLink.hidden = !!request.body;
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
        const response = await fetch(request.url, {
          method: request.body ? 'POST' : 'GET',
          body: request.body || undefined,
          credentials: 'same-origin',
          cache: 'no-store',
          headers: { Accept: 'application/pdf' },
          signal: fetchController.signal,
        });
        if (!response.ok || !/^application\/pdf(?:;|$)/i.test(response.headers.get('Content-Type') || '')) throw new Error(`PDF ${response.status}`);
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
      if (!useViewer()) return;
      if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      openPdf({ url: link.href, title: link.dataset.pdfTitle || link.querySelector('b')?.textContent, returnFocus: link });
    }));
    pdfForms.forEach((form) => form.addEventListener('submit', (event) => {
      if (!useViewer() || event.defaultPrevented || form.elements.format?.value !== 'pdf') return;
      event.preventDefault();
      // Keep the selected learners and CSRF token together, also for a manual retry.
      const body = new FormData(form);
      const modal = form.closest('.modal');
      const trigger = modal && document.querySelector(`[data-bs-target="#${CSS.escape(modal.id)}"]`);
      if (modal) window.bootstrap?.Modal.getInstance(modal)?.hide();
      openPdf({ url: form.action || location.href, title: form.dataset.pdfTitle, body, returnFocus: trigger || event.submitter });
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
    window.addEventListener('pagehide', () => { viewerHistoryActive = false; closeViewer(); });
  }

})();
