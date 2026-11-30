(() => {
  'use strict';
  const journey = () => document.querySelector('[data-draw-journey]');
  const active = () => document.querySelectorAll('[data-draw-journey]').forEach(rail => {
    const value = location.hash.replace(/^#/, '').replace(/-(pane|tab)$/, '');
    const matrix = !value || value === 'matrix';
    const key = rail.dataset.workflowContext || (matrix && new URLSearchParams(location.search).get('review') === 'publication' ? 'review'
      : matrix && new URLSearchParams(location.search).get('view') === 'results' ? 'results'
      : ({settings:'setup', challenges:'challenges', notes:'setup', groups:'players', matrix:'matches', standings:'results', 'main-bracket':'results', schedule:'schedule', oop:'schedule', publish:'review'})[value]
        || (document.getElementById('draw-format-form') ? 'setup' : rail.dataset.defaultStep || 'players'));
    const compactKey = rail.dataset.workspaceCompact !== undefined ? ({results:'matches', challenges:'setup', oop:document.getElementById('flexible-draw-workspace') ? 'schedule' : 'matches'}[value] || ({results:'matches', challenges:'setup'}[key] || key)) : key;
    rail.querySelectorAll('[data-journey-step]').forEach(link => {
      if (link.dataset.journeyStep === compactKey) link.setAttribute('aria-current', 'step');
      else link.removeAttribute('aria-current');
    });
    if (rail.dataset.guidedInterpro !== undefined) {
      const links = Array.from(rail.querySelectorAll('[data-journey-step]'));
      const current = links.find(link => link.dataset.journeyStep === key);
      const heading = rail.querySelector('[data-guided-heading]');
      const detail = rail.querySelector('[data-guided-detail]');
      if (current && heading) heading.textContent = current.dataset.guidedLabel;
      if (current && detail) detail.textContent = current.dataset.guidedDetail;
      const order = ['setup', 'players', 'matches', 'schedule', 'review', 'results'];
      const previous = key === 'challenges' ? links.find(link => link.dataset.journeyStep === 'setup')
        : links.find(link => link.dataset.journeyStep === order[order.indexOf(key) - 1]);
      const back = rail.querySelector('[data-guided-back]');
      if (previous && back) back.href = previous.href;
      const next = rail.querySelector('[data-journey-next]');
      const scoringForm = document.getElementById('drawSettingsForm');
      const playersPane = document.getElementById('groups-pane');
      if (next) next.hidden = Boolean(document.getElementById('draw-format-form') || (key === 'challenges' && document.getElementById('interpro-challenge-settings')) || (key === 'setup' && scoringForm?.dataset.rulesEditable === '1') || (key === 'players' && playersPane?.dataset.assignmentEditable === '1' && playersPane?.dataset.generationEditable === '1' && playersPane?.dataset.matchesGenerated !== '1'));
      if (!document.querySelector('[data-workspace-compact]')) document.documentElement.dataset.guidedInterproStep = key;
    }
  });
  let refreshing = false, pending = false;
  async function refresh() {
    const current = journey();
    if (!current) return;
    if (refreshing) { pending = true; return; }
    refreshing = true;
    try {
      const response = await fetch(current.dataset.workflowUrl, {headers:{Accept:'application/json'}, cache:'no-store'});
      if (!response.ok) throw Error('Progress could not be refreshed. Reload to review saved progress.');
      const data = await response.json();
      if (data.workflow_html) {
        const container = document.createElement('div');
        container.innerHTML = data.workflow_html;
        const replacement = container.querySelector('[data-draw-journey]');
        if (replacement) document.querySelectorAll('[data-draw-journey]').forEach(rail => {
          if (rail.dataset.workflowUrl !== current.dataset.workflowUrl) return;
          const updated = replacement.cloneNode(true);
          updated.dataset.workflowContext = rail.dataset.workflowContext || '';
          if (rail.dataset.workspaceCompact !== undefined) updated.dataset.workspaceCompact = '';
          rail.replaceWith(updated);
        });
      }
      active();
    } catch (error) {
      const next = journey()?.querySelector('[data-journey-next]');
      if (next) { next.textContent = 'Reload to review saved progress'; next.href = location.href; }
    } finally {
      refreshing = false;
      if (pending) { pending = false; refresh(); }
    }
  }
  window.addEventListener('hashchange', active);
  window.addEventListener('popstate', active);
  window.addEventListener('draw-workflow-saved', refresh);
  window.addEventListener('draw-workflow-mounted', active);
  document.addEventListener('click', event => {
    if (event.target.closest('[data-journey-create-matches]')) {
      document.getElementById('btn-regenerate-fixtures')?.click();
      return;
    }
    if (!event.target.closest('[data-draw-journey] a')) return;
    if (document.getElementById('fm-app')?.dataset.dirty === 'true' || window.RRGroups?.isDirty() || window.RRGroups?.isBusy()) {
      event.preventDefault();
      window.alert('Save or discard your player edits before leaving this step.');
      return;
    }
    const edit = event.target.closest('[data-guided-interpro] details');
    if (edit) edit.open = false;
  });
  if (window.jQuery) window.jQuery(document).ajaxSuccess((event, xhr, settings) => {
    if ((settings.type || 'GET').toUpperCase() !== 'GET') refresh();
  });
  active();
})();
