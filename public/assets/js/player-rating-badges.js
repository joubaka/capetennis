/* Private workspace badges. The endpoint validates actor and roster context. */
(function (root) {
  'use strict';
  const config = root.CTPlayerRatingConfig;
  if (!config) return;
  const cache = new Map();
  let scheduled = false;
  let running = false;
  let pending = false;
  const escape = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;'}[char]));

  root.CTPlayerRatings = {
    marker: function (identity, context = {}) {
      const id = Number(identity.playerId || identity.registrationId || identity.fixtureId);
      if (!Number.isSafeInteger(id) || id < 1) return '';
      const kind = identity.playerId ? 'player' : (identity.fixtureId ? 'fixture' : 'registration');
      const draw = Number(context.drawId || config.drawId || 0);
      const field = Number(context.categoryEventId || 0);
      return '<span data-rating-' + kind + '="' + id + '" data-rating-side="' + Number(identity.side || 1) + '" data-rating-draw="' + draw + '" data-rating-field="' + field + '"></span>';
    },
    refresh: schedule
  };

  function schedule() {
    if (scheduled) return;
    scheduled = true;
    root.setTimeout(() => { scheduled = false; scan(); }, 40);
  }
  function render(node, ratings) {
    if (node.dataset.ratingSvg) {
      node.innerHTML = ratings.map(rating => '<tspan class="player-rating-badge" dx="4" style="font-size:10px;fill:#075985;font-weight:700"><title>' + escape(rating.title) + '</title>[' + escape(rating.display_label || rating.label) + ']</tspan>').join('');
      node.dataset.ratingDone = '1';
      return;
    }
    node.innerHTML = ratings.map(rating => {
      const score = Number(rating.score ?? rating.label);
      if (!Number.isFinite(score)) return '';
      const local = !['all_age', 'ball'].includes(rating.rating_scope) || rating.comparable === false;
      const suggested = rating.suggested === true || local;
      // Explicit ball metadata only. Age, score and category names never establish a stage.
      const ball = typeof rating.ball_type === 'string' ? rating.ball_type.trim().toLowerCase() : '';
      const stage = ['red', 'orange', 'green', 'yellow', 'standard'].includes(ball) ? ball : 'unknown';
      const variant = local ? 'local' : 'shared';
      const suggestedTemplate = suggested ? config.stampTemplates?.[stage]?.['suggested_' + variant] : null;
      const template = suggestedTemplate || config.stampTemplates?.[stage]?.[variant];
      if (!template) return escape(rating.display_label || rating.label || score.toFixed(1));
      const stampMarkup = template.replaceAll('__CTR_SCORE__', () => escape(score.toFixed(1)))
        .replaceAll('__CTR_TITLE__', () => escape(rating.title || ''));
      const holder = root.document.createElement('template');
      holder.innerHTML = stampMarkup;
      const circle = holder.content.querySelector('[data-ctr-badge]');
      const number = circle?.querySelectorAll(':scope > span')[1];
      if (number) number.textContent = String(Math.trunc(score));
      if (circle) circle.title = (suggested ? 'Suggested CTR ' : 'CTR ') + score.toFixed(1) + ' · ' + (rating.title || 'Cape Tennis Rating');
      const stamp = holder.innerHTML;
      if (node.closest('.fm-player-identity')) {
        const details = [(suggested ? 'Suggested CTR ' : 'CTR ') + score.toFixed(1), rating.title || 'Cape Tennis Rating',
          'Ball pool: ' + stage, (rating.confidence_label || rating.confidence_band || 'Low') + ' confidence',
          local ? 'within-group only' : '', rating.evidence_basis === 'finish_only' ? 'final placings only' : '',
          rating.historical_connection ? 'old link' : ''].filter(Boolean).join(' · ');
        if (!circle) return escape(rating.display_label || rating.label || score.toFixed(1));
        circle.classList.add('fm-ctr-badge');
        circle.tabIndex = 0;
        circle.title = details;
        circle.setAttribute('aria-label', (suggested ? 'Suggested CTR ' : 'CTR ') + score.toFixed(1)
          + (local ? ' within-group only' : '') + ' · ' + circle.getAttribute('aria-label') + ' · ' + details);
        if (suggested) circle.dataset.ctrSuggested = 'true';
        return '<span class="fm-ctr-cue">' + circle.outerHTML
          + (suggested ? '<sup class="fm-ctr-qualification" title="Suggested CTR" aria-hidden="true">S</sup>' : '') + '</span>';
      }
      const confidence = rating.confidence_label || rating.confidence_band || 'Low';
      return '<span class="player-rating-badge" style="display:inline-flex;align-items:center;flex-wrap:wrap;gap:.25rem;vertical-align:middle">'
        + stamp + (suggested && !suggestedTemplate ? '<span class="ctr-suggested-label" style="padding:2px 5px;border-radius:6px;background:#fff3d9;color:#754b0c;font-size:.65rem;white-space:normal">Suggested CTR</span>' : '') + '<span class="small" style="font-size:.65rem;font-weight:500;white-space:normal">'
        + escape(confidence) + ' confidence' + (rating.evidence_basis === 'finish_only' ? ' · final placings only' : '') + (rating.historical_connection ? ' · old link' : '') + '</span></span>';
    }).join('');
    node.dataset.ratingDone = '1';
  }
  async function scan() {
    if (running) { pending = true; return; }
    const groups = new Map();
    document.querySelectorAll('[data-rating-player]:not([data-rating-done]), [data-rating-registration]:not([data-rating-done]), [data-rating-fixture]:not([data-rating-done])').forEach(node => {
      const kind = node.dataset.ratingPlayer ? 'p' : (node.dataset.ratingFixture ? 'f' : 'r');
      const id = Number(node.dataset.ratingPlayer || node.dataset.ratingRegistration || node.dataset.ratingFixture);
      const side = Number(node.dataset.ratingSide || 1);
      if (kind === 'f' && side !== 1 && side !== 2) { node.dataset.ratingDone = '1'; return; }
      if (!Number.isSafeInteger(id) || id < 1) { node.dataset.ratingDone = '1'; return; }
      const draw = Number(node.dataset.ratingDraw === undefined ? (config.drawId || 0) : node.dataset.ratingDraw);
      const field = Number(node.dataset.ratingField || 0);
      const category = Number(node.dataset.ratingCategory || 0);
      const context = category ? 'c:' + category : (field ? 'f:' + field : 'd:' + draw);
      const identityKey = kind + ':' + id + (kind === 'f' ? ':' + side : '');
      const key = context + ':' + identityKey;
      if (cache.has(key)) { render(node, cache.get(key)); return; }
      if (!groups.has(context)) groups.set(context, {draw, field, category, entries: new Map()});
      const entries = groups.get(context).entries;
      if (!entries.has(identityKey)) entries.set(identityKey, {key, identityKey, kind, id, nodes: []});
      entries.get(identityKey).nodes.push(node);
    });
    if (!groups.size) return;
    running = true;
    try {
      for (const group of groups.values()) {
        const entries = Array.from(group.entries.values());
        for (let index = 0; index < entries.length; index += 100) {
          const batch = entries.slice(index, index + 100);
          const params = new URLSearchParams();
          if (group.category) params.set('category_id', group.category);
          else if (group.field) params.set('category_event_id', group.field);
          else if (group.draw) params.set('draw_id', group.draw);
          batch.forEach(entry => params.append(entry.kind === 'p' ? 'players[]' : (entry.kind === 'f' ? 'fixtures[]' : 'registrations[]'), entry.id));
          const response = await fetch(config.endpoint + '?' + params, {credentials: 'same-origin', headers: {'Accept':'application/json'}});
          if (!response.ok) continue;
          const data = await response.json();
          batch.forEach(entry => {
            const ratings = data.ratings[entry.identityKey] || [];
            cache.set(entry.key, ratings);
            entry.nodes.forEach(node => render(node, ratings));
          });
        }
      }
    } catch (_) { /* A failed private lookup leaves the original name unchanged. */ }
    finally { running = false; if (pending) { pending = false; schedule(); } }
  }
  const observer = new MutationObserver(schedule);
  function boot() {
    observer.observe(document.body, {childList:true, subtree:true});
    schedule();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}(window));
