(() => {
  'use strict';
  const root = document.querySelector('[data-event-position-ranking]');
  if (!root) return;
  const picker = root.querySelector('[data-position-division]'), search = root.querySelector('[data-position-search]');
  const sections = root.querySelector('[data-position-divisions]'), status = root.querySelector('[data-position-status]');
  const printContext = root.querySelector('[data-position-print-context]');
  let timer = null, controller = null, etag = null, stopped = false;
  function filter() {
    const term = search.value.trim().toLocaleLowerCase(); let count = 0;
    sections.querySelectorAll('[data-position-category]').forEach(section => {
      const selected = picker.value === 'all' || section.dataset.positionCategory === picker.value;
      const rows = section.querySelectorAll('[data-position-name]'); let visibleRows = 0;
      rows.forEach(row => {
        row.hidden = !row.dataset.positionName.includes(term);
        if (!row.hidden) visibleRows++;
        if (selected && !row.hidden) count++;
      });
      section.hidden = !selected || (rows.length > 0 && visibleRows === 0);
    });
    const label = picker.selectedOptions[0]?.textContent || 'All divisions';
    status.textContent = picker.value === 'all' ? 'Showing all published divisions.' : `Showing ${label}.`;
    printContext.textContent = `${label}${term ? ' · Search: '+search.value.trim() : ''} · ${count} player${count === 1 ? '' : 's'} shown.`;
  }
  const node = (tag, text, className) => { const el = document.createElement(tag); if (text !== undefined) el.textContent = text; if (className) el.className = className; return el; };
  function render(payload) {
    const selected = picker.value;
    picker.replaceChildren(new Option('All divisions', 'all'));
    const fragment = document.createDocumentFragment();
    for (const division of payload.divisions) {
      picker.append(new Option(division.name, String(division.id)));
      const section = node('section', undefined, 'public-ranking-category'); section.dataset.positionCategory = String(division.id);
      section.append(node('h2', division.name, 'public-ranking-category__heading'));
      if (!division.complete || !division.rows.length) section.append(node('p', !division.complete ? 'Results under review' : 'No ranked players available.', 'px-4 pb-3'));
      else {
        const wrap = node('div', undefined, 'public-ranking-table-wrap'), table = node('table', undefined, 'table public-ranking-table position-ranking-table');
        const head = node('thead'), heading = node('tr');
        for (const label of ['Rank', 'Player']) { const cell = node('th', label); cell.scope = 'col'; heading.append(cell); }
        head.append(heading); table.append(head); const body = node('tbody');
        for (const row of division.rows) {
          const tr = node('tr', undefined, 'public-ranking-row'); tr.dataset.positionName = row.name.toLocaleLowerCase();
          tr.append(node('td', '#'+row.position, 'public-ranking-rank'));
          const player = node('td', undefined, 'public-ranking-player'), identity = node('div', undefined, 'position-ranking-identity');
          identity.append(node('span', row.name));
          const link = node('a', undefined, 'position-draw-action'); link.href = division.draw_url;
          link.setAttribute('aria-label', 'View draw for '+row.name);
          const icon = node('i', undefined, 'ti ti-arrow-up-right'); icon.setAttribute('aria-hidden', 'true');
          const pill = node('span', 'View draw ', 'public-ranking-player__action'); pill.append(icon);
          link.append(pill); identity.append(link); player.append(identity); tr.append(player); body.append(tr);
        }
        table.append(body); wrap.append(table); section.append(wrap);
      }
      fragment.append(section);
    }
    sections.replaceChildren(fragment);
    if ([...picker.options].some(option => option.value === selected)) picker.value = selected;
    root.querySelector('h1').textContent = payload.title; document.title = payload.title;
    root.querySelector('[data-position-summary="divisions"]').textContent = payload.divisions.length;
    root.querySelector('[data-position-summary="players"]').textContent = payload.divisions.reduce((sum, division) => sum+division.rows.length, 0);
    root.querySelector('[data-position-summary="complete"]').textContent = payload.divisions.filter(division => division.complete).length;
    filter();
  }
  function schedule() { clearTimeout(timer); if (!stopped && !document.hidden && root.dataset.liveUrl) timer = setTimeout(poll, 20000); }
  async function poll() {
    if (stopped || document.hidden || controller) return;
    controller = new AbortController();
    try {
      const response = await fetch(root.dataset.liveUrl, {headers: {'Accept':'application/json', ...(etag ? {'If-None-Match':etag} : {})}, cache:'no-store', signal:controller.signal});
      if (response.status === 404 || response.status === 403) {
        sections.replaceChildren(); status.textContent = 'These rankings are currently unavailable.'; etag = null;
        root.querySelectorAll('[data-position-summary]').forEach(value => { value.textContent = '0'; });
      } else if (response.status !== 304) {
        if (!response.ok) throw new Error('Refresh unavailable');
        render(await response.json()); etag = response.headers.get('ETag');
      }
    } catch (error) { if (error.name !== 'AbortError') status.textContent = 'Unable to refresh. Checking again shortly.'; }
    finally { controller = null; schedule(); }
  }
  picker.addEventListener('change', filter); search.addEventListener('input', filter);
  root.querySelector('[data-position-print]').addEventListener('click', () => window.print());
  window.addEventListener('beforeprint', filter);
  document.addEventListener('visibilitychange', () => { clearTimeout(timer); if (document.hidden) controller?.abort(); else if (root.dataset.liveUrl) poll(); });
  window.addEventListener('pagehide', () => { stopped = true; clearTimeout(timer); controller?.abort(); });
  window.addEventListener('pageshow', event => { if (event.persisted) { stopped = false; etag = null; if (!document.hidden && root.dataset.liveUrl) poll(); } });
  filter(); schedule();
})();
