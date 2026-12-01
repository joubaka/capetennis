const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/assets/js/roundrobin-public.js', 'utf8');
const startup = source.slice(source.indexOf("    const tabs = {'oop-tab'"), source.lastIndexOf('  });'));

function navigation(defaultTab, hash) {
  const clicks = [];
  const listeners = {};
  const elements = Object.fromEntries(['oop-tab', 'standings-tab', 'main-bracket-tab', 'matrix-pane'].map(id => [id, {
    open: false,
    click() { clicks.push(id); },
    addEventListener(name, handler) { listeners[id] = handler; },
  }]));
  const window = {location: {hash}, addEventListener(name, handler) { listeners[name] = handler; }};
  vm.runInNewContext(startup, {
    $app: {data: () => defaultTab}, window,
    document: {getElementById: id => elements[id]},
    history: {replaceState(a, b, value) {window.location.hash = value;}},
  });
  return {clicks, window, listeners, elements};
}

test('generic View draw and bare links follow the current draw stage', () => {
  for (const hash of ['', '#draw']) {
    assert.deepEqual(navigation('playoffs', hash).clicks, ['main-bracket-tab']);
    assert.deepEqual(navigation('standings', hash).clicks, ['standings-tab']);
  }
});

test('explicit panels override stage and tab switching retains the URL', () => {
  for (const [hash, id] of [['#standings', 'standings-tab'], ['#matrix', 'standings-tab'], ['#fixtures', 'oop-tab'], ['#schedule', 'oop-tab'], ['#playoffs', 'main-bracket-tab'], ['#main-bracket', 'main-bracket-tab']]) {
    assert.deepEqual(navigation('playoffs', hash).clicks, [id]);
  }
  const state = navigation('playoffs', '#draw');
  state.listeners['standings-tab']();
  assert.equal(state.window.location.hash, '#standings');
  state.listeners.hashchange();
  assert.equal(state.clicks.at(-1), 'standings-tab');
  assert.equal(navigation('playoffs', '#matrix').elements['matrix-pane'].open, true);
});
