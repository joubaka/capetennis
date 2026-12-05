/* Shared line-bracket presentation. Never creates fixtures or changes results. */
(function (root) {
  'use strict';
  const dimensions = { width: 220, column: 260, slotHeight: 32, lineGap: 64 };

  function element(tag, className, text, doc = root.document) {
    const node = doc.createElement(tag);
    node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }

  function createIdentity(player, className = '', doc = root.document) {
    const label = element('span', 'fm-player-identity ' + className, undefined, doc);
    if (Number(player.id) > 0 && player.publicRegistration !== false && !player.profiles?.length) label.dataset.publicDrawRegistration = String(Number(player.id));
    const name = String(player.name || 'Player unavailable').replace(/(\s*\(LL\))+$/, '');
    const names = element('span', 'fm-player-name-text', undefined, doc);
    if (player.profiles?.length) player.profiles.forEach((profile, index) => {
      if (index) names.append(doc.createTextNode(' / '));
      const link = element('a', 'fm-player-link', profile.name, doc);
      Object.assign(link, {href: profile.url, target: '_blank', rel: 'noopener'});
      names.append(link);
    });
    else names.textContent = name;
    label.append(names);
    if (player.lucky_loser) label.append(element('span', 'fm-player-ll', ' (LL)', doc));
    if (player.seed) label.append(element('span', 'fm-player-seed', ' [' + player.seed + ']', doc));
    label.title = String(player.name || name);
    if (root.CTPlayerRatings && Number(player.id) > 0) label.insertAdjacentHTML('beforeend', root.CTPlayerRatings.marker({registrationId:player.id}, {drawId:player.ratingDrawId}));
    return label;
  }

  function schedulePresentation(schedule) {
    const date = new Date(String(schedule.time).replace(' ', 'T'));
    const when = Number.isNaN(date.getTime()) ? String(schedule.time) : new Intl.DateTimeFormat('en-ZA', {
      weekday:'short', hour:'2-digit', minute:'2-digit', hour12:false
    }).format(date).replace(',', '');
    const preview = schedule.preview === true;
    const status = preview ? 'Preview only' : null;
    const fullDate = Number.isNaN(date.getTime()) ? String(schedule.time) : new Intl.DateTimeFormat('en-ZA', {
      weekday:'short', day:'2-digit', month:'short', year:'numeric', hour:'2-digit', minute:'2-digit', hour12:false
    }).format(date).replace(',', '');
    return {label:[status, fullDate, schedule.venue].filter(Boolean).join(' · '),
      when:[status, when].filter(Boolean).join(' · '), venue:schedule.venue,
      className:preview ? 'is-preview' : 'is-published'};
  }

  /** The sole browser/print scene renderer. Adapters supply topology and authorized actions. */
  function renderScene(board, sections, matches, options = {}, doc = root.document) {
    const metrics = {...dimensions, ...options.metrics};
    const positions = new Map(), lines = [];
    let yOffset = 0, width = 500;
    sections.forEach(section => {
      const entries = section.matches.map(key => [String(key), matches[key]]);
      if (!entries.length) return;
      const title = element('div', 'fm-section-label', section.title, doc);
      title.style.top = yOffset + 'px';
      board.append(title);
      yOffset += options.sectionHeading?.(board, section, yOffset) || 0;
      const rounds = [...new Set(entries.map(([, match]) => Number(match.round)))].sort((a,b) => a-b);
      const result = layout(entries.map(([key, match]) => ({key,
        column: section.independent ? 0 : rounds.indexOf(Number(match.round)), sources:match.sources,
        slotOrder:match.slotOrder})), yOffset + 96, metrics);
      const headings = section.independent ? section.roundLabels.slice(0,1) : section.roundLabels;
      headings.forEach((text, index) => {
        const heading = element('div', 'fm-round-title', text, doc);
        Object.assign(heading.style, {top:yOffset + 32 + 'px', left:index * metrics.column + 'px'});
        board.append(heading);
      });
      entries.forEach(([key, match]) => {
        const position = result.positions.get(key);
        positions.set(key, {...position, section:section.title});
        const card = createMatch(position, match.heading || 'Match ' + match.number, doc, metrics);
        Object.assign(card.dataset, {match:key, stage:match.stage || '', round:String(match.round),
          position:match.position ? String(match.position) : '', slotTop:String(position.top), slotBottom:String(position.bottom)});
        position.slotOrder.forEach((slot, visualSlot) => {
          const player = match.players[slot];
          const outcome = player && match.winner ? (Number(player.id) === Number(match.winner) ? 'winner' : 'loser') : '';
          const row = createSlot(visualSlot ? position.bottom-position.top : 0, outcome, doc);
          const source = match.sources[slot];
          const label = options.identity?.(player, slot, match, key) || (player ? createIdentity(player, 'fm-slot-name', doc)
            : element('span', 'fm-slot-name fm-source-name' + (['winner','loser'].includes(source.type) ? ' fm-feeder-name' : ''), source.label, doc));
          label.title ||= label.textContent;
          row.title = label.textContent + ' · ' + (source.label || '');
          options.decorateIdentity?.(label, player, slot, match, key);
          row.append(label);
          if (match.sets?.length) {
            const score = element('strong', 'fm-player-score', match.sets.map(set => set[slot]).join(' '), doc);
            score.dataset.slot = String(slot);
            row.append(score);
          }
          card.append(row);
        });
        if (match.schedule?.time) {
          card.classList.add('fm-match-has-schedule');
          card.append(createSchedule(schedulePresentation(match.schedule), doc));
        }
        if (match.note) card.append(element('div', 'fm-match-note' + (match.noteClass ? ' ' + match.noteClass : ''), match.note, doc));
        options.decorateMatch?.(card, match, key);
        board.append(card);
        match.sources.forEach((source, slot) => {
          const from = result.positions.get(String(source.match));
          if (from && (options.connectLosers || source.type === 'winner'))
            lines.push([from.x+metrics.width, from.middle, position.x, position.slotOrder.indexOf(slot) ? position.bottom : position.top]);
        });
      });
      const terminalKeys = terminalWinnerKeys(Object.fromEntries(entries)).filter(key => !options.showEndpoint || options.showEndpoint(matches[key], key));
      let sectionHeight = result.height;
      terminalKeys.forEach(key => {
        const match = matches[key], position = result.positions.get(key);
        const below = options.singletonEndpointBelow === true && terminalKeys.length === 1;
        const label = options.endpointLabel?.(match, section) || (match.position === 1 ? 'Champion' : (match.position ? 'Position '+match.position : 'Winner'));
        let endpointTop = below ? position.bottom + 64 : null;
        if (below) [...result.positions.values()].filter(other => other.x === position.x).sort((a,b) => a.top-b.top).forEach(other => {
          if (endpointTop < other.bottom + 32 && endpointTop + 64 > other.top - metrics.slotHeight) endpointTop = other.bottom + 64;
        });
        const endpoint = createEndpoint(position, label, doc, metrics, endpointTop);
        endpoint.dataset.terminalFrom = key;
        const name = endpoint.querySelector('.fm-winner-name');
        const winner = match.players.find(player => player && Number(player.id) === Number(match.winner));
        const identity = options.endpointIdentity?.(match, key) || (winner ? (options.identity?.(winner, null, match, key) || createIdentity(winner, 'fm-player-identity-winner', doc)) : null);
        if (identity) name.append(identity);
        else name.append(element('span', 'fm-pending-result', 'Awaiting result', doc));
        board.append(endpoint);
        if (below) {
          const right = position.x + metrics.width, centre = position.x + metrics.width / 2;
          lines.push([right, position.middle, right, endpointTop - 8],
            [right, endpointTop - 8, centre, endpointTop - 8], [centre, endpointTop - 8, centre, endpointTop]);
          sectionHeight = Math.max(sectionHeight, endpointTop + 64);
          width = Math.max(width, position.x + metrics.width);
        } else {
          lines.push([position.x+metrics.width, position.middle, position.x+metrics.width+120, position.middle]);
          width = Math.max(width, position.x+metrics.width*2+140);
        }
      });
      width = Math.max(width, result.width);
      yOffset = sectionHeight+35;
    });
    Object.assign(board.style, {width:width+'px', height:Math.max(yOffset,250)+'px'});
    // Tall multi-section draws flow over pages; never shrink every section to
    // a single page's height. Fixed preset boards can opt into a height bound.
    board.style.setProperty('--ct-print-scale', Math.min(1, 980/width,
      options.printMaxHeight ? options.printMaxHeight/Math.max(yOffset,250) : 1));
    board.prepend(createLinks(positions.values(), lines, width, yOffset, doc, metrics));
    return {positions, width, height:yOffset};
  }

  // Shared DOM primitives used by the editable Monrad and read-only adapters.
  // They deliberately contain no tournament state, network calls or handlers.
  function createMatch(position, label, doc = root.document, metrics = dimensions) {
    const match = doc.createElement('div');
    match.className = 'fm-match';
    Object.assign(match.style, { left: position.x + 'px', top: position.top - metrics.slotHeight + 'px',
      width: metrics.width + 'px', height: position.bottom - position.top + metrics.slotHeight + 'px' });
    const heading = doc.createElement('div');
    heading.className = 'fm-match-head';
    heading.textContent = label;
    match.append(heading);
    return match;
  }
  function createSlot(top, outcome = '', doc = root.document) {
    const slot = doc.createElement('div');
    slot.className = 'fm-slot' + (outcome ? ' ' + outcome : '');
    slot.style.top = top + 'px';
    return slot;
  }
  function createSchedule({ label, when, venue, className = '' }, doc = root.document) {
    const schedule = doc.createElement('div');
    schedule.className = 'fm-match-schedule' + (className ? ' ' + className : '');
    schedule.title = label;
    schedule.setAttribute('aria-label', label);
    const line = doc.createElement('div'), date = doc.createElement('span'), place = doc.createElement('span');
    line.className = 'fm-schedule-line';
    date.className = 'fm-schedule-when';
    date.textContent = when;
    line.append(date);
    place.className = 'fm-schedule-venue';
    place.textContent = venue ? '· ' + venue : '';
    line.append(place);
    schedule.append(line);
    return schedule;
  }
  function createLinks(positions, lines, width, height, doc = root.document, metrics = dimensions) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = doc.createElementNS(ns, 'svg');
    svg.classList.add('fm-links', 'ct-bracket-svg');
    svg.setAttribute('width', width);
    svg.setAttribute('height', height);
    svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
    svg.setAttribute('aria-hidden', 'true');
    const path = doc.createElementNS(ns, 'path');
    path.setAttribute('data-ct-edge', '');
    path.setAttribute('d', linePath(positions, lines, { raw: true, metrics }));
    svg.append(path);
    return svg;
  }
  function createEndpoint(position, label, doc = root.document, metrics = dimensions, belowTop = null) {
    const endpoint = doc.createElement('div');
    endpoint.className = 'fm-winner-endpoint';
    Object.assign(endpoint.style, { left: (belowTop === null ? position.x + metrics.width + 130 : position.x) + 'px',
      top: (belowTop === null ? position.middle - metrics.slotHeight : belowTop) + 'px', width:metrics.width + 'px' });
    if (belowTop !== null) endpoint.classList.add('fm-winner-endpoint-below');
    const heading = doc.createElement('span'), name = doc.createElement('strong');
    heading.className = 'fm-winner-label';
    heading.textContent = label;
    name.className = 'fm-winner-name';
    endpoint.append(heading, name);
    return endpoint;
  }

  // Reflect each alternate main-draw subtree. This keeps every seed band
  // distributed between the outer top/bottom anchors without changing routes.
  const mainSlotOrder = path => (String(path || '').match(/b/g) || []).length % 2 ? [1, 0] : [0, 1];
  function usesSeedLayout(draft) {
    if(draft?.seed_layout===true)return true;
    const size = Number(draft?.size);
    if (![4,8,16,32,64].includes(size) || !Object.keys(draft.seeds || {}).length || !draft.placement_sources) return false;
    let seeds=[1,2], placed=0;
    while(seeds.length<size)seeds=seeds.flatMap(seed=>[seed,seeds.length*2+1-seed]);
    for(const [path,slot] of Object.entries(draft.slots || {})) {
      if(slot.type!=='player')continue;
      const seed=draft.seeds[slot.id], source=draft.placement_sources[slot.id];
      if(!new RegExp('^[ab]{'+Math.log2(size)+'}$').test(path)
        || !['nomination','registration','ctr','ctr_unavailable'].includes(source?.basis)
        || source.path!==path || source.seed!==seed
        || seed!==seeds[parseInt(path.replaceAll('a','0').replaceAll('b','1'),2)])return false;
      placed++;
    }
    return placed>0;
  }

  function layout(entries, startY = 64, metrics = dimensions) {
    const matches = new Map(entries.map(entry => [entry.key, entry]));
    const positions = new Map();
    const visiting = new Set();
    let nextLine = startY;
    const reserveLine = () => {
      const y = nextLine;
      nextLine += metrics.lineGap;
      return y;
    };
    function position(key) {
      if (positions.has(key)) return positions.get(key);
      if (visiting.has(key)) throw new Error('Cyclic bracket layout');
      visiting.add(key);
      const match = matches.get(key);
      const slotOrder = match.slotOrder || [0, 1];
      const lines = slotOrder.map(slot => {
        const source = match.sources[slot];
        // Sources outside this section remain labelled, without misleading cross-section lines.
        const feeder = matches.get(source.match);
        return feeder && feeder.column < match.column ? position(feeder.key).middle : reserveLine();
      });
      let top = Math.min(...lines), bottom = Math.max(...lines);
      bottom = Math.max(bottom, top + metrics.lineGap);
      // Non-standard paths may share a feeder. Keep separate matches in a column readable.
      for (const previous of positions.values()) {
        if (previous.column === match.column && top <= previous.bottom + metrics.lineGap / 2 && bottom >= previous.top) {
          const shift = previous.bottom + metrics.lineGap - top;
          top += shift;
          bottom += shift;
        }
      }
      const result = { column: match.column, x: match.column * metrics.column, top, bottom, middle: (top + bottom) / 2, slotOrder };
      positions.set(key, result);
      nextLine = Math.max(nextLine, bottom + metrics.lineGap);
      visiting.delete(key);
      return result;
    }
    // Lay out each final from its actual feeders, rather than lining every round up at the top.
    [...entries].sort((a, b) => b.column - a.column).forEach(entry => position(entry.key));
    return {
      positions,
      width: Math.max(0, ...entries.map(entry => entry.column)) * metrics.column + metrics.width + (metrics.trailing ?? metrics.column - metrics.width),
      height: Math.max(startY, ...[...positions.values()].map(p => p.bottom)) + 48
    };
  }
  function linePath(positions, connections, viewport = {}) {
    const metrics = viewport.metrics || dimensions;
    // Draw every edge in the same SVG coordinate system. Mixing CSS borders with
    // centred SVG strokes leaves a half-pixel step (and a grey seam) at the joins.
    // Snap in screen coordinates, not CSS coordinates. At fractional zoom the
    // SVG's origin and round spacing can otherwise split a vertical across pixels.
    const scale = 1 / strokeWidth(viewport.ratio);
    const pixelX = value => viewport.raw ? value : (Math.round((value + (viewport.x || 0)) * scale) + 0.5) / scale - (viewport.x || 0);
    const pixelY = value => viewport.raw ? value : (Math.round((value + (viewport.y || 0)) * scale) + 0.5) / scale - (viewport.y || 0);
    const paths = [...positions].map(position => {
      const x = pixelX(position.x), right = pixelX(position.x + metrics.width);
      return `M ${x} ${pixelY(position.top)} H ${right} V ${pixelY(position.bottom)} H ${x}`;
    });
    connections.forEach(([x1, y1, x2, y2]) => {
      const start = `M ${pixelX(x1)} ${pixelY(y1)}`;
      paths.push(pixelY(y1) === pixelY(y2)
        ? `${start} H ${pixelX(x2)}`
        : `${start} H ${pixelX((x1 + x2) / 2)} V ${pixelY(y2)} H ${pixelX(x2)}`);
    });
    return paths.join(' ');
  }
  function terminalWinnerKeys(matches, { withinSections = false } = {}) {
    const entries = Object.entries(matches);
    const followedWinners = new Set();
    entries.forEach(([, match]) => {
      match.sources.forEach(source => {
        if (source.type === 'winner' && source.match
          && (!withinSections || matches[source.match]?.section === match.section)) followedWinners.add(source.match);
      });
    });
    return entries.map(([key]) => key).filter(key => !followedWinners.has(key));
  }
  // The compiler omits unplayed bye matches. Restore their lines for a full
  // opening bracket without adding them to the canonical match/fixture state.
  function withMainDrawByes(matches, draft) {
    const depth = Math.log2(Number(draft?.size));
    if (!Number.isInteger(depth) || depth < 2 || depth > 6) return matches;
    const slots = draft.slots || {};
    const main = Object.entries(matches).filter(([, match]) => match.section === 'Main draw');
    if (!main.length) return matches;
    const byPath = new Map(main.map(([key, match]) => [match.path, [key, match]]));
    const expanded = {};
    const visit = path => {
      if (path.length === depth) return { source: slots[path] || {type: 'bye'} };
      const children = [visit(path + 'a'), visit(path + 'b')];
      const existing = byPath.get(path);
      const key = existing?.[0] || `display_bye_${path || 'final'}`;
      const sources = children.map(child => child.key
        ? {...child.source, original_match: child.source.match, match: child.key}
        : {...child.source});
      let source;
      if (existing) {
        const match = existing[1];
        expanded[key] = {...match, sources};
        source = {type: 'winner', match: key};
      } else {
        source = children.find(child => child.source.type !== 'bye')?.source || {type: 'bye'};
        const players = children.map(child => child.source.type === 'player' ? child.source.id
          : child.source.type === 'winner' ? matches[child.source.match]?.winner || null : null);
        expanded[key] = {
          section: 'Main draw', path, round: depth - path.length,
          label: ['Final', 'Semifinals', 'Quarterfinals'][path.length] || `Round of ${2 ** (path.length + 1)}`,
          sources, players, byes: children.map(child => child.source.type === 'bye'),
          winner: source.type === 'player' ? source.id : matches[source.match]?.winner || null,
          sets: [], displayOnly: true,
        };
      }
      return {key, source};
    };
    visit('');
    return {...expanded, ...Object.fromEntries(Object.entries(matches).filter(([, match]) => match.section !== 'Main draw'))};
  }
  // Restore the fixed 16/32 feed-in template's collapsed bye paths for display.
  // Match signatures must agree with the saved graph; older/different topologies
  // are left intact rather than drawing a pathway that was never generated.
  function withFeedInByes(matches, draft) {
    const size = Number(draft?.size);
    if (![16, 32].includes(size)) return matches;
    const entries = Object.entries(matches);
    const section = entries.find(([, match]) => / · Feed-in$/.test(match.section))?.[1].section;
    if (!section) return matches;
    const main = new Map(entries.filter(([, match]) => match.section === 'Main draw' && !match.displayOnly)
      .map(([key, match]) => [match.path, key]));
    const signature = sources => JSON.stringify(sources.map(source => [source.type, source.match || null, source.id || null]));
    const real = new Map(entries.filter(([, match]) => match.section === section)
      .map(([key, match]) => [signature(match.sources), [key, match]]));
    const projected = {}, used = new Set();
    let round = 0, failed = false;
    const band = depth => Array.from({length: 2 ** depth}, (_, index) => {
      const path = index.toString(2).padStart(depth, '0').replaceAll('0', 'a').replaceAll('1', 'b');
      return {source: main.has(path) ? {type: 'loser', match: main.get(path)} : {type: 'bye'}};
    });
    const player = entry => {
      if (entry.source.type === 'player') return entry.source.id;
      const match = matches[entry.source.match];
      if (!match?.winner) return null;
      return entry.source.type === 'winner' ? match.winner
        : match.players.find(id => id && Number(id) !== Number(match.winner)) || null;
    };
    const step = (survivors, incoming = null) => {
      round++;
      const pairs = incoming ? incoming.map((entry, index) => [entry, survivors[index]])
        : Array.from({length: survivors.length / 2}, (_, index) => survivors.slice(index * 2, index * 2 + 2));
      return pairs.map((pair, index) => {
        const sources = pair.map(entry => entry.key
          ? {...entry.source, original_match: entry.source.match ?? null, match: entry.key} : {...entry.source});
        const actual = pair.map(entry => entry.source);
        if (actual.every(source => source.type !== 'bye')) {
          const existing = real.get(signature(actual));
          if (!existing) { failed = true; return {source: {type: 'bye'}}; }
          const [key, match] = existing;
          used.add(key);
          projected[key] = {...match, sources, round};
          return {key, source: {type: 'winner', match: key}};
        }
        const key = `display_feed_bye_${round}_${index}`;
        const survivor = pair.find(entry => entry.source.type !== 'bye') || {source: {type: 'bye'}};
        projected[key] = {section, round, path: null, label: `Feed-in round ${round}`, sources,
          players: pair.map(player), byes: actual.map(source => source.type === 'bye'),
          winner: player(survivor), sets: [], displayOnly: true};
        return {key, source: survivor.source};
      });
    };
    const openingDepth = Math.log2(size) - 1;
    let survivors = step(band(openingDepth));
    survivors = step(survivors, band(openingDepth - 1).reverse());
    if (size === 32) {
      survivors = step(survivors);
      survivors = step(survivors, band(2));
    }
    while (survivors.length > 1) survivors = step(survivors);
    if (failed || used.size !== real.size) return matches;
    const result = {};
    let inserted = false;
    entries.forEach(([key, match]) => {
      if (match.section !== section) result[key] = match;
      else if (!inserted) { Object.assign(result, projected); inserted = true; }
    });
    return result;
  }
  // Keep crispEdges at exactly one device pixel, including fractional browser zoom.
  // A 1 CSS-pixel stroke at e.g. 125% can otherwise rasterise into two columns.
  const strokeWidth = ratio => 1 / (Number.isFinite(ratio) && ratio > 0 ? ratio : 1);
  const api = { dimensions, layout, mainSlotOrder, usesSeedLayout, linePath, terminalWinnerKeys, strokeWidth, withMainDrawByes, withFeedInByes, createMatch, createSlot, createSchedule, createLinks, createEndpoint, createIdentity, renderScene, schedulePresentation };
  if (typeof module === 'object' && module.exports) module.exports = api;
  else root.TennisBracketLayout = api;
})(typeof window === 'undefined' ? globalThis : window);
