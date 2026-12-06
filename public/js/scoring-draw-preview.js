(() => {
  let instance = null;
  let loadTimeout = null;
  let loadVersion = 0;
  let drawDocument = null;
  let drawObserver = null;
  function clearFrameLayout(frame) {
    ['visibility', 'position', 'inset'].forEach(property => frame.style.removeProperty(property));
  }
  function challengeHeading(doc) {
    return [...doc.querySelectorAll('.fm-section-label')].find(heading =>
      /^Challenge(?:\s|$)/i.test(heading.textContent.trim()) && heading.getClientRects().length > 0);
  }
  function syncChallengeButton(modal) {
    const button = modal.querySelector('[data-scoring-draw-challenges]');
    if (!button) return;
    const available = drawDocument && !modal.querySelector('iframe').hidden && challengeHeading(drawDocument);
    button.disabled = !available;
    button.hidden = !available;
    button.classList.toggle('d-none', !available);
  }
  function resetChallengeButton(modal) {
    drawObserver?.disconnect();
    drawObserver = null;
    drawDocument = null;
    syncChallengeButton(modal);
  }
  function jumpToChallenges(modal) {
    const frame = modal.querySelector('iframe');
    const button = modal.querySelector('[data-scoring-draw-challenges]');
    if (button.disabled || frame.hidden || frame.contentDocument !== drawDocument) return;
    const heading = challengeHeading(drawDocument);
    if (!heading) { syncChallengeButton(modal); return; }
    const outerScroll = {left:window.scrollX, top:window.scrollY};
    const scroller = heading.closest('#fm-scroll, .fm-scroll');
    if (scroller) {
      scroller.scrollTo({left:0, top:Math.max(0, scroller.scrollTop + heading.getBoundingClientRect().top
        - scroller.getBoundingClientRect().top - scroller.clientTop - 8), behavior:'auto'});
    }
    const child = frame.contentWindow;
    child.scrollTo({left:0, top:Math.max(0, child.scrollY + heading.getBoundingClientRect().top - 8), behavior:'auto'});
    heading.tabIndex = -1;
    if (!heading.hasAttribute('role')) { heading.setAttribute('role', 'heading'); heading.setAttribute('aria-level', '2'); }
    heading.focus({preventScroll:true});
    if (window.scrollX !== outerScroll.left || window.scrollY !== outerScroll.top) window.scrollTo(outerScroll);
  }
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
    const version = ++loadVersion;
    resetChallengeButton(modal);
    clearTimeout(loadTimeout);
    frame.onload = null;
    frame.onerror = null;
    frame.hidden = true;
    clearFrameLayout(frame);
    frame.removeAttribute('src');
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
    // Keep the iframe measurable while its renderer lays out bracket notes.
    // display:none would give those notes zero height and overlap the cards.
    frame.style.visibility = 'hidden';
    frame.style.position = 'absolute';
    frame.style.inset = '0';
    frame.hidden = false;
    const failed = () => {
      if (version !== loadVersion) return;
      ++loadVersion;
      clearTimeout(loadTimeout);
      resetChallengeButton(modal);
      frame.hidden = true;
      frame.onload = null;
      frame.onerror = null;
      frame.removeAttribute('src');
      clearFrameLayout(frame);
      status.hidden = false;
      status.textContent = 'The draw could not be loaded. Close this window and tap View draw to try again.';
    };
    frame.onload = () => {
      if (version !== loadVersion || !frame.getAttribute('src')) return;
      try {
        const doc = frame.contentDocument;
        if (doc?.location.href === 'about:blank') return;
        const loadedUrl = new URL(doc.location.href);
        if (loadedUrl.origin !== url.origin || loadedUrl.pathname !== url.pathname
          || loadedUrl.searchParams.get('_scoring_refresh') !== url.searchParams.get('_scoring_refresh')) return;
        if (!doc?.querySelector('#fm-config, #round-robin-app')) throw new Error('Draw unavailable');
        clearTimeout(loadTimeout);
        status.hidden = true;
        frame.hidden = false;
        frame.style.removeProperty('visibility');
        drawDocument = doc;
        syncChallengeButton(modal);
        drawObserver = new MutationObserver(() => syncChallengeButton(modal));
        drawObserver.observe(doc.body, {childList:true, subtree:true});
      } catch (_) {
        failed();
      }
    };
    frame.onerror = failed;
    loadTimeout = setTimeout(failed, 20000);
    frame.src = url.toString();
  }
  document.addEventListener('click', event => {
    if (event.target.closest('[data-scoring-draw-challenges]')) {
      jumpToChallenges(document.getElementById('scoring-draw-modal'));
      return;
    }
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
    ++loadVersion;
    resetChallengeButton(event.target);
    clearTimeout(loadTimeout);
    frame.onload = null;
    frame.onerror = null;
    frame.removeAttribute('src');
    frame.hidden = true;
    clearFrameLayout(frame);
    instance?.dispose();
    instance = null;
  });
  window.addEventListener('resize', positionButton);
  window.addEventListener('scroll', positionButton, {passive:true});
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', positionButton);
  else positionButton();
})();
