const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');
const source = fs.readFileSync('resources/js/admin/roundrobin/schedule.js', 'utf8');

function harness() {
  const handlers = {}, nodes = new Map(), requests = [], errors = [];
  const accepted = [];
  const document = {getElementById: () => ({dispatchEvent(event) {accepted.push(event.detail.drawId);}})};
  let shows = 0, reloads = 0, resolveLoad, rejectLoad, resolveSave, rejectSave;
  function node(key) {
    if (!nodes.has(key)) nodes.set(key, {
      props: {}, attrs: {}, values: {}, length: 1,
      prop(name, value) { if (arguments.length === 1) return this.props[name]; this.props[name] = value; return this; },
      attr(name, value) { if (arguments.length === 1) return this.attrs[name]; this.attrs[name] = value; return this; },
      data(name, value) { if (arguments.length === 1) return this.values[name]; this.values[name] = value; return this; },
      empty() { return this; }, text(value) { this.textValue = value; return this; },
      append() { return this; }, css() { return this; }, removeClass() { return this; }, addClass() { return this; },
      val(value) { if (!arguments.length) return this.value; this.value = value; return this; },
      on(name, selector, fn) { handlers[`${name}:${selector}`] = fn; return this; },
      map() { return {get: () => key.includes('venue-select') ? ['7'] : ['3']}; }
    });
    return nodes.get(key);
  }
  const $ = value => typeof value === 'object' && value !== document ? value : node(value);
  $.fn = {};
  $.trim = value => String(value || '').trim();
  const window = {location: {reload() { reloads++; }}};
  const context = {window, document, CustomEvent: class {constructor(type, options) {this.type = type; this.detail = options.detail;}}, jQuery: $, bootstrap: {Modal: {
    getOrCreateInstance: () => ({show() { shows++; }}), getInstance: () => ({hide() {}})
  }}, AdminApi: {
    get(url) { requests.push({url}); return new Promise((resolve, reject) => {resolveLoad = resolve; rejectLoad = reject;}); },
    postJson(url, body) { requests.push({url, body}); return new Promise((resolve,reject) => {resolveSave = resolve;rejectSave = reject;}); }
  }, AdminToast: {error: message => errors.push(message), success() {}}, AdminRoutes: {get: () => '/events/252/venues'}};
  vm.runInNewContext(source, context);
  window.RRSchedule.initHub();
  const flush = () => new Promise(resolve => setImmediate(resolve));
  return {requests, errors, accepted, node, flush, shows: () => shows, reloads: () => reloads,
    open(id) { const button = node(`draw-${id}`); button.values = {'draw-id':id, 'draw-name':`Draw ${id}`, 'edit-url':`/draw/${id}/edit`, 'store-url':`/draw/${id}/venues`}; handlers['click:.btn-add-venues'].call(button); },
    load() { resolveLoad({venues:[], allVenues:[{id:7, name:'Fictional courts'}]}); },
    fail() { rejectLoad({message:'Permission changed. Reload the draw.'}); },
    save() { handlers['submit:#venuesForm']({preventDefault(){}}); },
    create() {node('#new-draw-venue-name').value='Fictional club';node('#new-draw-venue-courts').value=3;handlers['click:#create-draw-venue']();},
    failSave() {rejectSave({message:'Could not create venue.'});},
    saved() { resolveSave({success:true}); }
  };
}

test('hub opens the selected draw using the shared form and prevents concurrent target changes and duplicate saves', async () => {
  const h = harness();
  h.open(12); h.open(99);
  assert.equal(h.requests.length, 1);
  assert.equal(h.requests[0].url, '/draw/12/edit');
  assert.deepEqual(h.accepted, [12]);
  h.load(); await h.flush();
  assert.equal(h.shows(), 1);
  assert.equal(h.node('#venuesForm').attr('action'), '/draw/12/venues');
  h.save(); h.save(); h.open(99);
  assert.equal(h.requests.length, 2);
  assert.equal(h.requests[1].url, '/draw/12/venues');
  assert.equal(JSON.stringify(h.requests[1].body), '{"venue_id":["7"],"num_courts":["3"]}');
  h.saved(); await h.flush();
  assert.equal(h.reloads(), 1);
});

test('a pending venue creation cannot select its response into another draw modal', async () => {
  const h=harness();h.open(12);h.load();await h.flush();
  h.create();h.open(99);h.save();
  assert.equal(h.requests.length,2);
  assert.deepEqual(h.accepted,[12]);
  assert.equal(h.node('#venuesForm').attr('action'),'/draw/12/venues');
  h.failSave();await h.flush();
  h.open(99);h.load();await h.flush();
  assert.equal(h.node('#venuesForm').attr('action'),'/draw/99/venues');
});

test('failed load reports the error and allows opening the next draw without stale form state', async () => {
  const h = harness();
  h.open(12); h.fail(); await h.flush();
  assert.equal(h.shows(), 0);
  assert.match(h.errors[0], /Permission changed/);
  h.open(99); h.load(); await h.flush();
  assert.equal(h.node('#venuesForm').attr('action'), '/draw/99/venues');
  assert.equal(h.shows(), 1);
});
