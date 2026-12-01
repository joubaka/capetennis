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
    document.querySelectorAll('[data-public-draw-player], [data-public-draw-registration], [data-public-draw-slot], a.fm-player-link').forEach(element => {
      if (!targetIds(element).length || element.dataset.plusOverviewReady) return;
      element.dataset.plusOverviewReady = '1';
      element.setAttribute('role', 'button');
      element.setAttribute('tabindex', '0');
      element.setAttribute('aria-haspopup', 'dialog');
      element.setAttribute('title', 'Open Player Plus overview');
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
        if (scheduled || !mutations.some(mutation => [...mutation.addedNodes].some(node => node.nodeType === 1))) return;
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
