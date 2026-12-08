const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../resources/views/backend/event/partials/setup-field.blade.php'), 'utf8');
const choices = {
  families: {
    individual: { default: 1 }, team: { default: 3 }, selection: { default: 5 },
    interprovincial: { default: 13 }, masters: { default: 14 }, camp: { default: 2 }, 'parent-child': { default: 9 },
  },
  membership: { 1: 'individual', 2: 'camp', 3: 'team', 4: 'team', 5: 'selection', 6: 'advanced', 7: 'team', 8: 'team', 9: 'parent-child', 12: 'advanced', 13: 'interprovincial', 14: 'masters' },
};

function element(properties = {}) {
  const handlers = {};
  return Object.assign({
    hidden: false, disabled: false, checked: false, required: false,
    addEventListener(type, handler) { (handlers[type] ||= []).push(handler); },
    dispatchEvent(event) { for (const handler of handlers[event.type] || []) handler(event); },
  }, properties);
}

function select(options, value) {
  const control = element({ options });
  let current = String(value);
  Object.defineProperty(control, 'value', { get: () => current, set: next => { current = String(next); } });
  Object.defineProperty(control, 'selectedIndex', { get: () => options.findIndex(option => option.value === current) });
  return control;
}

function setup(selected) {
  const canonical = select(Object.keys(choices.membership).map(value => ({ value, dataset: { setupDescription: `Description ${value}` } })), selected);
  const family = select([...Object.keys(choices.families), 'advanced'].map(value => ({ value })), '');
  family.disabled = true;
  const controls = {
    setup: canonical, 'setup-family': family, 'setup-preset': element(),
    'setup-preset-label': element(), 'setup-advanced': element(), 'setup-help': element(),
    'setup-family-controls': element({ hidden: true }), 'setup-advanced-controls': element({ hidden: true }),
  };
  const script = source.match(/<script>([\s\S]*?)<\/script>/)[1].replace(/@json\(([^)]+)\)/g, (_, expression) => {
    if (expression === '$setupChoices') return JSON.stringify(choices);
    if (expression === '$setupRequired ?? true') return 'true';
    if (expression === '$setupHelpId') return '"setup-help"';
    if (expression === '$setupEmptyHelp') return '"Choose an event setup"';
    const match = expression.match(/^\$setupId(?:\.'([^']+)')?$/);
    assert.ok(match, `Unknown Blade expression ${expression}`);
    return JSON.stringify(`setup${match[1] || ''}`);
  });
  vm.runInNewContext(script, {
    document: { getElementById: id => controls[id] },
    Event: class { constructor(type, options) { this.type = type; this.bubbles = options?.bubbles; } },
  });
  return controls;
}

test('ordinary creation has one Individual family and submits canonical ID 1', () => {
  const ui = setup(1);
  assert.equal(ui['setup-family'].value, 'individual');
  assert.equal(ui.setup.value, '1');
  assert.equal(ui['setup-preset'].hidden, true);
  assert.equal(ui['setup-family'].disabled, false);
  assert.equal(ui['setup-family-controls'].hidden, false);
  assert.equal(ui['setup-family'].options.find(option => option.value === 'advanced').hidden, true);
  assert.equal(ui['setup-help'].textContent, 'Description 1');
});

test('Team family and school presets dispatch the exact canonical IDs once', () => {
  const ui = setup(1);
  const saves = [];
  ui.setup.addEventListener('change', () => saves.push(ui.setup.value));
  ui['setup-family'].value = 'team';
  ui['setup-family'].dispatchEvent({ type: 'change' });
  assert.equal(ui.setup.value, '3');
  assert.equal(ui['setup-preset'].hidden, false);
  assert.equal(ui['setup-preset-label'].textContent, 'Team preset');
  assert.deepEqual(ui.setup.options.filter(option => !option.hidden).map(option => option.value), ['3', '4', '7', '8']);
  for (const id of ['4', '7', '8']) {
    ui.setup.value = id;
    ui.setup.dispatchEvent({ type: 'change' });
    assert.equal(ui['setup-family'].value, 'team');
    assert.equal(ui.setup.value, id);
  }
  assert.deepEqual(saves, ['3', '4', '7', '8']);
});

test('legacy selection is retained and Advanced toggle never remaps it', () => {
  const ui = setup(6);
  assert.equal(ui.setup.value, '6');
  assert.equal(ui['setup-family'].value, 'advanced');
  assert.equal(ui['setup-advanced'].checked, true);
  assert.equal(ui['setup-preset'].hidden, false);
  let saves = 0;
  ui.setup.addEventListener('change', () => saves++);
  ui['setup-advanced'].checked = false;
  ui['setup-advanced'].dispatchEvent({ type: 'change' });
  assert.equal(ui.setup.value, '6');
  assert.equal(ui['setup-advanced'].checked, true);
  assert.equal(saves, 0);
});

test('assistant updates synchronize families and expose explicit legacy choices without remapping', () => {
  const ui = setup(1);
  for (const [id, expected] of [['13', 'interprovincial'], ['4', 'team'], ['6', 'advanced'], ['1', 'individual']]) {
    ui.setup.value = id;
    ui.setup.dispatchEvent({ type: 'change' });
    assert.equal(ui['setup-family'].value, expected);
    assert.equal(ui.setup.value, id);
    assert.equal(ui['setup-help'].textContent, `Description ${id}`);
  }
});

test('no-script fallback keeps canonical selection visible and family disabled', () => {
  assert.match(source, /id="\{\{ \$setupId \}\}-family-controls" hidden/);
  assert.match(source, /id="\{\{ \$setupId \}\}-family"[^>]*disabled/);
  assert.match(source, /id="\{\{ \$setupId \}\}-preset" class="mt-3">/);
  assert.equal((source.match(/name="eventType"/g) || []).length, 1);
});
