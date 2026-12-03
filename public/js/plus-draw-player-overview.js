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
  const printMedia = window.matchMedia?.('print');
  const headers = {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'};
  const svgBoxKey = element => { const box=element.getBBox(); return [box.x, box.y, box.width, box.height].map(value => value.toFixed(2)).join(':'); };

  const targetIds = element => {
    if (element.dataset.publicDrawPlayer) return [Number(element.dataset.publicDrawPlayer)].filter(id => participants.has(id));
    if (element.dataset.publicDrawRegistration) return (context.registrations[element.dataset.publicDrawRegistration] || []).map(Number).filter(id => participants.has(id));
    if (element.dataset.publicDrawSlot) return [Number(context.slots?.[element.dataset.publicDrawSlot])].filter(id => participants.has(id));
    if (element.matches('a.fm-player-link')) {
      const match = new URL(element.getAttribute('href'), location.href).pathname.match(/\/players\/(\d+)\/public-profile$/);
      return match && participants.has(Number(match[1])) ? [Number(match[1])] : [];
    }
    return [];
  };

  function ratingCue(element) {
    const ids = targetIds(element), meta = context.rating_context || {};
    const scoreFor = id => {
      const score = participants.get(id)?.rating?.score;
      return typeof score === 'number' && Number.isFinite(score) && score >= 0 && score <= 100 ? score : null;
    };
    const lines = ids.map(id => {
      const player = participants.get(id), rating = player?.rating, score = scoreFor(id);
      if (score === null) return `${player.name}: ${meta.label || 'Rating'} unavailable in this ball level.`;
      const details = [rating.suggested ? 'Suggested' : '', `${meta.label || 'Rating'} ${score.toFixed(1)}/100`,
        rating.confidence ? `${rating.confidence} confidence` : '', rating.local ? 'Within-group estimate only' : '',
        rating.historical ? 'Historical connection' : ''].filter(Boolean);
      return `${player.name}: ${details.join(' · ')}`;
    });
    if (meta.pool) lines.push(meta.pool);
    if (meta.as_of) lines.push(`Saved rating: ${meta.as_of}${meta.stale ? ' · Update pending' : ''}`);
    else if (meta.stale) lines.push('Saved rating update pending');
    lines.push('Click for Plus player details');
    return {text: ids.length === 1 ? (scoreFor(ids[0]) === null ? '—' : String(Math.trunc(scoreFor(ids[0])))) : '…',
      suggested: ids.some(id => participants.get(id)?.rating?.suggested || participants.get(id)?.rating?.local), title: lines.join('\n')};
  }

  function stampCue(hint, cue) {
    if (hint.dataset.ratingTitle === cue.title) return;
    hint.dataset.ratingTitle = cue.title;
    hint.replaceChildren();
    const stamp = root.querySelector('[data-plus-rating-stamp]')?.content.querySelector('[data-ctr-badge]')?.cloneNode(true);
    if (!stamp) { hint.textContent = cue.text; return; }
    stamp.querySelectorAll(':scope > span')[1].textContent = cue.text;
    if (!/^\d/.test(cue.text)) stamp.querySelectorAll(':scope > span')[2]?.remove();
    stamp.setAttribute('title', cue.title);
    stamp.setAttribute('aria-label', cue.title);
    if (cue.suggested) stamp.dataset.ctrSuggested = 'true';
    hint.append(stamp);
    if (cue.suggested) {
      const qualifier = document.createElement('sup');
      qualifier.className = 'plus-player-rating-qualification';
      qualifier.textContent = 'S';
      qualifier.title = 'Suggested CTR';
      hint.append(qualifier);
    }
  }

  function updateCue(element) {
    const cue = ratingCue(element);
    element.setAttribute('title', cue.title);
    element.setAttribute('aria-label', cue.title);
    const hint = element.querySelector('.plus-player-name-hint');
    if (hint) { stampCue(hint, cue); hint.setAttribute('title', cue.title); }
    const svgCue = element.dataset.plusSvgCue ? element : svgCues.get(element);
    if (svgCue) {
      if (svgCue !== element) {
        const desired = {};
        for (const key of ['publicDrawPlayer', 'publicDrawRegistration', 'publicDrawSlot']) if (element.dataset[key]) desired[key] = element.dataset[key];
        if (!Object.keys(desired).length) desired.publicDrawPlayer = String(targetIds(element)[0]);
        for (const key of ['publicDrawPlayer', 'publicDrawRegistration', 'publicDrawSlot']) {
          if (desired[key]) { if (svgCue.dataset[key] !== desired[key]) svgCue.dataset[key] = desired[key]; }
          else if (svgCue.dataset[key]) delete svgCue.dataset[key];
        }
      }
      stampCue(svgCue.querySelector('.plus-player-name-hint'), cue);
      if (svgCue.querySelector('title').textContent !== cue.title) svgCue.querySelector('title').textContent = cue.title;
      svgCue.setAttribute('title', cue.title); svgCue.setAttribute('aria-label', cue.title);
    }
  }

  function enhance() {
    // Print CSS hides cues. Measuring them then would reject their zero-sized
    // bounds and leave a retained SVG identity without its screen cue.
    if (printMedia?.matches) return;
    for (const [owner, cue] of svgCues) {
      if (!owner.isConnected || !cue.isConnected || !targetIds(owner).length) { cue.remove(); svgCues.delete(owner); }
      else if (cue.dataset.plusOwnerBox !== svgBoxKey(owner)) {
        cue.remove(); svgCues.delete(owner); delete owner.dataset.plusOverviewReady;
      }
    }
    document.querySelectorAll('[data-public-draw-player], [data-public-draw-registration], [data-public-draw-slot], a.fm-player-link').forEach(element => {
      if (!targetIds(element).length) {
        if (element.dataset.plusOverviewReady) {
          delete element.dataset.plusOverviewReady;
          for (const attribute of ['role', 'tabindex', 'aria-haspopup', 'aria-label', 'title']) element.removeAttribute(attribute);
          element.querySelector('.plus-player-name-hint')?.remove();
        }
        return;
      }
      if (element.dataset.plusOverviewReady) {
        if (element.namespaceURI === 'http://www.w3.org/2000/svg' && !element.dataset.plusSvgCue
          && !svgCues.has(element) && element.dataset.plusSvgBox && element.dataset.plusSvgBox !== svgBoxKey(element)) delete element.dataset.plusOverviewReady;
        else { updateCue(element); return; }
      }
      element.dataset.plusOverviewReady = '1';
      element.setAttribute('role', 'button');
      element.setAttribute('tabindex', '0');
      element.setAttribute('aria-haspopup', 'dialog');
      if (element.namespaceURI !== 'http://www.w3.org/2000/svg') {
        const hint = document.createElement('span');
        hint.className = 'plus-player-name-hint';
        hint.setAttribute('aria-hidden', 'true');
        stampCue(hint, ratingCue(element));
        element.append(hint);
        const foreign = element.closest('foreignObject');
        if (foreign) {
          const bounds = foreign.getBoundingClientRect(), badge = hint.getBoundingClientRect(), name = element.getBoundingClientRect();
          if (badge.right > bounds.right - 2 || badge.bottom > bounds.bottom || name.width > bounds.width || badge.top > name.top + 6) hint.remove();
        }
      } else if (!element.dataset.plusSvgCue && ['text', 'tspan', 'a'].includes(element.localName) && !element.hasAttribute('transform')) {
        const svg = element.ownerSVGElement;
        const box = element.getBBox();
        element.dataset.plusSvgBox = svgBoxKey(element);
        const cue = document.createElementNS('http://www.w3.org/2000/svg', 'g');
        cue.dataset.plusSvgCue = '1';
        cue.dataset.plusOwnerBox = svgBoxKey(element);
        const x = box.x + box.width + 4, y = box.y + (box.height - 22) / 2;
        cue.innerHTML = `<title></title><foreignObject x="${x}" y="${y}" width="22" height="22"><span xmlns="http://www.w3.org/1999/xhtml" class="plus-player-name-hint" style="margin:0" aria-hidden="true"></span></foreignObject>`;
        for (const key of ['publicDrawPlayer', 'publicDrawRegistration', 'publicDrawSlot']) if (element.dataset[key]) cue.dataset[key] = element.dataset[key];
        if (!targetIds(cue).length) cue.dataset.publicDrawPlayer = String(targetIds(element)[0]);
        const parent = element.parentNode.localName === 'text' ? element.parentNode.parentNode : element.parentNode;
        parent.append(cue);
        stampCue(cue.querySelector('.plus-player-name-hint'), ratingCue(element));
        const rect = cue.getBoundingClientRect(), frame = svg.getBoundingClientRect(), ownerRect = element.getBoundingClientRect();
        const overlaps = [...svg.querySelectorAll('text')].some(other => {
          if (cue.contains(other) || other === element || other.contains(element) || element.contains(other)) return false;
          const bounds = other.getBoundingClientRect();
          return rect.left < bounds.right + 2 && rect.right + 2 > bounds.left && rect.top < bounds.bottom && rect.bottom > bounds.top;
        });
        if (overlaps || rect.right > frame.right || rect.left < frame.left || rect.left < ownerRect.right + 1) cue.remove();
        else { svgCues.set(element, cue); cue.dataset.plusOverviewReady = '1'; cue.setAttribute('role', 'button'); cue.setAttribute('tabindex', '0'); cue.setAttribute('aria-haspopup', 'dialog'); }
      }
      updateCue(element);
    });
  }

  printMedia?.addEventListener('change', () => {
    if (!printMedia.matches && context) enhance();
  });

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
        const ownerTextChanged = mutation => {
          const element = mutation.target.nodeType === 1 ? mutation.target : mutation.target.parentElement;
          const owner = element?.closest('[data-plus-overview-ready]');
          return owner?.namespaceURI === 'http://www.w3.org/2000/svg' && !owner.dataset.plusSvgCue;
        };
        if (scheduled || !mutations.some(mutation => mutation.type === 'attributes' || ownerTextChanged(mutation)
          || [...mutation.addedNodes, ...mutation.removedNodes].some(node => node.nodeType === 1))) return;
        scheduled = true;
        const replacedSlot = mutations.some(mutation => (mutation.type === 'attributes' && !mutation.target.dataset.plusSvgCue)
          || [...mutation.addedNodes].some(node => node.nodeType === 1 && (node.matches?.('[data-public-draw-slot]') || node.querySelector?.('[data-public-draw-slot]'))));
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
      }).observe(document.body, {childList:true, characterData:true, subtree:true, attributes:true, attributeFilter:['data-public-draw-player', 'data-public-draw-registration', 'data-public-draw-slot']});
    }).catch(() => { /* Ordinary public names remain usable when premium context is unavailable. */ });
})();
