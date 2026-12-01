const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');
const assert = require('node:assert/strict');
const source = fs.readFileSync('resources/views/backend/schedule/event-venue-schedule.blade.php', 'utf8');

function payloadForDay(day, batch = null) {
  const start = source.indexOf('  const buildPayload =');
  const end = source.indexOf('  const post =', start);
  const code = source.slice(start, end)
    .replace(/^.*@if\(!empty\(\$planningScope\['venue_id'\]\)\).*$/gm, '')
    .replace(/@if\(\$planningDate\)([\s\S]*?)@endif/g, (_, body) => day ? body : '')
    .replaceAll('@json($planningDate)', JSON.stringify(day));
  const controls = {'reschedule-existing': {checked: false}, 'schedule-start': {value: '2026-12-01T08:45'}, 'schedule-end': {value: '2026-12-01T14:00'}};
  const context = {
    dayBatchPayload: batch,
    buildScheduleDraft: () => ({programme: {days: [{start: '2026-12-01T08:00'}]}, start: '2026-12-01T08:00', end: '2026-12-03T14:00'}),
    values: () => [11], readDrawRounds: () => [{draw_id: 11, rounds: [5]}],
    programmePayload: null, replanVenueIds: [], selectedAssignedVenueIds: () => [],
    document: {querySelectorAll: () => [], getElementById: id => controls[id]},
  };
  vm.runInNewContext(code + ';globalThis.result = buildPayload();', context);
  return JSON.parse(JSON.stringify(context.result));
}

test('single-day advanced previews omit programme rather than sending invalid null', () => {
  const payload = payloadForDay('2026-12-02');
  assert.equal(Object.hasOwn(payload, 'programme'), false);
  assert.equal(payload.start, '2026-12-02T08:45');
  assert.equal(payload.end, '2026-12-02T14:00');
  assert.deepEqual(payload.draw_ids, [11]);
  assert.deepEqual(payload.draw_rounds, [{draw_id: 11, rounds: [5]}]);
  assert.equal(payload.reschedule_existing, false);
});

test('multi-day programmes and day-batch payloads retain their complete options', () => {
  assert.deepEqual(payloadForDay(null).programme, {days: [{start: '2026-12-01T08:00'}]});
  const batch = {day_batch: true, selected_fixture_keys: ['individual:22'], full_day_scope: '2026-12-02'};
  assert.deepEqual(payloadForDay('2026-12-02', batch), batch);
});
