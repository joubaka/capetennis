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
  const inlineSources = new WeakMap();
  let unavailableSvg = new WeakMap();
  const identitySelector = '[data-public-draw-registration], [data-public-draw-player], a.fm-player-link';
  function inlineChoice(source) {
    if (source.closest('.fm-winner-endpoint, .fm-winner-name')) return;
    const owner = source.closest('.fm-player-identity') || source;
    const registration = Number(owner.dataset.publicDrawRegistration || source.dataset.publicDrawRegistration || 0);
    const profile = source.matches('a.fm-player-link') ? source.getAttribute('href')?.match(/\/players\/(\d+)\/public-profile(?:\?|$)/) : null;
    const player = Number(source.dataset.publicDrawPlayer || profile?.[1] || 0);
    const match = source.closest('[data-match]')?.dataset.match;
    const fixture = Number(source.closest('[data-fixture-id]')?.dataset.fixtureId || 0);
    if (match === undefined && !fixture) return;
    return choices.find(choice => choice.inline && (match !== undefined ? String(choice.key) === match : choice.id === fixture)
      && (registration ? choice.inline.registration_id === registration : player && choice.inline.player_id === player));
  }
  function svgLayout(source) {
    const text = source.closest('text') || source.querySelector('text') || source;
    if (text.localName !== 'text') return;
    const box = text.getBBox();
    const score = [...text.parentElement.children].filter(node => node !== text && !node.matches('[data-plus-demo-inline]') && node.localName === 'text'
      && /^\s*\d/.test(node.textContent) && node.getBBox().x > box.x).sort((a,b) => a.getBBox().x-b.getBBox().x)[0];
    const edge = score?.getBBox().x ?? (text.ownerSVGElement.viewBox.baseVal.width || text.ownerSVGElement.width.baseVal.value);
    const y = text.getAttribute('y') || String(box.y + box.height);
    return {text, x:String(box.x + box.width + 4), y, edge, signature:[box.x,box.width,y,edge].join(':')};
  }
  function positionSvg(control, layout) {
    if (control.getAttribute('x') !== layout.x) control.setAttribute('x', layout.x);
    if (control.getAttribute('y') !== layout.y) control.setAttribute('y', layout.y);
    const transform = 'translate(' + layout.x + ' ' + layout.y + ')';
    if (control.getAttribute('transform') !== transform) control.setAttribute('transform', transform);
    return Number(layout.x) + control.getBBox().width + 4 <= layout.edge;
  }
  function previewCue(control, svg) {
    if (svg) {
      const ns = 'http://www.w3.org/2000/svg';
      const circle = document.createElementNS(ns, 'circle');
      circle.setAttribute('cx', '13'); circle.setAttribute('cy', '-4'); circle.setAttribute('r', '12');
      circle.classList.add('plus-demo-inline-circle'); circle.setAttribute('aria-hidden', 'true');
      control.append(circle);
      for (const [value, className, x, y] of [['CTR', 'plus-demo-inline-brand', 13, -9], ['?', 'plus-demo-inline-question', 13, 4],
        ['Plus+', 'plus-demo-inline-plus', 30, -8], ['Click here', 'plus-demo-inline-label', 30, 3]]) {
        const label = document.createElementNS(ns, 'text'); label.textContent = value; label.classList.add(className);
        label.setAttribute('x', String(x)); label.setAttribute('y', String(y)); label.setAttribute('aria-hidden', 'true');
        control.append(label);
      }
      return;
    }
    const badge = document.createElement('span'); badge.className = 'plus-demo-inline-badge'; badge.setAttribute('aria-hidden', 'true');
    const brand = document.createElement('span'); brand.className = 'plus-demo-inline-brand'; brand.textContent = 'CTR';
    const question = document.createElement('span'); question.className = 'plus-demo-inline-question'; question.textContent = '?';
    badge.append(brand, question);
    const copy = document.createElement('span'); copy.className = 'plus-demo-inline-copy';
    const plus = document.createElement('span'); plus.className = 'plus-demo-inline-plus'; plus.textContent = 'Plus+';
    const label = document.createElement('span'); label.className = 'plus-demo-inline-label'; label.textContent = 'Click here';
    copy.append(plus, label); control.append(badge, copy);
  }
  function enhanceInline() {
    document.querySelectorAll('[data-plus-demo-inline]').forEach(control => {
      const source = inlineSources.get(control);
      if (!source?.isConnected || Number(control.dataset.plusDemoInline) !== inlineChoice(source)?.id) { control.remove(); return; }
      if (control.namespaceURI === 'http://www.w3.org/2000/svg') {
        const layout = svgLayout(source);
        if (!layout || !positionSvg(control, layout)) {
          if (layout) unavailableSvg.set(source, control.dataset.plusDemoInline + ':' + layout.signature);
          control.remove();
        }
      }
    });
    document.querySelectorAll(identitySelector).forEach(source => {
      const owner = source.closest('.fm-player-identity') || source;
      if (owner !== source && owner.dataset.publicDrawRegistration) return;
      const choice = inlineChoice(source);
      if (!choice || owner.querySelector('[data-plus-demo-inline]') || source.nextElementSibling?.matches('[data-plus-demo-inline]')) return;
      const svg = source.namespaceURI === 'http://www.w3.org/2000/svg';
      const layout = svg ? svgLayout(source) : null;
      if (svg && (!layout || unavailableSvg.get(source) === choice.id + ':' + layout.signature)) return;
      const control = svg ? document.createElementNS('http://www.w3.org/2000/svg', 'g') : document.createElement('button');
      control.dataset.plusDemoInline = String(choice.id);
      control.classList.add('plus-demo-inline');
      previewCue(control, svg);
      control.setAttribute('aria-label', 'Preview the matchup with ' + choice.names.join(' and '));
      control.setAttribute('aria-haspopup', 'dialog');
      if (svg) {
        control.setAttribute('role', 'button'); control.setAttribute('tabindex', '0');
        layout.text.after(control);
        if (!positionSvg(control, layout)) { unavailableSvg.set(source, choice.id + ':' + layout.signature); control.remove(); return; }
      } else {
        control.type = 'button';
        if (owner.classList.contains('fm-player-identity')) owner.append(control);
        else source.after(control);
      }
      inlineSources.set(control, source);
    });
  }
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
  function openInline(control) {
    const source = inlineSources.get(control), choice = source && inlineChoice(source);
    if (!choice || choice.id !== Number(control.dataset.plusDemoInline)) return;
    open(control);
    if (!used) { select.value = String(choice.id); load(choice.id); }
  }
  document.addEventListener('click', event => {
    const control = event.target.closest('[data-plus-demo-inline]');
    if (!control || !inlineSources.has(control)) return;
    event.preventDefault(); event.stopPropagation(); openInline(control);
  });
  document.addEventListener('keydown', event => {
    const control = event.target.closest('g[data-plus-demo-inline]');
    if (control && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); openInline(control); }
  });
  enhanceInline();
  window.addEventListener('resize', () => { unavailableSvg = new WeakMap(); enhanceInline(); });
  let scheduled = false;
  new MutationObserver(mutations => {
    const sourceTextChanged = mutation => {
      const element = mutation.target.nodeType === 1 ? mutation.target : mutation.target.parentElement;
      return element?.closest('svg') && element.closest(identitySelector) && !element.closest('[data-plus-demo-inline]');
    };
    if (scheduled || !mutations.some(mutation => mutation.type === 'attributes' || sourceTextChanged(mutation)
      || [...mutation.addedNodes, ...mutation.removedNodes].some(node => node.nodeType === 1))) return;
    scheduled = true; requestAnimationFrame(() => { scheduled = false; enhanceInline(); });
  }).observe(document.body, {subtree:true, childList:true, characterData:true, attributes:true, attributeFilter:['data-public-draw-registration','data-public-draw-player','data-match','data-fixture-id','x','y']});
  view?.addEventListener('click', () => load(select.value));
  root.querySelector('[data-plus-demo-close]').addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => opener?.focus());
  // The explicit matchup selector preserves every player/profile link, schedule lane and bracket line.
})();
