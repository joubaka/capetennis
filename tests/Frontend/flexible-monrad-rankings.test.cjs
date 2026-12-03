const fs = require('node:fs'), vm = require('node:vm'), test = require('node:test'), assert = require('node:assert/strict');
const source = fs.readFileSync('public/js/flexible-monrad.js', 'utf8');
const functions = source.slice(source.indexOf('  function automaticPlacement('), source.indexOf('  function setPlayerSeed('));
function harness() {
  const players = Array.from({length: 40}, (_, i) => ({id: i + 1, name: `Player ${i + 1}`, nomination: i, score: i, eligible: true}));
  const c = {state: {players: structuredClone(players)}, config: {placement: {canUseCtr: true, pool: 'orange', players}}, draft: {size: 64, slots: {}, seeds: {}}, history: [], dirty: false};
  vm.createContext(c); vm.runInContext(functions, c);
  return {c, rows: view => vm.runInContext(`placementRankingRows('${view}')`, c)};
}
test('top 16 and full views share placement ordering, include fields larger than32 and never edit draft', () => {
  const {c, rows} = harness(); const before = JSON.stringify({draft: c.draft, history: c.history, dirty: c.dirty});
  assert.equal(rows('top16').length, 16); assert.equal(rows('top16')[15].id, 16);
  assert.equal(rows('nomination').length, 40); assert.equal(rows('ctr')[0].id, 40);
  const ctrIds = rows('ctr').map(row => row.id);
  vm.runInContext("automaticPlacement('ctr')", c);
  assert.deepEqual(Array.from(ctrIds), Object.entries(c.draft.seeds).sort((a,b) => a[1]-b[1]).map(([id]) => Number(id)));
  c.draft = {size:64, slots:{}, seeds:{}};
  assert.equal(JSON.stringify({draft: c.draft, history: c.history, dirty: c.dirty}), before);
});
test('missing CTR or nomination is unranked, added players visible, withdrawn and ineligible omitted', () => {
  const {c, rows} = harness(); c.config.placement.players[0].score = null;
  c.config.placement.players[1].nomination = null;
  c.state.players[2].eligible = false; c.state.players[3].withdrawn = true;
  c.state.players.push({id:99, name:'Added player', eligible:true});
  assert.equal(rows('ctr').find(row => row.id === 1).position, null);
  assert.equal(rows('nomination').find(row => row.id === 2).position, null);
  assert.equal(rows('ctr').find(row => row.id === 99).score, null);
  assert.ok(!rows('nomination').some(row => row.id === 3 || row.id === 4));
});
test('CTR ranking view independently rejects an actor without the CTR capability', () => {
  const {c, rows} = harness(); c.config.placement.canUseCtr = false;
  assert.equal(rows('nomination').length,40); assert.throws(() => rows('ctr'), /Super Users/);
});
test('rendering labels the exact pool and suggested scores, uses text nodes, and does not mutate draft', () => {
  const {c} = harness(); c.config.placement.players[39].rating_label = 'Suggested CTR';
  Object.assign(c.config.placement, {using_saved_update: true, snapshot_as_of: '2026-11-30'});
  c.config.placement.players[39].rating_explanation = 'Limited evidence';
  c.state.players[39].name = '<script>unsafe name</script>';
  const nodes = {};
  const el = (tag, className, textContent = '') => ({tag, className, textContent, children:[], append(...children){this.children.push(...children);}, replaceChildren(){this.children=[];}, classList:{toggle(){}}});
  c.el = el; c.$ = id => nodes[id] ||= el('div'); nodes['fm-rankings-view'] = {...el('select'), value:'ctr'};
  const before = JSON.stringify(c.draft); vm.runInContext('renderPlacementRankings()', c);
  assert.match(nodes['fm-rankings-caption'].textContent, /Orange CTR.*40 players/);
  assert.match(nodes['fm-rankings-body'].children[0].children[2].textContent, /39.0 · Suggested CTR/);
  assert.equal(nodes['fm-rankings-body'].children[0].children[1].textContent, '<script>unsafe name</script>');
  assert.equal(nodes['fm-rankings-body'].children[0].children[2].title, 'Limited evidence');
  assert.match(nodes['fm-rankings-note'].textContent, /latest valid saved CTR as of 2026-11-30; update pending/);
  assert.equal(JSON.stringify(c.draft), before);
  c.config.placement.players[0].nomination_position = 17;
  nodes['fm-rankings-view'].value = 'nomination'; vm.runInContext('renderPlacementRankings()', c);
  assert.equal(nodes['fm-rankings-body'].children[0].children[0].textContent, 1);
  assert.equal(nodes['fm-rankings-body'].children[0].children[2].textContent, '17');
  assert.equal(nodes['fm-rankings-body'].children[1].children[2].textContent, 'Not recorded');
  c.config.placement.nomination_source = 'saved_private_roster';
  vm.runInContext('renderPlacementRankings()', c);
  assert.match(nodes['fm-rankings-note'].textContent, /saved selected list on the nominations page/);
  assert.match(nodes['fm-rankings-note'].textContent, /changes not yet published/);
  assert.match(nodes['fm-rankings-note'].textContent, /Existing draw positions and seeds stay unchanged/);
  assert.equal(JSON.stringify(c.draft), before);
});
