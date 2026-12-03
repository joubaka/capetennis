const { test } = require('node:test');
const assert = require('node:assert/strict');
const { layout, mainSlotOrder, usesSeedLayout, dimensions, linePath, terminalWinnerKeys, strokeWidth, withMainDrawByes } = require('../../public/js/tennis-bracket-layout.js');
const direct = () => ({ type: 'player' });
const feeder = match => ({ type: 'winner', match });

test('legacy manually arranged paths retain their original orientation while established automatic layout survives edits', () => {
  const draft={size:4,slots:{aa:{type:'player',id:1},ab:{type:'player',id:4},ba:{type:'player',id:2},bb:{type:'player',id:3}}};
  assert.equal(usesSeedLayout(draft),false);
  draft.seeds={1:1,2:2,3:3,4:4};
  assert.equal(usesSeedLayout(draft),false,'Seeds alone cannot infer historical automatic layout');
  draft.placement_sources=Object.fromEntries(Object.entries(draft.slots).map(([path,slot])=>[slot.id,{basis:'nomination',seed:slot.id,path}]));
  assert.equal(usesSeedLayout(draft),true);
  draft.seed_layout=true;
  draft.placement_sources[1].basis='manual';
  [draft.slots.aa,draft.slots.bb]=[draft.slots.bb,draft.slots.aa];
  assert.equal(usesSeedLayout(draft),true,'An intentional swap does not reverse the entire scene');
});

test('all horizontal and vertical edges align to physical pixel centres after zoom and scrolling', () => {
  for (const ratio of [0.8, 1, 1.125, 1.25, 1.5, 2]) {
    for (const origin of [{ x: 313.888885, y: -338.777771 }, { x: -127.3, y: 45.6 }]) {
      const path = linePath([{ x: 260, top: 96, bottom: 224 }], [[220, 96, 260, 96]], { ratio, ...origin });
      let axis = 'x';
      for (const token of path.split(' ')) {
        if (token === 'M' || token === 'H') { axis = 'x'; continue; }
        if (token === 'V') { axis = 'y'; continue; }
        const physical = (Number(token) + origin[axis]) * ratio;
        assert.ok(Math.abs(physical - (Math.round(physical - 0.5) + 0.5)) < 0.000001);
        axis = 'y';
      }
    }
  }
});

test('fractional zoom never expands a bracket stroke into two device pixels', () => {
  for (const ratio of [0.8, 1, 1.125, 1.25, 1.5, 1.75, 2, 2.5]) {
    assert.equal(strokeWidth(ratio) * ratio, 1);
  }
  assert.equal(strokeWidth(undefined), 1);
  assert.equal(strokeWidth(0), 1);
});

test('bracket edges and connectors share one pixel-aligned stroke at each join', () => {
  const positions = [
    { x: 0, top: 64, bottom: 128 },
    { x: 260, top: 96, bottom: 224 }
  ];
  const path = linePath(positions, [[220, 96, 260, 96]]);
  assert.equal(path, 'M 0.5 64.5 H 220.5 V 128.5 H 0.5 M 260.5 96.5 H 480.5 V 224.5 H 260.5 M 220.5 96.5 H 260.5');
});

test('custom-path elbows use the same pixel alignment as bracket edges', () => {
  assert.equal(linePath([], [[220, 96.25, 520, 128.25]]), 'M 220.5 96.5 H 370.5 V 128.5 H 520.5');
});

test('every winner without a follow-up match is a terminal bracket endpoint', () => {
  const matches = {
    main_1: { sources: [direct(), direct()] },
    main_final: { sources: [feeder('main_1'), direct()] },
    place_3_4: { sources: [{ type: 'loser', match: 'main_final' }, direct()] },
    place_7_9_first: { sources: [direct(), direct()] },
    place_7_9_final: { sources: [feeder('place_7_9_first'), direct()] }
  };
  assert.deepEqual(terminalWinnerKeys(matches), ['main_final', 'place_3_4', 'place_7_9_final']);
});

test('a visible section keeps its winner ending line when its winner feeds a different section', () => {
  const matches = {
    main_a: {section: 'Main draw', sources: [direct(), direct()]},
    main_final: {section: 'Main draw', sources: [feeder('main_a'), direct()]},
    third: {section: 'Positions 3–4', sources: [{type: 'loser', match: 'main_a'}, direct()]},
    gold_a: {section: 'Positions 5–16 · Feed-in', sources: [direct(), direct()]},
    gold_final: {section: 'Positions 5–16 · Feed-in', sources: [feeder('gold_a'), direct()]},
    challenge_2: {section: 'Challenge play-offs', sources: [{type: 'loser', match: 'main_final'}, feeder('third')]},
    challenge_4: {section: 'Challenge play-offs', sources: [{type: 'loser', match: 'third'}, feeder('gold_final')]}
  };
  assert.deepEqual(terminalWinnerKeys(matches), ['main_final', 'challenge_2', 'challenge_4']);
  assert.deepEqual(terminalWinnerKeys(matches, {withinSections: true}), ['main_final', 'third', 'gold_final', 'challenge_2', 'challenge_4']);
  // The ending line uses exactly the same thin, orthogonal path generator as playoffs.
  assert.equal(linePath([], [[220, 96, 340, 96]], {raw: true}), 'M 220 96 H 340');
});

test('standard bracket centres later rounds on their actual feeders', () => {
  const entries = [
    { key: 'a', column: 0, sources: [direct(), direct()] },
    { key: 'b', column: 0, sources: [direct(), direct()] },
    { key: 'final', column: 1, sources: [feeder('a'), feeder('b')] }
  ];
  const { positions, height, width } = layout(entries);
  assert.equal(positions.get('final').top, positions.get('a').middle);
  assert.equal(positions.get('final').bottom, positions.get('b').middle);
  assert.equal(width, dimensions.column * 2);
  assert.ok(height > positions.get('b').bottom);
  assert.deepEqual(layout(entries.slice().reverse()).positions.get('final'), positions.get('final'));
});

test('mirroring a lower subtree puts its first canonical entrant at the outside bottom', () => {
  const entries = [
    {key:'a', column:0, sources:[direct(), direct()], slotOrder:[0,1]},
    {key:'ba', column:0, sources:[direct(), direct()], slotOrder:[1,0]},
    {key:'bb', column:0, sources:[direct(), direct()], slotOrder:[0,1]},
    {key:'b', column:1, sources:[feeder('ba'), feeder('bb')], slotOrder:[1,0]},
    {key:'final', column:2, sources:[feeder('a'), feeder('b')]}
  ];
  const before = JSON.stringify(entries), {positions} = layout(entries);
  assert.ok(positions.get('a').top < positions.get('bb').top);
  assert.ok(positions.get('bb').bottom < positions.get('ba').top);
  assert.equal(positions.get('b').bottom, positions.get('ba').middle);
  assert.equal(positions.get('b').top, positions.get('bb').middle);
  assert.deepEqual(positions.get('ba').slotOrder, [1,0]);
  assert.equal(JSON.stringify(entries), before);
});

test('every main subtree distributes all sixteen and thirty-two seeds in conventional bands', () => {
  const expected = {
    16:[1,16,9,8,5,12,13,4,3,14,11,6,7,10,15,2],
    32:[1,32,17,16,9,24,25,8,5,28,21,12,13,20,29,4,3,30,19,14,11,22,27,6,7,26,23,10,15,18,31,2]
  };
  for (const size of [16,32]) {
    let seeds=[1,2];
    while(seeds.length<size)seeds=seeds.flatMap(seed=>[seed,seeds.length*2+1-seed]);
    const depth=Math.log2(size), entries=[];
    const visit=path=>{
      if(path.length===depth)return direct();
      const sources=['a','b'].map(side=>{const child=path+side;return child.length===depth?direct():(visit(child),feeder(child));});
      entries.push({key:path,column:depth-path.length-1,sources,slotOrder:mainSlotOrder(path)});
    };
    visit('');
    const {positions}=layout(entries);
    const visible=entries.filter(entry=>entry.column===0).flatMap(entry=>entry.slotOrder.map((slot,index)=>({
      seed:seeds[parseInt((entry.key+(slot?'b':'a')).replaceAll('a','0').replaceAll('b','1'),2)],
      y:index?positions.get(entry.key).bottom:positions.get(entry.key).top
    }))).sort((a,b)=>a.y-b.y).map(row=>row.seed);
    assert.deepEqual(visible,expected[size]);
    assert.deepEqual(visible.filter(seed=>seed<=4),[1,4,3,2]);
    assert.deepEqual(visible.filter(seed=>seed<=8),[1,8,5,4,3,6,7,2]);
  }
});

test('direct later-round entry consumes one line without inventing a qualifying match', () => {
  const { positions } = layout([
    { key: 'qualifier', column: 0, sources: [direct(), direct()] },
    { key: 'final', column: 1, sources: [direct(), feeder('qualifier')] }
  ]);
  assert.equal(positions.size, 2);
  assert.equal(positions.get('final').bottom, positions.get('qualifier').middle);
  assert.ok(positions.get('final').top < positions.get('qualifier').top);
});

test('placement sources outside a section retain independent readable positions', () => {
  const result = layout([
    { key: 'placement', column: 0, sources: [{ type: 'loser', match: 'elsewhere' }, direct()] }
  ], 400);
  assert.equal(result.positions.get('placement').top, 400);
  assert.equal(result.positions.get('placement').bottom, 464);
  assert.equal(result.height, 512);
});

test('64-player draw fits every match in its full-height bounds without same-round overlap', () => {
  const entries = [];
  for (let column = 0; column < 6; column++) {
    for (let i = 0; i < 32 / 2 ** column; i++) {
      entries.push({ key: `${column}-${i}`, column, sources: column ? [feeder(`${column - 1}-${i * 2}`), feeder(`${column - 1}-${i * 2 + 1}`)] : [direct(), direct()] });
    }
  }
  const { positions, height } = layout(entries);
  assert.equal(positions.size, 63);
  for (let column = 0; column < 6; column++) {
    const round = [...positions.values()].filter(p => p.column === column).sort((a, b) => a.top - b.top);
    round.forEach((p, index) => {
      assert.ok(p.bottom < height);
      if (index) assert.ok(p.top - dimensions.slotHeight > round[index - 1].bottom);
    });
  }
});

function feedInMain(size, byePaths) {
  const slots = {}, matches = {};
  const depth = Math.log2(size);
  let id = 0, number = 0;
  const visit = path => {
    if (path.length === depth) return slots[path] = byePaths.includes(path) ? {type: 'bye'} : {type: 'player', id: ++id};
    const sources = [visit(path + 'a'), visit(path + 'b')];
    if (sources[0].type === 'bye') return sources[1];
    if (sources[1].type === 'bye') return sources[0];
    const key = `main_${path || 'final'}`;
    matches[key] = {section: 'Main draw', path, round: depth - path.length, sources,
      number: ++number, id: number, players: sources.map(source => source.id || null), winner: null, sets: []};
    return feeder(key);
  };
  visit('');
  return {matches, draft: {size, slots}};
}

test('12 players in a 16-slot feed-in draw display every opening player and bye without changing fixtures', () => {
  const {matches, draft} = feedInMain(16, ['aaab', 'abab', 'baab', 'bbab']);
  matches.feed_1 = {section: 'Positions 5–12 · Feed-in', sources: [{type: 'loser', match: 'main_aaa'}, direct()]};
  const before = JSON.stringify(matches);
  const displayed = withMainDrawByes(matches, draft);
  const main = Object.entries(displayed).filter(([, match]) => match.section === 'Main draw');
  assert.equal(main.length, 15);
  assert.equal(main.filter(([, match]) => match.round === 1).length, 8);
  assert.equal(main.filter(([, match]) => match.displayOnly).length, 4);
  assert.equal(main.filter(([, match]) => match.round === 1).flatMap(([, match]) => match.byes || []).filter(Boolean).length, 4);
  assert.equal(main.filter(([, match]) => match.round === 1).flatMap(([, match]) => match.players).filter(Boolean).length, 12);
  assert.equal(JSON.stringify(matches), before);
  assert.equal(displayed.feed_1, matches.feed_1);
  for (const [key, match] of Object.entries(matches).filter(([, match]) => match.section === 'Main draw')) {
    assert.equal(displayed[key].id, match.id);
    assert.equal(displayed[key].number, match.number);
    assert.deepEqual(displayed[key].players, match.players);
  }
  const result = layout(main.map(([key, match]) => ({key, column: match.round - 1, sources: match.sources})));
  const opening = main.filter(([, match]) => match.round === 1).map(([key]) => result.positions.get(key)).sort((a, b) => a.top - b.top);
  opening.forEach((position, index) => {
    assert.equal(position.bottom - position.top, dimensions.lineGap);
    if (index) assert.ok(position.top > opening[index - 1].bottom);
  });
  assert.deepEqual(terminalWinnerKeys(displayed, {withinSections: true}).filter(key => !displayed[key].displayOnly || displayed[key].path === ''), ['main_final', 'feed_1']);
});

test('sparse feed-in draws keep both-bye branches explicit and retain original winner source labels', () => {
  const {matches, draft} = feedInMain(8, ['aaa', 'aab', 'aba', 'abb', 'baa']);
  const displayed = withMainDrawByes(matches, draft);
  assert.equal(Object.keys(displayed).length, 7);
  assert.ok(displayed.display_bye_a.byes.every(Boolean));
  assert.ok(displayed.display_bye_aa.byes.every(Boolean));
  assert.equal(displayed.display_bye_final.sources[1].match, 'main_b');
  assert.equal(displayed.display_bye_final.sources[1].original_match, 'main_b');
  assert.equal(displayed.display_bye_final.winner, null);
  assert.deepEqual(terminalWinnerKeys(displayed, {withinSections: true}).filter(key => !displayed[key].displayOnly || displayed[key].path === ''), ['display_bye_final']);
  matches.main_b.winner = 2;
  const resolved = withMainDrawByes(matches, draft).display_bye_final;
  assert.equal(resolved.winner, 2);
  assert.deepEqual(resolved.players, [null, 2]);
  assert.deepEqual(matches.main_b.players, [1, null]);
});
