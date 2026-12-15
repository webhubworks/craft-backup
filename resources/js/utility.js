// Backups utility. Craft runs this on every visit to the utility, before Vue mounts
// the content, so it waits for the shell and initializes each shell only once.
(() => {
  const headers = (accept) => ({
    Accept: accept,
    'X-Requested-With': 'XMLHttpRequest',
    'X-CSRF-TOKEN': window.Craft?.csrfTokenValue ?? '',
  });

  const request = async (url, method = 'GET', accept = 'application/json') => {
    const response = await fetch(url, { method, headers: headers(accept), credentials: 'same-origin' });
    if (!response.ok) {
      const data = await response.json().catch(() => ({}));
      throw new Error(data.message || `HTTP ${response.status}`);
    }
    return accept === 'application/json' ? response.json() : response.text();
  };

  const setBusy = (button, busy) => {
    button.toggleAttribute('disabled', busy);
    button.toggleAttribute('loading', busy);
  };

  // Calls check() every `ms` until it returns true, throws, or the utility is gone.
  // Jobs time out after an hour, so stop following one after that.
  const poll = (root, check, onError, ms) => {
    const until = Date.now() + 3600 * 1000;
    const tick = async () => {
      if (!root.isConnected) return;
      if (Date.now() > until) return onError(new Error(root.dataset.cbRequestError));
      try {
        if (await check()) return;
      } catch (error) {
        onError(error);
        return;
      }
      setTimeout(tick, ms);
    };
    setTimeout(tick, ms);
  };

  const loadCard = async (root, name) => {
    const body = root.querySelector(`[data-cb-card="${name}"] [data-cb-body]`);
    body.setAttribute('aria-busy', 'true');
    try {
      // Craft wraps the utility in a form, and innerHTML inside a form drops the first nested one: the newest backup's download.
      const template = document.createElement('template');
      template.innerHTML = await request(body.closest('[data-cb-card]').dataset.cbUrl, 'GET', 'text/html');
      body.replaceChildren(template.content);
    } catch (error) {
      const callout = document.createElement('craft-callout');
      callout.setAttribute('variant', 'danger');
      callout.textContent = `${root.dataset.cbLoadError} (${error.message})`;
      body.replaceChildren(callout);
    }
    body.removeAttribute('aria-busy');
    if (name === 'sanitize') watchSanitize(root);
  };

  const runBackup = async (root, button) => {
    const status = root.querySelector('[data-cb-run-status]');
    const fail = (error) => {
      status.textContent = error.message || root.dataset.cbRequestError;
      setBusy(button, false);
    };
    setBusy(button, true);
    try {
      const { message, queuedAt } = await request(root.dataset.cbRunUrl, 'POST');
      status.textContent = message;
      poll(root, async () => {
        const { lastRunAt } = await request(root.dataset.cbRunUrl);
        if (!lastRunAt || lastRunAt < queuedAt) return false;
        status.textContent = '';
        setBusy(button, false);
        ['health', 'checks', 'backups'].forEach((card) => loadCard(root, card));
        return true;
      }, fail, 5000);
    } catch (error) {
      fail(error);
    }
  };

  const createSanitizedCopy = async (root, button) => {
    setBusy(button, true);
    try {
      await request(root.dataset.cbSanitizeUrl, 'POST');
    } catch (error) {
      root.querySelector('[data-cb-sanitize-status]').textContent = error.message;
      setBusy(button, false);
      return;
    }
    loadCard(root, 'sanitize');
  };

  // The sanitize card marks a queued or running copy; follow it until it's done.
  const watchSanitize = (root) => {
    if (!root.querySelector('[data-cb-sanitize-state]:not([data-cb-sanitize-state=""])') || root.cbWatchingSanitize) return;
    root.cbWatchingSanitize = true;
    const done = () => {
      root.cbWatchingSanitize = false;
      loadCard(root, 'sanitize');
    };
    poll(root, async () => {
      const { status } = await request(root.dataset.cbSanitizeUrl);
      if (['queued', 'running'].includes(status?.state)) return false;
      if (status?.state === 'finished') loadCard(root, 'backups');
      done();
      return true;
    }, done, 3000);
  };

  const init = (root) => {
    root.dataset.cbReady = '';
    root.addEventListener('click', (event) => {
      const button = event.target.closest('[data-cb-run], [data-cb-sanitize]');
      if (!button || button.hasAttribute('disabled')) return;
      if (button.matches('[data-cb-run]')) runBackup(root, button);
      else createSanitizedCopy(root, button);
    });
    root.querySelectorAll('[data-cb-card]').forEach((card) => loadCard(root, card.dataset.cbCard));
  };

  const scan = () => {
    const roots = document.querySelectorAll('[data-cb-root]:not([data-cb-ready])');
    roots.forEach(init);
    return roots.length > 0;
  };
  if (!scan()) {
    const observer = new MutationObserver(() => scan() && observer.disconnect());
    observer.observe(document.body, { childList: true, subtree: true });
    setTimeout(() => observer.disconnect(), 10000);
  }
})();
