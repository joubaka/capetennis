const test=require('node:test'),assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs');
const source=fs.readFileSync('public/js/event-three-day-schedule.js','utf8');
const context={TextDecoder};vm.runInNewContext(source,context);const payload=context.EventThreeDaySchedule.payload;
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
    const group={courts:labels.map((value,index)=>({value,dataset:{venue:String(id),venueName:id===1?'Main venue':'Second venue'},checked:checked.includes(index),matches:()=>false}))};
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
  assert.match(first.count.textContent,/Main venue: Courts North A, North B · Second venue: Court Centre/);
  assert.equal(app.invalidations(),1);
  assert.match(app.status.textContent,/Generate a fresh complete event preview/);
  const values=JSON.parse(JSON.stringify(app.api.readDraws()));
  assert.deepEqual(values[0].court_allocations,[{venue_id:1,court_labels:['North A','North B']},{venue_id:2,court_labels:['Centre']}]);
  all.checked=false;app.change(all);
  assert.deepEqual(first.venues[0].courts.map(court=>court.checked),[false,false]);
  assert.equal(first.venues[1].courts[0].checked,true);
  assert.match(first.count.textContent,/1 court selected/);
  assert.match(first.count.textContent,/Second venue: Court Centre/);
  assert.doesNotMatch(first.count.textContent,/Main venue/);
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

function streamResponse(text, splits=[1,7,18]) {
  const bytes=new TextEncoder().encode(text),chunks=[];let offset=0;
  for(const end of [...splits,bytes.length]){chunks.push(bytes.slice(offset,end));offset=end;}
  let cancelled=false,released=false;
  return {ok:true,headers:{get:()=> 'application/x-ndjson'},body:{getReader:()=>({read:async()=>chunks.length?{value:chunks.shift(),done:false}:{done:true},cancel:async()=>{cancelled=true;},releaseLock:()=>{released=true;}})},cleaned:()=>cancelled&&released};
}
test('stream parser handles arbitrary UTF8 chunks, genuine counts and final capacity result',async()=>{
  const frames=[{type:'preparing'},{type:'progress',completed:2,total:5},{type:'result',data:{matches:[{name:'Léa'}],unscheduled:[{}]}}];
  const text=frames.map(JSON.stringify).join('\n')+'\n';
  const response=streamResponse(text,Array.from({length:new TextEncoder().encode(text).length},(_,index)=>index+1)),updates=[];
  const result=await context.EventThreeDaySchedule.readProgress(response,frame=>updates.push(frame));
  assert.equal(result.matches[0].name,'Léa');assert.equal(result.unscheduled.length,1);
  assert.equal(updates[1].completed,2);assert.equal(updates[1].total,5);assert.equal(updates[2].type,'result');assert.equal(response.cleaned(),true);
});
test('stream errors and incomplete connections cannot become successful previews and release reader',async()=>{
  for(const text of ['{"type":"preparing"}\n','{"type":"error","message":"Insufficient courts"}\n','broken\n']) {
    const response=streamResponse(text,[]);
    await assert.rejects(context.EventThreeDaySchedule.readProgress(response,()=>{}));assert.equal(response.cleaned(),true);
  }
  await assert.rejects(context.EventThreeDaySchedule.readProgress({ok:false,headers:{get:()=> 'application/json'},json:async()=>({errors:{court:['Choose a court']}})},()=>{}),/Choose a court/);
});

test('legacy JSON preview compatibility accepts only complete canonical full-event results',async()=>{
  const data={input:{event_three_day:true},revision:'a'.repeat(64),matches:[],unscheduled:[{}]},updates=[];
  const response=value=>({ok:true,status:200,headers:{get:()=> 'application/json'},json:async()=>value});
  assert.equal(await context.EventThreeDaySchedule.readProgress(response(data),frame=>updates.push(frame)),data);
  assert.equal(updates[0].type,'result');
  for(const invalid of [{},{...data,revision:'invalid'},{...data,input:{}}])await assert.rejects(context.EventThreeDaySchedule.readProgress(response(invalid),()=>{}),/unexpected preview/);
});
test('HTML hosting failures retain safe HTTP status diagnostics without displaying response bodies',async()=>{
  for(const status of [500,502,504,419,403]){
    const response={ok:false,status,headers:{get:()=> 'text/html'},json:async()=>{throw Error('sensitive server output');}};
    await assert.rejects(context.EventThreeDaySchedule.readProgress(response,()=>{}),error=>!error.message.includes('sensitive') && (error.message.includes(String(status)) || /session|permission/.test(error.message)));
  }
});

test('sequential batches keep one setup and actor token, update genuine totals then return combined preview',async()=>{
  const token='b'.repeat(64),preview={matches:[{},{}],unscheduled:[{}]},calls=[],updates=[];
  const first={generation_token:token,next_step:0,complete:false,completed:0,total:3};
  const next=async body=>{calls.push(body);return body.step===0?{...first,next_step:1,completed:2,current_draw:'Under 11 Girls'}:{...first,next_step:2,complete:true,completed:2,preview};};
  const result=await context.EventThreeDaySchedule.generateBatches(async()=>first,next,frame=>updates.push(frame));
  assert.equal(result.preview,preview);assert.equal(result.token,token);
  assert.deepEqual(calls.map(body=>body.step),[0,1]);assert.ok(calls.every(body=>body.generation_token===token && Object.keys(body).length===2));
  assert.equal(updates[1].completed,2);assert.equal(updates[1].current_draw,'Under 11 Girls');assert.equal(updates[2].type,'result');
});
test('batch errors, changed tokens, totals or stale steps cannot return a partial preview',async()=>{
  const state={generation_token:'c'.repeat(64),next_step:0,complete:false,completed:0,total:3};
  for(const replacement of [{next_step:0},{generation_token:'d'.repeat(64),next_step:1},{total:4,next_step:1}])await assert.rejects(context.EventThreeDaySchedule.generateBatches(async()=>state,async()=>({...state,...replacement}),()=>{}));
  await assert.rejects(context.EventThreeDaySchedule.generateBatches(async()=>state,async()=>{throw Error('Court availability changed');},()=>{}),/Court availability changed/);
});
