const fs = require('node:fs'), vm = require('node:vm'), test = require('node:test'), assert = require('node:assert/strict');
const source = fs.readFileSync('public/js/flexible-monrad.js', 'utf8');
const code = source.slice(source.indexOf('  function automaticPlacement('), source.indexOf('  function clearDrag('));
function harness(size = 32, count = 32) {
  const players = Array.from({length: count}, (_, i) => ({id: i + 1, nomination: i, score: i, eligible: true}));
  const context = {config: {placement: {canUseCtr: true, players}}, state: {players: structuredClone(players)}, draft: {size, slots: {}}};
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
