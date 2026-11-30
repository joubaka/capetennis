const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const script = fs.readFileSync(path.join(__dirname, '../../public/assets/js/roundrobin-public.js'), 'utf8').replace(/\r\n/g, '\n');
const render = script.slice(script.indexOf('  function renderOrderOfPlay() {'), script.indexOf('  /* ===============================\n   * STANDINGS'));

test('public fixtures put unfinished playoffs ahead of completed RR results and retain round order within both groups', () => {
  const fixtures = [
    {id:1, match_nr:1, group_id:1, round:1, stage:'RR', completed:true, score:'6-2'},
    {id:2, match_nr:2, group_id:2, round:1, stage:'RR', completed:true, score:'3-3'},
    {id:3, match_nr:3, group_id:1, round:2, stage:'RR', completed:false, score:'2-1'},
    {id:4, match_nr:4, group_id:2, round:2, stage:'RR', completed:false},
    {id:5, match_nr:5, round:1, stage:'MAIN', completed:false},
    {id:6, match_nr:6, round:1, stage:'MAIN', completed:true, score:'W/O'},
    {id:7, match_nr:7, group_id:1, round:2, stage:'RR', completed:true, score:'RET'},
  ];
  const original = JSON.stringify(fixtures);
  let html;
  vm.runInNewContext(render + '\nrenderOrderOfPlay();', {
    RR_OOP: fixtures,
    RR_GROUPS: [{id:1,name:'A',registrations:[1,2,3,4]}, {id:2,name:'B',registrations:[5,6,7]}],
    $: () => ({html(value) {html=value;}}),
    window: {},
    escapeHtml: value => String(value ?? ''),
    formatScheduleParts: () => ({date:'',time:''}),
  });
  const order = [...html.matchAll(/data-label="Match"[^>]*>(\d+)</g)].map(match => Number(match[1]));
  assert.deepEqual(order, [3,4,5,1,2,7,6]);
  assert.equal(JSON.stringify(fixtures), original);
  assert.match(html, /3-3/);
  assert.match(html, /2-1/);
});

test('published dates and start times lead across stages, with hidden and unscheduled times last', () => {
  const fixtures = [
    {id:2003,match_nr:2003,stage:'MAIN',time:'2026-12-02 08:00:00'},
    {id:2001,match_nr:2001,stage:'MAIN',time:'2026-12-01 08:45:00'},
    {id:3001,match_nr:3001,stage:'PLATE',time:'2026-12-01 08:00:00'},
    {id:3002,match_nr:3002,stage:'PLATE',time:'2026-12-01 08:00:00'},
    {id:1,match_nr:1,stage:'RR',completed:true,time:'2026-11-30 08:00:00'},
    {id:2,match_nr:2,stage:'RR',time:'2026-11-29 08:00:00',schedule_hidden:true},
    {id:5002,match_nr:5002,stage:'CHALLENGE'},
  ];
  const original = JSON.stringify(fixtures);
  let html;
  vm.runInNewContext(render + '\nrenderOrderOfPlay();', {
    RR_OOP: fixtures, RR_GROUPS: [], window: {},
    $: () => ({html(value) {html=value;}}),
    escapeHtml: value => String(value ?? ''),
    formatScheduleParts: () => ({date:'',time:''}),
  });
  const order = [...html.matchAll(/data-label="Match"[^>]*>(\d+)</g)].map(match => Number(match[1]));
  assert.deepEqual(order,[1,3001,3002,2001,2003,2,5002]);
  assert.equal(JSON.stringify(fixtures),original);
});
