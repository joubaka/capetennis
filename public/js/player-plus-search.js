/* Progressive enhancement of the existing, bounded sponsorship player search. */
(() => {
  'use strict';
  const form = document.querySelector('[data-plus-player-search]');
  if (!form || !window.fetch || !window.AbortController) return;
  const input = form.querySelector('[name="search"]');
  const results = document.querySelector('[data-plus-search-results]');
  const status = document.querySelector('[data-plus-search-status]');
  let timer, pending, sequence = 0;

  function formUrl() {
    const url = new URL(form.action, location.href);
    new FormData(form).forEach((value, key) => { if (String(value).trim()) url.searchParams.set(key, String(value).trim()); });
    return url;
  }

  async function load(url, updateHistory = true) {
    clearTimeout(timer);
    const current = ++sequence;
    pending?.abort(); pending = new AbortController();
    const search = (url.searchParams.get('search') || '').trim();
    if (search.length > 0 && search.length < 3) {
      results.removeAttribute('aria-busy');
      status.textContent = 'Type at least 3 characters to search.';
      return;
    }
    status.textContent = 'Searching players…'; results.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(url, {headers:{'Accept':'application/json','X-Player-Plus-Search':'1'}, credentials:'same-origin', cache:'no-store', signal:pending.signal});
      const data = await response.json();
      if (current !== sequence) return;
      if (!response.ok || typeof data.html !== 'string' || !Number.isInteger(data.total)) throw new Error('unavailable');
      results.innerHTML = data.html;
      status.textContent = data.total ? `${data.total} ${data.total === 1 ? 'player' : 'players'} found.` : 'No players found.';
      if (updateHistory) history.pushState(null, '', url);
    } catch (error) {
      if (error.name !== 'AbortError' && current === sequence) {
        status.textContent = 'Unable to search players. Please try again. ';
        const fallback=document.createElement('a'); fallback.href=url; fallback.textContent='Open full search page'; status.append(fallback);
      }
    } finally { if (current === sequence) results.removeAttribute('aria-busy'); }
  }
  input.addEventListener('input', () => {
    clearTimeout(timer); pending?.abort(); ++sequence; results.removeAttribute('aria-busy');
    const value=input.value.trim();
    if (value && value.length < 3) { status.textContent='Type at least 3 characters to search.'; return; }
    timer=setTimeout(() => load(formUrl()), 300);
  });
  form.addEventListener('submit', event => { event.preventDefault(); load(formUrl()); });
  form.querySelector('[data-plus-linked-players]').addEventListener('click', event => {
    if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault(); input.value=''; load(new URL(event.currentTarget.href));
  });
  results.addEventListener('click', event => {
    const link=event.target.closest('a');
    if (!link || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const url=new URL(link.href);
    if (url.origin !== location.origin || url.pathname !== new URL(form.action).pathname || !url.searchParams.has('page')) return;
    event.preventDefault(); load(url);
  });
  window.addEventListener('popstate', () => { input.value=new URL(location.href).searchParams.get('search') || ''; load(new URL(location.href), false); });
})();
