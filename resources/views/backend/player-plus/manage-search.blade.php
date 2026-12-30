<script data-plus-search>
(() => {
  if (!window.fetch || !window.AbortController) return;
  const input = document.getElementById('plus-search');
  const form = input.form;
  const results = document.getElementById('plus-results');
  const feedback = document.getElementById('plus-feedback');
  let timer, current;

  function refresh(page, delay = 0) {
    clearTimeout(timer);
    current?.abort();
    current = null;
    const url = new URL(location.href);
    url.search = new URLSearchParams(new FormData(form));
    if (page) url.searchParams.set('page', page);
    results.setAttribute('aria-busy', 'true');
    feedback.textContent = 'Searching…';
    timer = setTimeout(async () => {
      const request = current = new AbortController();
      const timeout = setTimeout(() => request.abort(), 12000);
      try {
        const response = await fetch(url, {
          headers: { Accept: 'application/json' },
          signal: request.signal,
          redirect: 'error'
        });
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (current !== request || request.signal.aborted) return;
        if (typeof data.html !== 'string') throw new Error();
        history.replaceState(history.state, '', url);
        results.innerHTML = data.html;
        document.querySelector('[data-plus-count]').textContent = data.activeCount;
        feedback.textContent = '';
        if (page) results.focus();
      } catch {
        if (current !== request) return;
        feedback.textContent = 'Results unchanged. ';
        const retry = document.createElement('a');
        retry.href = url;
        retry.textContent = 'Reload this search';
        feedback.append(retry);
      } finally {
        clearTimeout(timeout);
        if (current === request) results.removeAttribute('aria-busy');
      }
    }, delay);
  }

  input.addEventListener('input', () => refresh(null, 350));
  document.getElementById('plus-status').addEventListener('change', () => refresh());
  form.addEventListener('submit', event => {
    event.preventDefault();
    refresh();
  });
  results.addEventListener('click', event => {
    const link = event.target.closest('a[href]');
    if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button) return;
    const url = new URL(link.href);
    if (url.pathname !== location.pathname || !url.searchParams.has('page')) return;
    event.preventDefault();
    if (!results.hasAttribute('aria-busy')) refresh(url.searchParams.get('page'));
  });
})();
</script>
