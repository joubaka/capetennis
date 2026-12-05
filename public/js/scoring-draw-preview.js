(() => {
  let instance = null;
  let loadTimeout = null;
  function positionButton() {
    const nav = document.getElementById('layout-navbar');
    const bottom = nav?.getBoundingClientRect().bottom || 0;
    document.documentElement.style.setProperty('--scoring-draw-top', `${Math.max(12, bottom + 12)}px`);
  }
  function loadDraw() {
    const modal = document.getElementById('scoring-draw-modal');
    const frame = modal.querySelector('iframe');
    const status = modal.querySelector('[data-scoring-draw-status]');
    const option = modal.querySelector('select').selectedOptions[0];
    clearTimeout(loadTimeout);
    frame.onload = null;
    frame.onerror = null;
    frame.hidden = true;
    status.hidden = false;
    if (!option?.dataset.url) {
      status.textContent = 'This draw is not available to preview yet. Ask the organiser to generate and publish the draw.';
      return;
    }
    status.textContent = 'Loading current draw…';
    const url = new URL(option.dataset.url, location.href);
    url.searchParams.set('scoring_embed', '1');
    url.searchParams.set('_scoring_refresh', `${Date.now()}-${Math.random().toString(36).slice(2)}`);
    url.hash = 'draw';
    const failed = () => {
      clearTimeout(loadTimeout);
      frame.hidden = true;
      status.hidden = false;
      status.textContent = 'The draw could not be loaded. Close this window and tap View draw to try again.';
    };
    frame.onload = () => {
      if (!frame.getAttribute('src')) return;
      try {
        const doc = frame.contentDocument;
        if (doc?.location.href === 'about:blank') return;
        if (!doc?.querySelector('#fm-config, #round-robin-app')) throw new Error('Draw unavailable');
        clearTimeout(loadTimeout);
        status.hidden = true;
        frame.hidden = false;
      } catch (_) {
        failed();
      }
    };
    frame.onerror = failed;
    loadTimeout = setTimeout(failed, 20000);
    frame.src = url.toString();
  }
  document.addEventListener('click', event => {
    if (!event.target.closest('[data-scoring-draw-open]')) return;
    const modal = document.getElementById('scoring-draw-modal');
    instance = bootstrap.Modal.getOrCreateInstance(modal);
    instance.show();
    loadDraw();
  });
  document.addEventListener('change', event => {
    if (event.target.id === 'scoring-draw-select') loadDraw();
  });
  document.addEventListener('hidden.bs.modal', event => {
    if (event.target.id !== 'scoring-draw-modal') return;
    const frame = event.target.querySelector('iframe');
    clearTimeout(loadTimeout);
    frame.onload = null;
    frame.onerror = null;
    frame.removeAttribute('src');
    frame.hidden = true;
    instance?.dispose();
    instance = null;
  });
  window.addEventListener('resize', positionButton);
  window.addEventListener('scroll', positionButton, {passive:true});
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', positionButton);
  else positionButton();
})();
