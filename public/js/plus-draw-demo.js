/* Explicit once-off real matchup request; no field rating preload or private history. */
(() => {
  'use strict';
  const root = document.querySelector('[data-plus-demo]');
  if (!root || root.dataset.initialized) return;
  const dialog = root.querySelector('dialog');
  if (!dialog?.showModal) return;
  root.dataset.initialized = '1';
  const button = root.querySelector('[data-plus-demo-open]');
  const picker = root.querySelector('[data-plus-demo-picker]');
  const sample = root.querySelector('[data-plus-demo-sample]');
  const gate = root.querySelector('[data-plus-demo-gate]');
  const status = root.querySelector('[data-plus-demo-status]');
  const select = root.querySelector('[data-plus-demo-fixture]');
  const view = root.querySelector('[data-plus-demo-view]');
  let choices;
  try { choices = JSON.parse(root.querySelector('[data-plus-demo-choices]').textContent); } catch (_) { return; }
  let used = root.dataset.used === '1', busy = false, opener;
  function prompt() {
    button.textContent = 'Plus+ · Click here';
    button.setAttribute('aria-label', used ? 'Explore Player Plus benefits' : 'Preview one matchup and explore Player Plus benefits');
    root.querySelector('[data-plus-demo-note]').textContent = used ? 'Your once-off preview has been used. Explore Plus for continued access.' : 'One real matchup preview in this browser session. No account needed.';
  }
  function mode(name) {
    picker.hidden = name !== 'picker'; sample.hidden = name !== 'sample'; gate.hidden = name !== 'gate';
    root.querySelector('h2').textContent = name === 'gate' ? 'Continue with Cape Tennis' : name === 'sample' ? 'Real matchup ratings' : 'Choose a real matchup';
  }
  function open(trigger) {
    opener = trigger; status.textContent = ''; mode(used ? 'gate' : 'picker'); dialog.showModal(); root.querySelector('h2').focus({preventScroll:true});
  }
  const text = (tag, value) => { const e = document.createElement(tag); e.textContent = value; return e; };
  async function load(fixtureId) {
    if (busy || used) return;
    busy = true; if (view) view.disabled = true;
    status.textContent = 'Loading the two assigned players’ ratings…';
    try {
      const response = await fetch(root.dataset.url, {method:'POST', credentials:'same-origin', cache:'no-store',
        headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':root.dataset.token}, body:JSON.stringify({fixture_id:Number(fixtureId)})});
      const data = await response.json().catch(() => null);
      if (!response.ok) {
        status.textContent = response.status === 419 ? 'Your session has expired. Reload this page before trying again.'
          : ([422,429].includes(response.status) && data?.message ? data.message : 'The preview is unavailable. Please try again.');
        return;
      }
      if (!data) throw new Error('Unavailable preview');
      if (data.state === 'used') { used = true; mode('gate'); prompt(); status.textContent = ''; return; }
      const card = data.matchup;
      if (data.state !== 'preview' || !card || !Array.isArray(card.players) || card.players.length !== 2) throw new Error('The preview could not be displayed. Please reload the page.');
      const ratings = root.querySelector('[data-plus-demo-ratings]'); ratings.replaceChildren();
      for (const player of card.players) {
        const tile = document.createElement('section');
        tile.append(text('h4', player.name), text('strong', Number(player.score).toFixed(1)), text('span', (player.suggested ? 'Suggested ' : '') + card.label + ' / 100'), text('p', player.confidence + ' evidence confidence'));
        if (player.local) tile.append(text('p','Within-group estimate only; not a shared-scale comparison.'));
        if (player.historical) tile.append(text('p','Historical connection.'));
        ratings.append(tile);
      }
      root.querySelector('[data-plus-demo-pool]').textContent = card.pool;
      root.querySelector('[data-plus-demo-date]').textContent = (card.as_of ? 'Saved rating date: ' + card.as_of + '.' : 'Saved rating date unavailable.') + (card.stale ? ' Update pending.' : '');
      used = true; mode('sample'); prompt(); status.textContent = '';
    } catch (_) { status.textContent = 'The preview could not be loaded. Please try again.'; }
    finally { busy = false; if (view) view.disabled = false; }
  }
  button.hidden = false; prompt(); button.addEventListener('click', () => open(button));
  view?.addEventListener('click', () => load(select.value));
  root.querySelector('[data-plus-demo-close]').addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => opener?.focus());
  // The explicit matchup selector preserves every player/profile link, schedule lane and bracket line.
})();
