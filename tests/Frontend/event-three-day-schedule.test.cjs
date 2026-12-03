const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs');
const source=fs.readFileSync('public/js/event-three-day-schedule.js','utf8');
const context={};vm.runInNewContext(source,context);const payload=context.EventThreeDaySchedule.payload;
const draws=[11,12].flatMap((age,i)=>['Boys','Girls'].map((gender,j)=>({id:i*2+j+1,name:`Under ${age} ${gender}`,programme_supported:true,programme_rounds:[1,2,3,4],is_team:false,locked:false})));
const days=['04','05','06'].map(day=>({start:`2026-12-${day}T08:00`,end:`2026-12-${day}T18:00`}));
const ages=[11,12].map(age=>({age,court_allocations:[{venue_id:1,court_labels:['1','2']}]}));
const timing={duration:60,player_rest:30,court_gap:5};
test('full-event payload includes both genders and all ages independent of row selections, with shared real court pools',()=>{
  const result=payload(draws,days,ages,timing);
  assert.deepEqual(Array.from(result.draw_ids),[1,2,3,4]);
  assert.equal(result.programme.rounds.length,16);
  assert.equal(result.event_three_day,true);assert.equal(result.programme.preset,'three_day_feed_in');
  assert.equal(result.allow_partial,false);assert.equal(result.limit_daily_matches,true);
  assert.equal(result.event_age_courts[0].court_allocations[0].venue_id,result.event_age_courts[1].court_allocations[0].venue_id);
  assert.deepEqual(Array.from(result.venue_ids),[]);assert.equal(result.reschedule_existing,false);
});
test('each three-day window must finish later on the same date',()=>{
  for(const bad of [{start:days[0].start,end:days[0].start},{start:days[0].start,end:days[1].end}])assert.throws(()=>payload(draws,[bad,...days.slice(1)],ages,timing),/same date/);
  assert.throws(()=>payload(draws,days.slice(0,2),ages,timing),/three-day/);
});
test('incomplete or unsupported draws and missing age courts cannot be silently omitted',()=>{
  for(const replacement of [{locked:true},{is_team:true},{programme_supported:false},{programme_rounds:[]}])assert.throws(()=>payload([{...draws[0],...replacement},...draws.slice(1)],days,ages,timing),/none will be omitted/);
  assert.throws(()=>payload(draws,days,[{age:11,court_allocations:[]}],timing),/physical court/);
  assert.throws(()=>payload(draws,days,[{age:NaN,court_allocations:ages[0].court_allocations}],timing),/age group/);
});
