const fs = require('node:fs'), vm = require('node:vm'), test = require('node:test'), assert = require('node:assert/strict');
const source = fs.readFileSync('public/js/flexible-monrad.js', 'utf8');
const code = source.slice(source.indexOf('  function automaticPlacement('), source.indexOf('  function clearDrag('));
function harness(size = 32, count = 32) {
  const players = Array.from({length: count}, (_, i) => ({id: i + 1, nomination: i, score: i, eligible: true}));
  const context = {config: {placement: {canUseCtr: true, players}}, state: {players: structuredClone(players)}, draft: {size, slots: {}}};
  context.assignedPath = id => Object.keys(context.draft.slots).find(path => context.draft.slots[path].type === 'player' && Number(context.draft.slots[path].id) === Number(id));
  vm.createContext(context); vm.runInContext(code, context);
  return {context, run: order => vm.runInContext(`automaticPlacement('${order}')`, context)};
}
test('nomination seeding separates top seeds and uniquely places the complete field', () => {
  const {context: c, run} = harness(); run('nomination');
  assert.equal(c.draft.slots.aaaaa.id, 1); assert.equal(c.draft.slots.baaaa.id, 2);
  assert.equal(c.draft.slots.abaaa.id, 4); assert.equal(c.draft.slots.bbaaa.id, 3);
  assert.equal(new Set(Object.values(c.draft.slots).map(p => p.id)).size, 32);
});
test('CTR sorts descending and mixed retains nomination first 16, then sorts only remaining', () => {
  const {context: c, run} = harness(); run('ctr'); assert.equal(c.draft.slots.aaaaa.id, 32);
  run('mixed'); assert.equal(c.draft.slots.aaaaa.id, 1); assert.equal(c.draft.slots.aaaab.id, 17);
  assert.equal(c.draft.slots.aaaba.id, 16); assert.equal(c.draft.slots.aaabb.id, 32);
});
test('missing CTR uses nomination then identity order; added players remain present and byes fill gaps', () => {
  const {context: c, run} = harness(8, 5); c.config.placement.players.forEach(p => p.score = null);
  c.state.players.push({id: 90, eligible: true}); run('ctr');
  const slots = Object.values(c.draft.slots); assert.equal(slots.filter(p => p.type === 'bye').length, 2);
  assert.ok(slots.some(p => p.id === 90)); assert.equal(c.draft.slots.aaa.id, 1);
});
test('ineligible and withdrawn excluded; oversize and insufficient nominations reject without replacement', () => {
  const {context: c, run} = harness(4, 5); assert.throws(() => run('nomination'), /fits all/);
  assert.equal(Object.keys(c.draft.slots).length, 0); c.state.players[4].withdrawn = true; run('nomination');
  assert.ok(!Object.values(c.draft.slots).some(p => p.id === 5));
  c.config.placement.players[0].nomination = null; assert.throws(() => run('mixed'), /nomination position/);
});
test('CTR capability is checked independently of the selector', () => {
  const {context: c, run} = harness(); c.config.placement.canUseCtr = false;
  assert.throws(() => run('ctr'), /Super Users/); run('nomination');
});
test('mixed records nomination first16 and actual CTR tail, including changed order and fallback', () => {
  const {context: c, run} = harness(); const impact = run('mixed');
  assert.equal(impact.ctrCount, 16); assert.equal(impact.changed, 16);
  assert.equal(c.draft.placement_sources[1].basis, 'nomination');
  assert.equal(c.draft.placement_sources[16].basis, 'nomination');
  assert.equal(c.draft.placement_sources[32].basis, 'ctr');
  c.config.placement.players.forEach(p => p.score = null); const fallback = run('mixed');
  assert.equal(fallback.ctrCount, 0); assert.equal(c.draft.placement_sources[17].basis, 'ctr_unavailable');
});
test('equal CTR and nomination order is recorded as CTR used without changed order', () => {
  const {context: c, run} = harness(); c.config.placement.players.forEach(p => p.score = 100 - p.id);
  const impact = run('mixed'); assert.equal(impact.ctrCount,16); assert.equal(impact.changed,0);
  assert.equal(c.draft.placement_sources[17].basis, 'ctr');
});
test('source survives reload and becomes manual after position or seed edits, without inventing legacy origin', () => {
  const {context: c, run} = harness(); run('mixed');
  c.draft = JSON.parse(JSON.stringify(c.draft)); assert.equal(vm.runInContext('placementSource(32)', c), 'ctr');
  c.draft.seeds[32] = 42; vm.runInContext('normalizePlacementSources()', c);
  assert.equal(c.draft.placement_sources[32].basis, 'manual');
  const path = c.assignedPath(31); c.draft.slots.aaaaa = c.draft.slots[path]; delete c.draft.slots[path];
  vm.runInContext('normalizePlacementSources()', c); assert.equal(c.draft.placement_sources[31].basis, 'manual');
  delete c.draft.placement_sources; assert.equal(vm.runInContext('placementSource(31)', c), 'unknown');
});
test('a manual player swap marks both placements manual and Undo restores the recorded method', () => {
  const {context:c, run} = harness(); run('mixed'); const before = structuredClone(c.draft);
  const a = c.assignedPath(31), b = c.assignedPath(32);
  [c.draft.slots[a], c.draft.slots[b]] = [c.draft.slots[b], c.draft.slots[a]];
  vm.runInContext('normalizePlacementSources()',c);
  assert.equal(c.draft.placement_sources[31].basis, 'manual'); assert.equal(c.draft.placement_sources[32].basis, 'manual');
  c.draft = before; assert.equal(vm.runInContext('placementSource(32)',c), 'ctr');
});
test('availability explains invalid and disconnected pool data instead of claiming CTR influence', () => {
  const {context: c} = harness(); c.config.placement.pool = 'orange'; c.config.placement.ctr_status = 'snapshot_unavailable';
  c.config.placement.players.forEach(p => p.score = null);
  assert.match(vm.runInContext('ctrAvailabilityText()',c), /Orange CTR: 0 of 32.*unavailable or no longer valid/);
  c.config.placement.ctr_status = 'different_components';
  assert.match(vm.runInContext('ctrAvailabilityText()',c), /do not share one comparable rating scale/);
});
test('previous-day valid CTR remains usable and carries saved-date update-pending wording', () => {
  const {context:c, run} = harness(); Object.assign(c.config.placement, {pool:'standard', ctr_status:'saved_previous', using_saved_update:true, snapshot_as_of:'2026-11-30'});
  const impact = run('mixed'); assert.equal(impact.ctrCount,16); assert.equal(impact.changed,16);
  assert.match(vm.runInContext('ctrAvailabilityText()',c), /32 of 32.*latest valid saved CTR as of 2026-11-30; update pending/);
});
test('private availability distinguishes safe specific snapshot failures without copying arbitrary text', () => {
  const {context:c} = harness(); c.config.placement.players.forEach(p => p.score = null);
  c.config.placement.ctr_status = 'snapshot_unavailable';
  const cases = {missing_snapshot:/No saved rating calculation/, policy_changed:/earlier model or policy/, unreadable_snapshot:/could not be read or validated/, publication_changed:/source publication or context changed/, read_budget:/read limit was reached/};
  for (const [issue, expected] of Object.entries(cases)) {
    c.config.placement.snapshot_issue = issue; assert.match(vm.runInContext('ctrAvailabilityText()',c),expected);
  }
  c.config.placement.snapshot_issue = 'arbitrary-private-detail';
  assert.doesNotMatch(vm.runInContext('ctrAvailabilityText()',c),/arbitrary-private-detail/);
  c.config.placement.canUseCtr = false; assert.equal(vm.runInContext('ctrAvailabilityText()',c),'');
});
