(function (root) {
  'use strict';
  const payload = (draws, days, divisions, timing) => {
    if (!draws.length || days.length !== 3) throw Error('Choose a three-day event with generated draws.');
    if (days.some(day => !day.start || !day.end || day.start.slice(0,10) !== day.end.slice(0,10) || day.end <= day.start)) throw Error('Each day must finish after it starts on the same date.');
    const ids=draws.map(draw=>Number(draw.id)),provided=divisions.map(division=>division.draw_id);
    if (provided.length!==ids.length || new Set(provided).size!==ids.length || provided.some(id=>!Number.isInteger(id) || !ids.includes(id))
      || divisions.some(division=>!division.court_allocations.length)) throw Error('Choose venues and at least one physical court exactly once for every draw/division.');
    if (draws.some(draw => draw.is_team || !draw.programme_supported || !draw.programme_rounds.length || draw.locked)) throw Error('Every event draw must be generated, supported and unlocked. Review the event draws first; none will be omitted.');
    return {event_three_day:true, event_draw_courts:divisions, draw_ids:ids,
      programme:{preset:'three_day_feed_in', days, rounds:draws.flatMap(draw => draw.programme_rounds.map(round => ({draw_id:Number(draw.id),round,day:1,sequence:round})))},
      start:days[0].start,end:days[2].end, ...timing, wave_minutes:timing.duration,
      allow_partial:false, limit_daily_matches:true, draw_rounds:[],draw_starts:[],venue_starts:[],venue_ids:[],replan_venue_ids:[],reschedule_existing:false,gender_waves:'combined',rank_venue_preferences:[]};
  };
  function requestError(response, data = {}) {
    if (data.message) return data.message;
    const validation=Object.values(data.errors || {}).flat()[0];if(validation)return validation;
    if(response.status===419)return 'Your session expired. Reload this page and sign in again before generating.';
    if(response.status===403)return 'You no longer have permission to manage this event. Reload the page.';
    if([502,504].includes(response.status))return `The server timed out while generating the preview (HTTP ${response.status}). No schedule was saved. Please try again.`;
    if(response.status>=500)return `The server could not finish the preview (HTTP ${response.status}). No schedule was saved.`;
    if(response.redirected)return 'The server redirected this request. Reload the page and sign in again.';
    return response.ok ? 'The server returned an unexpected preview response. Reload the page and try again.' : `Request failed (HTTP ${response.status || 'unknown'}).`;
  }
  async function readProgress(response, update) {
    if (!response.ok || !response.headers.get('Content-Type')?.includes('application/x-ndjson')) {
      const data = await response.json().catch(()=>({}));
      if(response.ok && data.input?.event_three_day===true && Array.isArray(data.matches) && Array.isArray(data.unscheduled) && /^[a-f0-9]{64}$/.test(data.revision || '')) {update({type:'result',data});return data;}
      throw Error(requestError(response,data));
    }
    const reader=response.body.getReader(),decoder=new TextDecoder();let buffer='',result;
    const frame=line=>{if(!line.trim())return;const value=JSON.parse(line);if(value.type==='error')throw Error(value.message);if(value.type==='result'){result=value.data;update(value);}else update(value);};
    try {for(;;){const {value,done}=await reader.read();buffer+=decoder.decode(value,{stream:!done});let end;while((end=buffer.indexOf('\n'))>=0){frame(buffer.slice(0,end));buffer=buffer.slice(end+1);}if(done)break;}
    if(buffer.trim())frame(buffer);
    if(!result)throw Error('The connection ended before the preview finished. Please generate again.');
    return result;
    } finally {await reader.cancel().catch(()=>{});reader.releaseLock();}
  }
  async function generateBatches(start, next, update) {
    let state=await start();
    const token=state.generation_token,total=state.total;
    if(!/^[a-f0-9]{64}$/.test(token || '') || !Number.isInteger(total) || total<0)throw Error('The server returned an invalid generation checkpoint.');
    for(let count=0;count<=2000;count++){
      if(state.generation_token!==token || state.total!==total)throw Error('The event preview changed. Generate it again.');
      if(state.complete){if(!state.preview)throw Error('The complete preview was not returned.');update({type:'result',data:state.preview});return {preview:state.preview,token};}
      update({type:'progress',completed:state.completed,total:state.total,current_draw:state.current_draw});
      const previous=state;
      state=await next({generation_token:token,step:previous.next_step});
      if(state.next_step!==previous.next_step+1 || state.completed<previous.completed)throw Error('The preview checkpoint is out of date. Generate it again.');
    }
    throw Error('The preview exceeded its batch limit. Review the event setup.');
  }
  function mount({document:doc, draws, onOpen, onChange, onPreview, initiallyOpen = false}) {
    const panel = doc.getElementById('event-three-day-setup');
    if (!panel) return;
    const form = doc.getElementById('event-three-day-form'), status = doc.getElementById('event-three-day-status'), button = doc.getElementById('event-three-day-generate');
    const divisionPanels = [...panel.querySelectorAll('[data-event-division]')];
    const readDraws = () => divisionPanels.map(divisionPanel => {
      const courts = new Map();
      divisionPanel.querySelectorAll('[data-event-court]:checked').forEach(input => {
        const venue = Number(input.dataset.venue); courts.set(venue,[...(courts.get(venue) || []),input.value]);
      });
      return {draw_id:Number(divisionPanel.dataset.eventDivision),court_allocations:[...courts].map(([venue_id,court_labels]) => ({venue_id,court_labels}))};
    });
    const counts = () => divisionPanels.forEach(divisionPanel => {
      const chosen = [...divisionPanel.querySelectorAll('[data-event-court]:checked')];
      const venues = new Map();
      chosen.forEach(input => {
        const key = input.dataset.venue;
        if (!venues.has(key)) venues.set(key, {name: input.dataset.venueName || 'Venue '+key, courts: []});
        venues.get(key).courts.push(input.value);
      });
      const summary = [...venues.values()].map(venue => `${venue.name}: Court${venue.courts.length === 1 ? '' : 's'} ${venue.courts.join(', ')}`).join(' · ');
      divisionPanel.querySelector('[data-event-court-count]').textContent = `${chosen.length} court${chosen.length === 1 ? '' : 's'} selected${summary ? ' · '+summary : ''}`;
      divisionPanel.querySelectorAll('[data-event-court-all]').forEach(all => {
        const courts = [...all.closest('[data-event-venue-courts]').querySelectorAll('[data-event-court]')];
        const selected = courts.filter(court => court.checked).length;
        all.checked = courts.length > 0 && selected === courts.length;
        all.indeterminate = selected > 0 && selected < courts.length;
        all.disabled = courts.length === 0;
      });
    });
    const open = () => {onOpen();panel.hidden=false;counts();panel.scrollIntoView({behavior:'smooth',block:'start'});};
    doc.querySelectorAll('[data-event-three-day-open]').forEach(opener => opener.addEventListener('click',open));
    form.addEventListener('change',event => {
      if (event.target.matches('[data-event-court-all]')) {
        event.target.closest('[data-event-venue-courts]').querySelectorAll('[data-event-court]').forEach(court => {court.checked=event.target.checked;});
      }
      counts();onChange();status.textContent='Setup changed. Generate a fresh complete event preview before saving.';
    });
    form.addEventListener('submit',async event => {
      event.preventDefault(); if (!form.reportValidity()) return;
      let data;
      try {data=payload(draws,[...panel.querySelectorAll('[data-event-three-day-window]')].map(day=>({start:day.querySelector('[data-event-day-start]').value,end:day.querySelector('[data-event-day-end]').value})),readDraws(),
        {duration:Number(panel.querySelector('[data-event-duration]').value),player_rest:Number(panel.querySelector('[data-event-rest]').value),court_gap:Number(panel.querySelector('[data-event-gap]').value)});}
      catch(error){status.textContent=error.message;return;}
      if(button.disabled)return;
      const modalElement=doc.getElementById('event-generation-progress'),modal=modalElement && root.bootstrap?.Modal.getOrCreateInstance(modalElement);
      const update=frame=>{if(!modalElement)return;const finished=frame.type==='result',known=finished || frame.type==='progress' && frame.total>0;const percent=finished ? 100 : known ? Math.min(99,Math.floor(frame.completed/frame.total*100)) : null;modalElement.querySelector('[data-generation-stage]').textContent=finished ? `Preview complete · 100% · ${frame.data.unscheduled.length} unallocated` : known ? `${frame.completed} of ${frame.total} matches allocated · ${percent}%${frame.current_draw ? ' · '+frame.current_draw : ''}` : 'Preparing draws and checking existing bookings…';const bar=modalElement.querySelector('[role=progressbar]');bar.style.width=known ? `${percent}%` : '100%';bar.classList.toggle('progress-bar-animated',!known);if(known)bar.setAttribute('aria-valuenow',percent);else bar.removeAttribute('aria-valuenow');};
      update({type:'preparing'});modal?.show();
      const label=button.innerHTML; button.disabled=true;button.setAttribute('aria-busy','true');button.innerHTML='<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> Scheduling all event draws…';
      status.textContent='Checking the complete event, shared courts, feeder order and daily player limits…';
      try {const result=await onPreview(data,update);if(result)status.textContent=`${result.matches.length} suggested matches · ${result.unscheduled.length} unallocated. ${result.unscheduled.length ? 'Adjust courts or hours; the complete schedule cannot be saved yet.' : 'Review and save the complete schedule privately.'}`;}
      catch(error){status.textContent=error.message;}
      finally{modal?.hide();button.disabled=false;button.removeAttribute('aria-busy');button.innerHTML=label;button.focus?.();}
    });
    counts(); if(initiallyOpen)open();
    return {open, readDraws};
  }
  root.EventThreeDaySchedule = {payload,mount,readProgress,requestError,generateBatches};
})(typeof window === 'undefined' ? globalThis : window);
