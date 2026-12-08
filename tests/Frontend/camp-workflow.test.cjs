const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function page() {
  const events = {}, windowEvents = {}, hidden = [];
  const button = {tagName:'BUTTON', name:'decision', value:'reject', textContent:'Reject', disabled:false, dataset:{}};
  const originalDisabled = {tagName:'INPUT', value:'Unavailable', disabled:true, dataset:{}};
  const form = {method:'post', action:'/camp-action', dataset:{}, setAttribute(){}, removeAttribute(){}, append(input){ hidden.push(input); }, querySelector(){return hidden.find(input=>input.name==='_camp_form');}, querySelectorAll(selector){ return selector.includes('submit-copy') ? hidden.filter(input=>input.dataset.campSubmitCopy) : [button, originalDisabled]; }};
  const root = {contains(node){return node===form;}, addEventListener(name,fn){events['root:'+name]=fn;}};
  const document = {querySelector(selector){return selector.includes('workflow') ? root : null;}, querySelectorAll(selector){return selector.includes('busy') && form.dataset.campBusy ? [form] : [];}, addEventListener(name,fn){events[name]=fn;}, createElement(){const input={dataset:{},remove(){hidden.splice(hidden.indexOf(input),1);}};return input;}};
  const window = {addEventListener(name,fn){windowEvents[name]=fn;}};
  vm.runInNewContext(fs.readFileSync('public/assets/js/camp-workflow.js','utf8'),{document,window});
  return {events,windowEvents,form,button,originalDisabled,hidden};
}
test('native submit preserves decision and prevents repeats; bfcache restores original controls',()=>{
 const p=page(); let blocked=false;
 p.events.submit({target:p.form,submitter:p.button});
 assert.equal(p.hidden[1].name,'decision');assert.equal(p.hidden[1].value,'reject');assert.equal(p.button.disabled,true);
 p.events.submit({target:p.form,submitter:p.button,preventDefault(){blocked=true;}});assert.equal(blocked,true);
 p.windowEvents.pageshow();assert.equal(p.hidden.length,1);assert.equal(p.button.disabled,false);assert.equal(p.button.textContent,'Reject');assert.equal(p.originalDisabled.disabled,true);assert.equal(p.originalDisabled.value,'Unavailable');
});
test('cancelled and unrelated forms are never made busy',()=>{
 const p=page();p.events.submit({target:p.form,defaultPrevented:true});assert.equal(p.form.dataset.campBusy,undefined);
 p.events.submit({target:{method:'post',dataset:{}}});assert.equal(p.button.disabled,false);
});
test('native invalid inputs open containing disclosures before browser focus',()=>{
 const p=page();const details={tagName:'DETAILS',parentElement:null,open:false};p.events['root:invalid']({target:{parentElement:details}});assert.equal(details.open,true);
});
test('changing a coach identity choice clears its previous review consent',()=>{
 const p=page();const confirmation={checked:true};const form={action:'/backend/camps/2/submissions/4',querySelector(){return confirmation;}};
 p.events['root:change']({target:{form,name:'player_id'}});assert.equal(confirmation.checked,false);
 confirmation.checked=true;p.events['root:change']({target:{form,name:'identity_confirmed'}});assert.equal(confirmation.checked,true);
});

function selectionPage(closed) {
 const listeners={}, toggleListeners={};
 const button={disabled:closed}, status={textContent:''};
 const inputs=[{name:'ids[]',disabled:false,checked:false,dataset:{}},{name:'ids[]',disabled:true,checked:false,dataset:{}},{name:'ids[]',disabled:false,checked:false,dataset:{campReady:'0'}}];
 const form={dataset:{campSelection:'ids[]',campSelectionClosed:closed?'1':'0'},querySelectorAll(){return inputs;},querySelector(selector){return selector.includes('selection-count')?status:selector.includes('button')?button:null;},addEventListener(name,fn){listeners[name]=fn;},dispatchEvent(){listeners.change({target:toggle});}};
 const toggle={form,dataset:{campSelectAll:'ids[]'},checked:false,addEventListener(name,fn){toggleListeners[name]=fn;}};
 const root={addEventListener(){},contains(){return true;}};
 const document={addEventListener(){},querySelector(selector){return selector.includes('workflow')?root:null;},querySelectorAll(selector){if(selector==='[data-camp-select-all]')return[toggle];if(selector==='form[data-camp-selection]')return[form];return[];}};
 vm.runInNewContext(fs.readFileSync('public/assets/js/camp-workflow.js','utf8'),{document,window:{addEventListener(){}},Event});
 return{button,status,inputs,toggle,toggleListeners};
}

test('select-all skips protected/inactive rows and does not reenable closed invitation sending',()=>{
 const closed=selectionPage(true);closed.toggle.checked=true;closed.toggleListeners.change();
 assert.equal(closed.inputs[0].checked,true);assert.equal(closed.inputs[1].checked,false);assert.equal(closed.inputs[2].checked,false);assert.equal(closed.button.disabled,true);assert.equal(closed.status.textContent,'1 players selected.');
 const open=selectionPage(false);assert.equal(open.button.disabled,true);open.toggle.checked=true;open.toggleListeners.change();assert.equal(open.button.disabled,false);open.toggle.checked=false;open.toggleListeners.change();assert.equal(open.button.disabled,true);
});
