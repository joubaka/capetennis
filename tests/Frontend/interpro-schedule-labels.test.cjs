const fs=require('node:fs');
const vm=require('node:vm');
const test=require('node:test');
const assert=require('node:assert/strict');
const source=fs.readFileSync('public/js/interpro-bracket.js','utf8');
const layout=require('../../public/js/tennis-bracket-layout.js');
function render(preview) {
  const nodes=[];
  const doc={createElement(tag){return {tag,children:[],textContent:'',append(...children){this.children.push(...children);},setAttribute(key,value){this[key]=value;}};}};
  return layout.createSchedule(layout.schedulePresentation({time:'2026-11-28 08:00:00',venue:'Bloemhof',court:'10',...(preview ? {preview:true} : {})}),doc);
}
test('public schedule shows day time and venue on one line without publication status or court',()=>{
  const node=render(false);
  assert.match(node.className,/is-published/);
  for(const text of ['Sat','2026','08:00','Bloemhof']) assert.ok(node.title.includes(text),text);
  assert.doesNotMatch(node.title,/Published|Court/);
  assert.equal(node['aria-label'],node.title);
  assert.equal(node.children.length,1);
  assert.equal(node.children[0].children[0].textContent,'Sat 08:00');
  assert.equal(node.children[0].children[1].textContent,'· Bloemhof');
});
test('private preview carries explicit warning and orange scoped print-safe styling',()=>{
  const node=render(true);
  assert.match(node.className,/is-preview/); assert.match(node.title,/Preview only/);
  assert.equal(node.children[0].children[0].textContent,'Preview only · Sat 08:00');
  assert.doesNotMatch(node.title,/Court/);
  const view=fs.readFileSync('resources/views/backend/draw/roundrobin/interpro-feed-in.blade.php','utf8');
  assert.match(view,/\.interpro-feed-in \.fm-match-schedule\.is-preview\s*\{\s*color: #b45309/);
});
test('long venue keeps full accessible text and schedule input remains unchanged',()=>{
  const doc={createElement(){return {children:[],append(...children){this.children.push(...children);},setAttribute(key,value){this[key]=value;}};}};
  const input={time:'2026-11-28 08:00:00',venue:'An unusually long fictional tennis campus',court:'Court 10'};
  const snapshot=JSON.stringify(input);
  const node=layout.createSchedule(layout.schedulePresentation(input),doc);
  assert.match(node['aria-label'],/2026.*An unusually long fictional tennis campus/);
  assert.doesNotMatch(node['aria-label'],/Court|Published/);
  assert.equal(JSON.stringify(input),snapshot);
  const css=fs.readFileSync('public/css/flexible-monrad.css','utf8');
  assert.match(css, /\.fm-schedule-when\s*\{\s*flex: 0 0 auto/);
  assert.match(css, /\.fm-schedule-venue\s*\{[^}]*text-overflow: ellipsis/s);
});
test('skipped challenge endpoint uses retained position independently of its unplayed winner',()=>{
  let Component, options;
  const document={createElement(){return {dataset:{},append(){},setAttribute(){}};}};
  const engine={renderScene(board,sections,matches,value){options=value;},createIdentity(player,className){return {player,className};}};
  const window={customElements:{get(){},define(name,value){Component=value;}},TennisBracketLayout:engine};
  vm.runInNewContext(source,{window,document,HTMLElement:class {}});
  new Component().board({key:'standard',title:'Playoffs',sections:[]},{},engine);
  const players=[{id:11,name:'Fictional Runner Up'},{id:12,name:'Fictional Third Place'}];
  const match={players,winner:null,sets:[],retained_position_registration_id:11};
  assert.equal(options.endpointIdentity(match).player,players[0]);
  assert.equal(match.winner,null);
  assert.deepEqual(match.sets,[]);
  for(const retained of [null,99]) assert.equal(options.endpointIdentity({...match,retained_position_registration_id:retained}),null);
});
