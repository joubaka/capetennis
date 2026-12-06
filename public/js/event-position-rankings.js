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
      section.hidden = !selected;
      section.querySelectorAll('[data-position-name]').forEach(row => {
        row.hidden = !row.dataset.positionName.includes(term);
        if (selected && !row.hidden) count++;
      });
    });
    status.textContent = `${count} player${count === 1 ? '' : 's'} shown`;
    printContext.textContent = `${picker.selectedOptions[0]?.textContent || 'All divisions'}${term ? ' · Search: '+search.value.trim() : ''}`;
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
        const wrap = node('div', undefined, 'public-ranking-table-wrap'), table = node('table', undefined, 'table public-ranking-table');
        const head = node('thead'), heading = node('tr');
        for (const label of ['Position', 'Player', 'Draw']) { const cell = node('th', label); cell.scope = 'col'; heading.append(cell); }
        head.append(heading); table.append(head); const body = node('tbody');
        for (const row of division.rows) {
          const tr = node('tr'); tr.dataset.positionName = row.name.toLocaleLowerCase();
          tr.append(node('td', String(row.position), 'public-ranking-rank'), node('td', row.name, 'public-ranking-player'));
          const action = node('td'), link = node('a', undefined, 'position-draw-action'); link.href = division.draw_url;
          link.setAttribute('aria-label', 'View draw for '+row.name);
          const icon = node('i', undefined, 'ti ti-tournament position-draw-icon'); icon.setAttribute('aria-hidden', 'true');
          link.append(icon, node('span', 'View draw', 'position-draw-label')); action.append(link); tr.append(action); body.append(tr);
        }
        table.append(body); wrap.append(table); section.append(wrap);
      }
      fragment.append(section);
    }
    sections.replaceChildren(fragment);
    if ([...picker.options].some(option => option.value === selected)) picker.value = selected;
    root.querySelector('h1').textContent = payload.title; document.title = payload.title;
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
      } else if (response.status !== 304) {
        if (!response.ok) throw new Error('Refresh unavailable');
        render(await response.json()); etag = response.headers.get('ETag');
      }
    } catch (error) { if (error.name !== 'AbortError') status.textContent = 'Unable to refresh. Checking again shortly.'; }
    finally { controller = null; schedule(); }
  }
  picker.addEventListener('change', filter); search.addEventListener('input', filter);
  root.querySelector('[data-position-print]').addEventListener('click', () => window.print());
  document.addEventListener('visibilitychange', () => { clearTimeout(timer); if (document.hidden) controller?.abort(); else if (root.dataset.liveUrl) poll(); });
  window.addEventListener('pagehide', () => { stopped = true; clearTimeout(timer); controller?.abort(); });
  window.addEventListener('pageshow', event => { if (event.persisted) { stopped = false; etag = null; if (!document.hidden && root.dataset.liveUrl) poll(); } });
  filter(); schedule();
})();
