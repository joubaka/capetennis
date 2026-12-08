const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function harness(saved) {
  const groups = {
    round_robin: ['round_robin', 'round_robin_playoffs', 'round_robin_round_robin', 'qualification_round_robin_playoffs', 'interpro_rr_feed_in'],
    knockout: ['playoffs'], monrad: ['monrad', 'feed_in_monrad', 'custom_monrad'],
  };
  const defaults = {round_robin: 'round_robin_playoffs', knockout: 'playoffs', monrad: 'monrad'};
  const events = [];
  const make = () => ({hidden: false, dataset: {}, attributes: {}, listeners: {}, classList: {toggle() {}},
    setAttribute(k, v) { this.attributes[k] = v; }, addEventListener(k, fn) { (this.listeners[k] ||= []).push(fn); },
    dispatchEvent(event) { for (const fn of this.listeners[event.type] || []) fn(event); },
  });
  const inputs = [], panels = [], buttons = [];
  for (const [key, values] of Object.entries(groups)) {
    const radios = values.map(value => {
      const input = Object.assign(make(), {value, checked: value === saved, closest: () => null});
      input.addEventListener('change', () => events.push(value));
      inputs.push(input); return input;
    });
    const panel = make(); panel.dataset.formatFamilyPanel = key;
    panel.querySelector = () => radios.find(input => input.checked);
    panel.querySelectorAll = () => radios; panels.push(panel);
    const button = make(); button.dataset = {formatFamily: key, defaultWorkflow: defaults[key]}; buttons.push(button);
  }
  const controls = make(); controls.hidden = true; controls.querySelectorAll = () => buttons;
  const form = make(); form.querySelector = selector => selector === '[data-format-family-controls]' ? controls : inputs.find(input => input.checked);
  form.querySelectorAll = selector => selector === '[data-format-family-panel]' ? panels : inputs;
  vm.runInNewContext(fs.readFileSync('public/js/draw-format-families.js', 'utf8'), {
    document: {getElementById: () => form}, Event: class { constructor(type) { this.type = type; } },
  });
  return {inputs, panels, buttons, controls, events, form, make};
}

test('every saved workflow is retained on read, including all advanced presets', () => {
  for (const saved of ['round_robin', 'round_robin_playoffs', 'round_robin_round_robin', 'qualification_round_robin_playoffs', 'interpro_rr_feed_in', 'playoffs', 'monrad', 'feed_in_monrad', 'custom_monrad']) {
    const app = harness(saved);
    assert.equal(app.controls.hidden, false);
    assert.deepEqual(app.inputs.filter(input => input.checked).map(input => input.value), [saved]);
    assert.equal(app.panels.filter(panel => !panel.hidden).length, 1);
    assert.ok(app.panels.find(panel => !panel.hidden).querySelector('[name="workflow"]:checked'));
    assert.equal(app.events.length, 0, 'reading existing setup must not trigger a change');
  }
});

test('switching family clears the hidden prior workflow and notifies the existing setup listeners', () => {
  const app = harness('interpro_rr_feed_in');
  app.buttons.find(button => button.dataset.formatFamily === 'monrad').dispatchEvent({type: 'click'});
  assert.deepEqual(app.inputs.filter(input => input.checked).map(input => input.value), ['monrad']);
  assert.deepEqual(app.events, ['monrad']);
  app.buttons.find(button => button.dataset.formatFamily === 'knockout').dispatchEvent({type: 'click'});
  assert.deepEqual(app.inputs.filter(input => input.checked).map(input => input.value), ['playoffs']);
  assert.deepEqual(app.events, ['monrad', 'playoffs']);
  assert.equal(app.buttons.find(button => button.dataset.formatFamily === 'knockout').attributes['aria-pressed'], 'true');
});

test('first visit reveals round-robin choices without inventing a saved workflow', () => {
  const app = harness();
  assert.equal(app.panels.find(panel => !panel.hidden).dataset.formatFamilyPanel, 'round_robin');
  assert.equal(app.inputs.filter(input => input.checked).length, 0);
  assert.equal(app.events.length, 0);
});

test('advanced selection opens its details and actual Interpro step script survives a family switch', () => {
  const app = harness('interpro_rr_feed_in');
  const nodes = {};
  for (const selector of ['[data-format-stage="format"]', '[data-format-stage="challenges"]', '[data-interpro-challenge-rules]', '[data-format-back]', 'button[type="submit"]', '#challenge-playoffs', '[data-interpro-format-summary]', '[data-format-options]', '[data-edit-format]']) {
    nodes[selector] = app.make();
  }
  nodes['#challenge-playoffs'].focus = () => {};
  nodes['[data-interpro-challenge-rules]'].querySelectorAll = () => [];
  const familyQuery = app.form.querySelector;
  app.form.querySelector = selector => nodes[selector] || familyQuery(selector);
  const familyAll = app.form.querySelectorAll;
  app.form.querySelectorAll = selector => selector === '[name="workflow"]' || selector === '[data-format-family-panel]' ? familyAll(selector) : [];
  const heading = app.make(); heading.previousElementSibling = app.make(); heading.scrollIntoView = () => {};
  vm.runInNewContext(fs.readFileSync('public/js/interpro-setup-steps.js', 'utf8'), {
    document: {getElementById: () => app.form, querySelector: selector => selector === 'h3' ? heading : null, querySelectorAll: () => []},
  });
  assert.equal(nodes['[data-format-options]'].hidden, true);
  nodes['[data-edit-format]'].dispatchEvent({type: 'click'});
  assert.equal(nodes['[data-format-options]'].hidden, false);
  app.buttons.find(button => button.dataset.formatFamily === 'monrad').dispatchEvent({type: 'click'});
  assert.equal(nodes['[data-interpro-format-summary]'].hidden, true);
  assert.equal(nodes['button[type="submit"]'].textContent, 'Continue to players →');
  const advanced = {open: false};
  app.inputs.forEach(input => { input.checked = input.value === 'interpro_rr_feed_in'; });
  const interpro = app.inputs.find(input => input.checked); interpro.closest = () => advanced;
  interpro.dispatchEvent({type: 'change'});
  assert.equal(advanced.open, true);
  assert.equal(nodes['[data-format-options]'].hidden, false, 'explicit format editing remains available');
  let prevented = false;
  app.form.dispatchEvent({type: 'submit', preventDefault() { prevented = true; }, stopImmediatePropagation() {}});
  assert.equal(prevented, true);
  assert.equal(nodes['[data-format-stage="challenges"]'].hidden, false);
  assert.equal(nodes['[data-format-stage="format"]'].hidden, true);
});
