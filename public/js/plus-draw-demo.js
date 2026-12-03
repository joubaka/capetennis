/* Fictional marketing preview only: never requests real ratings or changes access. */
(() => {
  'use strict';
  const root = document.querySelector('[data-plus-demo]');
  if (!root || root.dataset.initialized) return;
  const dialog = root.querySelector('dialog');
  if (!dialog?.showModal) return;
  root.dataset.initialized = '1';
  const button = root.querySelector('[data-plus-demo-open]');
  const key = 'ct.plus.matchup-demo.used.v1';
  let used = false, opener;
  try { used = localStorage.getItem(key) === '1'; } catch (_) { /* Browser storage may be disabled. */ }
  try { used ||= document.cookie.split(';').some(value => value.trim() === 'ct_plus_matchup_demo=1'); } catch (_) { /* In-memory fallback remains usable. */ }
  function consume() {
    used = true;
    try { localStorage.setItem(key, '1'); } catch (_) { /* No identity or data is stored. */ }
    try { document.cookie = 'ct_plus_matchup_demo=1; Max-Age=31536000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''); } catch (_) { /* In-memory fallback. */ }
  }
  function prompt() {
    button.textContent = used ? (root.dataset.signedIn === '1' ? 'Explore Player Plus' : 'Register or explore Player Plus') : 'Try one free matchup demo';
    root.querySelector('[data-plus-demo-note]').textContent = used
      ? (root.dataset.signedIn === '1' ? 'You’ve tried the fictional demo. Explore Plus for the next step.' : 'You’ve tried the fictional demo. Register or explore Plus for the next step.')
      : 'Fictional example, not these players’ ratings. One demo in this browser.';
  }
  function open(trigger) {
    opener = trigger;
    root.querySelector('[data-plus-demo-sample]').hidden = used;
    root.querySelector('[data-plus-demo-gate]').hidden = !used;
    root.querySelector('h2').textContent = used ? 'Continue with Cape Tennis' : 'Your free matchup demo';
    dialog.showModal();
    if (!used) consume();
    prompt();
    root.querySelector('h2').focus({preventScroll:true});
  }
  button.hidden = false; prompt();
  button.addEventListener('click', () => open(button));
  root.querySelector('[data-plus-demo-close]').addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => opener?.focus());
  // Profile links retain their existing destination. Only non-link identity labels gain the demo action.
  function enhance() {
    document.querySelectorAll('.fm-player-identity, [data-public-draw-registration], [data-public-draw-player]').forEach(label => {
      if (label.closest('a, [data-plus-demo], [data-plus-overview-ready]') || label.parentElement?.closest('[data-plus-demo-name]') || label.querySelector('a, [data-plus-overview-ready]')
          || label.dataset.plusDemoName || label.namespaceURI === 'http://www.w3.org/2000/svg') return;
      label.dataset.plusDemoName = '1';
      label.setAttribute('role', 'button'); label.setAttribute('tabindex', '0'); label.setAttribute('aria-haspopup', 'dialog');
      label.setAttribute('title', 'Try a fictional Plus matchup demo — not this player’s rating');
    });
  }
  document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-plus-demo-name]');
    if (!trigger || event.defaultPrevented) return;
    event.preventDefault(); open(trigger);
  });
  document.addEventListener('keydown', event => {
    const trigger = event.target.closest('[data-plus-demo-name]');
    if (trigger && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); open(trigger); }
  });
  window.addEventListener('storage', event => { if (event.key === key && event.newValue === '1') { used = true; prompt(); } });
  enhance();
  new MutationObserver(enhance).observe(document.body, {childList:true, subtree:true});
})();
