const test = require('node:test'), assert = require('node:assert/strict'), vm = require('node:vm'), fs = require('node:fs');
const source = fs.readFileSync('public/js/head-office-seed-display.js', 'utf8');
function harness(initial = {}) {
  const elements = {};
  const node = (extra = {}) => Object.assign({value:'', hidden:false, disabled:false, textContent:'', listeners:{},
    addEventListener(name, fn){this.listeners[name] = fn;}, focus(){this.focused = true;}}, extra);
  for (const id of ['dialog','mode','count','custom','error','feedback','name','form']) elements[`draw-seed-display-${id}`] = node();
  const dialog = elements['draw-seed-display-dialog'];
  dialog.showModal = () => {dialog.open = true;};
  dialog.close = () => {dialog.open = false; dialog.listeners.close?.();};
  elements['draw-seed-display-form'].reportValidity = () => true;
  const buttons = [node({dataset:{drawSeedDisplay:'42', drawName:'Girls <u13>'}}), node({dataset:{drawSeedDisplay:'43', drawName:'Boys'}})];
  const actions = [node(), node()];
  buttons.forEach((button,index) => {button.closest = () => ({querySelector:()=>actions[index]});});
  const cancel = node();
  const storage = new Map(Object.entries(initial));
  const api = {getItem:key => storage.get(key), setItem:(key,value) => storage.set(key,value)};
  const context = {document:{getElementById:id=>elements[id], querySelectorAll:selector=>selector==='[data-draw-seed-display]' ? buttons : [cancel]}, localStorage:api};
  vm.runInNewContext(source, context);
  return {elements, buttons, actions, cancel, storage, api, dialog,
    open:index=>buttons[index].listeners.click(),
    save:()=>elements['draw-seed-display-form'].listeners.submit({preventDefault(){}})};
}
test('opens current same-browser draw choice with presets or custom and isolates every draw', () => {
  for (const value of ['all','0','4','8','12']) {
    const app = harness({'ct-draw-seeds:42':value, 'ct-draw-seeds:43':'8'});
    app.open(0);
    assert.equal(app.elements['draw-seed-display-mode'].value, value==='12' ? 'custom' : value);
    assert.equal(app.elements['draw-seed-display-name'].textContent, 'Girls <u13>');
    assert.equal(app.elements['draw-seed-display-count'].disabled, value!=='12');
    if (value==='12') assert.equal(app.elements['draw-seed-display-count'].value,'12');
    app.save();
    assert.equal(app.storage.get('ct-draw-seeds:42'),value);
    assert.equal(app.storage.get('ct-draw-seeds:43'),'8');
    assert.equal(app.dialog.open,false);
    assert.equal(app.actions[0].focused,true);
    app.open(1);
    assert.equal(app.elements['draw-seed-display-mode'].value,'8');
  }
});
test('cancel never changes storage and opening again reloads the stored selection', () => {
  const app = harness({'ct-draw-seeds:42':'4'});
  app.open(0); app.elements['draw-seed-display-mode'].value='0'; app.cancel.listeners.click();
  assert.equal(app.storage.get('ct-draw-seeds:42'),'4');
  app.open(0); assert.equal(app.elements['draw-seed-display-mode'].value,'4');
});
test('custom limits validate before storage and unavailable storage does not claim success', () => {
  const app = harness(); app.open(0);
  app.elements['draw-seed-display-mode'].value='custom';
  app.elements['draw-seed-display-mode'].listeners.change();
  assert.equal(app.elements['draw-seed-display-custom'].hidden,false);
  for (const value of ['0','65','3.5','', '-1']) {
    app.elements['draw-seed-display-count'].value=value; app.save();
    assert.equal(app.storage.has('ct-draw-seeds:42'),false);
    assert.equal(app.dialog.open,true);
  }
  app.elements['draw-seed-display-count'].value='16'; app.save();
  assert.equal(app.storage.get('ct-draw-seeds:42'),'16');
  app.open(0); app.api.setItem=()=>{throw Error('Unavailable');}; app.save();
  assert.equal(app.dialog.open,true);
  assert.equal(app.elements['draw-seed-display-error'].hidden,false);
  assert.match(app.elements['draw-seed-display-error'].textContent,/could not remember/);
});
