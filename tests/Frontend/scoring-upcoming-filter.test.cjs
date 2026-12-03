const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

test('completion filters include delayed, unscheduled and playing matches without using the clock', () => {
  const source = fs.readFileSync(path.resolve(__dirname, '../../resources/views/frontend/scoring/workspace.blade.php'), 'utf8');
  const start = source.indexOf('  function applyScoreFilter(');
  const end = source.indexOf('\n  }', start) + 4;
  function element(dataset = {}) {
    const classes = new Set();
    return {dataset, textContent: '', setAttribute() {}, classList: {
      toggle(name, enabled) { if (enabled) classes.add(name); else classes.delete(name); },
      contains(name) { return classes.has(name); }
    }};
  }
  const cards = [
    ['overdue', 'outstanding', 'past'], ['future', 'outstanding', 'upcoming'],
    ['unscheduled', 'outstanding', 'unscheduled'], ['waiting', 'outstanding', 'past'],
    ['playing', 'playing', 'unscheduled'], ['completed', 'completed', 'completed'],
    ['walkover', 'completed', 'completed'], ['retired', 'completed', 'completed'],
    ['voided', 'completed', 'completed']
  ].map(([id, scoreState, scoreTiming]) => Object.assign(element({scoreState, scoreTiming, scoreUnscheduled: id === 'unscheduled' ? 'true' : 'false'}), {id}));
  const buttons = ['uncompleted', 'unscheduled', 'completed', 'all'].map(scoreFilter => element({scoreFilter}));
  assert.deepEqual([...source.matchAll(/data-score-filter="([^"]+)"/g)].map(match => match[1]), ['uncompleted', 'completed', 'all', 'unscheduled']);
  const ids = Object.fromEntries(['score-visible-count', 'score-visible-label', 'score-filter-empty'].map(id => [id, element()]));
  const context = vm.createContext({document: {
    querySelectorAll(selector) { return selector === '[data-score-filter]' ? buttons : cards; },
    getElementById(id) { return ids[id]; }
  }});
  vm.runInContext(source.slice(start, end), context);
  function visible(filter) {
    context.applyScoreFilter(filter, false);
    return cards.filter(card => !card.classList.contains('d-none')).map(card => card.id);
  }
  assert.deepEqual(visible('uncompleted'), ['overdue', 'future', 'unscheduled', 'waiting', 'playing']);
  assert.equal(ids['score-visible-count'].textContent, 5);
  assert.equal(ids['score-visible-label'].textContent, 'uncompleted matches');
  // A scheduled match playing now has timing=unscheduled in the legacy timing
  // classification; only the explicit absence of a booking belongs here.
  assert.deepEqual(visible('unscheduled'), ['unscheduled']);
  const prerequisiteSource = fs.readFileSync(path.resolve(__dirname, '../../resources/views/frontend/scoring/unscheduled-prerequisites.blade.php'), 'utf8');
  assert.match(prerequisiteSource, /data-score-unscheduled="true"/);
  assert.equal(source.includes('data-unscheduled-prerequisites'), false);
  cards[3].dataset.scoreUnscheduled = 'true';
  assert.deepEqual(visible('unscheduled'), ['unscheduled', 'waiting']);
  assert.deepEqual(visible('completed'), ['completed', 'walkover', 'retired', 'voided']);
  assert.equal(visible('all').length, 9);
  cards.splice(0, 5);
  assert.deepEqual(visible('uncompleted'), []);
  assert.equal(ids['score-filter-empty'].classList.contains('d-none'), false);
});

test('admin fixture filters use canonical completion rather than a score string or schedule', () => {
  for (const file of ['resources/js/admin/roundrobin/oop.js', 'public/assets/js/admin/roundrobin/oop.js']) {
    const source = fs.readFileSync(path.resolve(__dirname, '../..', file), 'utf8');
    const start = source.indexOf('  function matches(f)');
    const end = source.indexOf('\n  function render()', start);
    let status = 'uncompleted';
    const context = vm.createContext({$: selector => ({val: () => selector === '#rr-ops-status' ? status : ''})});
    vm.runInContext(source.slice(start, end), context);
    const rows = [
      {id: 'playing-with-partial-score', score: '6-4', completed: false, time: '2000-01-01'},
      {id: 'future', score: '', completed: false, time: '2099-01-01'},
      {id: 'walkover-without-sets', score: '', completed: true},
      {id: 'voided', score: '', completed: true},
      {id: 'finished', score: '6-4 6-3', completed: true}
    ];
    const visible = () => rows.filter(row => context.matches(row)).map(row => row.id);
    assert.deepEqual(visible(), ['playing-with-partial-score', 'future']);
    status = 'completed';
    assert.deepEqual(visible(), ['walkover-without-sets', 'voided', 'finished']);
    status = 'all';
    assert.equal(visible().length, 5);
  }
});
