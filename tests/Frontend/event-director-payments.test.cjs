const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function fixture(mode = 'partial') {
  const handlers = {};
  const checkbox = { checked: true, disabled: false };
  const excess = { hidden: false, querySelector: () => checkbox };
  const output = { replaceChildren() {}, textContent: '' };
  const panel = { querySelectorAll: () => [], querySelector: () => output };
  const modeInput = { value: mode };
  const selectors = {
    '[data-payment-mode]': modeInput,
    '[data-net-settlement]': panel,
    '[data-already-paid-excess]': excess,
    '[name="amount"]': { value: '', dataset: {} },
    '[name="reference"]': {},
    '[data-payment-submit]': {},
    '[name="paid_at"]': { closest: () => ({}) },
    '[data-reference-label]': {},
    '[data-funding-label]': {},
    '[name="convenor_id"]': { selectedOptions: [] },
    '[name="settlement_confirmed"]': { checked: true },
    '[name="already_paid_excess_confirmed"]': checkbox,
  };
  const form = { querySelector: selector => selectors[selector] };
  const document = {
    body: {},
    querySelectorAll: () => [form],
    addEventListener: (name, callback) => { handlers[name] = callback; },
  };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/event-director-payments.js'), 'utf8'), {
    document, WeakSet, MutationObserver: class { observe() {} },
  });
  return { checkbox, excess, modeInput, change(name) { handlers.change({ target: { name, closest: () => form } }); } };
}

test('full net settlement disables and clears already-paid excess confirmation', () => {
  const state = fixture('full_net');
  assert.equal(state.excess.hidden, true);
  assert.equal(state.checkbox.disabled, true);
  assert.equal(state.checkbox.checked, false);
  state.modeInput.value = 'partial';
  state.change('payment_mode');
  assert.equal(state.excess.hidden, false);
  assert.equal(state.checkbox.disabled, false);
  assert.equal(state.checkbox.checked, false);
});

test('changing the director requires a new already-paid confirmation', () => {
  const state = fixture();
  state.change('convenor_id');
  assert.equal(state.checkbox.checked, false);
});
