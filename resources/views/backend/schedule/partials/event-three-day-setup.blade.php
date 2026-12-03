@if(!$teamPlanning && $programmeDayCount === 3)
@php
  $savedEventDrawCourts = collect($scheduleDraft['event_three_day_draw_courts'] ?? [])->keyBy('draw_id');
  $savedEventAgeCourts = collect($scheduleDraft['event_three_day_age_courts'] ?? [])->keyBy('age');
@endphp
<section id="event-three-day-setup" class="workspace-section mb-3" hidden aria-labelledby="event-three-day-title">
  <div class="section-body">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
      <div><h2 id="event-three-day-title" class="h5">Schedule all {{ $draws->count() }} event draws</h2><p class="small text-muted mb-0">Includes every draw across all age groups and genders. Times remain private until you save and publish separately.</p></div>
      <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#venue-management-modal">Edit event venues &amp; courts</button>
    </div>
    <form id="event-three-day-form">
      <h3 class="h6">1. Playing days and hours</h3>
      <div class="row g-3 mb-3">
        @foreach($programmeDates as $date)
          @php
            $savedDay = collect($scheduleDraft['programme']['days'] ?? [])->first(fn ($day) => substr($day['start'], 0, 10) === $date);
          @endphp
          <div class="col-12 col-md-4" data-event-three-day-window>
            <strong>{{ \Carbon\Carbon::parse($date)->format('D j M') }}</strong>
            <label class="form-label d-block mt-2">Starts<input id="event-three-day-start-{{ $loop->index }}" class="form-control" type="datetime-local" data-event-day-start required min="{{ $date }}T00:00" max="{{ $date }}T23:59" value="{{ str_replace(' ', 'T', $savedDay['start'] ?? $date.' 08:00') }}"></label>
            <label class="form-label d-block">Finishes<input id="event-three-day-end-{{ $loop->index }}" class="form-control" type="datetime-local" data-event-day-end required min="{{ $date }}T00:00" max="{{ $date }}T23:59" value="{{ str_replace(' ', 'T', $savedDay['end'] ?? $date.' 18:00') }}"></label>
          </div>
        @endforeach
      </div>
      <h3 class="h6">2. Venues and court amounts per division</h3>
      <p class="small text-muted">Choose courts separately for each boys' and girls' draw. Divisions may share a venue or physical court: the scheduler shares those courts and prevents overlapping bookings.</p>
      @foreach($draws as $divisionDraw)
        @php
          $drawId = (int) $divisionDraw['id'];
          $age = str_starts_with((string) $divisionDraw['programme_age'], 'monrad:') ? substr($divisionDraw['programme_age'], 7) : null;
          $roundPools = collect($scheduleDraft['round_venue_setups'] ?? [])->where('draw_id', $drawId);
          $currentPools = $roundPools->isNotEmpty()
              ? $roundPools->flatMap(fn ($row) => $row['court_allocations'])->groupBy('venue_id')->map(fn ($pools) => $pools->pluck('court_labels')->flatten()->unique()->all())->all()
              : ($divisionDraw['court_allocations'] ?? []);
          $savedPools = $savedEventDrawCourts->has($drawId) ? ($savedEventDrawCourts->get($drawId)['court_allocations'] ?? []) : null;
          $legacyPools = $savedEventAgeCourts->get($age)['court_allocations'] ?? [];
          $initialPools = $savedPools !== null ? collect($savedPools)->mapWithKeys(fn ($pool) => [(int) $pool['venue_id'] => $pool['court_labels']])->all()
              : ($roundPools->isNotEmpty() || !empty($currentPools) ? $currentPools : collect($legacyPools)->mapWithKeys(fn ($pool) => [(int) $pool['venue_id'] => $pool['court_labels']])->all());
        @endphp
        <details class="border rounded mb-3" data-event-division="{{ $drawId }}">
          <summary class="p-3" style="cursor:pointer">
            <strong>{{ $divisionDraw['name'] }}</strong>
            <span class="d-block small text-muted mt-1" data-event-court-count role="status"></span>
          </summary>
          <fieldset class="border-0 px-3 pb-3 m-0">
          <legend class="visually-hidden">Courts for {{ $divisionDraw['name'] }}</legend>
          @forelse($venues as $venue)
            <div class="border-top pt-2 mt-2" data-event-venue-courts><strong class="small">{{ $venue['name'] }} · {{ $venue['courts'] }} physical courts</strong>
              <label class="small d-flex align-items-center gap-2 mt-2"><input id="event-draw-{{ $drawId }}-venue-{{ $venue['id'] }}-all" type="checkbox" class="form-check-input m-0" data-event-court-all aria-label="All courts at {{ $venue['name'] }} for {{ $divisionDraw['name'] }}">All courts</label>
              <div class="d-flex flex-wrap gap-3 mt-2">
                @foreach($venue['court_list'] as $court)
                  <label class="small"><input id="event-draw-{{ $drawId }}-venue-{{ $venue['id'] }}-court-{{ $loop->index }}" type="checkbox" class="form-check-input me-1" data-event-court data-venue="{{ $venue['id'] }}" data-venue-name="{{ $venue['name'] }}" value="{{ $court['label'] }}" @checked(in_array((string) $court['label'], array_map('strval', $initialPools[$venue['id']] ?? []), true))>Court {{ $court['label'] }}</label>
                @endforeach
              </div>
            </div>
          @empty
            <p class="text-warning small">Add an event venue and its courts, then reload this setup.</p>
          @endforelse
          </fieldset>
        </details>
      @endforeach
      <h3 class="h6">3. Match timing</h3>
      <div class="row g-3 mb-3">
        <div class="col-12 col-sm-4"><label class="form-label">Match minutes<input id="event-three-day-duration" class="form-control" type="number" data-event-duration required min="15" max="480" value="{{ $scheduleDraft['duration'] }}"></label></div>
        <div class="col-12 col-sm-4"><label class="form-label">Player rest minutes<input id="event-three-day-rest" class="form-control" type="number" data-event-rest required min="0" max="480" value="{{ $scheduleDraft['player_rest'] }}"></label></div>
        <div class="col-12 col-sm-4"><label class="form-label">Court gap minutes<input id="event-three-day-gap" class="form-control" type="number" data-event-gap required min="0" max="120" value="{{ $scheduleDraft['court_gap'] }}"></label></div>
      </div>
      <p class="small text-muted">Uses the agreed nine-round, three-day feed-in plan with at most three matches per player per day. Fixed and played matches stay in place. Every configured match must fit before the complete event schedule can be saved.</p>
      <button type="submit" class="btn btn-primary" id="event-three-day-generate">Generate full event schedule</button>
      <p id="event-three-day-status" class="small mt-3 mb-0" role="status" aria-live="polite"></p>
    </form>
  </div>
</section>
<div class="modal" id="event-generation-progress" tabindex="-1" aria-labelledby="event-generation-title" aria-describedby="event-generation-help" data-bs-backdrop="static" data-bs-keyboard="false">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-body p-4">
    <h2 class="h5" id="event-generation-title"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Generating event schedule</h2>
    <p data-generation-stage role="status" aria-live="polite">Preparing draws…</p>
    <div class="progress mb-3"><div class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" aria-label="Match allocation progress" aria-valuemin="0" aria-valuemax="100" style="width:100%"></div></div>
    <p class="small text-muted mb-0" id="event-generation-help">Keep this page open while the preview runs. This does not save or publish your schedule.</p>
  </div></div></div>
</div>
@elseif(request()->boolean('three_day_event'))
  <div class="alert alert-warning" role="status">Schedule all draws with this preset requires a three-day individual feed-in event. Review the event dates and generated draw formats before continuing.</div>
@endif
