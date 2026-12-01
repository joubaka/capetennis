const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

test('Upcoming keeps all unplayed matches regardless of time, excluding playing and resolved matches', () => {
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
  ].map(([id, scoreState, scoreTiming]) => Object.assign(element({scoreState, scoreTiming}), {id}));
  const buttons = ['upcoming', 'outstanding', 'now', 'completed', 'all'].map(scoreFilter => element({scoreFilter}));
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
  assert.deepEqual(visible('upcoming'), ['overdue', 'future', 'unscheduled', 'waiting']);
  assert.equal(ids['score-visible-count'].textContent, 4);
  assert.deepEqual(visible('now'), ['playing']);
  assert.deepEqual(visible('outstanding'), ['overdue', 'future', 'unscheduled', 'waiting', 'playing']);
  assert.deepEqual(visible('completed'), ['completed', 'walkover', 'retired', 'voided']);
  assert.equal(visible('all').length, 9);
  cards.splice(0, 4);
  assert.deepEqual(visible('upcoming'), []);
  assert.equal(ids['score-filter-empty'].classList.contains('d-none'), false);
});
