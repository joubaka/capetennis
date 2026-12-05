const test = require('node:test');
const assert = require('node:assert/strict');
const layout = require('../../public/js/tennis-bracket-layout.js');

function documentStub() {
  const element = (tag, className = '') => ({tag,className,style:{setProperty(){}},dataset:{},children:[],
    append(...nodes){this.children.push(...nodes);},prepend(...nodes){this.children.unshift(...nodes);},setAttribute(name,value){this[name]=value;},
    querySelector(selector){return this.children.find(child=>child.className.split(' ').includes(selector.slice(1)));}});
  const create = tag => {
    const node=element(tag);
    node.classList={add(value){node.className += ' '+value;}};
    return node;
  };
  return {createElement:create,createElementNS:(_,tag)=>create(tag)};
}
function scenario() {
  const matches={};
  for(let index=0;index<6;index++)matches['m'+index]={number:index+1,round:index+1,
    sources:[index?{type:'winner',match:'m'+(index-1),label:'Previous winner'}:{type:'player',label:'Fictional entrant'}, {type:'player',label:'Fictional entrant'}],
    players:[null,null],sets:[[6,4],[6,7],[10,8]],winner:null};
  return {matches,sections:[{title:'Positions 5–32 · Feed-in',matches:Object.keys(matches),roundLabels:['1','2','3','4','5','6']}]};
}
function render(options={}) {
  const doc=documentStub(),board=doc.createElement('div'),data=scenario();
  const before=JSON.stringify(data);
  const result=layout.renderScene(board,data.sections,data.matches,options,doc);
  assert.equal(JSON.stringify(data),before,'Presentation never changes source participants, scores or topology');
  return {board,result};
}

test('modest feed-in rendering retains the right-hand result without changing global or default geometry',()=>{
  const original={...layout.dimensions};
  const legacy=render();
  const compact=render({metrics:{width:210,column:236,trailing:0,endpointGap:100}});
  assert.equal(legacy.result.width,1880);
  assert.equal(compact.result.width,1710);
  assert.equal(compact.result.height,legacy.result.height,'The normal bracket height stays unchanged');
  assert.deepEqual(layout.dimensions,original);
  assert.equal(render().result.width,1880,'A later unrelated renderer still receives the original geometry');
  const cards=compact.board.children.filter(node=>node.className==='fm-match');
  assert(cards.every(card=>card.style.width==='210px'));
  const endpoint=compact.board.children.find(node=>node.dataset.terminalFrom);
  const final=compact.result.positions.get('m5');
  assert.equal(Number.parseFloat(endpoint.style.left),final.x+210+100);
  assert.equal(Number.parseFloat(endpoint.style.top),final.middle-32,'Winner stays to the right at the original vertical alignment');
  assert(compact.board.children[0].children[0].d.includes('H 210 V'),'SVG bracket width follows the same per-render card width');
});

test('multiple terminal challenges retain adjacent endpoints instead of stacking into other matches',()=>{
  const doc=documentStub(),board=doc.createElement('div');
  const matches={a:{number:1,round:1,sources:[{type:'player',label:'A'},{type:'player',label:'B'}],players:[null,null]},
    b:{number:2,round:1,sources:[{type:'player',label:'C'},{type:'player',label:'D'}],players:[null,null]}};
  const result=layout.renderScene(board,[{title:'Challenge play-offs',matches:['a','b'],roundLabels:['Starting pairs']}],matches,
    {metrics:{width:210,column:236,trailing:0,endpointGap:100}},doc);
  const endpoints=board.children.filter(node=>node.dataset.terminalFrom);
  assert.equal(endpoints.length,2);
  endpoints.forEach(endpoint=>{
    const position=result.positions.get(endpoint.dataset.terminalFrom);
    assert.equal(Number.parseFloat(endpoint.style.left),position.x+210+100);
    assert.equal(Number.parseFloat(endpoint.style.top),position.middle-32);
    assert(!endpoint.className.includes('endpoint-below'));
  });
});

test('singleton main-draw and placement results keep the same right-hand connector route',()=>{
  const doc=documentStub(),board=doc.createElement('div');
  const match=(number,round,sources)=>({number,round,sources,players:[null,null]});
  const direct=()=>({type:'player',label:'Fictional entrant'});
  const matches={a:match(1,1,[direct(),direct()]),b:match(2,1,[direct(),direct()]),
    final:match(3,2,[{type:'winner',match:'a'},{type:'winner',match:'b'}])};
  const result=layout.renderScene(board,[{title:'Main draw',matches:Object.keys(matches),roundLabels:['Semifinals','Final']}],matches,
    {metrics:{width:210,column:236,trailing:0,endpointGap:100}},doc);
  const endpoint=board.children.find(node=>node.dataset.terminalFrom==='final');
  assert.equal(Number.parseFloat(endpoint.style.left),result.positions.get('final').x+310);
  assert.equal(Number.parseFloat(endpoint.style.top),result.positions.get('final').middle-32);
  const collisionBoard=doc.createElement('div');
  const collision=layout.renderScene(collisionBoard,[{title:'Main draw',matches:['a','b'],roundLabels:['Round']}],matches,
    {metrics:{width:210,column:236,trailing:0,endpointGap:100},showEndpoint:(_,key)=>key==='a'},doc);
  const moved=collisionBoard.children.find(node=>node.dataset.terminalFrom==='a');
  assert.equal(Number.parseFloat(moved.style.left),collision.positions.get('a').x+310);
  assert.equal(Number.parseFloat(moved.style.top),collision.positions.get('a').middle-32,'Other cards never move a result underneath the bracket');
});
