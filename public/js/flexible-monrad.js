/* Native browser module: served directly, no bundler or third-party drag dependency. */
(() => {
  'use strict';
  const config = JSON.parse(document.getElementById('fm-config').textContent);
  const $ = id => document.getElementById(id);
  const clone = value => JSON.parse(JSON.stringify(value));
  const bracketLayout = window.TennisBracketLayout;
  const bracketDimensions = bracketLayout.dimensions;
  let state = config.state,
    draft = clone(state.draft),
    history = [],
    selected = null,
    selectedPlayer = null,
    draggedPlayer = null;
  let dirty = false,
    busy = false,
    scoreKey = null,
    demoGraph = null;
  const seedDisplayKey = `ct-draw-seeds:${config.drawId || config.draw_id || config.refreshUrl || 'demo'}`;
  function seedDisplayLimit(value) {
    return value === 'all' ? 'all' : /^\d+$/.test(String(value)) && Number(value) <= 64 ? Number(value) : 'all';
  }
  let viewerSeedLimit = 'all';
  try { if (config.canChooseSeedDisplay) viewerSeedLimit = seedDisplayLimit(localStorage.getItem(seedDisplayKey) ?? 'all'); } catch (_) { /* Storage may be unavailable. */ }
  const publicSeedsVisible = () => Boolean(state.draft.show_seeds_publicly);
  const seedSuffix = id => {
    const seed = draft.seeds?.[Number(id)];
    return Number.isInteger(Number(seed)) && Number(seed) > 0 && (viewerSeedLimit === 'all' || Number(seed) <= viewerSeedLimit) ? ` [${Number(seed)}]` : '';
  };
  function matchWithdrawalMarker(match, id) {
    if (!match || match.displayOnly || match.previous_result) return null;
    if (match.walkover && match.players?.includes(Number(id)) && Number(match.winner) !== Number(id)) return 'W/O';
    if (Number(match.retired_registration_id) === Number(id)) return 'RET';
    if (match.automatic === 'walkover' && match.withdrawn_players?.includes(Number(id))) return 'W/O';
    if (match.sets?.length && match.winner) return null;
    if (match.pending_withdrawal_players?.includes(Number(id))) return playerRecord(id)?.late_withdrawal ? 'LW' : 'W';
    return null;
  }
  const name = (id, match = null) => {
    const player = state.players.find(p => Number(p.id) === Number(id));
    const marker = match ? matchWithdrawalMarker(match, id) : null;
    const suffix = match ? (marker ? ` (${marker})` : '') : (player?.withdrawn ? ` (${player.late_withdrawal ? 'LW — Late withdrawal' : 'W — Withdrawn'})` : '');
    return player ? player.name + seedSuffix(id) + suffix : (id ? 'Player unavailable' : 'Awaiting result');
  };
  const playerRecord = id => state.players.find(p => Number(p.id) === Number(id));
  function playerNameNode(id, extraClass = '', match = null) {
    const player = playerRecord(id);
    const profiles = Array.isArray(player?.profiles) ? player.profiles : [];
    const wrapper = bracketLayout.createIdentity({id, name:player?.name ?? name(id),
      publicRegistration:config.readOnly, ratingDrawId:config.drawId || config.draw_id,
      profiles:config.readOnly ? profiles : [], seed:seedSuffix(id) ? draft.seeds[Number(id)] : null}, extraClass);
    if (!config.readOnly && assignedPath(id)) {
      const source = placementSource(id);
      const detail = source === 'ctr' ? 'Placed by descending comparable CTR; equal scores use nomination order.'
        : source === 'ctr_unavailable' ? 'CTR was unavailable: placed using nomination / registration fallback.'
          : source === 'manual' ? 'Starting position or seed was changed manually.' : 'Recorded placement method for this player.';
      wrapper.dataset.placementSource = source;
      wrapper.title += ' · ' + placementSourceLabel(source) + ' · ' + detail;
      wrapper.setAttribute('aria-label', wrapper.title);
    }
    const marker = match ? matchWithdrawalMarker(match, id) : (player?.withdrawn ? (player.late_withdrawal ? 'LW' : 'W') : null);
    if (marker) {
      const badge = el('span', 'fm-withdrawal-label', marker);
      badge.title = marker === 'W/O' ? 'Walkover conceded in this match' : marker === 'RET' ? 'Retired from this match' : (player?.late_withdrawal ? 'Late withdrawal (LW)' : 'Withdrawn (W)');
      badge.setAttribute('aria-label', badge.title);
      wrapper.append(badge);
    }
    return wrapper;
  }
  const roundName = depth => ['Final', 'Semifinals', 'Quarterfinals'][depth] || `Round of ${2 ** (depth + 1)}`;
  const editable = () => config.canEdit && !state.generated && !state.published && !state.locked && !busy;
  const customStarts = !['playoffs', 'monrad', 'feed_in_monrad'].includes(config.workflow);
  const allowedStart = path => customStarts || path.length === Math.log2(draft.size);
  const message = (text, error = false) => {
    $('fm-message').textContent = text;
    $('fm-message').className = error ? 'error' : '';
    if ($('fm-slot-dialog').open) $('fm-slot-error').textContent = error ? text : '';
  };
  const el = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const assignedPath = id =>
    Object.keys(draft.slots).find(
      path => draft.slots[path].type === 'player' && Number(draft.slots[path].id) === Number(id)
    );
  const descendants = path => Object.keys(draft.slots).filter(p => p.startsWith(path) && p !== path);
  const suppressed = path => {
    for (let i = 1; i <= path.length; i++) if (draft.slots[path.slice(0, i)]) return true;
    return false;
  };
  function mutate(fn) {
    if (!editable()) return;
    const before = clone(draft);
    try {
      fn();
      normalizePlacementSources();
    } catch (error) {
      draft = before;
      message(error.message, true);
      return false;
    }
    history.push(before);
    if (history.length > 60) history.shift();
    dirty = true;
    message('Unsaved changes.');
    render();
    return true;
  }
  function place(id, path, swap = false) {
    if (!path || !allowedStart(path)) return;
    if (state.players.find(p => Number(p.id) === Number(id))?.eligible === false) {
      message('This player is no longer eligible. Remove their starting assignment.', true);
      return;
    }
    if (!id || !path) {
      message('Choose a player from the list first.', true);
      return;
    }
    const success = mutate(() => {
      const source = assignedPath(id),
        target = draft.slots[path];
      if (source === path) return;
      if (descendants(path).some(p => draft.slots[p].type === 'player' && p !== source))
        throw Error(
          'This qualifying path already contains players. Move them individually before placing a direct entrant here.'
        );
      if (source && (path.startsWith(source) || source.startsWith(path)))
        throw Error('Remove this player first, then place them in the earlier or later round.');
      if (target?.type === 'player' && !swap)
        throw Error('This slot is occupied. Click the box and choose Swap players.');
      if (swap && (!source || target?.type !== 'player'))
        throw Error('To swap, select a player already assigned elsewhere and an occupied destination.');
      if (source) {
        if (swap) draft.slots[source] = target;
        else delete draft.slots[source];
      }
      descendants(path).forEach(p => delete draft.slots[p]);
      draft.slots[path] = { type: 'player', id: Number(id) };
      selectedPlayer = null;
    });
    if (success) {
      $('fm-slot-dialog').close();
      selectedPlayer = null;
    }
  }
  function automaticPlacement(order) {
    const players = orderedPlacementPlayers(order);
    if (!players.length) throw Error('No eligible players are available for automatic placement.');
    if (players.length > draft.size) throw Error('Choose a starting bracket that fits all eligible players.');
    // Deterministic bracket seeding: 1 and 2 in opposite halves, 1–4 in separate quarters.
    let seeds = [1, 2];
    while (seeds.length < draft.size) seeds = seeds.flatMap(seed => [seed, seeds.length * 2 + 1 - seed]);
    const depth = Math.log2(draft.size);
    const slots = {};
    seeds.forEach((seed, index) => {
      const path = index.toString(2).padStart(depth, '0').replaceAll('0', 'a').replaceAll('1', 'b');
      slots[path] = players[seed - 1] ? {type: 'player', id: Number(players[seed - 1].id)} : {type: 'bye'};
    });
    draft.slots = slots;
    draft.seeds = Object.fromEntries(players.map((player, index) => [Number(player.id), index + 1]));
    const nominationOrder = orderedPlacementPlayers('nomination');
    draft.placement_sources = Object.fromEntries(players.map((player, index) => [Number(player.id), {
      basis: order === 'nomination' || (order === 'mixed' && index < 16)
        ? (player.nomination !== null ? 'nomination' : 'registration')
        : (player.score !== null ? 'ctr' : 'ctr_unavailable'),
      path: Object.keys(slots).find(path => slots[path].id === Number(player.id)), seed: index + 1,
    }]));
    draft.seed_layout = true;
    const ctrPlayers = players.filter(player => draft.placement_sources[player.id].basis === 'ctr');
    const changed = ctrPlayers.filter(player => nominationOrder.findIndex(other => Number(other.id) === Number(player.id)) !== players.indexOf(player)).length;
    return {ctrCount: ctrPlayers.length, changed};
  }
  function placementSource(id) {
    const source = draft.placement_sources?.[id];
    if (!source) return 'unknown';
    return source.path === assignedPath(id) && (source.seed ?? null) === (draft.seeds?.[id] ?? null) ? source.basis : 'manual';
  }
  function placementSourceLabel(source) {
    return {nomination: 'Nomination', ctr: 'CTR', ctr_unavailable: 'CTR unavailable · fallback', registration: 'Registration order', manual: 'Manual edit', unknown: 'Source not recorded'}[source] || 'Source not recorded';
  }
  function normalizePlacementSources() {
    if (!draft.placement_sources) return;
    Object.keys(draft.placement_sources).forEach(id => {
      const path = assignedPath(id);
      if (!path) delete draft.placement_sources[id];
      else if (placementSource(id) === 'manual') draft.placement_sources[id] = {basis: 'manual', path, seed: draft.seeds?.[id] ?? null};
    });
  }
  function ctrAvailabilityText() {
    const placement = config.placement;
    if (!placement?.canUseCtr) return '';
    const pool = {red: 'Red CTR', orange: 'Orange CTR', standard: 'CTR (Green/Yellow)'}[placement.pool] || 'CTR';
    const players = orderedPlacementPlayers('nomination');
    const available = players.filter(player => player.score !== null).length;
    const reasons = {pool_unknown: 'The draw ball level needs review.', snapshot_unavailable: 'The saved rating calculation is unavailable or no longer valid.',
      different_components: 'The players do not share one comparable rating scale.'};
    const snapshotReasons = {missing_snapshot: 'No saved rating calculation is available yet.', policy_changed: 'The saved rating calculation uses an earlier model or policy and is withheld until a valid update is available.',
      unreadable_snapshot: 'The saved rating calculation could not be read or validated.', publication_changed: 'The saved ratings are withheld because their source publication or context changed.',
      read_budget: 'The rating read limit was reached; try again later.'};
    const reason = placement.ctr_status === 'snapshot_unavailable' ? (snapshotReasons[placement.snapshot_issue] || reasons.snapshot_unavailable) : reasons[placement.ctr_status];
    return `${pool}: ${available} of ${players.length} eligible players have comparable ratings.${savedCtrQualifier()} ${reason || (available < players.length ? 'Some players have no comparable rating in this pool.' : 'Available ratings will order the CTR portion from highest to lowest.')} Unavailable CTR uses nomination / registration order.`;
  }
  function savedCtrQualifier() {
    const placement = config.placement;
    if (!placement?.using_saved_update) return '';
    return ` Using the latest valid saved CTR${placement.snapshot_as_of ? ` as of ${placement.snapshot_as_of}` : ''}; update pending.`;
  }
  function renderPlacementSources() {
    if ($('fm-ctr-status')) {
      $('fm-ctr-status').textContent = ctrAvailabilityText();
      $('fm-ctr-status').hidden = config.readOnly || !config.placement?.canUseCtr;
    }
    if (!$('fm-placement-summary')) return;
    const counts = {};
    state.players.filter(player => assignedPath(player.id)).forEach(player => { const source = placementSource(player.id); counts[source] = (counts[source] || 0) + 1; });
    $('fm-placement-summary').textContent = Object.entries(counts).map(([basis, count]) => `${count} ${placementSourceLabel(basis)}`).join(' · ');
    $('fm-placement-summary').hidden = config.readOnly || !Object.keys(counts).length;
  }
  function orderedPlacementPlayers(order) {
    const source = config.placement?.players || [];
    if (order !== 'nomination' && !config.placement?.canUseCtr) throw Error('CTR placement is available to Super Users only.');
    const players = state.players.filter(player => player.eligible !== false && !player.withdrawn).map(player =>
      source.find(p => Number(p.id) === Number(player.id)) || {id: player.id, nomination: null, score: null});
    const nomination = (a, b) => (a.nomination ?? Infinity) - (b.nomination ?? Infinity) || Number(a.id) - Number(b.id);
    const ctr = (a, b) => (b.score ?? -Infinity) - (a.score ?? -Infinity) || nomination(a, b);
    players.sort(nomination);
    if (order === 'ctr') players.sort(ctr);
    else if (order === 'mixed') {
      const nominated = players.filter(p => p.nomination !== null);
      if (nominated.length < Math.min(16, players.length)) throw Error('The mixed option needs a nomination position for the first 16 players (or the full field if smaller).');
      const first = nominated.slice(0, 16);
      const firstIds = new Set(first.map(p => Number(p.id)));
      players.splice(0, players.length, ...first, ...players.filter(p => !firstIds.has(Number(p.id))).sort(ctr));
    }
    return players;
  }
  function placementRankingRows(view) {
    const ctr = view === 'ctr';
    const players = orderedPlacementPlayers(ctr ? 'ctr' : 'nomination');
    return (view === 'top16' ? players.slice(0, 16) : players).map((player, index) => ({
      ...player,
      name: state.players.find(current => Number(current.id) === Number(player.id))?.name || 'Player unavailable',
      position: (ctr ? player.score !== null : player.nomination !== null) ? index + 1 : null,
    }));
  }
  function renderPlacementRankings() {
    const view = $('fm-rankings-view').value;
    const ctr = view === 'ctr';
    const rows = placementRankingRows(view);
    const pool = {red: 'Red CTR', orange: 'Orange CTR', standard: 'CTR (Green/Yellow)'}[config.placement?.pool] || 'CTR — ball level needs review';
    $('fm-rankings-caption').textContent = ctr ? `${pool} — full draw (${rows.length} players)` : `Nomination ${view === 'top16' ? 'top 16' : 'full draw'} (${rows.length} players)`;
    $('fm-rankings-value-heading').textContent = ctr ? pool : 'Nomination position';
    $('fm-rankings-note').textContent = ctr
      ? `Highest comparable saved CTR first.${savedCtrQualifier()} Players without comparable CTR follow nomination / registration order and have no CTR rank. All CTR ratings remain provisional.`
      : config.placement?.nomination_source === 'saved_private_roster'
        ? 'Uses the saved selected list on the nominations page, including changes not yet published. Rank includes only eligible players in this draw; nomination position is their number in that saved list. Players outside the selected list follow registration order and have no rank. Existing draw positions and seeds stay unchanged.'
        : 'Rank is the nomination order among eligible players in this draw. Nomination position is the original stored list number, where recorded. Missing nominations follow registration order and have no rank.';
    $('fm-rankings-view').classList.toggle('ct-super-admin-control', ctr);
    const body = $('fm-rankings-body');
    body.replaceChildren();
    rows.forEach(player => {
      const row = el('tr');
      row.append(el('td', '', player.position ?? '—'), el('td', 'fm-ranking-player', player.name));
      const value = el('td');
      value.textContent = ctr ? (player.score === null ? 'No comparable CTR' : `${Number(player.score).toFixed(1)} · ${player.rating_label || 'CTR'}`)
        : (player.nomination === null ? 'Unavailable' : player.nomination_position == null ? 'Not recorded' : String(player.nomination_position));
      if (ctr && player.rating_explanation) value.title = player.rating_explanation;
      row.append(value); body.append(row);
    });
    $('fm-rankings-empty').hidden = rows.length > 0;
  }
  function setPlayerSeed(id, value) {
    const seed = value === '' ? null : Number(value);
    if (seed !== null && (!Number.isInteger(seed) || seed < 1 || seed > draft.size)) {
      throw Error(`Choose a seed number from 1 to ${draft.size}, or leave it blank.`);
    }
    draft.seeds = Object.assign({}, draft.seeds);
    if (seed !== null && Object.entries(draft.seeds).some(([other, assigned]) => Number(other) !== Number(id) && Number(assigned) === seed)) {
      throw Error('That seed number belongs to another player. Clear or change their seed first.');
    }
    if (seed === null) delete draft.seeds[id];
    else draft.seeds[id] = seed;
  }
  function clearDrag() {
    draggedPlayer = null;
    $('fm-sidebar').classList.remove('drop-target');
    document.querySelectorAll('.fm-slot.drop-target').forEach(slot => slot.classList.remove('drop-target'));
  }
  function draggablePlayer(button, id, enabled) {
    button.draggable = enabled;
    button.addEventListener('dragstart', event => {
      if (!editable() || !button.draggable) {
        event.preventDefault();
        return;
      }
      draggedPlayer = Number(id);
      event.dataTransfer.setData('text/plain', String(id));
      event.dataTransfer.effectAllowed = 'move';
    });
    button.addEventListener('dragend', clearDrag);
  }
  let swapDraggedPlayer = null;
  const canSwapPlayer = (id, match) => !!(config.canSwap && !config.readOnly && state.generated && !state.locked && !busy
    && !match.displayOnly && !match.pending_withdrawal_players?.some(Boolean)
    && state.swappable_registration_ids?.some(player => Number(player) === Number(id)));
  function generatedPlayerDrag(label, id, match) {
    if (!id || !canSwapPlayer(id, match)) return;
    label.draggable = true;
    label.title += ' · Drag onto another player to swap positions';
    label.addEventListener('dragstart', event => {
      if (!canSwapPlayer(id, match)) { event.preventDefault(); return; }
      event.stopPropagation();
      swapDraggedPlayer = Number(id);
      event.dataTransfer.setData('application/x-cape-tennis-player-swap', String(id));
      event.dataTransfer.effectAllowed = 'move';
    });
    label.addEventListener('dragend', () => { swapDraggedPlayer = null; });
    label.addEventListener('dragover', event => {
      if (swapDraggedPlayer === null || swapDraggedPlayer === Number(id) || !canSwapPlayer(id, match)) return;
      event.preventDefault();
      event.stopPropagation();
      event.dataTransfer.dropEffect = 'move';
    });
    label.addEventListener('drop', event => {
      event.preventDefault();
      event.stopPropagation();
      const first = swapDraggedPlayer;
      swapDraggedPlayer = null;
      if (first === null || first === Number(id) || !canSwapPlayer(id, match)) return;
      run(async () => {
        state = await request(config.urls.swapPlayers, {first_registration_id: first, second_registration_id: Number(id), revision: state.revision});
        draft = clone(state.draft);
        history = [];
        dirty = false;
        message('Players swapped. The schedule now shows the updated players at the same times and courts.');
      });
    });
  }
  function allowReturnToList(event) {
    if (!editable() || draggedPlayer === null || !assignedPath(draggedPlayer)) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    $('fm-sidebar').classList.add('drop-target');
  }
  function returnToList(event) {
    event.preventDefault();
    event.stopPropagation();
    const path = draggedPlayer === null ? null : assignedPath(draggedPlayer);
    clearDrag();
    if (path && mutate(() => {
      delete draft.slots[path];
      selectedPlayer = null;
    })) message('Player returned to unplaced. Save draft to keep this change.');
  }
  function pickerOptions() {
    const query = $('fm-pick-search').value.toLowerCase(),
      picker = $('fm-pick');
    picker.replaceChildren();
    state.players
      .filter(p => p.eligible !== false && p.name.toLowerCase().includes(query))
      .forEach(p => {
        const path = assignedPath(p.id);
        const option = el('option', '', p.name + (path ? ` · ${roundName(path.length - 1)}` : ''));
        option.value = p.id;
        picker.append(option);
      });
    if (selectedPlayer) picker.value = selectedPlayer;
    if (window.jQuery?.fn.select2 && window.jQuery(picker).hasClass('select2-hidden-accessible'))
      window.jQuery(picker).trigger('change.select2');
  }
  function enhancePlayerPicker() {
    const jq = window.jQuery;
    if (!jq?.fn.select2) return false;
    const picker = jq($('fm-pick'));
    if (!picker.hasClass('select2-hidden-accessible')) {
      picker.removeAttr('size').select2({
        dropdownParent: jq($('fm-slot-dialog')),
        width: '100%',
        minimumResultsForSearch: 0,
        selectOnClose: false
      });
      picker.on('select2:open', () => {
        $('fm-slot-dialog').querySelector('.select2-container--open .select2-search__field')?.focus();
      });
      $('fm-pick-search-fallback').hidden = true;
      $('fm-slot-dialog').addEventListener('close', () => picker.select2('close'));
    }
    picker.next('.select2-container').find('[role="combobox"]')[0]?.focus();
    return true;
  }
  function openSlot(path) {
    if (!editable() || !allowedStart(path)) return;
    selected = path;
    $('fm-slot-error').textContent = '';
    $('fm-slot-title').textContent = roundName(path.length - 1) + ' starting position';
    $('fm-slot-description').textContent =
      draft.slots[path]?.type === 'player'
        ? `Currently: ${name(draft.slots[path].id)}`
        : 'Choose a direct entrant, or leave this position to its qualifying path.';
    $('fm-pick-search').value = '';
    pickerOptions();
    $('fm-remove').disabled = !draft.slots[path];
    $('fm-seed-controls').hidden = draft.slots[path]?.type !== 'player';
    $('fm-seed').value = draft.seeds?.[draft.slots[path]?.id] ?? '';
    $('fm-seed').max = draft.size;
    $('fm-slot-dialog').showModal();
    if (!enhancePlayerPicker()) $('fm-pick-search').focus();
  }
  function renderPlayers() {
    const list = $('fm-players'),
      query = $('fm-search').value.toLowerCase();
    list.replaceChildren();
    let assigned = 0;
    state.players.forEach(player => {
      const path = assignedPath(player.id);
      if (path) assigned++;
      if (!player.name.toLowerCase().includes(query)) return;
      const button = el(
        'button',
        `fm-player${path ? ' assigned' : ''}${selectedPlayer === player.id ? ' selected' : ''}`
      );
      button.type = 'button';
      button.append(playerNameNode(player.id), el('small', '', player.withdrawn ? 'Withdrawn — unavailable' : path ? 'Placed' : 'Unplaced'));
      button.title = path ? `${name(player.id)} · Placed in ${roundName(path.length - 1)}` : name(player.id);
      draggablePlayer(button, player.id, editable() && player.eligible !== false);
      button.addEventListener('dragover', allowReturnToList);
      button.addEventListener('drop', returnToList);
      button.disabled = !editable() || player.eligible === false;
      button.addEventListener('click', () => {
        selectedPlayer = player.id;
        message(`${player.name} selected. Click their starting position.`);
        renderPlayers();
      });
      list.append(button);
    });
    $('fm-count').textContent = `${assigned} / ${state.players.length} placed`;
  }
  function indexOfPath(path) {
    return [...path].reduce((sum, char) => sum * 2 + (char === 'b' ? 1 : 0), 0);
  }
  function draftBoard() {
    const board = $('fm-board'),
      depth = Math.log2(draft.size);
    const entries = [];
    for (let level = depth - 1; level >= 0; level--) {
      for (let i = 0; i < 2 ** level; i++) {
        const path = level ? i.toString(2).padStart(level, '0').replaceAll('0', 'a').replaceAll('1', 'b') : '';
        if (!suppressed(path)) entries.push({ key: path, column: depth - 1 - level,
          slotOrder: bracketLayout.usesSeedLayout(draft) ? bracketLayout.mainSlotOrder(path) : [0, 1], sources: ['a', 'b'].map(side => ({ match: path + side })) });
      }
    }
    const { positions: boxes, width, height: boardHeight } = bracketLayout.layout(entries);
    board.style.width = width + 'px';
    board.style.height = boardHeight + 'px';
    for (let level = depth - 1; level >= 0; level--) {
      const x = (depth - 1 - level) * bracketDimensions.column;
      const title = el('div', 'fm-round-title', roundName(level));
      title.style.left = x + 'px';
      board.append(title);
      for (let i = 0; i < 2 ** level; i++) {
        const path = level ? i.toString(2).padStart(level, '0').replaceAll('0', 'a').replaceAll('1', 'b') : '';
        if (suppressed(path)) continue;
        const card = bracketMatch(boxes.get(path), `${roundName(level)} · ${i + 1}`);
        boxes.get(path).slotOrder.forEach((slot, visualSlot) => {
          const side = slot ? 'b' : 'a';
          const key = path + side,
            source = draft.slots[key];
          const label =
            source?.type === 'player'
              ? name(source.id)
              : source?.type === 'bye'
              ? 'BYE'
              : level === depth - 1
              ? '+ Place player'
              : customStarts ? '+ Direct entrant / qualifying path' : 'Winner from previous round';
          const button = el(
            'button',
            `fm-slot ${source?.type === 'player' ? 'direct' : source?.type === 'bye' ? 'bye' : 'empty'}`,
            label
          );
          button.type = 'button';
          if (source?.type === 'player') {
            button.replaceChildren(playerNameNode(source.id, 'fm-slot-name'));
            button.classList.add('fm-sourced-slot');
            button.title = button.children[0].title;
          }
          button.style.top = (visualSlot ? boxes.get(path).bottom - boxes.get(path).top : 0) + 'px';
          if (!button.title) button.title = label;
          button.dataset.slot = key;
          button.disabled = !editable() || !allowedStart(key);
          if (source?.type === 'player') draggablePlayer(button, source.id, editable() && allowedStart(key));
          button.setAttribute('aria-label', `${roundName(level)} ${i + 1}, ${visualSlot === 0 ? 'top' : 'bottom'}: ${label}`);
          button.addEventListener('click', () => {
            if (selectedPlayer && source?.type !== 'player') place(selectedPlayer, key);
            else openSlot(key);
          });
          button.addEventListener('dragover', event => {
            if (editable() && allowedStart(key) && draggedPlayer !== null) {
              event.preventDefault();
              event.dataTransfer.dropEffect = 'move';
              button.classList.add('drop-target');
            }
          });
          button.addEventListener('dragleave', () => button.classList.remove('drop-target'));
          button.addEventListener('drop', event => {
            event.preventDefault();
            button.classList.remove('drop-target');
            const id = draggedPlayer;
            clearDrag();
            if (id !== null && state.players.some(p => Number(p.id) === id)) {
              const swap = Boolean(assignedPath(id) && draft.slots[key]?.type === 'player');
              place(id, key, swap);
            }
          });
          card.append(button);
        });
        board.append(card);
      }
    }
    const lines = [];
    boxes.forEach((box, path) => {
      if (!path) return;
      const target = boxes.get(path.slice(0, -1));
      if (!target) return;
      const slot = path.endsWith('a') ? 0 : 1;
      lines.push([box.x + bracketDimensions.width, box.middle, target.x, target.slotOrder.indexOf(slot) ? target.bottom : target.top]);
    });
    connectors(board, boxes.values(), lines, width, boardHeight);
  }
  function bracketMatch(position, label) {
    return bracketLayout.createMatch(position, label, document);
  }
  function connectors(board, positions, lines, width, height) {
    const svg = bracketLayout.createLinks(positions, lines, width, height, document);
    board.prepend(svg);
    window.TennisBracket.refresh();
  }
  function sourceLabel(source) {
    if (source.current_position) return `Updated position ${source.current_position}`;
    if (source.base_position) return `Before challenges: ${source.base_position}`;
    if (source.type === 'player') return 'Direct entry';
    if (source.type === 'bye') return 'Bye';
    return `${source.type === 'winner' ? 'Winner' : 'Loser'} of Match ${state.matches[source.original_match || source.match]?.number ?? '?'}`;
  }
  function scheduleParts(schedule) {
    if (!schedule?.time) return { date: '', time: '' };
    const parsed = new Date(String(schedule.time).replace(' ', 'T'));
    if (Number.isNaN(parsed.getTime())) return { date: String(schedule.time), time: '' };
    return {
      date: new Intl.DateTimeFormat('en-ZA', {
        weekday: 'short', day: '2-digit', month: 'short', year: 'numeric'
      }).format(parsed).replace(',', ''),
      time: new Intl.DateTimeFormat('en-ZA', {
        hour: '2-digit', minute: '2-digit', hour12: false
      }).format(parsed),
    };
  }
  function scheduleLabel(schedule, includeVenue = false) {
    const parts = scheduleParts(schedule);
    if (!parts.date) return '';
    const preview = schedule.preview === true ? ' (Preview)' : '';
    const court = String(schedule.court || '').trim();
    return [(parts.time ? `${parts.date} ${parts.time}` : parts.date) + preview, includeVenue ? schedule.venue : null, !config.readOnly && court ? (/^court\b/i.test(court) ? court : `Court ${court}`) : null]
      .filter(Boolean).join(' · ');
  }
  function matchParticipantLabel(match, slot) {
    if (match.players?.[slot]) return name(match.players[slot], match);
    if (match.withdrawn_players?.[slot]) return name(match.withdrawn_players[slot], match);
    if (match.byes?.[slot]) return 'Bye';
    if (config.workflow === 'feed_in_monrad' && match.challenge_positions && !match.vacant?.[slot]) return 'Awaiting player';
    return match.vacant?.[slot] ? 'Bye (inactive)' : sourceLabel(match.sources[slot]);
  }
  function challengeStageHeading(round) {
    return ({ 1: 'Step 1 · Starting pairs', 2: 'Step 2 · Updated 3 vs 4', 3: 'Step 3 · 2 vs new 3' })[round] || 'Challenge matches';
  }
  function challengePendingNote(match) {
    if (config.workflow === 'feed_in_monrad' && !match.rolling_challenge) return 'Waiting for this pair’s placement results';
    if (match.requires_new_third) return 'After 3 vs 4 · only if position 3 changes';
    return match.rolling_gate ? 'Waiting for required earlier results' : 'Waiting for main draw and placement results';
  }
  function challengeExplanation(rolling) {
    return 'Starting positions come from the main draw and placement matches. Each challenge winner takes the higher position; the loser takes the lower one. '
      + (rolling ? 'Read left to right: play the selected starting pairs, then updated 3 vs 4, then 2 vs new 3 only if position 3 changes. ' : '')
      + 'Only selected matches are played. If players already met, the previous result stands and its winner takes the higher position. Unavailable players do not play.';
  }
  function generatedBoard() {
    const selectedMatches = Object.fromEntries(Object.entries(state.matches).filter(([, match]) => match.challenge_status !== 'disabled'));
    const displayMatches = config.workflow === 'feed_in_monrad'
      ? bracketLayout.withFeedInByes(bracketLayout.withMainDrawByes(selectedMatches, state.draft), state.draft) : selectedMatches;
    const sections = new Map(), matches = {};
    Object.entries(displayMatches).forEach(([key, match]) => {
      if (!sections.has(match.section)) sections.set(match.section, []);
      sections.get(match.section).push(key);
      let note = '', noteClass = '';
      if (match.displayOnly) note = match.byes.every(Boolean) ? 'Byes · no match played' : 'Bye · no match played';
      else if (match.pending_withdrawal_players?.some(id => ['LW', 'W'].includes(matchWithdrawalMarker(match, id)))) {note = 'Late withdrawal · admin decision required'; noteClass = 'fm-match-note-alert';}
      else if (match.previous_result) {note = 'Previous result · First result stands'; noteClass = 'fm-match-note-previous';}
      else if (match.skip_reason) note = match.skip_reason.includes('already played') ? 'Not played · players have already met'
        : match.skip_reason.includes('Position 3 did not change') ? 'Not needed · position 3 unchanged' : 'Not played · player unavailable';
      else if (match.challenge_status === 'pending') {note = challengePendingNote(match); noteClass = 'fm-pending-result';}
      else if (match.walkover) note = '';
      else if (match.retired_registration_id) note = 'RET · ' + name(match.retired_registration_id, {}) + ' retired';
      else if (match.automatic) note = match.automatic === 'walkover'
        ? (match.withdrawn_players?.some(Boolean) ? '' : match.byes?.some(Boolean) ? 'Bye · opponent advances' : '')
        : 'Closed · no active players';
      const knownWinner = match.winner && match.players.some(player => player && Number(player) === Number(match.winner));
      matches[key] = {...match, raw:match, note, noteClass, winner:knownWinner ? match.winner : null,
        slotOrder:state.main_draw_seed_layout && match.section === 'Main draw' ? bracketLayout.mainSlotOrder(match.path) : [0, 1],
        heading:match.displayOnly ? 'Bye' : `Match ${match.number}${match.challenge_positions ? ' · '+match.challenge_positions.join(' v ') : ''}`,
        players:match.players.map(id => id ? {id, name:name(id, match)} : null),
        sources:match.sources.map((source, slot) => ({...source, title:sourceLabel(source), label:match.byes?.[slot] ? 'Bye' : match.vacant?.[slot] ? 'Bye (inactive)' : config.workflow === 'feed_in_monrad' && match.challenge_positions ? 'Awaiting player' : sourceLabel(source)}))};
    });
    const definition = [...sections].map(([title, keys]) => {
      const rounds = [...new Set(keys.map(key => Number(matches[key].round)))].sort((a,b) => a-b);
      return {title, matches:keys, roundLabels:rounds.map(round => {
        const match = keys.map(key => matches[key]).find(match => Number(match.round) === round);
        return match.challenge_positions ? challengeStageHeading(round) : match.label;
      })};
    });
    bracketLayout.renderScene($('fm-board'), definition, matches, {
      ...(config.workflow === 'feed_in_monrad' ? {
        metrics:{width:210, column:236, trailing:0, endpointGap:100},
      } : {}),
      connectLosers:true,
      sectionHeading:(board, section, yOffset) => {
        if (section.title !== 'Challenge play-offs') return 0;
        const explanation = el('p', 'fm-challenge-explanation', challengeExplanation(state.rolling_challenges));
        Object.assign(explanation.style, {position:'absolute', top:(yOffset+28)+'px', left:'0', width:Math.min(700,Math.max(220,$('fm-scroll').clientWidth-32))+'px', fontSize:'13px', lineHeight:'1.5', margin:'0'});
        board.append(explanation);
        return explanation.offsetHeight+40;
      },
      identity:(player, slot, projected) => {
        const match = projected.raw;
        const pending = slot === null ? null : match.pending_withdrawal_players?.[slot];
        const withdrawn = slot === null ? null : match.withdrawn_players?.[slot];
        const id = pending || player?.id || withdrawn;
        const marker = matchWithdrawalMarker(match, id);
        if (!id && slot !== null && config.workflow === 'feed_in_monrad' && match.challenge_positions && !match.byes?.[slot] && !match.vacant?.[slot]) {
          const awaiting = el('span', 'fm-slot-name fm-source-name', 'Awaiting player');
          awaiting.title = sourceLabel(match.sources[slot]);
          return awaiting;
        }
        return id ? playerNameNode(id, (slot === null ? 'fm-player-identity-winner' : 'fm-slot-name') + (marker && marker !== 'RET' ? ' fm-player-identity-withdrawal' : ''), match) : null;
      },
      decorateIdentity:(label, player, slot, projected) => {
        if (Number(player?.id) > 0) label.dataset.familyRegistration = String(player.id);
        generatedPlayerDrag(label, player?.id, projected.raw);
      },
      decorateMatch:(card, projected, key) => {
        const match = projected.raw;
        if (match.previous_result) {
          const badge = card.querySelector('.fm-match-note');
          badge.title = match.previous_result.number ? 'Result carried from match ' + match.previous_result.number + '. No replay required.' : 'Earlier result carried forward. No replay required.';
        }
        if (match.winner && !match.displayOnly && !match.previous_result && !match.retired_registration_id
          && (match.walkover || (match.automatic === 'walkover' && (match.withdrawn_players?.some(Boolean) || !match.byes?.some(Boolean))))) {
          const winnerRow = card.querySelector('.fm-slot.winner');
          if (winnerRow) winnerRow.append(el('strong', 'fm-player-score', 'W/O'));
        }
        if (Number.isInteger(Number(match.id)) && Number(match.id) > 0 && !match.displayOnly) {
          card.dataset.familyFixture = String(match.id);
          card.id = 'fixture-' + match.id;
        }
        if (match.skip_reason && !match.previous_result) card.querySelector('.fm-match-note').title = match.skip_reason;
        if (config.canScore && !state.locked && !match.displayOnly && !match.automatic && match.challenge_status !== 'pending' && !match.pending_withdrawal_players?.some(Boolean) && match.players.every(Boolean)) {
          const score = el('button', 'fm-score-button', match.winner ? 'Edit result' : 'Enter result');
          score.type = 'button'; score.disabled = busy;
          score.addEventListener('click', () => openScore(key));
          card.append(score);
        }
      },
      showEndpoint:projected => !projected.displayOnly || projected.path === '',
      endpointLabel:(match, section) => {
        const placement = section.title.match(/^Positions\s+(\d+)/);
        const base = match.winner ? state.base_positions?.find(row => Number(row.player) === Number(match.winner))?.position : null;
        return match.challenge_positions ? `Winner takes position ${match.challenge_positions[0]}` : section.title === 'Main draw' ? 'Champion'
          : placement ? `${state.challenge_playoffs ? 'Base position' : 'Position'} ${base || placement[1]}` : 'Winner';
      },
      endpointIdentity:match => match.challenge_status === 'skipped' && !match.previous_result ? el('span', 'fm-pending-result', 'Skipped · positions unchanged') : null,
    });
    $('fm-positions').replaceChildren();
    $('fm-results').querySelector('h2').textContent = state.challenge_playoffs && !state.positions_complete
      ? 'Provisional positions · challenge play-offs pending' : 'Final positions';
    state.positions.forEach(p => {
      const chip = el('div', 'fm-position');
      chip.append(el('strong', '', p.status === 'dnf' ? 'DNF' : p.position));
      if (p.status === 'dnf') chip.title = 'Did not finish · gave a walkover';
      chip.append(p.player ? playerNameNode(p.player) : el('span', 'fm-source-name' + (!p.bye && !p.vacant ? ' fm-pending-result' : ''), p.bye ? 'Bye · no position awarded' : p.vacant ? 'Unassigned after withdrawal' : 'Awaiting results'));
      $('fm-positions').append(chip);
    });
  }
  function render() {
    renderPlacementSources();
    $('fm-swap-help').hidden = !config.canSwap || config.readOnly || !state.generated || state.locked;
    document.querySelectorAll('[data-draw-next-schedule]').forEach(section => { section.hidden = !state.generated; });
    $('fm-app').dataset.dirty = String(dirty || busy);
    // PHP encodes an empty associative array as []; always edit a keyed object.
    draft.slots = Object.assign({}, draft.slots);
    $('fm-board').replaceChildren();
    $('fm-size').value = draft.size;
    $('fm-add-player').hidden = !config.canAddPlayer || state.generated || state.published || state.locked;
    $('fm-add-player').disabled = !editable();
    $('fm-add-paid-entry').disabled = busy || config.paidEntryRequired;
    const status = $('fm-status');
    if (status) {
      status.textContent = state.locked
        ? 'Locked'
        : state.published
        ? 'Published'
        : state.generated
        ? config.demo
          ? 'Demo preview'
          : 'Ready to publish'
        : dirty
        ? 'Unsaved draft'
        : 'Draft';
    }
    const phase = $('fm-phase');
    if (phase) {
      phase.textContent = state.generated
        ? (config.workflow === 'playoffs' ? 'Play the knockout draw' : 'Play the draw and complete every position')
        : 'Players and starting positions';
    }
    $('fm-board-title').textContent = state.generated ? (config.workflow === 'playoffs' ? 'Playoff bracket' : 'Main draw & placement matches') : 'Starting positions';
    $('fm-sidebar').hidden = state.generated || config.readOnly;
    $('fm-workspace')?.classList.toggle('generated', state.generated);
    document.querySelector('.fm-workspace').style.gridTemplateColumns =
      state.generated || config.readOnly ? 'minmax(0,1fr)' : '';
    ['fm-size', 'fm-undo', 'fm-byes', 'fm-save', 'fm-generate'].forEach(id => {
      $(id).hidden = state.generated || config.readOnly;
      $(id).disabled = !editable();
    });
    $('fm-size').parentElement.hidden = state.generated || config.readOnly;
    $('fm-toolbar').querySelector('.fm-help').hidden = !!config.readOnly;
    $('fm-undo').disabled = !editable() || !history.length;
    if ($('fm-public-seeds-control')) {
      $('fm-public-seeds-control').hidden = !config.canConfigureSeedVisibility;
      $('fm-public-seeds').checked = publicSeedsVisible();
      $('fm-public-seeds').disabled = busy || state.locked || !state.revision;
      $('fm-public-seeds-control').title = state.revision ? 'Changes only public seed visibility; player positions stay unchanged.' : 'Save draft before changing public seed visibility.';
    }
    ['fm-placement-label', 'fm-auto-place', 'fm-placement-help'].forEach(id => {
      if ($(id)) $(id).hidden = !config.canEdit || state.generated || state.published || state.locked || !config.placement;
    });
    if ($('fm-view-rankings')) $('fm-view-rankings').hidden = config.readOnly || !config.placement;
    if ($('fm-auto-place')) $('fm-auto-place').disabled = !editable();
    if ($('fm-placement-order')) $('fm-placement-order').disabled = !editable();
    ['fm-placement-order', 'fm-auto-place'].forEach(id => $(id)?.classList.toggle('ct-super-admin-control', $('fm-placement-order')?.value !== 'nomination'));
    $('fm-example').hidden = !config.demo || state.generated;
    $('fm-save').textContent = config.demo ? 'Save demo on this device' : 'Save draft';
    $('fm-generate').textContent = config.demo ? 'Preview fixtures' : 'Generate fixtures';
    $('fm-publish').hidden = !state.generated || !config.canPublish || state.locked;
    $('fm-publish').textContent = state.published ? 'Unpublish draw' : 'Publish draw';
    $('fm-publish').disabled = busy;
    document.querySelectorAll('[data-workspace-publish-draw-proxy]').forEach(button => {
      button.textContent = state.published ? 'Unpublish draw' : 'Publish draw';
      button.disabled = busy || !state.generated || !config.canPublish || state.locked;
      button.setAttribute('aria-pressed', String(Boolean(state.published)));
      button.classList.toggle('btn-success', Boolean(state.published));
      button.classList.toggle('btn-outline-primary', !state.published);
      button.title = state.locked ? 'Unlock the draw before changing publication.' : !state.generated ? 'Generate and review the fixtures before publishing.' : '';
    });
    $('fm-reopen').hidden = !state.generated || config.readOnly || !config.canEdit || state.published || state.locked;
    $('fm-reopen').disabled = busy || !!state.reopen_blocker;
    $('fm-reopen').title = state.reopen_blocker || 'Rebuild unplayed matches while keeping starting positions. Review the reset before confirming.';
    const reopenHelp = document.getElementById('fm-reopen-help');
    if (reopenHelp) { reopenHelp.hidden = !state.generated || !state.reopen_blocker; reopenHelp.textContent = state.reopen_blocker || ''; }
    const withdrawn = state.players.filter(p => p.withdrawn);
    $('fm-withdrawn').hidden = !!config.readOnly || !withdrawn.length;
    const lateWithdrawals = withdrawn.filter(p => p.late_withdrawal);
    $('fm-withdrawn').classList.toggle('fm-late-withdrawal-notice', lateWithdrawals.length > 0);
    $('fm-withdrawn').textContent = config.readOnly ? '' : `${lateWithdrawals.length ? 'Late withdrawal' : 'Withdrawal'}: ${withdrawn.map(p => p.name).join(', ')}. ` +
      (state.generated ? 'Completed results remain recorded. Unplayed matches advance active opponents by walkover; withdrawn players receive no final position.' :
        'Remove their starting assignments before saving or generating.') +
      (state.generated && state.withdrawals_pending && config.canScore && !state.locked ? ' Choose Redraw without player, or Continue as late withdrawal to record the player as the loser and advance the opponent.' : '');
    $('fm-withdrawals').hidden = !state.generated || config.readOnly || !config.canScore || state.locked || !state.withdrawals_pending;
    $('fm-withdrawals').disabled = busy;
    $('fm-withdrawals').textContent = lateWithdrawals.length ? 'Continue as late withdrawal' : 'Apply withdrawal';
    $('fm-withdrawal-redraw').hidden = !state.generated || config.readOnly || !config.canPrepareWithdrawalRedraw || state.locked || !state.has_withdrawals;
    $('fm-withdrawal-redraw').disabled = busy;
    if ($('fm-public')) $('fm-public').hidden = !state.published;
    $('fm-results').hidden = !state.generated;
    if (state.generated) generatedBoard();
    else {
      renderPlayers();
      draftBoard();
    }
    renderPrint();
    renderTimetable();
    renderRoster();
    document.querySelectorAll('[data-share-draw]').forEach(button => {
      button.disabled = !state.published;
      button.title = state.published ? 'Share public draw link' : 'Publish the draw before sharing';
    });
    document.querySelectorAll('[data-workspace-public]').forEach(link => {
      link.dataset.workspaceDrawPublished = state.published ? '1' : '0';
      link.hidden = !state.published && link.dataset.workspaceSchedulePublished !== '1';
      link.textContent = state.published ? 'Public view' : 'Preview times';
    });
    document.querySelectorAll('[data-workspace-draw-status]').forEach(label => {
      label.textContent = `Draw: ${state.published ? 'published' : 'unpublished'}`;
      label.classList.toggle('bg-label-success', Boolean(state.published));
      label.classList.toggle('bg-label-secondary', !state.published);
    });
    document.querySelectorAll('[data-workspace-lock-status]').forEach(label => { label.hidden = !state.locked; });
    // Fit the complete diagram to landscape paper; vertical pagination stays native.
    $('fm-board').style.setProperty('--ct-print-scale', Math.min(1, 980 / (parseFloat($('fm-board').style.width) || $('fm-board').offsetWidth || 980)));
  }
  function renderTimetable() {
    const root = $('fm-timetable');
    if (!root) return;
    root.replaceChildren();
    const matches = Object.values(state.matches || {}).filter(match => match.challenge_status !== 'disabled');
    if (!matches.length) { root.append(el('p', '', 'Generate fixtures before scheduling matches.')); return; }
    const table = el('table');
    const head = el('thead');
    const titles = el('tr');
    ['Match', 'Players / feeder paths', 'Date', 'Time', 'Venue', ...(!config.readOnly ? ['Court'] : [])].forEach(title => titles.append(el('th', '', title)));
    head.append(titles); table.append(head);
    const body = el('tbody');
    matches.sort((a, b) => String(a.schedule?.time || '9999').localeCompare(String(b.schedule?.time || '9999')) || a.number - b.number).forEach(match => {
      const row = el('tr');
      row.dataset.familyFixture = String(match.id);
      const players = match.players.map((id, i) => matchParticipantLabel(match, i)).join(' vs ');
      const scheduleHidden = match.schedule_hidden === true;
      const visibleSchedule = !scheduleHidden && match.schedule?.time ? match.schedule : null;
      const schedule = scheduleParts(visibleSchedule);
      const cells = [
        ['Match', String(match.number)],
        ['Players', players],
        ['Date', schedule.date || ''],
        ['Time', schedule.time ? schedule.time + (visibleSchedule?.preview === true ? ' (Preview)' : '') : ''],
        ['Venue', visibleSchedule?.venue || ''],
        ['Court', visibleSchedule?.court ? `Court ${visibleSchedule.court}` : ''],
      ];
      cells.filter(([label]) => !config.readOnly || label !== 'Court').forEach(([label, value]) => {
        const cell = el('td', '', String(value));
        cell.dataset.label = label;
        row.append(cell);
      });
      body.append(row);
    });
    table.append(body); root.append(table);
  }

  if (window.location.hash === '#schedule') {
    window.addEventListener('load', () => document.getElementById('fm-timetable')?.scrollIntoView({ block: 'start' }));
  }
  function renderRoster() {
    const roster = $('fm-generated-roster');
    if (!roster) return;
    roster.hidden = !state.generated || location.hash !== '#groups';
    roster.replaceChildren();
    if (!state.generated) return;
    roster.append(el('h2', '', 'Generated draw roster'));
    roster.append(el('p', '', 'Starting positions are read-only after generation. Use Edit starting positions below when the draw is unpublished and unlocked.'));
    const ids = new Set(Object.values(draft.slots).filter(slot => slot.type === 'player').map(slot => Number(slot.id)));
    const list = el('ul');
    state.players.filter(player => ids.has(Number(player.id))).forEach(player => list.append(el('li', '', player.name + (player.withdrawn ? ` (${player.late_withdrawal ? 'LW — Late withdrawal' : 'W — Withdrawn'})` : ''))));
    roster.append(list);
  }
  function renderPrint() {
    const root = $('fm-print-content');
    root.replaceChildren();
    const sections = new Map();
    if (state.generated)
      Object.values(config.workflow === 'feed_in_monrad'
        ? bracketLayout.withFeedInByes(state.matches, state.draft) : state.matches).filter(match => match.challenge_status !== 'disabled').forEach(match => {
        if (!sections.has(match.section)) sections.set(match.section, []);
        sections
          .get(match.section)
          .push([
            match.displayOnly ? 'Bye' : `Match ${match.number}`,
            match.label,
            ...match.players.map((id, i) => matchParticipantLabel(match, i)),
            match.displayOnly ? 'Bye · no match played' : match.walkover ? 'W/O' : match.automatic === 'walkover' ? (match.byes?.some(Boolean) ? 'Bye · no match played' : 'W/O') : match.automatic === 'void' ? 'Closed — no active players' : match.sets.map(s => s.join('-')).join(', ') + (match.retired_registration_id ? ' RET' : '') + (match.previous_result ? ' · Previous result stands (match ' + match.previous_result.number + ')' : ''),
            match.schedule_hidden !== true && match.schedule?.time ? scheduleLabel(match.schedule, true) : ''
          ]);
      });
    else
      Object.entries(draft.slots)
        .filter(([, s]) => s.type === 'player')
        .sort(([a], [b]) => a.localeCompare(b))
        .forEach(([path, source]) => {
          if (!sections.has('Starting positions')) sections.set('Starting positions', []);
          sections
            .get('Starting positions')
            .push([
              roundName(path.length - 1),
              String(indexOfPath(path.slice(0, -1)) + 1),
              (bracketLayout.usesSeedLayout(draft) ? bracketLayout.mainSlotOrder(path.slice(0, -1)) : [0, 1])[0] === (path.endsWith('a') ? 0 : 1) ? 'Top' : 'Bottom',
              name(source.id)
            ]);
        });
    sections.forEach((rows, title) => {
      const section = el('section', 'fm-print-section');
      section.append(el('h2', '', title));
      const table = el('table');
      const head = el('thead'),
        tr = el('tr');
      (state.generated
        ? ['Match', 'Round', 'Player 1 / source', 'Player 2 / source', 'Result', 'Scheduled']
        : ['Starting round', 'Match', 'Slot', 'Player']
      ).forEach((t, index) => tr.append(el('th', state.generated && index === 4 ? 'fm-print-result' : '', t)));
      head.append(tr);
      table.append(head);
      const body = el('tbody');
      rows.forEach(row => {
        const r = el('tr');
        row.forEach((cell, index) => r.append(el('td', state.generated && index === 4 ? 'fm-print-result' : '', cell)));
        body.append(r);
      });
      table.append(body);
      section.append(table);
      root.append(section);
    });
    Object.entries(config.notes || {}).forEach(([title, note]) => {
      if (!note) return;
      const section = el('section', 'fm-print-section');
      section.append(el('h2', '', title.replace(/_/g, ' ') + ' rules & notes'));
      const text = el('p', '', note);
      text.style.whiteSpace = 'pre-wrap';
      section.append(text); root.append(section);
    });
  }
  let refreshInFlight = false;
  let refreshStopped = false;
  function canRefreshDraw() {
    return !config.demo && config.refreshUrl && state.generated && state.challenge_playoffs
      && !refreshStopped && !busy && !dirty && !document.hidden
      && !$('fm-score-dialog')?.open && !document.querySelector('dialog[open]')
      && !document.activeElement?.matches('input, textarea, select, [contenteditable="true"]');
  }
  async function refreshDraw() {
    if (refreshInFlight || !canRefreshDraw()) return;
    const previous = state;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    refreshInFlight = true;
    try {
      const response = await fetch(config.refreshUrl, {
        headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal
      });
      if ([401, 403, 404, 419].includes(response.status) || response.redirected) {
        refreshStopped = true;
        window.location.reload();
        return;
      }
      if (!response.ok) return;
      const next = await response.json();
      // A save or score edit may have begun while this read was in flight.
      if (state !== previous || !canRefreshDraw() || !next.state || !next.urls) return;
      if (JSON.stringify(next) === JSON.stringify(config)) return;
      const scroll = $('fm-scroll');
      const left = scroll.scrollLeft, top = scroll.scrollTop;
      Object.assign(config, next);
      state = next.state;
      draft = clone(state.draft);
      render();
      scroll.scrollLeft = left;
      scroll.scrollTop = top;
    } catch (_) {
      // Keep the current draw during temporary network failures; retry next tick.
    } finally {
      clearTimeout(timeout);
      refreshInFlight = false;
    }
  }
  async function request(url, body, method = 'POST') {
    const response = await fetch(url, {
      method,
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
      },
      body: JSON.stringify(body)
    });
    const data = await response
      .json()
      .catch(() => ({ message: 'The server returned an unexpected response. Reload and try again.' }));
    if (!response.ok) {
      const error = Error(data.errors ? Object.values(data.errors).flat().join(' ') : data.message || 'Unable to save.');
      error.details = data;
      throw error;
    }
    return data;
  }
  async function run(fn) {
    if (busy) return;
    busy = true;
    render();
    try {
      await fn();
      if (!config.demo && !config.readOnly) window.dispatchEvent(new Event('draw-workflow-saved'));
    } catch (error) {
      message(error.message, true);
    } finally {
      busy = false;
      render();
    }
  }
  async function saveDraft() {
    if (config.demo) {
      localStorage.setItem('ct-flexible-monrad-demo', JSON.stringify(draft));
      dirty = false;
      message('Demo saved on this device. No event data was changed.');
      return;
    }
    state = await request(config.urls.save, { revision: state.revision, draft }, 'PUT');
    draft = clone(state.draft);
    dirty = false;
    history = [];
    message('Draft saved.');
  }
  $('fm-add-player').addEventListener('click', () => {
    if (!editable()) return;
    $('fm-system-player-error').textContent = '';
    $('fm-system-player-results').replaceChildren();
    $('fm-add-paid-entry').checked = !!config.paidEntryRequired;
    $('fm-add-player-dialog').showModal();
    $('fm-system-player-search').focus();
  });
  let playerSearchSequence = 0;
  $('fm-system-player-search-form').addEventListener('submit', async event => {
    event.preventDefault();
    const sequence = ++playerSearchSequence;
    const results = $('fm-system-player-results');
    results.replaceChildren();
    $('fm-system-player-error').textContent = '';
    try {
      const response = await fetch(config.urls.searchPlayers + '?q=' + encodeURIComponent($('fm-system-player-search').value.trim()), {headers: {Accept: 'application/json'}});
      const data = await response.json();
      if (sequence !== playerSearchSequence) return;
      if (!response.ok) throw Error(data.errors ? Object.values(data.errors).flat().join(' ') : data.message || 'Unable to search players.');
      if (!data.players.length) results.append(el('p', '', 'No players found. Try another name.'));
      data.players.forEach(player => {
        const button = el('button', '', 'Add ' + player.name + ' · profile #' + player.id);
        button.type = 'button';
        button.addEventListener('click', () => run(async () => {
          if (!config.canAddPlayer || state.generated || state.published || state.locked) return;
          const addPaidEntry = $('fm-add-paid-entry').checked;
          try {
            state = await request(config.urls.addPlayer, {player_id: player.id, revision: state.revision, add_paid_entry: addPaidEntry});
          } catch (error) {
            $('fm-system-player-error').textContent = error.message;
            return;
          }
          // Retain local, unsaved positions; the server owns the additional player pool.
          $('fm-add-player-dialog').close();
          message(player.name + (addPaidEntry ? ' added as an event entry paid outside the app. ' : ' is available in the player list. ') + 'Place them in a starting position.');
        }));
        results.append(button);
      });
    } catch (error) {
      if (sequence === playerSearchSequence) $('fm-system-player-error').textContent = error.message;
    }
  });
  function syncWalkoverEntry() {
    const walkover = ['walkover', 'medical_walkover'].includes($('fm-result-type').value);
    $('fm-absence-panel').hidden = $('fm-result-type').value === 'played';
    $('fm-score-format').textContent = $('fm-result-type').value === 'retired' ? 'Enter the score when play stopped, including any unfinished set.' : (walkover ? 'Choose the walkover winner. No set scores are recorded.' : (state.score_guidance || `Best of ${state.best_of || 1}: enter completed sets.`));
    $('fm-retired-panel').hidden = $('fm-result-type').value !== 'retired';
    $('fm-walkover-panel').hidden = !walkover;
    const grid = $('fm-score-dialog').querySelector('[data-set-score-grid]');
    CTSetScoreGrid.setCompletionEnabled(grid, $('fm-result-type').value === 'played');
    grid.hidden = walkover;
    grid.querySelectorAll('input').forEach(input => { input.disabled = walkover || input.closest('[data-score-row]')?.hidden; });
  }
  $('fm-result-type').addEventListener('change', syncWalkoverEntry);
  function openScore(key) {
    scoreKey = key;
    const match = state.matches[key];
    $('fm-score-title').textContent = `Match ${match.number}`;
    $('fm-score-players').textContent = match.players.map(id => name(id, match)).join(' vs ');
    $('fm-score-format').textContent = state.score_guidance || `Best of ${state.best_of || 1}: enter completed sets.`;
    CTSetScoreGrid.populate($('fm-score-dialog').querySelector('[data-set-score-grid]'), {
      names: match.players.map(name), maxSets: state.score_max_sets || state.best_of || 1, scores: match.sets,
      setTypes: state.score_set_types || []
    });
    $('fm-result-type').value = match.retired_registration_id ? 'retired' : (match.walkover ? ((config.medicalWalkovers || []).includes(Number(match.id)) ? 'medical_walkover' : 'walkover') : 'played');
    $('fm-walkover-winner').replaceChildren(new Option('Choose the winner', ''), ...match.players.map(id => new Option(name(id, match), id)));
    $('fm-walkover-winner').value = match.walkover ? match.winner : '';
    $('fm-retired-player').replaceChildren(new Option('Choose the player', ''), ...match.players.map(id => new Option(name(id, match), id)));
    $('fm-retired-player').value = match.retired_registration_id || '';
    $('fm-absence-scope').value = match.absence_scope || 'match';
    $('fm-absence-scope').disabled = match.absence_scope === 'event';
    syncWalkoverEntry();
    $('fm-score-error').textContent = '';
    $('fm-reset').checked = false;
    $('fm-reset-label').hidden = true;
    $('fm-score-dialog').showModal();
    (match.walkover ? $('fm-walkover-winner') : $('fm-score-dialog').querySelector('.score-input:not(:disabled)')).focus();
  }
  function demoResolve() {
    const resolve = source => {
      if (source.type === 'player') return source.id;
      const from = state.matches[source.match];
      if (!from?.winner) return null;
      return source.type === 'winner' ? from.winner : from.players.find(id => id !== from.winner);
    };
    Object.values(state.matches).forEach(match => {
      match.players = match.sources.map(resolve);
    });
    state.positions = Object.entries(demoGraph.positions).map(([position, source]) => ({
      position: Number(position),
      player: resolve(source)
    }));
  }
  async function submitScore(remove) {
    if (busy) return;
    const match = state.matches[scoreKey];
    let sets = null;
    const walkoverWinner = !remove && ['walkover', 'medical_walkover'].includes($('fm-result-type').value) ? Number($('fm-walkover-winner').value) : null;
    const retiredPlayer = !remove && $('fm-result-type').value === 'retired' ? Number($('fm-retired-player').value) : null;
    if (retiredPlayer !== null && !match.players.includes(retiredPlayer)) {
      $('fm-score-error').textContent = 'Choose the player who retired.';
      return;
    }
    if (!remove && ['walkover', 'medical_walkover'].includes($('fm-result-type').value) && !match.players.includes(walkoverWinner)) {
      $('fm-score-error').textContent = 'Choose the walkover winner.';
      return;
    }
    if (!remove && walkoverWinner === null) {
      try { sets = CTSetScoreGrid.read($('fm-score-dialog').querySelector('[data-set-score-grid]')); }
      catch (error) { $('fm-score-error').textContent = retiredPlayer !== null && error.message === 'Enter at least one completed set.' ? 'Enter the score when play stopped. Use 0–0 if no games were completed.' : error.message; return; }
    }
    busy = true;
    try {
      if (sets && config.demo && retiredPlayer === null) {
        const bestOf = state.best_of || 1;
        const needed = Math.floor(bestOf / 2) + 1;
        const wins = [0, 0];
        for (const set of sets) {
          if (Math.max(...wins) === needed) throw Error('Remove sets entered after the match was already won.');
          const high = Math.max(...set), low = Math.min(...set);
          if (!((high === 6 && low >= 0 && low <= 4) || (high === 7 && [5, 6].includes(low))))
            throw Error('Enter a completed set: 6–0 to 6–4, 7–5 or 7–6.');
          wins[set[0] > set[1] ? 0 : 1]++;
        }
        if (Math.max(...wins) !== needed) throw Error(`This match needs ${needed} set wins to finish.`);
      }
      if (config.demo) {
        const winner = retiredPlayer ? match.players.find(id => id !== retiredPlayer) : (walkoverWinner || (sets ? match.players[sets.filter(s => s[0] > s[1]).length > sets.length / 2 ? 0 : 1] : null));
        if (match.winner && match.winner !== winner) {
          const changed = new Set([scoreKey]);
          let more = true;
          while (more) {
            more = false;
            Object.entries(state.matches).forEach(([k, m]) => {
              if (!changed.has(k) && m.sources.some(s => changed.has(s.match))) {
                changed.add(k);
                more = true;
              }
            });
          }
          const affected = [...changed].filter(k => k !== scoreKey && state.matches[k].winner);
          if (affected.length && !$('fm-reset').checked)
            throw Error(
              `This correction changes later scored matches: ${affected
                .map(k => 'Match ' + state.matches[k].number)
                .join(', ')}. Confirm resetting these results before continuing.`
            );
          changed.forEach(k => {
            if (k !== scoreKey) {
              state.matches[k].sets = [];
              state.matches[k].winner = null;
              state.matches[k].walkover = false;
              state.matches[k].retired_registration_id = null;
            }
          });
        }
        match.walkover = !!walkoverWinner;
        match.retired_registration_id = retiredPlayer;
        match.sets = sets || [];
        match.winner = winner;
        demoResolve();
      } else
        state = await request(
          config.urls.score.replace('__FIXTURE__', match.id),
          { revision: state.revision, sets, walkover_reason: !remove && $('fm-result-type').value === 'medical_walkover' ? 'medical' : null, walkover_winner_id: walkoverWinner, retired_registration_id: retiredPlayer, absence_scope: !remove && (walkoverWinner || retiredPlayer) ? $('fm-absence-scope').value : 'match', reset_dependents: $('fm-reset').checked,
            ...(remove && match.walkover ? {clear_walkover: true} : {}) },
          'PUT'
        );
      config.medicalWalkovers = (config.medicalWalkovers || []).filter(id => Number(id) !== Number(match.id));
      if (!remove && walkoverWinner && $('fm-result-type').value === 'medical_walkover') config.medicalWalkovers.push(Number(match.id));
      $('fm-score-dialog').close();
      message(remove ? 'Result deleted.' : 'Result saved; winner and loser paths updated.');
      render();
    } catch (error) {
      $('fm-score-error').textContent = error.message;
      $('fm-reset-label').hidden = !error.message.includes('Confirm resetting');
    } finally {
      busy = false;
      render();
    }
  }
  $('fm-sidebar').addEventListener('dragover', allowReturnToList);
  $('fm-sidebar').addEventListener('dragleave', event => {
    if (!$('fm-sidebar').contains(event.relatedTarget)) $('fm-sidebar').classList.remove('drop-target');
  });
  $('fm-sidebar').addEventListener('drop', returnToList);
  $('fm-search').addEventListener('input', renderPlayers);
  $('fm-pick-search').addEventListener('input', pickerOptions);
  $('fm-place').addEventListener('click', () => place(Number($('fm-pick').value), selected));
  $('fm-swap').addEventListener('click', () => place(Number($('fm-pick').value), selected, true));
  $('fm-seed-save').addEventListener('click', () => {
    const id = draft.slots[selected]?.id;
    if (id && mutate(() => setPlayerSeed(id, $('fm-seed').value))) {
      $('fm-slot-dialog').close();
      message('Seed number updated. Save draft to keep it.');
    }
  });
  $('fm-seed-display-open')?.addEventListener('click', () => {
    const presets = ['all', '0', '4', '8'];
    const value = String(viewerSeedLimit);
    $('fm-seed-display-mode').value = presets.includes(value) ? value : 'custom';
    $('fm-seed-display-count').value = typeof viewerSeedLimit === 'number' && viewerSeedLimit > 0 ? viewerSeedLimit : 4;
    $('fm-seed-display-custom').hidden = $('fm-seed-display-mode').value !== 'custom';
    $('fm-seed-display-count').disabled = $('fm-seed-display-mode').value !== 'custom';
    $('fm-draw-options').open = false;
    $('fm-seed-display-dialog').showModal();
  });
  $('fm-seed-display-mode')?.addEventListener('change', () => {
    $('fm-seed-display-custom').hidden = $('fm-seed-display-mode').value !== 'custom';
    $('fm-seed-display-count').disabled = $('fm-seed-display-mode').value !== 'custom';
  });
  $('fm-seed-display-form')?.addEventListener('submit', event => {
    event.preventDefault();
    const mode = $('fm-seed-display-mode').value;
    viewerSeedLimit = seedDisplayLimit(mode === 'custom' ? $('fm-seed-display-count').value : mode);
    let stored = true;
    try { localStorage.setItem(seedDisplayKey, String(viewerSeedLimit)); } catch (_) { stored = false; }
    render();
    $('fm-seed-display-dialog').close();
    $('fm-draw-options').querySelector('summary').focus();
    message(`Seed display updated for your view.${stored ? ' Remembered in this browser for this draw.' : ' Browser storage is unavailable; this choice lasts until you reload.'}`);
  });
  $('fm-public-seeds')?.addEventListener('change', async event => {
    if (!config.canConfigureSeedVisibility || state.locked || busy || !state.revision) return;
    const show = event.target.checked;
    busy = true;
    render();
    try {
      state = await request(config.urls.seedVisibility, {revision: state.revision, show_seeds_publicly: show}, 'PUT');
      // Keep unsaved player placements, seeds and Undo history intact.
      draft.show_seeds_publicly = state.draft.show_seeds_publicly;
      message(show ? 'Seed numbers are visible publicly.' : 'Seed numbers are hidden publicly. Administrators can still see them.');
    } catch (error) { message(error.message, true); }
    finally { busy = false; render(); }
  });
  $('fm-remove').addEventListener('click', () => {
    if (mutate(() => delete draft.slots[selected])) $('fm-slot-dialog').close();
  });
  $('fm-bye').addEventListener('click', () => {
    if (
      mutate(() => {
        if (
          draft.slots[selected]?.type === 'player' ||
          descendants(selected).some(p => draft.slots[p].type === 'player')
        )
          throw Error('Remove or move assigned players before marking this path as a bye.');
        descendants(selected).forEach(p => delete draft.slots[p]);
        draft.slots[selected] = { type: 'bye' };
      })
    )
      $('fm-slot-dialog').close();
  });
  $('fm-undo').addEventListener('click', () => {
    if (editable() && history.length) {
      draft = history.pop();
      dirty = true;
      render();
      message('Last placement change undone.');
    }
  });
  $('fm-auto-place')?.addEventListener('click', () => {
    if (!editable()) return;
    if (Object.values(draft.slots).some(slot => slot.type === 'player') &&
        !confirm('Replace the current starting positions? You can Undo this change.')) return;
    const order = $('fm-placement-order').value;
    let impact;
    if (mutate(() => { impact = automaticPlacement(order); })) {
      const effect = order === 'nomination' ? '' : impact.ctrCount
        ? ` CTR used for ${impact.ctrCount} players; ${impact.changed ? `${impact.changed} seed positions differ from nomination order.` : 'the CTR order agrees with nomination order, so their positions are unchanged.'}`
        : ' CTR did not influence placement: no comparable CTR was available for the CTR portion.';
      message(`Players placed. Save draft to keep these positions.${order === 'mixed' && state.players.filter(player => player.eligible !== false && !player.withdrawn).length <= 16 ? ' All players are within the first 16 nomination seeds; there is no remaining CTR portion.' : effect}`);
    }
  });
  $('fm-placement-order')?.addEventListener('change', render);
  $('fm-view-rankings')?.addEventListener('click', () => {
    if (config.readOnly || !config.placement) return;
    renderPlacementRankings();
    $('fm-rankings-dialog').showModal();
  });
  $('fm-rankings-view')?.addEventListener('change', renderPlacementRankings);
  $('fm-size').addEventListener('change', event => {
    const size = Number(event.target.value);
    if (Object.values(draft.slots).some(s => s.type === 'player')) {
      message('Remove assigned players before changing bracket size.', true);
      render();
      return;
    }
    mutate(() => {
      draft = { size, slots: {} };
    });
  });
  $('fm-byes').addEventListener('click', () =>
    mutate(() => {
      const depth = Math.log2(draft.size);
      const fill = path => {
        if (draft.slots[path]) return;
        if (allowedStart(path) && !descendants(path).some(p => draft.slots[p].type === 'player')) {
          descendants(path).forEach(p => delete draft.slots[p]);
          draft.slots[path] = { type: 'bye' };
          return;
        }
        if (path.length < depth) {
          fill(path + 'a');
          fill(path + 'b');
        }
      };
      fill('a');
      fill('b');
    })
  );
  $('fm-example').addEventListener('click', () => {
    if (
      Object.values(draft.slots).some(s => s.type === 'player') &&
      !confirm('Replace this demo layout with the 22-player example? You can Undo this change.')
    )
      return;
    mutate(() => {
      draft = { size: 32, slots: { aaa: { type: 'player', id: 1 }, bbb: { type: 'player', id: 2 } } };
      let id = 3;
      ['aaba', 'abba', 'baaa', 'baba'].forEach(p => (draft.slots[p] = { type: 'player', id: id++ }));
      const fill = path => {
        if (draft.slots[path]) return;
        if (path.length === 5) {
          draft.slots[path] = { type: 'player', id: id++ };
          return;
        }
        fill(path + 'a');
        fill(path + 'b');
      };
      fill('a');
      fill('b');
    });
  });
  $('fm-save').addEventListener('click', () => run(saveDraft));
  $('fm-generate').addEventListener('click', () =>
    run(async () => {
      if (config.demo) {
        demoGraph = await request(config.urls.generate, { draft });
        state.matches = {};
        const numbers = Object.fromEntries(demoGraph.fixture_order.map((key, index) => [key, index + 1]));
        Object.entries(demoGraph.nodes).forEach(([key, node], index) => {
          state.matches[key] = { ...node, id: index + 1, number: numbers[key], players: [], winner: null, sets: [] };
        });
        state.main_draw_seed_layout = bracketLayout.usesSeedLayout(draft);
        state.generated = true;
        demoResolve();
        dirty = false;
        message('Demo fixtures generated. Try entering results to see both paths advance.');
      } else {
        if (dirty || state.revision === 0) await saveDraft();
        state = await request(config.urls.generate, { revision: state.revision });
        dirty = false;
        message('Fixtures generated. Review the draw, then choose Schedule matches. Saving match times and publication are separate. Starting assignments are now frozen.');
      }
    })
  );
  $('fm-publish').addEventListener('click', () =>
    run(async () => {
      try {
        state = await request(config.urls.publish, { revision: state.revision, published: !state.published });
        const text = state.published ? 'Draw published. Schedule publication is unchanged.' : 'Draw unpublished. Schedule publication is unchanged.';
        message(text);
        document.querySelectorAll('[data-publication-status], [data-share-status]').forEach(label => { label.textContent = text; label.classList.remove('text-danger'); });
      } catch (error) {
        document.querySelectorAll('[data-publication-status], [data-share-status]').forEach(label => { label.textContent = error.message; label.classList.add('text-danger'); });
        throw error;
      }
    })
  );
  $('fm-rolling-challenges')?.addEventListener('click', () => run(async () => {
    const stages = [...document.querySelectorAll('[data-rolling-stage]:checked')].map(input => input.dataset.rollingStage);
    const feedback = $('fm-rolling-feedback');
    feedback.textContent = '';
    const body = {revision: state.revision, stages};
    try {
      try {
        state = await request(config.urls.configureRollingChallenges, body);
      } catch (error) {
        const detail = error.details;
        if (!detail?.schedule_confirmation || !detail.schedule_removals?.length) throw error;
        const times = detail.schedule_removals.map(row => `Match ${row.match}: ${row.time} · ${row.venue}${row.court ? ' · Court '+row.court : ''}`).join('\n');
        if (!confirm(`Saving these choices will remove the following PRIVATE saved times, including affected later matches:\n\n${times}\n\nYou will need to schedule those matches again. Save these choices and remove exactly these times?`)) {
          feedback.textContent = 'No changes saved. Existing match times are retained.';
          return;
        }
        state = await request(config.urls.configureRollingChallenges, {...body, schedule_confirmation: detail.schedule_confirmation});
      }
      document.querySelectorAll('[data-rolling-stage]').forEach(input => { input.checked = state.rolling_challenge_stages.includes(input.dataset.rollingStage); });
      feedback.textContent = 'Challenge choices saved for this draw. Schedule publication is unchanged.';
      message(feedback.textContent);
    } catch (error) {
      feedback.textContent = error.message;
      throw error;
    }
  }));
  $('fm-withdrawals').addEventListener('click', () => run(async () => {
    state = await request(config.urls.withdrawals, { revision: state.revision });
    message('Late withdrawal recorded. The withdrawn player is the loser and the active opponent advances by walkover.');
  }));
  $('fm-withdrawal-redraw').addEventListener('click', () => {
    if (!confirm('Prepare a new draw without the withdrawn player? This unpublishes and clears only this category’s fixtures and times. A schedule snapshot is retained for rebuilding the same footprint; every other category remains unchanged.')) return;
    run(async () => {
      state = await request(config.urls.prepareWithdrawalRedraw, { revision: state.revision });
      dirty = false;
      message(`Withdrawal redraw prepared. ${state.preserved_schedule_count || 0} previous time slots were preserved in the audit snapshot. Review the remaining players and generate the replacement draw, then preview this category in Schedule.`);
    });
  });
  $('fm-reopen').addEventListener('click', () => {
    if (state.reopen_blocker || (!state.reopen_has_schedule && !confirm('Edit this draw? Generated fixtures will be removed so you can rebuild them. Starting positions are kept. Recorded results block this operation.'))) return;
    run(async () => {
      if (config.demo) {
        state.generated = false;
        state.matches = {};
        state.positions = [];
        demoGraph = null;
      } else {
        const body = { revision: state.revision };
        try { state = await request(config.urls.reopen, body); }
        catch (error) {
          if (!error.details?.schedule_confirmation) throw error;
          if (!confirm(error.details.message + '\n\nContinue editing this draw?')) return;
          state = await request(config.urls.reopen, { ...body, schedule_confirmation: error.details.schedule_confirmation });
        }
        draft = clone(state.draft);
        history = [];
        dirty = !!state.setup_withdrawals_removed;
      }
      location.hash = 'groups';
      message('Starting positions reopened. Generate fixtures again when ready, then schedule this draw again.');
    });
  });
  $('fm-score-save').addEventListener('click', () => submitScore(false));
  $('fm-score-delete').addEventListener('click', () => submitScore(true));
  $('fm-print')?.addEventListener('click', () => window.print());
  window.addEventListener('hashchange', renderRoster);
  setInterval(refreshDraw, 10000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshDraw(); });
  window.addEventListener('online', refreshDraw);
  window.addEventListener('draw-workspace-notes-saved', event => { config.notes = event.detail; renderPrint(); });
  window.addEventListener('beforeunload', event => {
    if (dirty && !config.demo) {
      event.preventDefault();
      event.returnValue = '';
    }
  });
  if (config.demo) {
    try {
      const saved = JSON.parse(localStorage.getItem('ct-flexible-monrad-demo'));
      if (saved && [4, 8, 16, 32, 64].includes(saved.size) && saved.slots) draft = saved;
    } catch (_) {}
    message('Demo only: these are dummy players. No event data is changed.');
  }
  if (state.setup_withdrawals_removed && !state.generated) {
    dirty = true;
    message('Withdrawn players returned to the player list. Save the draft to keep the updated starting positions.');
  }
  render();
  if (location.hash === '#edit-starting-positions' && !config.readOnly && config.canEdit) {
    location.hash = 'groups';
    if (state.generated && !$('fm-reopen').disabled && !$('fm-reopen').hidden) $('fm-reopen').click();
  }
})();
