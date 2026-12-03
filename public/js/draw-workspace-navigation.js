(() => {
  'use strict';
  const workspaceSection = () => {
    const hash = location.hash.slice(1).replace(/-(tab|pane)$/, '');
    const context = document.querySelector('[data-workspace-context]')?.dataset.workspaceContext;
    const initial = document.querySelector('[data-workspace-compact]')?.dataset.defaultStep;
    const publicationReview = (!hash || hash === 'matrix') && new URLSearchParams(location.search).get('review') === 'publication';
    return hash === 'publish' || publicationReview ? 'publish'
      : hash === 'oop' && document.getElementById('flexible-draw-workspace') ? 'schedule'
      : ({settings:'setup', notes:'setup', challenges:'setup', groups:'players', schedule:'schedule', print:'print'})[hash || context]
        || (hash ? 'matches' : ({setup:'setup', players:'players', schedule:'schedule', review:'publish'})[initial] || 'matches');
  };
  const paintWorkspace = () => {
    const section = workspaceSection();
    document.documentElement.dataset.drawWorkspaceSection = section;
    document.querySelectorAll('[data-individual-draw-tools][open]').forEach(menu => { menu.open = false; });
    document.querySelectorAll('[data-workspace-publication-panel]').forEach(panel => { panel.hidden = section !== 'publish'; });
    document.querySelectorAll('[data-workspace-match-context]').forEach(panel => { panel.hidden = section !== 'matches' || !panel.textContent.trim(); });
    document.querySelectorAll('[data-workspace-player-context]').forEach(panel => { panel.hidden = section !== 'players' || !panel.textContent.trim(); });
    document.querySelectorAll('[data-workspace-section-link]').forEach(link => {
      const selected = ({settings:'setup', groups:'players', matrix:'matches'})[link.dataset.workspaceSectionLink] || link.dataset.workspaceSectionLink;
      if (selected === section) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
    });
  };
  window.addEventListener('hashchange', paintWorkspace);
  window.addEventListener('popstate', paintWorkspace);
  window.addEventListener('draw-workflow-mounted', paintWorkspace);
  paintWorkspace();
  document.addEventListener('click', event => {
    document.querySelectorAll('[data-individual-draw-tools][open]').forEach(menu => {
      if (!menu.contains(event.target) || (event.target.closest('a, button') && !event.target.closest('.draw-ranking-reference'))) menu.open = false;
    });
    if (!event.target.closest('[data-workspace-switch], [data-workspace-section-link], [data-workspace-back-to-draws]')) return;
    if (document.getElementById('fm-app')?.dataset.dirty === 'true' || window.RRGroups?.isDirty() || window.RRGroups?.isBusy()) {
      event.preventDefault();
      window.alert('Save or discard your player edits before leaving this step.');
    }
  });
  const status = document.querySelector('[data-share-status]');
  const publicationStatus = (button, message, failed = false) => {
    const target = button.closest('[data-draw-publication]')?.querySelector('[data-publication-status]') || status;
    [...new Set([target, status].filter(Boolean))].forEach(label => {
      label.textContent = message;
      label.classList.toggle('text-danger', failed);
      label.classList.toggle('text-muted', !failed);
    });
  };
  const paintPublication = (button, published, kind) => {
    button.textContent = `${published ? 'Unpublish' : 'Publish'} ${kind}`;
    button.setAttribute('aria-pressed', String(published));
    button.classList.toggle('btn-success', published);
    button.classList.toggle('btn-outline-primary', !published);
  };
  const paintPublicationBadge = (kind, published) => {
    document.querySelectorAll(`[data-workspace-${kind}-status]`).forEach(label => {
      label.textContent = `${kind === 'draw' ? 'Draw' : 'Schedule'}: ${published ? 'published' : 'unpublished'}`;
      label.classList.toggle('bg-label-success', published);
      label.classList.toggle('bg-label-secondary', !published);
    });
  };
  document.querySelectorAll('[data-workspace-publish-draw-proxy]').forEach(button => button.addEventListener('click', () => {
    const editorButton = document.getElementById('fm-publish');
    if (!editorButton || editorButton.disabled || editorButton.hidden) return;
    editorButton.click();
  }));
  document.querySelectorAll('[data-workspace-publish-draw]').forEach(button => button.addEventListener('click', async () => {
    if (button.disabled || !window.confirm(button.textContent.trim() + '?')) return;
    button.disabled = true;
    try {
      const flexible = button.dataset.flexibleRevision !== undefined;
      const response = await fetch(button.dataset.workspacePublishDraw, {method:'POST', headers:{
        'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content,
        Accept:'application/json', 'Content-Type':'application/json'
      }, body: JSON.stringify(flexible ? {revision:Number(button.dataset.flexibleRevision),published:button.dataset.published !== '1'} : {})});
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || 'Publication failed. Reload this page and try again.');
      button.dataset.published = data.published ? '1' : '0';
      if (flexible) button.dataset.flexibleRevision = String(data.revision);
      paintPublication(button, Boolean(data.published), 'draw');
      paintPublicationBadge('draw', Boolean(data.published));
      document.querySelectorAll('[data-share-draw]').forEach(item => { item.disabled = !data.published; });
      document.querySelectorAll('[data-workspace-public]').forEach(link => {
        link.dataset.workspaceDrawPublished = data.published ? '1' : '0';
        link.hidden = !data.published && link.dataset.workspaceSchedulePublished !== '1';
        link.textContent = data.published ? 'Public view' : 'Preview times';
      });
      publicationStatus(button, data.published ? 'Draw published. Schedule publication is unchanged.' : 'Draw unpublished. Schedule publication is unchanged.');
      window.dispatchEvent(new Event('draw-workflow-saved'));
    } catch (error) { publicationStatus(button, error.message, true); }
    finally { button.disabled = false; }
  }));
  document.querySelectorAll('[data-share-draw]').forEach(button => button.addEventListener('click', async () => {
    if (button.disabled) return;
    try {
      if (navigator.share) await navigator.share({ title: document.title, url: button.dataset.shareDraw });
      else if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(button.dataset.shareDraw);
        if (status) status.textContent = 'Public draw link copied.';
      } else window.prompt('Copy the public draw link:', button.dataset.shareDraw);
    } catch (error) {
      if (error.name !== 'AbortError' && status) status.textContent = 'Could not share. Open Public view and copy its address.';
    }
  }));
  document.querySelectorAll('[data-workspace-switch]').forEach(link => link.addEventListener('click', () => {
    const allowed = ['groups', 'matrix', 'standings', 'main-bracket', 'schedule', 'oop', 'settings', 'notes', 'print', 'publish'];
    const context = location.hash.slice(1) || document.querySelector('[data-workspace-context]')?.dataset.workspaceContext;
    if (allowed.includes(context)) link.hash = context;
  }));
  document.querySelectorAll('[data-workspace-publish-schedule]').forEach(button => button.addEventListener('click', async () => {
    if (button.disabled || !window.confirm(button.textContent.trim() + '?')) return;
    const siblings = [...document.querySelectorAll('[data-workspace-publish-schedule]')].filter(item => item.dataset.workspacePublishSchedule === button.dataset.workspacePublishSchedule);
    siblings.forEach(item => { item.disabled = true; });
    try {
      const response = await fetch(button.dataset.workspacePublishSchedule, { method: 'POST', headers: {
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, Accept: 'application/json'
      }});
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || 'Publication failed.');
      siblings.forEach(item => paintPublication(item, Boolean(data.oop_published), 'schedule'));
      paintPublicationBadge('schedule', Boolean(data.oop_published));
      document.querySelectorAll('[data-workspace-public]').forEach(link => {
        link.dataset.workspaceSchedulePublished = data.oop_published ? '1' : '0';
        link.hidden = link.dataset.workspaceDrawPublished !== '1' && !data.oop_published;
        link.textContent = link.dataset.workspaceDrawPublished === '1' ? 'Public view' : 'Preview times';
      });
      publicationStatus(button, data.oop_published
        ? (data.preview_only ? 'Times published for authorized front-page preview; the draw remains hidden from the public.' : 'Schedule published and visible with the public draw.')
        : 'Schedule unpublished.');
      window.dispatchEvent(new Event('draw-workflow-saved'));
    } catch (error) { publicationStatus(button, error.message, true); }
    finally { siblings.forEach(item => { item.disabled = false; }); }
  }));
  const workspace = document.getElementById('flexible-draw-workspace');
  document.querySelector('[data-workspace-notes]')?.addEventListener('submit', async event => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } });
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || 'Could not save notes.');
      const notes = {};
      form.querySelectorAll('textarea').forEach(field => { notes[field.name.slice(6, -1)] = field.value; });
      window.dispatchEvent(new CustomEvent('draw-workspace-notes-saved', { detail: notes }));
      if (status) status.textContent = 'Rules and notes saved.';
    } catch (error) { if (status) status.textContent = error.message; }
    finally { button.disabled = false; }
  });
  document.querySelectorAll('[data-workspace-lock]').forEach(button => button.addEventListener('click', async () => {
    if (document.getElementById('fm-app')?.dataset.dirty === 'true') {
      if (status) status.textContent = 'Save your starting-position edits before locking the draw.';
      return;
    }
    if (!window.confirm(button.textContent.trim() + '? Save any starting-position edits first.')) return;
    button.disabled = true;
    try {
      const response = await fetch(button.dataset.workspaceLock, { method: 'POST', headers: {
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, Accept: 'application/json'
      }});
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || 'Lock update failed.');
      location.reload();
    } catch (error) { if (status) status.textContent = error.message; button.disabled = false; }
  }));
  if (!workspace) return;
  const aliases = { standings: 'matrix', 'main-bracket': 'matrix', oop: 'schedule', notes: 'settings' };
  let publicationReview = new URLSearchParams(location.search).get('review') === 'publication';
  function open() {
    const hash = location.hash.slice(1).replace(/-(tab|pane)$/, '');
    const defaultTab = workspace.dataset.hasGeneratedDraw === '1' ? 'matrix' : document.querySelector('[data-workspace-compact]')?.dataset.defaultStep === 'setup' ? 'settings' : 'groups';
    const tab = hash === 'publish' || (publicationReview && (!hash || hash === 'matrix')) ? 'publish' : aliases[hash] || (['groups', 'matrix', 'schedule', 'settings', 'print'].includes(hash) ? hash : defaultTab);
    const panel = ['groups', 'matrix'].includes(tab) ? 'editor' : tab;
    const reviewing = tab === 'publish';
    workspace.querySelectorAll('[data-flexible-panel]').forEach(element => { element.hidden = element.dataset.flexiblePanel !== panel; });
    workspace.querySelectorAll('[data-flexible-tab]').forEach(button => {
      const active = button.dataset.flexibleTab === tab;
      button.classList.toggle('active', active);
      button.setAttribute('aria-pressed', String(active));
    });
    workspace.querySelectorAll('[data-workspace-review]').forEach(link => {
      link.classList.toggle('active', reviewing);
      link.setAttribute('aria-current', reviewing ? 'step' : 'false');
    });
    window.dispatchEvent(new Event('resize'));
  }
  workspace.querySelectorAll('[data-flexible-tab]').forEach(button => button.addEventListener('click', () => {
    publicationReview = false;
    location.hash = button.dataset.flexibleTab;
    open();
  }));
  window.addEventListener('hashchange', open);
  document.getElementById('fm-workspace-print').addEventListener('click', () => {
    workspace.classList.remove('print-draw-only', 'print-timetable');
    window.print();
  });
  document.getElementById('fm-draw-only-print').addEventListener('click', () => {
    workspace.classList.remove('print-timetable');
    workspace.classList.add('print-draw-only');
    window.print();
  });
  document.getElementById('fm-timetable-print').addEventListener('click', () => {
    workspace.classList.remove('print-draw-only');
    workspace.classList.add('print-timetable');
    window.print();
  });
  window.addEventListener('afterprint', () => workspace.classList.remove('print-draw-only', 'print-timetable'));
  open();
})();
