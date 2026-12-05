(function () {
  'use strict';
  // Embedded draw previews share the layout but must not duplicate header polling or calls.
  if (window.self !== window.top) return;
  const modal = document.getElementById('matches-today');
  if (!modal || !window.bootstrap?.Modal || window.ctMatchesTodayStarted) return;
  window.ctMatchesTodayStarted = true;
  const account = Number(modal.dataset.accountId);
  const list = modal.querySelector('[data-matches-today-list]');
  const message = modal.querySelector('[data-matches-today-message]');
  const call = modal.querySelector('[data-matches-today-call]');
  const instance = bootstrap.Modal.getOrCreateInstance(modal);
  let data = null, signature = '', busy = false, stopped = false, controller, timer;
  let pendingCall = false, presented = new Set(), callTokens = new Set(), transition = false;
  const otherTransitions = new Set();
  const buttons = () => document.querySelectorAll('[data-matches-today-open]');
  const storageKey = token => `ct.matches-today.called.${account}.${token}`;
  function seen(token) {
    if (presented.has(token)) return true;
    try { return localStorage.getItem(storageKey(token)) === '1'; } catch (_) { return false; }
  }
  function remember(token) {
    presented.add(token);
    try { localStorage.setItem(storageKey(token), '1'); } catch (_) { /* In-memory dismissal still works. */ }
  }
  function text(tag, value, className) {
    const node = document.createElement(tag);
    node.textContent = value;
    if (className) node.className = className;
    return node;
  }
  const alerts = () => (data?.players || []).flatMap(player => player.matches
    .filter(match => match.status === 'on_court' && match.alert_token && !seen(match.alert_token))
    .map(match => ({player, match})));
  function blocked() {
    return transition || otherTransitions.size > 0 || !!document.querySelector('.modal.show:not(#matches-today), .modal.showing:not(#matches-today), .offcanvas.show, .offcanvas.showing, dialog[open]');
  }
  const statusRank = {on_court: 0, next: 1, waiting: 2, scheduled: 2, estimated: 2, completed: 3};
  const statusIcon = {on_court: '●', next: '▶', waiting: '◷', scheduled: '◷', estimated: '◷', completed: '✓'};
  function displayMatches(matches) {
    // Presentation order only: preserve the server's queue and its original payload.
    return matches.map((match, index) => ({match, index})).sort((left, right) =>
      (statusRank[left.match.status] ?? 2) - (statusRank[right.match.status] ?? 2)
      || String(left.match.scheduled_at).localeCompare(String(right.match.scheduled_at))
      || left.index - right.index).map(entry => entry.match);
  }
  function render() {
    const top = modal.querySelector('.modal-body').scrollTop;
    list.replaceChildren();
    for (const player of data?.players || []) {
      const section = text('section', '', 'matches-today-player');
      section.append(text('h3', player.name));
      for (const match of displayMatches(player.matches)) {
        const status = Object.hasOwn(statusRank, match.status) ? match.status : 'scheduled';
        const card = text('article', '', `matches-today-match matches-today-match--${status}`);
        card.dataset.matchKey = match.key;
        card.dataset.matchStatus = status;
        if (status === 'waiting' || status === 'scheduled' || status === 'estimated') card.append(text('p', 'Coming up', 'matches-today-eyebrow'));
        const badge = text('div', '', 'matches-today-state');
        const icon = text('span', statusIcon[status], 'matches-today-state-icon');
        icon.setAttribute('aria-hidden', 'true');
        badge.append(icon, text('p', match.status_label, 'matches-today-status'));
        card.append(badge);
        if (match.status_detail) card.append(text('p', match.status_detail, 'matches-today-detail small mb-2'));
        card.append(text('p', match.participants.filter(Boolean).join(' vs '), 'matches-today-participants mb-1'));
        if (status === 'completed' && typeof match.score === 'string' && match.score.trim()) {
          const outcomeLabels = {won: 'Won', lost: 'Lost', draw: 'Draw', void: 'Result:'};
          const outcome = Object.hasOwn(outcomeLabels, match.outcome) ? match.outcome : null;
          const result = text('p', '', `matches-today-score${outcome ? ' matches-today-score--' + outcome : ''}`);
          result.dataset.matchOutcome = outcome || 'unknown';
          result.append(text('span', (outcome ? outcomeLabels[outcome] : 'Result:') + ' ', 'matches-today-outcome'),
            text('span', match.score, 'matches-today-score-value'));
          card.append(result);
        }
        card.append(text('p', `${match.time} · ${match.venue}`, 'matches-today-time mb-1'));
        card.append(text('p', `${match.event} · ${match.draw}`, 'small text-muted mb-2'));
        // The endpoint owns this relative/same-origin application link.
        const url = new URL(match.url, location.origin);
        if (url.origin === location.origin) {
          const link = text('a', 'View draw', 'btn btn-sm btn-outline-primary');
          link.href = url.href;
          card.append(link);
        }
        section.append(card);
      }
      list.append(section);
    }
    message.textContent = data?.limited ? 'Some match updates are unavailable. Open your draw for the latest details.'
      : data?.players?.length ? '' : 'No published matches for your linked players today.';
    message.hidden = !message.textContent;
    modal.querySelector('.modal-body').scrollTop = top;
    buttons().forEach(button => { button.closest('[data-matches-today-trigger]').hidden = !data?.players?.length; });
  }
  function showCalls() {
    if (stopped || document.hidden || navigator.onLine === false || blocked()) { pendingCall = alerts().length > 0; return; }
    const current = alerts();
    if (!current.length) { pendingCall = false; return; }
    call.replaceChildren(); callTokens.clear();
    current.forEach(({player, match}) => {
      call.append(text('p', `${player.name}, it’s your turn to go on court!`));
      call.append(text('div', `${match.participants.filter(Boolean).join(' vs ')} · ${match.venue}`, 'mb-2'));
      callTokens.add(match.alert_token);
    });
    call.hidden = false;
    pendingCall = false;
    if (modal.classList.contains('show')) callTokens.forEach(remember);
    else instance.show();
  }
  function clear() {
    data = null; signature = ''; pendingCall = false; callTokens.clear(); call.hidden = true; call.replaceChildren(); list.replaceChildren();
    buttons().forEach(button => { button.closest('[data-matches-today-trigger]').hidden = true; });
    instance.hide();
  }
  function paused() {
    pendingCall = false;
    call.hidden = true;
    list.querySelectorAll('.matches-today-status').forEach(status => { status.textContent = 'Live queue update unavailable'; });
    list.querySelectorAll('.matches-today-match').forEach(card => {
      card.className = 'matches-today-match matches-today-match--paused';
      card.dataset.matchStatus = 'paused';
      card.querySelector('.matches-today-state-icon').textContent = '◷';
      const eyebrow = card.querySelector('.matches-today-eyebrow');
      if (eyebrow) eyebrow.hidden = true;
      const detail = card.querySelector('.matches-today-detail');
      if (detail) detail.hidden = true;
      const result = card.querySelector('.matches-today-score');
      if (result) result.hidden = true;
    });
    message.hidden = false;
    message.textContent = 'Updates paused. Reconnecting…';
    signature = '';
  }
  async function refresh() {
    if (busy || stopped || document.hidden || navigator.onLine === false) return;
    clearTimeout(timer);
    busy = true;
    controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 8000);
    try {
      const response = await fetch(modal.dataset.matchesTodayEndpoint, {headers: {Accept: 'application/json'}, credentials: 'same-origin', cache: 'no-store', signal: controller.signal});
      if ([401, 403, 419].includes(response.status) || response.redirected) { stopped = true; clear(); return; }
      if (!response.ok) throw new Error('Queue update unavailable');
      const next = await response.json();
      if (Number(next.account_id) !== account || !Array.isArray(next.players)) { stopped = true; clear(); return; }
      if (!modal.isConnected || stopped) return;
      const nextSignature = JSON.stringify(next);
      data = next;
      if (signature !== nextSignature) { signature = nextSignature; render(); }
      // Remove individual calls when stopped, completed or withdrawn, even if another player stays on court.
      const stillCalled = data.players.flatMap(player => player.matches.filter(match => match.status === 'on_court' && callTokens.has(match.alert_token)).map(match => ({player, match})));
      if (callTokens.size) {
        call.replaceChildren(); callTokens.clear();
        stillCalled.forEach(({player, match}) => {
          call.append(text('p', `${player.name}, it’s your turn to go on court!`));
          call.append(text('div', `${match.participants.filter(Boolean).join(' vs ')} · ${match.venue}`, 'mb-2'));
          callTokens.add(match.alert_token);
        });
        call.hidden = !stillCalled.length;
      }
      showCalls();
    } catch (_) {
      if (!stopped && !document.hidden) paused();
    } finally {
      clearTimeout(timeout); busy = false;
      if (!stopped) timer = setTimeout(refresh, data?.players?.length ? 10000 : 60000);
    }
  }
  document.addEventListener('click', event => {
    if (!event.target.closest('[data-matches-today-open]')) return;
    if (blocked()) return;
    call.hidden = true;
    instance.show();
    refresh();
  });
  modal.addEventListener('show.bs.modal', () => { transition = true; });
  modal.addEventListener('shown.bs.modal', () => { transition = false; if (stopped) { instance.hide(); return; } if (!call.hidden) callTokens.forEach(remember); if (pendingCall) refresh(); });
  modal.addEventListener('hide.bs.modal', () => { transition = true; });
  modal.addEventListener('hidden.bs.modal', () => { transition = false; call.hidden = true; callTokens.clear(); call.replaceChildren(); if (pendingCall) refresh(); });
  for (const eventName of ['show.bs.modal', 'hide.bs.modal', 'show.bs.offcanvas', 'hide.bs.offcanvas']) {
    document.addEventListener(eventName, event => { if (event.target !== modal) otherTransitions.add(event.target); });
  }
  for (const eventName of ['shown.bs.modal', 'hidden.bs.modal', 'shown.bs.offcanvas', 'hidden.bs.offcanvas']) {
    document.addEventListener(eventName, event => { otherTransitions.delete(event.target); });
  }
  // Revalidate after another modal closes; never display a stale queued call.
  document.addEventListener('hidden.bs.modal', event => { if (event.target !== modal && pendingCall) refresh(); });
  document.addEventListener('hidden.bs.offcanvas', () => { if (pendingCall) refresh(); });
  document.addEventListener('visibilitychange', () => {
    clearTimeout(timer);
    if (document.hidden) { controller?.abort(); pendingCall = false; }
    else refresh();
  });
  window.addEventListener('offline', () => { controller?.abort(); paused(); });
  window.addEventListener('online', refresh);
  window.addEventListener('pageshow', refresh);
  window.addEventListener('pagehide', () => { clearTimeout(timer); controller?.abort(); });
  window.addEventListener('storage', event => { if (event.key?.startsWith(`ct.matches-today.called.${account}.`)) presented.clear(); });
  refresh();
})();
