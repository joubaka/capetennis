/* Independent progressive enhancement: never changes draw state or polls ratings. */
(() => {
  'use strict';
  const root = document.querySelector('[data-plus-draw-overview]');
  if (!root || root.dataset.initialized) return;
  root.dataset.initialized = '1';
  const dialog = root.querySelector('dialog');
  if (!dialog?.showModal) return;
  const ownSelect = root.querySelector('[data-plus-selected]');
  const targetSelect = root.querySelector('#plus-player-target');
  const status = root.querySelector('[data-plus-status]');
  const body = root.querySelector('[data-plus-card-body]');
  let context, activeTarget, opener, requestSequence = 0, pending, refreshTimer, binding = {}, manualSelection = false;
  const participants = new Map();
  const attemptedBindings = new Set();
  const svgCues = new Map();
  const headers = {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'};

  const targetIds = element => {
    if (element.dataset.publicDrawPlayer) return [Number(element.dataset.publicDrawPlayer)].filter(id => participants.has(id));
    if (element.dataset.publicDrawRegistration) return (context.registrations[element.dataset.publicDrawRegistration] || []).map(Number).filter(id => participants.has(id));
    if (element.dataset.publicDrawSlot) return [Number(context.slots?.[element.dataset.publicDrawSlot])].filter(id => participants.has(id));
    if (element.matches('a.fm-player-link')) {
      const match = new URL(element.href, location.href).pathname.match(/\/players\/(\d+)\/public-profile$/);
      return match && participants.has(Number(match[1])) ? [Number(match[1])] : [];
    }
    return [];
  };

  function enhance() {
    for (const [owner, cue] of svgCues) {
      if (!owner.isConnected || !cue.isConnected) { cue.remove(); svgCues.delete(owner); }
    }
    document.querySelectorAll('[data-public-draw-player], [data-public-draw-registration], [data-public-draw-slot], a.fm-player-link').forEach(element => {
      if (!targetIds(element).length || element.dataset.plusOverviewReady) return;
      element.dataset.plusOverviewReady = '1';
      element.setAttribute('role', 'button');
      element.setAttribute('tabindex', '0');
      element.setAttribute('aria-haspopup', 'dialog');
      element.setAttribute('title', 'View Plus player details');
      element.setAttribute('aria-label', `${element.textContent.trim()} · View Plus player details`);
      if (element.namespaceURI !== 'http://www.w3.org/2000/svg') {
        const hint = document.createElement('span');
        hint.className = 'plus-player-name-hint';
        hint.setAttribute('aria-hidden', 'true');
        hint.innerHTML = 'P<span>+</span>';
        element.append(hint);
        const foreign = element.closest('foreignObject');
        if (foreign) {
          const bounds = foreign.getBoundingClientRect(), badge = hint.getBoundingClientRect(), name = element.getBoundingClientRect();
          if (badge.right > bounds.right - 2 || badge.bottom > bounds.bottom || name.width > bounds.width || badge.top > name.top + 6) hint.remove();
        }
      } else if (!element.dataset.plusSvgCue && ['text', 'tspan', 'a'].includes(element.localName) && !element.hasAttribute('transform')) {
        const svg = element.ownerSVGElement;
        const box = element.getBBox();
        const cue = document.createElementNS('http://www.w3.org/2000/svg', 'g');
        cue.dataset.plusSvgCue = '1';
        const x = box.x + box.width + 4, y = box.y + (box.height - 14) / 2;
        cue.innerHTML = `<title>View Plus player details</title><rect x="${x}" y="${y}" width="22" height="14" rx="4" fill="#122f50"/><text x="${x + 4}" y="${y + 10}" fill="#fff" font-family="Arial,sans-serif" font-size="10" font-weight="700">P<tspan fill="#ffd34e">+</tspan></text>`;
        cue.setAttribute('aria-label', 'View Plus player details'); cue.setAttribute('title', 'View Plus player details');
        for (const key of ['publicDrawPlayer', 'publicDrawRegistration', 'publicDrawSlot']) if (element.dataset[key]) cue.dataset[key] = element.dataset[key];
        if (!targetIds(cue).length) cue.dataset.publicDrawPlayer = String(targetIds(element)[0]);
        const parent = element.parentNode.localName === 'text' ? element.parentNode.parentNode : element.parentNode;
        parent.append(cue);
        const rect = cue.getBoundingClientRect(), frame = svg.getBoundingClientRect(), ownerRect = element.getBoundingClientRect();
        const overlaps = [...svg.querySelectorAll('text')].some(other => {
          if (cue.contains(other) || other === element || other.contains(element) || element.contains(other)) return false;
          const bounds = other.getBoundingClientRect();
          return rect.left < bounds.right + 2 && rect.right + 2 > bounds.left && rect.top < bounds.bottom && rect.bottom > bounds.top;
        });
        if (overlaps || rect.right > frame.right || rect.left < frame.left || rect.left < ownerRect.right + 1) cue.remove();
        else { svgCues.set(element, cue); cue.dataset.plusOverviewReady = '1'; cue.setAttribute('role', 'button'); cue.setAttribute('tabindex', '0'); cue.setAttribute('aria-haspopup', 'dialog'); }
      }
    });
  }

  async function loadCard() {
    if (!activeTarget) return;
    const sequence = ++requestSequence;
    pending?.abort(); pending = new AbortController();
    body.replaceChildren(); status.textContent = 'Loading player overview…';
    const url = new URL(root.dataset.cardUrl.replace('__PLAYER__', String(activeTarget)), location.href);
    if (ownSelect.value) url.searchParams.set('selected_player', ownSelect.value);
    else if (context.preview_allowed) url.searchParams.set('preview', '1');
    if (binding.slot) url.searchParams.set('slot', binding.slot);
    if (binding.registration) url.searchParams.set('registration', binding.registration);
    try {
      const response = await fetch(url, {headers, credentials:'same-origin', cache:'no-store', signal:pending.signal});
      const data = await response.json();
      if (sequence !== requestSequence || !dialog.open) return;
      if (!response.ok || typeof data.html !== 'string') {
        status.textContent = response.status === 401 || response.status === 403 ? 'Your linked Player Plus access is no longer available. Close this overview and sign in again if needed.' : 'This player overview is unavailable. The draw or its publication may have changed.';
        return;
      }
      body.innerHTML = data.html;
      body.scrollTop = 0;
      status.textContent = '';
      body.querySelector('[data-plus-card-heading]')?.focus({preventScroll:true});
    } catch (error) {
      if (error.name !== 'AbortError' && sequence === requestSequence && dialog.open) status.textContent = 'Unable to load the player overview. Please try again.';
    }
  }

  function open(element) {
    const ids = targetIds(element);
    if (!ids.length) return;
    opener = element;
    binding = {slot: element.dataset.publicDrawSlot, registration: element.dataset.publicDrawRegistration};
    targetSelect.replaceChildren(...ids.map(id => new Option(participants.get(id).name, id)));
    root.querySelector('[data-plus-target-choice]').hidden = ids.length < 2;
    activeTarget = ids[0];
    if (!dialog.open) dialog.showModal();
    loadCard();
  }

  document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-plus-overview-ready]');
    if (!trigger || event.defaultPrevented) return;
    event.preventDefault(); event.stopPropagation(); open(trigger);
  }, true);
  document.addEventListener('keydown', event => {
    const trigger = event.target.closest('[data-plus-overview-ready]');
    if (trigger && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); open(trigger); }
  });
  ownSelect.addEventListener('change', () => { manualSelection = true; loadCard(); });
  targetSelect.addEventListener('change', () => { activeTarget = Number(targetSelect.value); loadCard(); });
  root.querySelector('[data-plus-close]').addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => { if (dialog.open) return; ++requestSequence; pending?.abort(); body.replaceChildren(); status.textContent = ''; opener?.focus(); });
  dialog.addEventListener('click', event => { if (event.target === dialog) { const box = dialog.getBoundingClientRect(); if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) dialog.close(); } });

  function acceptContext(data) {
      if (!data || !Array.isArray(data.players) || !Array.isArray(data.participants)) return;
      context = data;
      participants.clear();
      data.participants.forEach(player => participants.set(Number(player.id), player));
      const previous = ownSelect.value;
      ownSelect.replaceChildren(...data.players.map(player => new Option(player.name + (player.preview ? ' · Super User preview' : ''), player.id)));
      if (data.preview_allowed) ownSelect.append(new Option('Super User preview · no personal comparison', ''));
      const valid = value => data.players.some(player => String(player.id) === value) || (value === '' && data.preview_allowed);
      const preferred = data.default_player_id == null ? '' : String(data.default_player_id);
      if (!valid(previous)) manualSelection = false;
      ownSelect.value = manualSelection ? previous : valid(preferred) ? preferred : (data.players[0] ? String(data.players[0].id) : '');
      root.querySelector('.plus-player-context').hidden = false;
      root.hidden = false;
      enhance();
      if (dialog.open && previous !== ownSelect.value) loadCard();
  }

  const getContext = () => fetch(root.dataset.contextUrl, {headers, credentials:'same-origin', cache:'no-store'}).then(response => response.ok ? response.json() : null);
  getContext().then(data => {
      acceptContext(data);
      if (!context) return;
      let scheduled = false;
      new MutationObserver(mutations => {
        if (scheduled || !mutations.some(mutation => [...mutation.addedNodes, ...mutation.removedNodes].some(node => node.nodeType === 1))) return;
        scheduled = true;
        const replacedSlot = mutations.some(mutation => [...mutation.addedNodes].some(node => node.nodeType === 1 && (node.matches?.('[data-public-draw-slot]') || node.querySelector?.('[data-public-draw-slot]'))));
        requestAnimationFrame(() => {
          scheduled = false; enhance();
          let unknown = false;
          document.querySelectorAll('[data-public-draw-player], [data-public-draw-registration], [data-public-draw-slot], a.fm-player-link').forEach(element => {
            if (targetIds(element).length) return;
            const key = element.dataset.publicDrawPlayer ? 'p:'+element.dataset.publicDrawPlayer : element.dataset.publicDrawRegistration ? 'r:'+element.dataset.publicDrawRegistration : element.dataset.publicDrawSlot ? 's:'+element.dataset.publicDrawSlot : element.href;
            if (!key || key === 'r:0' || attemptedBindings.has(key)) return;
            attemptedBindings.add(key); unknown = true;
          });
          if (unknown || replacedSlot) {
            clearTimeout(refreshTimer);
            refreshTimer = setTimeout(() => getContext().then(acceptContext).catch(() => {}), 200);
          }
        });
      }).observe(document.body, {childList:true, subtree:true});
    }).catch(() => { /* Ordinary public names remain usable when premium context is unavailable. */ });
})();
