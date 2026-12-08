const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');
const source = fs.readFileSync('public/js/flexible-monrad.js', 'utf8');
const placement = source.slice(source.indexOf('  function automaticPlacement('), source.indexOf('  function clearDrag('));

function context() {
  const players = Array.from({length: 32}, (_, index) => ({id: index + 100, name: `Player ${index + 1}`, nomination: index, score: index, eligible: true}));
  const ctx = {config: {placement: {canUseCtr: true, players}}, state: {players}, draft: {size: 32, slots: {}}, viewerSeedLimit: 'all'};
  vm.createContext(ctx);
  vm.runInContext(placement, ctx);
  return ctx;
}

test('ordinary viewers ignore saved browser seed choices while managers retain them', () => {
  const preferences = source.slice(source.indexOf('  const seedDisplayKey ='), source.indexOf('  const publicSeedsVisible ='));
  for (const canChooseSeedDisplay of [false, true]) {
    let reads = 0;
    const ctx = {config: {drawId: 1, canChooseSeedDisplay}, localStorage: {getItem() {reads++; return '0';}}};
    vm.createContext(ctx);
    vm.runInContext(preferences, ctx);
    assert.equal(vm.runInContext('viewerSeedLimit', ctx), canChooseSeedDisplay ? 0 : 'all');
    assert.equal(reads, canChooseSeedDisplay ? 1 : 0);
  }
});

test('automatic seeding stores every sorted rank by player identity, including ranks after 16', () => {
  const ctx = context();
  vm.runInContext("automaticPlacement('mixed')", ctx);
  assert.equal(Object.keys(ctx.draft.seeds).length, 32);
  assert.equal(ctx.draft.seeds[100], 1);
  assert.equal(ctx.draft.seeds[115], 16);
  assert.equal(ctx.draft.seeds[131], 17);
  assert.equal(ctx.draft.seeds[116], 32);
  assert.equal(ctx.draft.seeds[ctx.draft.slots.aaaab.id], 32, 'Seed rank is independent of bracket slot order');
});

test('seed edits reject duplicates and invalid values; swaps retain each player seed', () => {
  const ctx = context();
  vm.runInContext("automaticPlacement('nomination')", ctx);
  assert.throws(() => vm.runInContext('setPlayerSeed(100, 2)', ctx), /belongs to another player/);
  assert.throws(() => vm.runInContext('setPlayerSeed(100, 33)', ctx), /from 1 to 32/);
  vm.runInContext("setPlayerSeed(101, ''); setPlayerSeed(100, 2)", ctx);
  assert.equal(ctx.draft.seeds[100], 2);
  assert.equal(ctx.draft.seeds[101], undefined);
  const before = JSON.stringify(ctx.draft.seeds);
  Object.assign(ctx, {
    allowedStart: () => true,
    assignedPath: id => Object.keys(ctx.draft.slots).find(path => Number(ctx.draft.slots[path].id) === Number(id)),
    descendants: () => [], mutate: fn => {fn(); return true;},
    $: () => ({close() {}}), message() {}, selectedPlayer: null,
  });
  const move = source.slice(source.indexOf('  function place('), source.indexOf('  function automaticPlacement('));
  vm.runInContext(move + "\nplace(100, 'baaaa', true);", ctx);
  assert.equal(ctx.draft.slots.baaaa.id, 100);
  assert.equal(JSON.stringify(ctx.draft.seeds), before);
});

test('names and linked public identities show compact seed suffixes only when projected', () => {
  const ctx = context();
  ctx.draft.seeds = {100: 24};
  const node = (tag, className, text = '') => ({
    tag, className, children: [], value: text, dataset: {},
    append(...children) {this.children.push(...children);},
    set textContent(value) {this.value = value;},
    get textContent() {return this.value + this.children.map(child => typeof child === 'string' ? child : child.textContent).join('');},
    setAttribute() {},
  });
  const doc = {createTextNode: text => text, createElement: tag => node(tag, '')};
  const layout = require('../../public/js/tennis-bracket-layout.js');
  Object.assign(ctx, {el: node, window: {}, bracketLayout:{createIdentity:(player, extra)=>layout.createIdentity(player,extra,doc)}, document: doc, assignedPath: () => null});
  const identity = source.slice(source.indexOf('  const seedSuffix ='), source.indexOf('  const roundName ='));
  vm.runInContext(identity, ctx);
  assert.equal(vm.runInContext('name(100)', ctx), 'Player 1 [24]');
  assert.equal(vm.runInContext('playerNameNode(100).children[0].className', ctx), 'fm-player-name-text');
  assert.equal(vm.runInContext('playerNameNode(100).children[1].className', ctx), 'fm-player-seed');
  ctx.config.readOnly = true;
  ctx.state.players[0].profiles = [{name: 'Player 1', url: '/fictional-profile'}];
  assert.equal(vm.runInContext('playerNameNode(100).textContent', ctx), 'Player 1 [24]');
  for (const limit of [0, 4, 8, 23]) {
    ctx.viewerSeedLimit = limit;
    assert.equal(vm.runInContext('playerNameNode(100).textContent', ctx), 'Player 1');
  }
  ctx.viewerSeedLimit = 24;
  assert.equal(vm.runInContext('playerNameNode(100).textContent', ctx), 'Player 1 [24]');
  ctx.viewerSeedLimit = 'all';
  delete ctx.draft.seeds;
  assert.equal(vm.runInContext('playerNameNode(100).textContent', ctx), 'Player 1');
});

test('public visibility changes preserve unsaved placements, seeds and Undo history', async () => {
  const ctx = context();
  vm.runInContext("automaticPlacement('nomination')", ctx);
  const before = JSON.stringify(ctx.draft);
  let handler, calls = 0;
  Object.assign(ctx, {
    busy: false, dirty: true, history: [{size: 4, slots: {}}],
    $: () => ({addEventListener(event, callback) {handler = callback;}}),
    render() {}, message() {},
    request: async () => {calls++; return {revision: 2, draft: {slots: {}, seeds: {}, show_seeds_publicly: true}};},
  });
  ctx.state.revision = 1;
  ctx.config.canConfigureSeedVisibility = true;
  ctx.config.urls = {seedVisibility: '/fictional-seed-visibility'};
  const control = source.slice(source.indexOf("  $('fm-public-seeds')?.addEventListener"), source.indexOf("  $('fm-remove').addEventListener"));
  vm.runInContext(control, ctx);
  await handler({target: {checked: true}});
  const after = JSON.parse(JSON.stringify(ctx.draft));
  delete after.show_seeds_publicly;
  assert.deepEqual(after, JSON.parse(before));
  assert.equal(ctx.draft.show_seeds_publicly, true);
  assert.equal(ctx.dirty, true);
  assert.equal(ctx.history.length, 1);
  assert.equal(ctx.state.revision, 2);
  ctx.state.revision = 0;
  await handler({target: {checked: false}});
  assert.equal(calls, 1, 'Unsaved first drafts require an explicit Save draft');
});

test('Undo and bracket-size reset cannot reverse the persisted visibility switch', () => {
  const ctx = context();
  let handler;
  Object.assign(ctx, {
    history: [{size: 32, slots: {}, show_seeds_publicly: false}],
    $: () => ({addEventListener(event, callback) {handler = callback;}}),
    editable: () => true, render() {}, message() {}, mutate: fn => fn(),
  });
  ctx.state.draft = {show_seeds_publicly: true};
  vm.runInContext(source.slice(source.indexOf('  const publicSeedsVisible ='), source.indexOf('  const seedSuffix =')), ctx);
  const undo = source.slice(source.indexOf("  $('fm-undo').addEventListener"), source.indexOf("  $('fm-auto-place')?.addEventListener"));
  vm.runInContext(undo, ctx);
  handler();
  assert.equal(ctx.draft.show_seeds_publicly, false);
  assert.equal(vm.runInContext('publicSeedsVisible()', ctx), true);
  const resize = source.slice(source.indexOf("  $('fm-size').addEventListener"), source.indexOf("  $('fm-byes').addEventListener"));
  vm.runInContext(resize, ctx);
  handler({target: {value: 16}});
  assert.equal(ctx.draft.size, 16);
  assert.equal(vm.runInContext('publicSeedsVisible()', ctx), true);
});
