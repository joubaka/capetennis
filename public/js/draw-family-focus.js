(function () {
  'use strict';
  if (window.ctFamilyFocusStarted) return;
  window.ctFamilyFocusStarted = true;
  const root = document.querySelector('[data-draw-family-focus]');
  const config = root ? JSON.parse(root.querySelector('[data-family-config]').textContent) : null;
  const selected = root?.querySelector('[data-family-player]');
  const initialHash = location.hash;
  const explicitFixture = /^#fixture-([1-9][0-9]*)$/.exec(initialHash);
  let observer, timeout, pending = false, interacted = false;
  const initialSelection = config?.selected_player_id;
  const choice = () => config?.players.find(player => Number(player.id) === Number(selected?.value || initialSelection));
  const visible = element => !!element && element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden';
  function targets(id) {
    return [...document.querySelectorAll('[data-family-fixture="' + Number(id) + '"]')];
  }
  function stop() { observer?.disconnect(); clearTimeout(timeout); pending = false; }
  function revealPanel(target, automatic, data) {
    const hash = automatic ? initialHash : '';
    const intentionalTab = !!hash && !/^#(?:draw|fixture-[1-9][0-9]*)$/.test(hash);
    if (automatic && intentionalTab) return;
    const anchor = location.hash;
    function showRoundRobinTab(button) {
      if (!button) return;
      if (/^#fixture-[1-9][0-9]*$/.test(anchor) && !button.classList.contains('active')) {
        // Bootstrap's later shown handler updates the panel fragment. Restore
        // a deliberate match link after it, only for this programmatic switch.
        button.addEventListener('shown.bs.tab', () => {
          if (!interacted) history.replaceState(null, '', anchor);
        }, {once:true});
      }
      button.click();
    }
    const fmPanel = target?.closest('.fm-public-panel');
    if (fmPanel?.hidden) {
      document.querySelector('[data-fm-public-tab="' + (fmPanel.id === 'fm-schedule-panel' ? 'schedule' : 'draw') + '"]')?.click();
    }
    const rrPanel = target?.closest('.tab-pane');
    if (rrPanel && !rrPanel.classList.contains('active')) {
      showRoundRobinTab(document.querySelector('[data-bs-target="#' + rrPanel.id + '"]'));
    } else if (!target && data && document.getElementById('rrTabs')) {
      showRoundRobinTab(document.getElementById(data.stage === 'RR' ? 'oop-tab' : 'main-bracket-tab'));
    }
    if (/^#fixture-[1-9][0-9]*$/.test(anchor)) history.replaceState(null, '', anchor);
  }
  function move(target, data, manual) {
    document.querySelectorAll('.ct-family-match, .ct-family-player').forEach(node => node.classList.remove('ct-family-match', 'ct-family-player'));
    const identityFor = entry => {
      const registration = Number(entry?.registration_id), player = Number(entry?.id);
      return (registration > 0 ? target.querySelector('[data-family-registration="' + registration + '"]')
        || target.querySelector('[data-public-draw-registration="' + registration + '"]') : null)
        || (player > 0 ? target.querySelector('[data-public-draw-player="' + player + '"]') : null);
    };
    let identity = identityFor(data);
    // A deliberate result link still prefers this account's participant when
    // present, without changing which player Find my match will use next.
    if (!identity && !data) {
      for (const linked of [choice(), ...(config?.players || [])]) {
        identity = identityFor(linked);
        if (identity) break;
      }
    }
    // Guest deep links must also land on a name: final wrappers and wide table
    // rows can have an empty centre far from either participant.
    identity ||= target.querySelector('[data-family-registration], [data-public-draw-registration], [data-public-draw-player]')
      || (target.matches('.fm-match') ? target.querySelector('.fm-slot-name') : null);
    const anchor = identity || target;
    if (identity) identity.classList.add('ct-family-player');
    else target.classList.add('ct-family-match');
    if (manual) { anchor.tabIndex = -1; anchor.focus({preventScroll:true}); }
    const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
    anchor.scrollIntoView({block:'center', inline:'center', behavior:reduced ? 'auto' : 'smooth'});
    // scrollIntoView also handles nested horizontal/vertical bracket viewports.
    // Keep the card clear of a fixed phone navigation header.
    const header = [...document.querySelectorAll('.layout-navbar, .navbar.fixed-top, [data-fixed-header]')].find(visible);
    if (header && getComputedStyle(header).position !== 'static') {
      const overlap = header.getBoundingClientRect().bottom + 16 - anchor.getBoundingClientRect().top;
      if (overlap > 0) window.scrollBy({top:-overlap, behavior:reduced ? 'auto' : 'smooth'});
    }
    if (data && root) root.querySelector('[data-family-status]').textContent = data.kind === 'latest' ? 'Latest completed match' : 'Next assigned match';
  }
  function find(automatic = false, fixedId = null) {
    stop();
    const data = choice();
    const id = fixedId || data?.fixture_id;
    if (!id) return;
    pending = true;
    function attempt() {
      if (automatic && interacted) { stop(); return; }
      const candidates = targets(id);
      let target = candidates.find(visible);
      if (!target) {
        const intentionalTab = automatic && initialHash && !/^#(?:draw|fixture-[1-9][0-9]*)$/.test(initialHash);
        if (!fixedId && !intentionalTab && document.getElementById('rrTabs')) {
          revealPanel(null, automatic, data);
          target = targets(id).find(visible);
          if (!target && data?.stage !== 'RR') return;
        }
        // Prefer the actual bracket card; tables remain available on Schedule.
        if (!target) {
          const desired = candidates.find(node => node.closest('#fm-draw-panel, #main-bracket-pane')) || candidates[0];
          revealPanel(desired, automatic, fixedId ? null : data);
          target = targets(id).find(visible);
        }
      }
      if (!target) return;
      stop();
      requestAnimationFrame(() => move(target, fixedId ? null : data, !automatic));
    }
    observer = new MutationObserver(attempt);
    observer.observe(document.body, {childList:true, subtree:true, attributes:true, attributeFilter:['class', 'hidden']});
    timeout = setTimeout(stop, 15000);
    attempt();
  }
  selected?.addEventListener('change', () => { interacted = false; find(false); });
  root?.querySelector('[data-family-find]')?.addEventListener('click', () => { interacted = false; find(false); });
  // A real navigation/scroll takes precedence while an asynchronous bracket loads.
  for (const event of ['wheel', 'touchstart', 'pointerdown', 'keydown']) {
    window.addEventListener(event, e => {
      if (!root?.contains(e.target)) { interacted = true; if (pending) stop(); }
    }, {passive:true});
  }
  window.addEventListener('hashchange', () => {
    stop();
    const anchor = /^#fixture-([1-9][0-9]*)$/.exec(location.hash);
    if (anchor) { interacted = false; find(false, Number(anchor[1])); }
  });
  const start = () => {
    if (document.readyState !== 'complete') return;
    const roundRobin = document.getElementById('round-robin-app');
    if (roundRobin && roundRobin.dataset.publicNavigationReady !== '1') return;
    if (interacted) return;
    if (explicitFixture) find(true, Number(explicitFixture[1]));
    else if (config && !initialHash) find(true);
    else if (config && ['#draw', '#schedule', '#fixtures', '#playoffs', '#main-bracket'].includes(initialHash)) find(true);
  };
  document.addEventListener('ct:public-draw-ready', start, {once:true});
  if (document.readyState === 'complete') start();
  else window.addEventListener('load', start, {once:true});
})();
