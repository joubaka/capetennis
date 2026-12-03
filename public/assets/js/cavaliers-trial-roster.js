(() => {
  const root = document.querySelector('[data-cavaliers-roster]');
  if (!root) return;

  const element = (selector) => root.querySelector(selector);
  const division = element('[data-division]');
  const divisionChoices = root.querySelectorAll('[data-division-choice]');
  const exportPdf = element('[data-export-pdf]');
  const editor = element('[data-editor]');
  const status = element('[data-status]');
  const save = element('[data-save]');
  const publish = element('[data-publish]');
  const unpublish = element('[data-unpublish]');
  const publicationReview = element('[data-publication-review]');
  const reload = element('[data-reload]');
  const search = element('[data-search]');
  const searchResults = element('[data-search-results]');
  const swapForm = element('[data-swap]');
  const swapTarget = element('[data-swap-target]');
  const reviewCandidates = element('[data-review-candidates]');
  const candidateReview = element('[data-candidate-review]');
  const candidateList = element('[data-candidate-list]');
  const meritList = element('[data-merit-list]');
  const playerInfo = element('[data-player-info]');
  const walletRefund = element('[data-wallet-refund]');
  let refundReview = null;
  let refundPlayer = null;
  const addCandidates = element('[data-add-candidates]');
  const openSetup = element('[data-open-setup]');
  const candidateSetup = element('[data-candidate-setup]');
  const limits = { selected: Number(root.dataset.selectedLimit), reserves: Number(root.dataset.reserveLimit) };
  const labels = { selected: 'Selected', reserves: 'Reserves' };
  let activeDivision = '';
  let draft = null;
  let dirty = false;
  let busy = false;
  let stale = false;
  let swap = null;
  let searchVersion = 0;
  let found = [];
  let candidates = null;
  let meritCandidates = [];
  let previewRequest = null;
  const skippedCandidates = new Set();
  const orderSortables = new Map();

  function setStatus(message, error = false) {
    status.textContent = message;
    status.classList.toggle('text-danger', error);
  }

  async function request(url, options = {}) {
    const response = await fetch(url, {
      ...options,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
      },
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      const message = Object.values(data.errors ?? {}).flat()[0] ?? data.message;
      throw Object.assign(new Error(message || 'The request failed. Try again.'), { status: response.status });
    }
    return data;
  }

  function button(label, action, disabled = false) {
    const control = document.createElement('button');
    control.type = 'button';
    control.className = 'btn btn-sm btn-outline-secondary';
    control.textContent = label;
    control.disabled = disabled || busy || stale;
    control.addEventListener('click', action);
    return control;
  }

  function renderSearch() {
    const chosen = rosterIds();
    searchResults.replaceChildren();
    searchResults.classList.toggle('d-none', found.length === 0);
    found.forEach((player) => {
      const row = document.createElement('li');
      row.className = 'list-group-item d-flex flex-wrap gap-2 justify-content-between align-items-center';
      const name = document.createElement('span');
      name.textContent = player.name;
      const actions = document.createElement('div');
      actions.className = 'd-flex flex-wrap gap-1';
      if (chosen.has(player.id)) {
        actions.textContent = draft.declined.some(({ id }) => id === player.id) ? 'Declined' : draft.no_response.some(({ id }) => id === player.id) ? 'No response' : 'Already on this roster';
      } else {
        for (const key of Object.keys(limits)) {
          const action = key === 'selected' ? 'Add to nominations' : 'Add reserve';
          actions.append(button(action, () => transferPlayer(player, key), draft[key].length >= limits[key]));
        }
      }
      row.append(name, actions);
      searchResults.append(row);
    });
  }

  function render() {
    division.disabled = busy;
    divisionChoices.forEach((choice) => {
      const current = choice.dataset.divisionChoice === activeDivision;
      choice.setAttribute('aria-pressed', String(current));
      choice.classList.toggle('btn-primary', current);
      choice.classList.toggle('btn-outline-primary', !current);
      choice.disabled = busy;
    });
    reload.disabled = busy;
    editor.hidden = !draft;
    if (!draft) return;
    if (exportPdf) {
      exportPdf.hidden = !draft.revision || dirty || busy || stale;
      exportPdf.href = division.selectedOptions[0].dataset.pdfUrl;
    }
    search.querySelectorAll('input, button').forEach((control) => { control.disabled = busy || stale; });
    save.disabled = !dirty || busy || stale;
    publish.disabled = !draft.publication || !draft.revision || dirty || busy || stale || draft.selected.length === 0;
    unpublish.disabled = !draft.publication?.published || busy || stale;
    element('[data-publication-status]').textContent = draft.publication?.published
      ? `Public · ${draft.publication.players.length} nominees`
      : 'Private · The event page is hidden for this division.';
    for (const key of Object.keys(limits)) {
      const list = element(`[data-list="${key}"]`);
      list.setAttribute('aria-busy', String(busy));
      if (typeof Sortable !== 'undefined' && !orderSortables.has(key)) {
        orderSortables.set(key, new Sortable(list, {
          animation: 150,
          handle: '[data-roster-drag]',
          draggable: '[data-roster-player]',
          dataIdAttr: 'data-roster-player',
          onEnd: () => saveDroppedOrder(key),
        }));
      }
      orderSortables.get(key)?.option('disabled', busy || stale);
      list.replaceChildren();
      element(`[data-count="${key}"]`).textContent = `${draft[key].length} / ${limits[key]}`;
      element(`[data-empty="${key}"]`).hidden = draft[key].length !== 0;
      draft[key].forEach((player, index) => {
        const row = document.createElement('li');
        row.className = 'list-group-item d-flex gap-2 align-items-baseline px-2 py-1';
        row.dataset.rosterPlayer = String(player.id);
        if (draft.registration_statuses?.[player.id] === 'not_registered') row.classList.add('bg-label-warning');
        const content = document.createElement('div');
        content.className = 'd-flex flex-grow-1 flex-wrap gap-1 align-items-center justify-content-between';
        const name = playerSummary(player, meritCandidates.find(({ id }) => id === player.id));
        if (orderSortables.has(key)) {
          const handle = document.createElement('span');
          handle.dataset.rosterDrag = '';
          handle.className = 'ti ti-grip-vertical align-self-center';
          handle.title = 'Drag to reorder and save';
          handle.setAttribute('aria-hidden', 'true');
          handle.style.cursor = busy || stale ? 'default' : 'grab';
          handle.style.touchAction = 'none';
          row.append(handle);
        }
        const actions = document.createElement('div');
        actions.className = 'd-flex flex-wrap gap-1';
        const opposite = key === 'selected' ? 'reserves' : 'selected';
        actions.dataset.rosterActions = '';
        const describe = (control, iconName) => {
          control.classList.add('px-2', 'py-1');
          control.setAttribute('aria-label', `${control.textContent} — ${player.name}`);
          if (iconName) {
            control.title = control.textContent;
            const icon = document.createElement('i');
            icon.className = `ti ti-${iconName}`;
            icon.setAttribute('aria-hidden', 'true');
            control.replaceChildren(icon);
          }
          return control;
        };
        actions.append(
          describe(button('Up', () => moveWithin(key, index, -1), index === 0), 'arrow-up'),
          describe(button('Down', () => moveWithin(key, index, 1), index === draft[key].length - 1), 'arrow-down')
        );
        const dropdown = document.createElement('div');
        dropdown.className = 'dropdown';
        const toggle = describe(button('Actions'));
        toggle.classList.add('dropdown-toggle');
        toggle.dataset.bsToggle = 'dropdown';
        toggle.setAttribute('aria-expanded', 'false');
        const menu = document.createElement('div');
        menu.className = 'dropdown-menu dropdown-menu-end';
        const item = (label, action, disabled = false) => {
          const control = button(label, () => {
            window.bootstrap?.Dropdown.getInstance(toggle)?.hide();
            toggle.focus();
            action();
          }, disabled);
          control.className = 'dropdown-item';
          control.setAttribute('aria-label', `${label} — ${player.name}`);
          return control;
        };
        menu.append(
          item(`Move to ${opposite === 'selected' ? 'nominations' : 'reserves'}`, () => transferPlayer(player, opposite, key), draft[opposite].length >= limits[opposite]),
          item('Swap', () => showSwap(key, index, opposite), draft[opposite].length === 0),
          item('Mark declined', () => transferPlayer(player, 'declined', key)),
          item('Mark no response', () => transferPlayer(player, 'no_response', key)),
          item(meritCandidates.some(({ id }) => id === player.id) ? 'Return to merit list' : `Remove from ${key === 'selected' ? 'nominations' : 'reserves'}`, () => transferPlayer(player, null, key))
        );
        menu.lastElementChild.classList.add('text-danger');
        if (walletRefund && draft.registration_statuses?.[player.id] === 'registered') {
          const refund = item('Full wallet refund', () => openWalletRefund(player), dirty || !draft.revision);
          refund.classList.add('ct-super-admin-control');
          menu.append(refund);
        }
        dropdown.append(toggle, menu);
        actions.append(dropdown);
        content.append(name, actions);
        row.append(content);
        list.append(row);
      });
    }
    renderSearch();
    renderCandidates();
    renderExclusions();
    renderMerit();
  }

  function rosterIds() {
    return new Set([...draft.selected, ...draft.reserves, ...draft.declined, ...draft.no_response].map((player) => player.id));
  }

  function openWalletRefund(player) {
    if (busy || stale || dirty || !draft?.revision) return;
    refundPlayer = player;
    refundReview = null;
    element('[data-refund-player]').textContent = player.name;
    element('[data-refund-reason]').value = '';
    element('[data-refund-status]').textContent = '';
    element('[data-refund-review]').hidden = true;
    element('[data-refund-checked]').checked = false;
    element('[data-refund-confirm]').disabled = true;
    walletRefund.showModal();
    element('[data-refund-reason]').focus();
  }

  if (walletRefund) {
    const reason = element('[data-refund-reason]');
    const checked = element('[data-refund-checked]');
    const confirm = element('[data-refund-confirm]');
    const preview = element('[data-refund-preview]');
    const cancel = element('[data-refund-cancel]');
    const message = element('[data-refund-status]');
    const invalidate = () => {
      refundReview = null;
      checked.checked = false;
      confirm.disabled = true;
      element('[data-refund-review]').hidden = true;
    };
    reason.addEventListener('input', invalidate);
    checked.addEventListener('change', () => { confirm.disabled = !refundReview || !checked.checked || busy; });
    cancel.addEventListener('click', () => { if (!busy) walletRefund.close(); });
    walletRefund.addEventListener('cancel', (event) => { if (busy) event.preventDefault(); });
    preview.addEventListener('click', async () => {
      if (busy || dirty || stale || !reason.value.trim()) {
        message.textContent = 'Enter a reason before previewing.';
        return;
      }
      invalidate();
      busy = true;
      preview.disabled = cancel.disabled = reason.disabled = true;
      message.textContent = 'Preparing refund and email preview…';
      render();
      try {
        refundReview = await request(division.selectedOptions[0].dataset.refundPreviewUrl.replace('__PLAYER__', String(refundPlayer.id)), {
          method: 'POST', body: JSON.stringify({ reason: reason.value.trim(), revision: draft.revision, fingerprint: draft.publication.fingerprint }),
        });
        element('[data-refund-recipients]').textContent = `Full wallet credit: R${Number(refundReview.net).toFixed(2)} · To: ${refundReview.to} · CC: ${refundReview.cc.join(', ')} · Reply-to: ${refundReview.reply_to.join(', ')}`;
        element('[data-refund-email]').srcdoc = refundReview.html;
        element('[data-refund-review]').hidden = false;
        message.textContent = 'Review the email and combined refund, withdrawal and decline before confirming.';
      } catch (error) {
        message.textContent = error.message;
      } finally {
        busy = false;
        preview.disabled = cancel.disabled = reason.disabled = false;
        render();
      }
    });
    confirm.addEventListener('click', async () => {
      if (busy || !refundReview || !checked.checked) return;
      busy = true;
      preview.disabled = cancel.disabled = reason.disabled = checked.disabled = confirm.disabled = true;
      message.textContent = 'Processing wallet refund and nomination decline…';
      render();
      try {
        const result = await request(division.selectedOptions[0].dataset.refundConfirmUrl.replace('__PLAYER__', String(refundPlayer.id)), {
          method: 'POST', body: JSON.stringify({ reason: reason.value.trim(), preview_token: refundReview.token, confirmed: true }),
        });
        walletRefund.close();
        busy = false;
        await load();
        setStatus(result.message + (!draft ? ' The roster could not refresh. Reload the saved draft to see the result.' : ''), !result.mail_queued || !draft);
      } catch (error) {
        invalidate();
        message.textContent = `${error.message} Refresh the preview before trying again. If the result is uncertain, reload the roster first.`;
      } finally {
        busy = false;
        preview.disabled = cancel.disabled = reason.disabled = checked.disabled = false;
        render();
      }
    });
  }

  function renderExclusions() {
    for (const [key, action] of [['declined', 'decline'], ['no_response', 'no response']]) {
      element(`[data-${key}-count]`).textContent = draft[key].length;
      element(`[data-${key}-empty]`).hidden = draft[key].length > 0;
      element(`[data-${key}-list]`).replaceChildren(...draft[key].map((player, index) => {
        const row = document.createElement('li');
        row.className = 'list-group-item d-flex flex-wrap gap-2 align-items-center justify-content-between px-2 py-1';
        const undo = button(`Undo ${action}`, () => {
          draft[key].splice(index, 1);
          skippedCandidates.add(player.id);
          changed();
        });
        undo.setAttribute('aria-label', `Undo ${action} for ${player.name}`);
        row.append(playerSummary(player, meritCandidates.find(({ id }) => id === player.id)), undo);
        return row;
      }));
    }
  }

  function playerSummary(player, evidence) {
    const summary = document.createElement('div');
    summary.className = 'd-flex flex-wrap gap-1 align-items-center text-break';
    const name = document.createElement('span');
    name.className = 'fw-semibold';
    name.textContent = player.name;
    summary.append(name);
    const registration = draft.registration_statuses?.[player.id];
    if (registration) {
      const badge = document.createElement('small');
      badge.dataset.registrationStatus = registration;
      badge.className = `badge rounded-pill text-wrap bg-label-${registration === 'registered' ? 'success' : 'warning'}`;
      badge.textContent = registration === 'registered' ? 'Registered'
        : registration === 'pending' ? 'Registration pending' : 'Not registered';
      summary.append(badge);
    }
    if (!evidence || !playerInfo) return summary;

    const source = document.createElement('small');
    source.className = `badge rounded-pill text-wrap ${evidence.source === 'Inter-Districts' ? 'bg-label-primary' : 'bg-label-warning'}`;
    source.textContent = [evidence.region, evidence.source].filter(Boolean).join(' · ');
    summary.append(source);
    const flags = [
      [evidence.lost_all, 'danger', 'Lost all'],
      [evidence.only_beat_winless, 'warning', 'Beat winless'],
      [evidence.wins > 0 && evidence.losses === 0, 'success', 'Won all'],
    ];
    for (const [applies, colour, label] of flags) {
      if (!applies) continue;
      const flag = document.createElement('small');
      flag.className = `badge rounded-pill text-wrap bg-label-${colour}`;
      flag.textContent = label;
      summary.append(flag);
    }
    const info = button('Info', () => {
      playerInfo.querySelector('h5').textContent = player.name;
      const details = candidateMatchResults(evidence);
      details.open = true;
      const context = document.createElement('p');
      context.className = 'text-muted small mb-2';
      const band = evidence.band && evidence.rank ? `Band ${evidence.band}, No. ${evidence.rank}` : '';
      const record = Number.isInteger(evidence.wins) ? `${evidence.wins}–${evidence.losses} singles` : '';
      context.textContent = [source.textContent, evidence.team, evidence.list_status, band, record].filter(Boolean).join(' · ');
      element('[data-player-info-content]').replaceChildren(context, details);
      playerInfo.showModal();
    });
    info.classList.replace('btn-outline-secondary', 'btn-outline-primary');
    info.classList.add('px-2', 'py-1');
    info.setAttribute('aria-label', `Results for ${player.name}`);
    info.setAttribute('aria-haspopup', 'dialog');
    summary.append(info);
    return summary;
  }

  function renderMerit() {
    if (!meritList) return;
    const existing = rosterIds();
    const next = meritCandidates.filter(({ id }) => !existing.has(id)).slice(0, 10);
    element('[data-merit-message]').hidden = next.length > 0;
    meritList.replaceChildren(...next.map((candidate) => {
      const row = document.createElement('li');
      row.className = 'list-group-item d-flex flex-wrap gap-2 align-items-baseline justify-content-between px-2 py-1';
      const actions = document.createElement('div');
      actions.className = 'd-flex flex-wrap gap-1';
      for (const key of Object.keys(limits)) {
        const action = key === 'selected' ? 'Add to nominations' : 'Add reserve';
        const control = button(action, () => transferPlayer(candidate, key), draft[key].length >= limits[key]);
        control.dataset.transferTarget = key;
        control.dataset.playerId = String(candidate.id);
        control.setAttribute('aria-label', `${action} — ${candidate.name}`);
        actions.append(control);
      }
      row.append(playerSummary(candidate, candidate), actions);
      return row;
    }));
  }

  function loadPreview() {
    const url = division.selectedOptions[0]?.dataset.candidateUrl;
    if (!url) return;
    if (previewRequest) return previewRequest;
    const pending = request(url);
    previewRequest = pending;
    const message = element('[data-merit-message]');
    message.textContent = 'Loading merit list…';
    pending.then((preview) => {
      if (previewRequest !== pending) return;
      meritCandidates = preview.candidates;
      message.textContent = 'No more eligible players in the merit list.';
      render();
    }, () => {
      if (previewRequest !== pending) return;
      previewRequest = null;
      message.textContent = 'Merit list unavailable. Open Review candidates to try again.';
    });
    return pending;
  }

  function candidatePlaces() {
    const existing = rosterIds();
    const reviewed = new Set(candidates.map(({ id }) => id));
    const retained = Object.fromEntries(Object.keys(limits).map((key) => [
      key, draft[key].filter(({ id }) => !reviewed.has(id) || !skippedCandidates.has(id)),
    ]));
    const removed = draft.selected.length + draft.reserves.length - retained.selected.length - retained.reserves.length;
    const selected = limits.selected - retained.selected.length;
    const reserves = limits.reserves - retained.reserves.length;
    const checked = candidates.filter(({ id }) => !existing.has(id) && !skippedCandidates.has(id));
    return {
      retained,
      removed,
      selected: checked.slice(0, selected),
      reserves: checked.slice(selected, selected + reserves),
      leftOut: Math.max(0, checked.length - selected - reserves),
    };
  }

  function updateCandidateCount() {
    const { retained, removed, selected, reserves, leftOut } = candidatePlaces();
    const places = new Map();
    const setPlaces = (players, label, offset = 0, suffix = '') => {
      players.forEach((player, index) => places.set(player.id, `${label} ${offset + index + 1}${suffix}`));
    };
    setPlaces(retained.selected, 'Selected', 0, ' · On draft');
    setPlaces(retained.reserves, 'Reserve', 0, ' · On draft');
    draft.declined.forEach(({ id }) => places.set(id, 'Declined'));
    draft.no_response.forEach(({ id }) => places.set(id, 'No response'));
    setPlaces(selected, 'Selected', retained.selected.length);
    setPlaces(reserves, 'Reserve', retained.reserves.length);
    const existing = rosterIds();
    candidates.forEach((candidate, index) => {
      const place = candidateList.children[index].querySelector('[data-candidate-placement]');
      place.textContent = places.get(candidate.id)
        ?? (skippedCandidates.has(candidate.id)
          ? (existing.has(candidate.id) ? 'Remove from draft' : 'Not checked')
          : 'Beyond available places');
    });
    const remaining = leftOut ? ` · ${leftOut} beyond available places` : '';
    element('[data-candidate-count]').textContent = candidates.length
      ? `${selected.length} selected · ${reserves.length} reserves to add${removed ? ` · ${removed} to remove` : ''}${remaining}`
      : 'No eligible candidates found for this division.';
    addCandidates.disabled = busy || stale || selected.length + reserves.length + removed === 0;
  }

  function candidateMatchResults(candidate) {
    const matches = candidate.matches ?? [];
    const disclosure = document.createElement('details');
    disclosure.className = 'mt-2 small';
    const summary = document.createElement('summary');
    summary.className = 'text-primary';
    summary.textContent = `Match results (${matches.length})`;
    summary.setAttribute('aria-label', `Match results for ${candidate.name} (${matches.length})`);
    disclosure.append(summary);
    if (matches.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'text-muted mb-0 mt-1';
      empty.textContent = 'No counted match details available.';
      disclosure.append(empty);
      return disclosure;
    }
    const list = document.createElement('ul');
    list.className = 'mb-0 mt-1 ps-3';
    matches.forEach((match) => {
      const item = document.createElement('li');
      item.classList.toggle('text-success', match.outcome === 'Won');
      item.classList.toggle('text-danger', match.outcome === 'Lost');
      const score = match.score ? `Home–away score ${match.score}` : 'Score unavailable';
      item.textContent = [match.opponent, match.outcome, match.format, score].filter(Boolean).join(' · ');
      list.append(item);
    });
    disclosure.append(list);
    return disclosure;
  }

  function renderCandidates() {
    if (!reviewCandidates) return;
    reviewCandidates.disabled = busy || stale || !candidateSetup.hidden;
    openSetup.disabled = busy || stale || !candidateSetup.hidden;
    candidateSetup.querySelectorAll('[data-setup-fieldset], button').forEach((control) => { control.disabled = busy || stale; });
    candidateReview.hidden = candidates === null;
    if (candidates === null) return;

    candidateList.replaceChildren();
    candidates.forEach((candidate) => {
      const excluded = [...draft.declined, ...draft.no_response].some(({ id }) => id === candidate.id);
      const wonAll = candidate.wins > 0 && candidate.losses === 0;
      const row = document.createElement('li');
      row.className = 'list-group-item';
      row.classList.toggle('list-group-item-danger', candidate.lost_all);
      row.classList.toggle('list-group-item-warning', candidate.only_beat_winless === true);
      row.classList.toggle('list-group-item-success', wonAll && !candidate.only_beat_winless);
      const label = document.createElement('label');
      label.className = 'd-inline-flex gap-2 align-items-start text-break';
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.className = 'form-check-input';
      checkbox.checked = !excluded && !skippedCandidates.has(candidate.id);
      checkbox.disabled = excluded || busy || stale;
      checkbox.addEventListener('change', () => {
        if (checkbox.checked) skippedCandidates.delete(candidate.id);
        else skippedCandidates.add(candidate.id);
        updateCandidateCount();
      });
      const details = document.createElement('span');
      const name = document.createElement('strong');
      name.textContent = candidate.name;
      const source = document.createElement('span');
      source.className = `badge ms-2 ${candidate.source === 'Inter-Districts' ? 'bg-label-primary' : 'bg-label-warning'}`;
      source.textContent = candidate.source;
      const place = document.createElement('span');
      place.className = 'badge bg-label-secondary ms-2';
      place.dataset.candidatePlacement = '';
      const evidence = document.createElement('small');
      evidence.className = 'd-block text-muted';
      const record = candidate.wins === null
        ? 'No counted published singles results'
        : `${candidate.wins}–${candidate.losses} singles${candidate.starting_credit ? ' · +1 roster credit' : ''}`;
      const outcome = candidate.lost_all ? 'Lost all counted singles' : (wonAll ? 'Won all counted singles' : '');
      const bandReview = candidate.review_adjacent_band ? 'Review against the band above' : '';
      const band = candidate.band && candidate.rank ? `Band ${candidate.band}, No. ${candidate.rank}` : '';
      const position = candidate.source_position ? `Finalized ranking #${candidate.source_position}` : '';
      evidence.textContent = [
        candidate.list_status, candidate.team, position, band, record, outcome,
        candidate.only_beat_winless ? 'Only beat opponents who lost all counted singles' : '', bandReview,
      ].filter(Boolean).join(' · ');
      details.append(name, source, place, evidence);
      label.append(checkbox, details);
      row.append(label, candidateMatchResults(candidate));
      candidateList.append(row);
    });
    updateCandidateCount();
  }

  function renderRegions(selector, regions, selected) {
    const fields = element(selector);
    fields.replaceChildren();
    regions.forEach((region) => {
      const label = document.createElement('label');
      label.className = 'd-flex gap-2 mb-2 align-items-start';
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.className = 'form-check-input';
      checkbox.value = region.id;
      checkbox.checked = selected.includes(region.id);
      const name = document.createElement('span');
      name.textContent = region.name;
      label.append(checkbox, name);
      fields.append(label);
    });
  }

  function closeSetup() {
    if (!candidateSetup) return;
    candidateSetup.hidden = true;
    openSetup.setAttribute('aria-expanded', 'false');
  }

  openSetup?.addEventListener('click', async () => {
    busy = true;
    searchVersion++;
    closeCandidateReview();
    closeSwap();
    render();
    setStatus('Loading Inter-Districts setup…');
    try {
      const settings = await request(division.selectedOptions[0].dataset.setupUrl);
      renderRegions('[data-candidate-regions]', settings.regions, settings.region_ids);
      renderRegions('[data-excluded-regions]', settings.regions, settings.excluded_result_region_ids);
      candidateSetup.hidden = false;
      openSetup.setAttribute('aria-expanded', 'true');
      setStatus('');
    } catch (error) {
      setStatus(error.message, true);
    } finally {
      busy = false;
      render();
    }
    if (!candidateSetup.hidden) candidateSetup.querySelector('input')?.focus();
  });

  candidateSetup?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const checked = (selector) => [...element(selector).querySelectorAll('input:checked')].map(({ value }) => Number(value));
    busy = true;
    render();
    setStatus('Saving setup…');
    try {
      await request(division.selectedOptions[0].dataset.setupUrl, {
        method: 'PUT',
        body: JSON.stringify({
          region_ids: checked('[data-candidate-regions]'),
          excluded_result_region_ids: checked('[data-excluded-regions]'),
        }),
      });
      closeSetup();
      previewRequest = null;
      meritCandidates = [];
      loadPreview();
      setStatus('Setup saved for this division. Review candidates to see the updated list.');
    } catch (error) {
      setStatus(error.message, true);
    } finally {
      busy = false;
      render();
    }
    if (candidateSetup.hidden) reviewCandidates.focus();
  });

  element('[data-close-setup]')?.addEventListener('click', () => {
    closeSetup();
    render();
    openSetup.focus();
  });

  function closeCandidateReview() {
    candidates = null;
    skippedCandidates.clear();
    if (candidateReview) {
      candidateReview.hidden = true;
      candidateList.replaceChildren();
    }
  }

  reviewCandidates?.addEventListener('click', async () => {
    busy = true;
    searchVersion++;
    closeCandidateReview();
    closeSwap();
    render();
    setStatus('Loading candidates…');
    try {
      const preview = await loadPreview();
      candidates = preview.candidates;
      const existing = rosterIds();
      const defaultPlaces = draft.revision || dirty ? 0 : limits.selected - draft.selected.length;
      let suggested = 0;
      candidates.forEach(({ id, opt_in }) => {
        if (!existing.has(id) && (opt_in || suggested++ >= defaultPlaces)) skippedCandidates.add(id);
      });
      const summary = element('[data-candidate-region-summary]');
      summary.textContent = `Source division: ${preview.source_division}. Candidate regions: ${preview.candidate_regions.join(', ') || 'None'}. Results excluded: ${preview.excluded_result_regions.join(', ') || 'None'}.`;
      const notice = element('[data-candidate-notice]');
      notice.hidden = !preview.missing_regions.length;
      notice.textContent = preview.missing_regions.length
        ? `No published team for this division: ${preview.missing_regions.join(', ')}.`
        : '';
      const plattelandNotice = element('[data-platteland-notice]');
      plattelandNotice.hidden = !preview.platteland_notice;
      plattelandNotice.textContent = preview.platteland_notice ?? '';
      setStatus('Review the checked players and apply any changes to the draft.');
    } catch (error) {
      setStatus(error.message, true);
    } finally {
      busy = false;
      render();
    }
  });

  element('[data-close-candidates]')?.addEventListener('click', () => {
    closeCandidateReview();
    reviewCandidates.focus();
  });

  addCandidates?.addEventListener('click', () => {
    const { retained, selected, reserves } = candidatePlaces();
    draft.selected = [...retained.selected, ...selected];
    draft.reserves = [...retained.reserves, ...reserves];
    closeCandidateReview();
    changed();
    setStatus('Roster updated. Save draft to keep these changes.');
    save.focus();
  });

  function changed() {
    dirty = true;
    closeSwap();
    render();
    setStatus('Unsaved changes.');
  }

  async function transferPlayer(player, target, source = null) {
    if (!draft || busy || stale || (target && !['selected', 'reserves', 'declined', 'no_response'].includes(target))) return;
    if (target && draft[target].length >= (['declined', 'no_response'].includes(target) ? 256 : limits[target])) return;
    if (!source && rosterIds().has(player.id)) return;
    const proposed = { ...draft, ...Object.fromEntries(['selected', 'reserves', 'declined', 'no_response'].map((key) => [key, draft[key].slice()])) };
    if (source) {
      const index = proposed[source].findIndex(({ id }) => id === player.id);
      if (index < 0 || source === target) return;
      proposed[source].splice(index, 1);
    }
    if (target) proposed[target].push({ id: player.id, name: player.name });
    busy = true;
    searchVersion++;
    closeSwap();
    render();
    setStatus(dirty ? 'Saving transfer and current draft edits…' : 'Saving transfer…');
    try {
      const { revision, registration_statuses } = await request(division.selectedOptions[0].dataset.draftUrl, {
        method: 'PUT',
        body: JSON.stringify({ revision: proposed.revision,
          ...Object.fromEntries(['selected', 'reserves', 'declined', 'no_response'].map((key) => [key, proposed[key].map(({ id }) => id)])),
        }),
      });
      if (typeof revision !== 'string' || !/^[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}$/i.test(revision)) throw new Error('The save could not be confirmed.');
      draft = { ...proposed, revision, registration_statuses: registration_statuses || proposed.registration_statuses };
      dirty = false;
      if (['declined', 'no_response'].includes(target)) {
        skippedCandidates.add(player.id);
        await transferNominations(draft.selected.length > 0, `${player.name} marked ${target === 'declined' ? 'declined' : 'no response'}. Draft saved. `);
        return;
      }
      if (target) skippedCandidates.delete(player.id);
      else skippedCandidates.add(player.id);
      setStatus(target ? `${player.name} added to the end of ${target === 'selected' ? 'nominations' : 'reserves'}. Draft saved.`
        : `${player.name} removed from the draft. Draft saved.`);
    } catch (error) {
      // A network/server error may follow a committed write. Keep the pre-action view
      // and pending edits, but require an authoritative reload before another mutation.
      stale = error.status !== 422;
      reload.classList.toggle('d-none', !stale);
      const outcome = error.status === 409 ? 'The saved draft changed. Reload it before continuing.'
        : stale ? 'The save outcome is unconfirmed. Reload the saved draft before continuing.' : 'Transfer rejected. Your draft is unchanged.';
      setStatus(`${error.message} ${outcome}`, true);
    } finally {
      busy = false;
      render();
    }
  }

  function moveWithin(key, index, offset) {
    const list = draft[key];
    [list[index], list[index + offset]] = [list[index + offset], list[index]];
    changed();
    const row = element(`[data-list="${key}"]`).children[index + offset];
    const controls = [...row.querySelectorAll('[data-roster-actions] button')];
    const direction = controls[offset < 0 ? 0 : 1];
    (direction.disabled ? controls.find((control) => !control.disabled) : direction)?.focus();
  }

  async function saveDroppedOrder(key) {
    if (!draft || busy || stale) { render(); return; }
    const ids = orderSortables.get(key).toArray().map(Number);
    const players = draft[key];
    if (ids.length === players.length && ids.every((id, index) => id === players[index]?.id)) return;
    if (ids.length !== players.length || new Set(ids).size !== players.length || ids.some(id => !players.some(player => player.id === id))) {
      render();
      return;
    }
    const proposed = { ...draft, [key]: ids.map(id => players.find(player => player.id === id)) };
    const previous = draft;
    draft = proposed;
    busy = true;
    searchVersion++;
    closeSwap();
    render();
    setStatus('Saving nomination order…');
    try {
      const { revision, registration_statuses } = await request(division.selectedOptions[0].dataset.draftUrl, {
        method: 'PUT',
        body: JSON.stringify({ revision: proposed.revision,
          ...Object.fromEntries(['selected', 'reserves', 'declined', 'no_response'].map(name => [name, proposed[name].map(({ id }) => id)])),
        }),
      });
      if (typeof revision !== 'string' || !/^[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}$/i.test(revision)) throw new Error('The save could not be confirmed.');
      draft = { ...proposed, revision, registration_statuses: registration_statuses || proposed.registration_statuses };
      dirty = false;
      setStatus('Nomination order saved.');
    } catch (error) {
      draft = previous;
      stale = error.status !== 422;
      reload.classList.toggle('d-none', !stale);
      const outcome = error.status === 409 ? 'The saved draft changed. Reload it before continuing.'
        : stale ? 'The save outcome is unconfirmed. Reload the saved draft before continuing.' : 'Order rejected. Your previous draft is unchanged.';
      setStatus(`${error.message} ${outcome}`, true);
    } finally {
      busy = false;
      render();
    }
  }

  function showSwap(key, index, opposite) {
    swap = { key, index, opposite };
    element('[data-swap-label]').textContent = `Swap ${draft[key][index].name} with`;
    swapTarget.replaceChildren(new Option('Choose a player', '', true, true));
    draft[opposite].forEach((player, position) => {
      swapTarget.add(new Option(`${position + 1}. ${player.name}`, String(position)));
    });
    swapForm.hidden = false;
    swapTarget.focus();
  }

  function closeSwap() {
    swap = null;
    swapForm.hidden = true;
  }

  swapForm.addEventListener('submit', (event) => {
    event.preventDefault();
    if (!swap || busy || stale) return;
    const { key, index, opposite } = swap;
    const target = Number(swapTarget.value);
    [draft[key][index], draft[opposite][target]] = [draft[opposite][target], draft[key][index]];
    changed();
  });
  element('[data-cancel-swap]').addEventListener('click', closeSwap);

  async function load() {
    activeDivision = division.value;
    draft = null;
    previewRequest = null;
    meritCandidates = [];
    dirty = false;
    stale = false;
    found = [];
    search.reset();
    searchVersion++;
    closeSwap();
    closeCandidateReview();
    closeSetup();
    reload.classList.add('d-none');
    setStatus('');
    if (!activeDivision) {
      render();
      return;
    }
    busy = true;
    render();
    setStatus('Loading draft…');
    try {
      limits.selected = Number(division.selectedOptions[0].dataset.selectedLimit || root.dataset.selectedLimit);
      draft = await request(division.selectedOptions[0].dataset.draftUrl);
      draft.declined ??= [];
      draft.no_response ??= [];
      loadPreview();
      setStatus(draft.revision ? 'Saved draft loaded.' : 'New draft.');
    } catch (error) {
      reload.classList.remove('d-none');
      setStatus(error.message, true);
    } finally {
      busy = false;
      render();
    }
  }

  divisionChoices.forEach((choice) => choice.addEventListener('click', () => {
    if (busy) return;
    if (choice.dataset.divisionChoice === activeDivision) return;
    if (dirty && !window.confirm('Discard unsaved changes in this division?')) {
      return;
    }
    division.value = choice.dataset.divisionChoice;
    load();
  }));
  reload.addEventListener('click', () => {
    if (busy) return;
    if (!dirty || window.confirm('Discard unsaved changes and load the saved draft?')) load();
  });

  search.addEventListener('submit', async (event) => {
    event.preventDefault();
    const version = ++searchVersion;
    const url = new URL(division.selectedOptions[0].dataset.searchUrl, document.baseURI);
    url.searchParams.set('q', element('[data-search-input]').value.trim());
    found = [];
    renderSearch();
    setStatus('Searching…');
    try {
      const players = await request(url);
      if (version !== searchVersion) return;
      found = players;
      renderSearch();
      setStatus(players.length ? `${players.length} result(s). Refine the name if needed.` : 'No matching players.');
    } catch (error) {
      if (version === searchVersion) setStatus(error.message, true);
    }
  });

  save.addEventListener('click', async () => {
    if (!draft || !dirty || busy || stale) return;
    busy = true;
    searchVersion++;
    closeSwap();
    render();
    setStatus('Saving draft…');
    try {
      const { revision, registration_statuses } = await request(division.selectedOptions[0].dataset.draftUrl, {
        method: 'PUT',
        body: JSON.stringify({
          revision: draft.revision,
          selected: draft.selected.map((player) => player.id),
          reserves: draft.reserves.map((player) => player.id),
          declined: draft.declined.map((player) => player.id),
          no_response: draft.no_response.map((player) => player.id),
        }),
      });
      draft.revision = revision;
      draft.registration_statuses = registration_statuses || draft.registration_statuses;
      dirty = false;
      setStatus('Draft saved.');
    } catch (error) {
      stale = error.status === 409;
      reload.classList.toggle('d-none', !stale);
      setStatus(error.message, true);
    } finally {
      busy = false;
      render();
    }
  });

  function reviewPublication() {
    const current = draft.publication.players;
    const selected = new Set(draft.selected.map(({ id }) => id));
    const nominated = new Set(current.map(({ id }) => id));
    const changes = element('[data-publication-changes]');
    const intro = document.createElement('p');
    const name = division.selectedOptions[0].textContent.trim();
    intro.textContent = `Publish ${draft.selected.length} selected players for ${name}. Reserves, declined and no-response players stay private.`;
    changes.replaceChildren(intro);
    for (const [label, players] of [
      ['Add to public list', draft.selected.filter(({ id }) => !nominated.has(id))],
      ['Remove from public list', current.filter(({ id }) => !selected.has(id))],
    ]) {
      if (!players.length) continue;
      const heading = document.createElement('h6');
      heading.textContent = label;
      const list = document.createElement('ul');
      for (const player of players) {
        const row = document.createElement('li');
        row.textContent = player.name;
        list.append(row);
      }
      changes.append(heading, list);
    }
    publicationReview.returnValue = '';
    publicationReview.showModal();
  }

  async function transferNominations(makePublic, prefix = '') {
    const option = division.selectedOptions[0];
    const name = option.textContent.trim();
    if (!makePublic && !prefix && !window.confirm(`Hide nominations for ${name} from the public event page?`)) return;

    busy = true;
    searchVersion++;
    closeSwap();
    closeCandidateReview();
    render();
    setStatus(makePublic ? 'Publishing nominations…' : 'Unpublishing nominations…');
    try {
      draft.publication = await request(option.dataset.nominationsUrl, {
        method: 'POST',
        body: JSON.stringify({
          revision: draft.revision,
          fingerprint: draft.publication.fingerprint,
          publish: makePublic,
        }),
      });
      setStatus(prefix + (makePublic
        ? `${draft.publication.players.length} selected players published for ${name}.`
        : `Nominations for ${name} are now private.`));
    } catch (error) {
      stale = error.status === 409;
      reload.classList.toggle('d-none', !stale);
      setStatus(prefix + (prefix ? 'Publication was not confirmed. ' : '') + error.message, true);
    } finally {
      busy = false;
      render();
    }
  }
  publish.addEventListener('click', reviewPublication);
  publicationReview.addEventListener('close', () => {
    if (publicationReview.returnValue === 'publish') transferNominations(true);
  });
  unpublish.addEventListener('click', () => transferNominations(false));
  element('[data-email-nominees]').addEventListener('click', () => {
    const recipients = document.getElementById('emailRecipientSelect');
    if (!recipients) return;
    recipients.value = 'All players in nominations';
    recipients.dispatchEvent(new Event('change', { bubbles: true }));
  });

  window.addEventListener('beforeunload', (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = true;
  });
  if (division.value) load();
})();
