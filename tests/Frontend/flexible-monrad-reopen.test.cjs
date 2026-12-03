const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');
const source = fs.readFileSync('public/js/flexible-monrad.js', 'utf8');

function harness({confirm = true, blocker = null} = {}) {
  const nodes = new Map();
  const get = id => {
    if (!nodes.has(id)) nodes.set(id, {listeners: {}, addEventListener(event, fn) { this.listeners[event] = fn; }});
    return nodes.get(id);
  };
  const context = {state: {generated: true, revision: 7, reopen_has_schedule: true, reopen_blocker: blocker},
    config: {urls: {reopen: '/draw/42/reopen'}}, $: get, location: {hash: ''}, requests: [], confirmations: [], messages: [],
    clone: value => JSON.parse(JSON.stringify(value)), draft: {slots: {old: {id: 1}}}, history: ['old'], dirty: false,
    document: {querySelector: () => ({content: 'csrf'})},
    confirm(text) { context.confirmations.push(text); return confirm; },
    message(text) { context.messages.push(text); },
    run(fn) { context.pending = fn(); },
    async fetch(url, options) {
      const body = JSON.parse(options.body);
      context.requests.push({url, body});
      return {ok: !!body.schedule_confirmation, json: async () => body.schedule_confirmation
        ? {generated: false, revision: 8, draft: {slots: {}}, setup_withdrawals_removed: true}
        : {schedule_confirmation: 'a'.repeat(64), message: 'All scheduled matches for this draw will be deleted. Generated fixtures will also be removed.'}};
    }};
  vm.createContext(context);
  const request = source.slice(source.indexOf('  async function request('), source.indexOf('  async function run('));
  const handler = source.slice(source.indexOf("  $('fm-reopen').addEventListener"), source.indexOf("  $('fm-score-save').addEventListener"));
  vm.runInContext(request + handler, context);
  return {context, async click() { get('fm-reopen').listeners.click(); await context.pending; }};
}

test('scheduled edit shows one warning and sends current confirmation before opening positions', async () => {
  const h = harness();
  await h.click();
  assert.equal(h.context.confirmations.length, 1);
  assert.match(h.context.confirmations[0], /All scheduled matches for this draw will be deleted/);
  assert.equal(h.context.requests.length, 2);
  assert.deepEqual(h.context.requests[0].body, {revision: 7});
  assert.deepEqual(h.context.requests[1].body, {revision: 7, schedule_confirmation: 'a'.repeat(64)});
  assert.equal(h.context.location.hash, 'groups');
  assert.equal(h.context.state.generated, false);
  assert.deepEqual(h.context.draft, {slots: {}});
  assert.equal(h.context.history.length, 0);
  assert.equal(h.context.dirty, true);
  assert.match(h.context.messages[0], /schedule this draw again/);
});

test('cancelling scheduled edit never submits destructive confirmation', async () => {
  const h = harness({confirm: false});
  await h.click();
  assert.equal(h.context.requests.length, 1);
  assert.equal(h.context.state.generated, true);
  assert.equal(h.context.location.hash, '');
});

test('recorded result blocker prevents edit requests', async () => {
  const h = harness({blocker: 'Results have been recorded.'});
  await h.click();
  assert.equal(h.context.requests.length, 0);
});
