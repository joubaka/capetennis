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

  const printMedia = window.matchMedia?.('print');
  const headers = {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'};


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
    lines.push(context.preview_allowed === true
      ? 'Tap for rating details, matchup comparison and public results'
      : 'Tap for Plus details: rating, matchup comparison and public results');
    return {text: ids.length === 1 ? (scoreFor(ids[0]) === null ? '—' : String(Math.trunc(scoreFor(ids[0])))) : '…',
      suggested: ids.some(id => participants.get(id)?.rating?.suggested || participants.get(id)?.rating?.local), title: lines.join('\n')};
  }

  const triggerOwners = new WeakMap();
  const sourceControls = new WeakMap();
  const svgNames = new WeakMap();
  const markerSelector = '[data-rating-player], [data-rating-registration], [data-rating-fixture]';

  function positionSvgCopy(control) {
    const x = Number(control.getAttribute('x') || 0);
    const y = Number(control.getAttribute('y') || 0);
    const badgeWidth = [...control.children].filter(node => node.matches(markerSelector)).reduce((width, node) => width + node.getBBox().width, 0);
    for (const [selector, offset] of [['.plus-player-details-plus', -5], ['.plus-player-details-label', 5]]) {
      const line = control.querySelector(selector);
      line.setAttribute('x', String(x + badgeWidth + 4));
      line.setAttribute('y', String(y + offset));
    }
  }

  function enhance() {
    if (printMedia?.matches) return;
    document.querySelectorAll('[data-plus-overview-ready], [data-plus-static-rating]').forEach(control => {
      const source = triggerOwners.get(control);
      if (!source?.isConnected) control.remove();
    });
    document.querySelectorAll('[data-public-draw-player], [data-public-draw-registration], [data-public-draw-slot], a.fm-player-link').forEach(element => {
      const ids = targetIds(element);
      const owner = element.closest('.fm-player-identity') || element;
      if (element.matches('a.fm-player-link') && (ids.length || targetIds(owner).length)) {
        if (ids.length && element.dataset.publicDrawPlayer !== String(ids[0])) element.dataset.publicDrawPlayer = String(ids[0]);
        element.removeAttribute('href'); element.removeAttribute('target'); element.removeAttribute('rel');
      }
      if (owner !== element) {
        const registration = owner.dataset.publicDrawRegistration || owner.querySelector('[data-rating-registration]')?.dataset.ratingRegistration;
        if (registration) {
          if (owner.dataset.publicDrawRegistration !== registration) owner.dataset.publicDrawRegistration = registration;
          return;
        }
      }
      let control = sourceControls.get(element);
      if (control && !control.isConnected) control = null;
      if (!control) control = owner.querySelector('[data-plus-overview-ready]');
      if (!control && element.nextElementSibling?.matches('[data-plus-overview-ready]')) control = element.nextElementSibling;
      const bindingKey = [element.dataset.publicDrawSlot || '', element.dataset.publicDrawRegistration || '', ids.join(',')].join(':');
      if (control && control.dataset.plusTriggerBinding !== bindingKey) { control.remove(); control = null; }
      if (!ids.length) { control?.remove(); return; }
      const ownPlayer = ids.some(id => context.players.some(player => Number(player.id) === id));
      // This display preference never broadens the server-provided participant scope.
      const compactRating = context.preview_allowed === true && owner.classList.contains('fm-player-identity');
      owner.classList.toggle('fm-player-identity-compact-rating', compactRating);
      const cue = ratingCue(element);
      if (!control) {
        const svg = owner.namespaceURI === 'http://www.w3.org/2000/svg';
        if (svg && !['text', 'tspan', 'a'].includes(owner.localName)) return;
        control = svg ? document.createElementNS('http://www.w3.org/2000/svg', 'text') : document.createElement('span');
        control.dataset.plusOverviewReady = '1';
        control.dataset.plusTriggerBinding = bindingKey;
        control.classList.add('plus-player-details-trigger');
        control.setAttribute('role', 'button');
        control.setAttribute('tabindex', '0');
        control.setAttribute('aria-haspopup', 'dialog');
        let marker = owner.querySelector(markerSelector);
        if (!marker && element.nextElementSibling?.matches(markerSelector)) marker = element.nextElementSibling;
        if (!marker && window.CTPlayerRatings) {
          const registration = Number(owner.dataset.publicDrawRegistration || element.dataset.publicDrawRegistration || 0);
          if (svg) {
            marker = document.createElementNS('http://www.w3.org/2000/svg', 'tspan');
            marker.dataset[registration ? 'ratingRegistration' : 'ratingPlayer'] = String(registration || ids[0]);
            marker.dataset.ratingDraw = String(context.draw_id);
            marker.dataset.ratingSvg = '1';
          } else {
            const holder = document.createElement('template');
            holder.innerHTML = window.CTPlayerRatings.marker(registration ? {registrationId:registration} : {playerId:ids[0]}, {drawId:context.draw_id});
            marker = holder.content.firstElementChild;
          }
        }
        if (marker) {
          const owned = [...owner.querySelectorAll(markerSelector)];
          if (owned.length) control.append(...owned);
          else control.append(marker);
        }
        const copy = svg ? document.createElementNS('http://www.w3.org/2000/svg', 'tspan') : document.createElement('span');
        copy.classList.add('plus-player-details-copy');
        const plus = svg ? document.createElementNS('http://www.w3.org/2000/svg', 'tspan') : document.createElement('span');
        plus.classList.add('plus-player-details-plus');
        plus.textContent = 'Plus+';
        copy.append(plus);
        const label = svg ? document.createElementNS('http://www.w3.org/2000/svg', 'tspan') : document.createElement('span');
        label.classList.add('plus-player-details-label');
        label.textContent = 'Click here';
        copy.append(label);
        if (!compactRating) control.append(copy);
        if (svg) (owner.closest('text') || owner.querySelector('text') || owner).after(control);
        else if (owner.classList.contains('fm-player-identity')) owner.append(control);
        else element.after(control);
        window.CTPlayerRatings?.refresh();
      }
      control.classList.toggle('plus-player-details-trigger', !ownPlayer);
      control.classList.toggle('plus-player-static-rating', ownPlayer);
      control.classList.toggle('plus-player-rating-compact', compactRating);
      if (ownPlayer) {
        delete control.dataset.plusOverviewReady;
        control.dataset.plusStaticRating = '1';
        for (const attribute of ['role', 'tabindex', 'aria-haspopup']) control.removeAttribute(attribute);
      } else {
        delete control.dataset.plusStaticRating;
        control.dataset.plusOverviewReady = '1';
        control.setAttribute('role', 'button');
        control.setAttribute('tabindex', '0');
        control.setAttribute('aria-haspopup', 'dialog');
      }
      if (owner.namespaceURI === 'http://www.w3.org/2000/svg') {
        positionSvgCopy(control);
        const text = owner.closest('text') || owner.querySelector('text') || owner;
        const name = [...text.childNodes].find(node => node.nodeType === Node.TEXT_NODE && node.textContent.trim());
        if (name) {
          const previous = svgNames.get(text);
          const full = previous && name.textContent === previous.display ? previous.full : name.textContent;
          const originalLength = previous?.originalLength ?? text.getAttribute('textLength');
          const originalAdjust = previous?.originalAdjust ?? text.getAttribute('lengthAdjust');
          text.removeAttribute('textLength'); text.removeAttribute('lengthAdjust');
          const box = text.getBBox();
          const nextScore = [...text.parentElement.children].filter(node => node !== text && node !== control && node.localName === 'text'
            && /^\s*\d/.test(node.textContent) && node.getBBox().x > box.x).sort((a,b) => a.getBBox().x-b.getBBox().x)[0];
          const boundary = Math.min(nextScore?.getBBox().x ?? Infinity, originalLength ? box.x + Number(originalLength) + 4 : Infinity);
          let display = full;
          if (Number.isFinite(boundary)) {
            const available = Math.max(12, boundary - box.x - control.getBBox().width - 12);
            const measure = document.createElement('canvas').getContext('2d');
            const style = getComputedStyle(text);
            measure.font = style.font || style.fontSize + ' ' + style.fontFamily;
            while (display.length > 2 && measure.measureText(display).width > available) display = display.replace(/…$/, '').slice(0,-1) + '…';
          }
          if (name.textContent !== display) name.textContent = display;
          svgNames.set(text, {full, display, originalLength, originalAdjust});
          if (text.getAttribute('aria-label') !== full) text.setAttribute('aria-label', full);
        }
        const box = text.getBBox();
        control.setAttribute('x', String(box.x + box.width + 4));
        control.setAttribute('y', text.getAttribute('y') || String(box.y + box.height));
        positionSvgCopy(control);
      }
      sourceControls.set(element, control);
      triggerOwners.set(control, element);
      const title = ownPlayer ? cue.title.split('\n').slice(0, -1).join('\n') : cue.title;
      if (control.getAttribute('title') !== title) control.setAttribute('title', title);
      if (control.getAttribute('aria-label') !== title) control.setAttribute('aria-label', title);
      control.querySelectorAll('[data-ctr-badge][tabindex]').forEach(badge => badge.removeAttribute('tabindex'));
    });
  }

  printMedia?.addEventListener('change', () => {
    if (printMedia.matches) {
      document.querySelectorAll('svg [data-public-draw-player], svg [data-public-draw-registration], svg [data-public-draw-slot], svg a.fm-player-link').forEach(owner => {
        const text = owner.closest('text') || owner.querySelector('text') || owner;
        const saved = svgNames.get(text);
        const name = [...text.childNodes].find(node => node.nodeType === Node.TEXT_NODE && node.textContent.trim());
        if (!saved || !name) return;
        if (name.textContent !== saved.full) name.textContent = saved.full;
        if (saved.originalLength) text.setAttribute('textLength', saved.originalLength);
        if (saved.originalAdjust) text.setAttribute('lengthAdjust', saved.originalAdjust);
      });
    } else if (context) enhance();
  });

  function compatible(anchor, target) {
    return !context?.opponents || Number(anchor) === Number(target) || (context.opponents[anchor] || []).map(Number).includes(Number(target));
  }

  function selectCompatibleAnchor(preferSelf = false) {
    if (!context?.opponents) return;
    const self = context.players.find(player => Number(player.id) === activeTarget);
    if (preferSelf && self) ownSelect.value = String(self.id);
    else if (!compatible(ownSelect.value, activeTarget)) {
      const choice = context.players.find(player => compatible(player.id, activeTarget));
      if (choice) ownSelect.value = String(choice.id);
    }
  }

  async function loadCard() {
    if (!activeTarget) return;
    selectCompatibleAnchor();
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
    const source = triggerOwners.get(element);
    if (!source) return;
    const ids = targetIds(source);
    if (!ids.length) return;
    if (ids.some(id => context.players.some(player => Number(player.id) === id))) return;
    opener = element;
    binding = {slot: source.dataset.publicDrawSlot, registration: source.dataset.publicDrawRegistration};
    targetSelect.replaceChildren(...ids.map(id => new Option(participants.get(id).name, id)));
    root.querySelector('[data-plus-target-choice]').hidden = ids.length < 2;
    activeTarget = ids[0];
    selectCompatibleAnchor(true);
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
  ownSelect.addEventListener('change', () => {
    manualSelection = true;
    if (!compatible(ownSelect.value, activeTarget)) {
      activeTarget = Number(ownSelect.value);
      binding = {};
      targetSelect.replaceChildren(new Option(participants.get(activeTarget)?.name || 'Your player', activeTarget));
      root.querySelector('[data-plus-target-choice]').hidden = true;
    }
    loadCard();
  });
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
          const owner = element?.closest('[data-public-draw-player], [data-public-draw-registration], [data-public-draw-slot]');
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
