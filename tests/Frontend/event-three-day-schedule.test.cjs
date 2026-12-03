const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs');
const source=fs.readFileSync('public/js/event-three-day-schedule.js','utf8');
const context={};vm.runInNewContext(source,context);const payload=context.EventThreeDaySchedule.payload;
const draws=[11,12].flatMap((age,i)=>['Boys','Girls'].map((gender,j)=>({id:i*2+j+1,name:`Under ${age} ${gender}`,programme_supported:true,programme_rounds:[1,2,3,4],is_team:false,locked:false})));
const days=['04','05','06'].map(day=>({start:`2026-12-${day}T08:00`,end:`2026-12-${day}T18:00`}));
const ages=draws.map(draw=>({draw_id:draw.id,court_allocations:[{venue_id:1,court_labels:[String(draw.id),'5']}]}));
const timing={duration:60,player_rest:30,court_gap:5};
test('full-event payload includes both genders and all ages independent of row selections, with shared real court pools',()=>{
  const result=payload(draws,days,ages,timing);
  assert.deepEqual(Array.from(result.draw_ids),[1,2,3,4]);
  assert.equal(result.programme.rounds.length,16);
  assert.equal(result.event_three_day,true);assert.equal(result.programme.preset,'three_day_feed_in');
  assert.equal(result.allow_partial,false);assert.equal(result.limit_daily_matches,true);
  assert.equal(result.event_draw_courts[0].court_allocations[0].venue_id,result.event_draw_courts[1].court_allocations[0].venue_id);
  assert.deepEqual(Array.from(result.venue_ids),[]);assert.equal(result.reschedule_existing,false);
});
test('each three-day window must finish later on the same date',()=>{
  for(const bad of [{start:days[0].start,end:days[0].start},{start:days[0].start,end:days[1].end}])assert.throws(()=>payload(draws,[bad,...days.slice(1)],ages,timing),/same date/);
  assert.throws(()=>payload(draws,days.slice(0,2),ages,timing),/three-day/);
});
test('incomplete or unsupported draws and missing division courts cannot be silently omitted',()=>{
  for(const replacement of [{locked:true},{is_team:true},{programme_supported:false},{programme_rounds:[]}])assert.throws(()=>payload([{...draws[0],...replacement},...draws.slice(1)],days,ages,timing),/none will be omitted/);
  assert.throws(()=>payload(draws,days,[{draw_id:1,court_allocations:[]}],timing),/physical court/);
  for(const pools of [ages.slice(1),[ages[0],...ages.slice(0,3)],[...ages.slice(0,3),{...ages[3],draw_id:99}]])assert.throws(()=>payload(draws,days,pools,timing),/draw\/division/);
  assert.throws(()=>payload(draws,days,[{draw_id:NaN,court_allocations:ages[0].court_allocations}],timing),/draw\/division/);
});

function selectionHarness() {
  const listeners={},status={},button={},panels=[];let invalidations=0;
  const makeVenue=(id,labels,checked=[])=>{
    const group={courts:labels.map((value,index)=>({value,dataset:{venue:String(id)},checked:checked.includes(index),matches:()=>false}))};
    group.querySelectorAll=()=>group.courts;
    group.all={checked:false,indeterminate:false,disabled:false,closest:()=>group,matches:selector=>selector==='[data-event-court-all]'};
    return group;
  };
  const makeAge=(age,venues)=>{
    const count={textContent:''};
    return {dataset:{eventDivision:String(age)},venues,count,
      querySelector:()=>count,
      querySelectorAll:selector=>selector==='[data-event-court-all]' ? venues.map(venue=>venue.all)
        : venues.flatMap(venue=>venue.courts).filter(court=>court.checked)};
  };
  panels.push(makeAge(11,[makeVenue(1,['North A','North B']),makeVenue(2,['Centre'],[0])]));
  panels.push(makeAge(12,[makeVenue(1,['North A','North B'],[0]),makeVenue(2,['Centre'])]));
  const form={addEventListener:(name,fn)=>{listeners[name]=fn;}};
  const panel={querySelectorAll:()=>panels,scrollIntoView(){}};
  const elements={'event-three-day-setup':panel,'event-three-day-form':form,'event-three-day-status':status,'event-three-day-generate':button};
  const api=context.EventThreeDaySchedule.mount({document:{getElementById:id=>elements[id],querySelectorAll:()=>[]},draws,onOpen(){},onChange(){invalidations++;},onPreview(){}});
  return {panels,api,status,change:target=>listeners.change({target}),invalidations:()=>invalidations};
}

test('venue All courts derives none, all and mixed state from saved individual choices on mount',()=>{
  const app=selectionHarness(),[first,second]=app.panels;
  assert.equal(first.venues[0].all.checked,false);assert.equal(first.venues[0].all.indeterminate,false);
  assert.equal(first.venues[1].all.checked,true);assert.equal(first.venues[1].all.indeterminate,false);
  assert.equal(second.venues[0].all.checked,false);assert.equal(second.venues[0].all.indeterminate,true);
  assert.match(first.count.textContent,/1 court selected/);assert.match(second.count.textContent,/1 court selected/);
  assert.equal(app.invalidations(),0);
});

test('All courts selects and clears only its own division and venue, updating counts and exact court payload',()=>{
  const app=selectionHarness(),[first,second]=app.panels,all=first.venues[0].all;
  all.checked=true;app.change(all);
  assert.deepEqual(first.venues[0].courts.map(court=>court.checked),[true,true]);
  assert.equal(first.venues[1].courts[0].checked,true);
  assert.deepEqual(second.venues[0].courts.map(court=>court.checked),[true,false]);
  assert.match(first.count.textContent,/3 courts selected/);
  assert.equal(app.invalidations(),1);
  assert.match(app.status.textContent,/Generate a fresh complete event preview/);
  const values=JSON.parse(JSON.stringify(app.api.readDraws()));
  assert.deepEqual(values[0].court_allocations,[{venue_id:1,court_labels:['North A','North B']},{venue_id:2,court_labels:['Centre']}]);
  all.checked=false;app.change(all);
  assert.deepEqual(first.venues[0].courts.map(court=>court.checked),[false,false]);
  assert.equal(first.venues[1].courts[0].checked,true);
  assert.match(first.count.textContent,/1 court selected/);
  assert.equal(app.invalidations(),2);
});

test('individual court changes keep the venue master mixed, checked or clear without changing another division',()=>{
  const app=selectionHarness(),venue=app.panels[0].venues[0];
  venue.courts[0].checked=true;app.change(venue.courts[0]);
  assert.equal(venue.all.checked,false);assert.equal(venue.all.indeterminate,true);
  venue.courts[1].checked=true;app.change(venue.courts[1]);
  assert.equal(venue.all.checked,true);assert.equal(venue.all.indeterminate,false);
  venue.courts.forEach(court=>{court.checked=false;app.change(court);});
  assert.equal(venue.all.checked,false);assert.equal(venue.all.indeterminate,false);
  assert.deepEqual(app.panels[1].venues[0].courts.map(court=>court.checked),[true,false]);
});
