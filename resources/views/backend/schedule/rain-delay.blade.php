@extends('layouts.backend')

@section('title', 'Rain delay')
@section('page-style')<style>[data-rain-delay] .btn,[data-rain-delay] input,[data-rain-delay] select { min-height:44px !important; } [data-rain-delay] .form-check-input { min-height:1.2rem !important; } [data-rain-delay] td { min-width:9rem; }</style>@endsection

@section('content')
<div class="card" data-rain-delay><div class="card-body">
  <div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><div><h3>Rain delay</h3><p class="mb-0">{{ $event->name }}</p></div><a class="btn btn-outline-primary" href="{{ route('backend.event-venue-schedule.calendar', $event) }}">Back to saved schedule</a></div>
  @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
  @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
  <p>Move remaining unplayed matches by an exact delay, keeping their courts and order. Matches that cannot fit return to planning. Future-day bookings for the affected draws will be cleared across all venues.</p>
  <form method="post" action="{{ route('backend.event-venue-schedule.rain-delay', $event) }}" class="row g-3" id="rain-preview-form">
    @csrf
    <div class="col-md-6"><label class="form-label" for="rain-draw">Draw</label><select class="form-select" id="rain-draw" name="draw_id" required><option value="">Choose draw</option>@foreach($draws as $draw)<option value="{{ $draw->id }}" @selected((int) old('draw_id', $values['draw_id'] ?? 0) === $draw->id)>{{ $draw->drawName }}</option>@endforeach</select></div>
    <div class="col-md-6"><label class="form-label" for="rain-venue">Venue</label><select class="form-select" id="rain-venue" name="venue_id" required><option value="">Choose venue</option>@foreach($venues as $venue)<option value="{{ $venue->id }}" @selected((int) old('venue_id', $values['venue_id'] ?? 0) === $venue->id)>{{ $venue->name }}</option>@endforeach</select></div>
    <div class="col-sm-4"><label class="form-label" for="rain-date">Playing date</label><input class="form-control" id="rain-date" type="date" name="date" value="{{ old('date', $values['date'] ?? '') }}" required></div>
    <div class="col-sm-4"><label class="form-label" for="rain-from">Delay matches from</label><input class="form-control" id="rain-from" type="time" name="from_time" value="{{ old('from_time', $values['from_time'] ?? '') }}" required></div>
    <div class="col-sm-4"><label class="form-label" for="rain-end">End of play</label><input class="form-control" id="rain-end" type="time" name="end_time" value="{{ old('end_time', $values['end_time'] ?? '') }}" required><small>Confirm the venue’s closing time.</small></div>
    <div class="col-md-6"><label class="form-label" for="rain-minutes">Delay in minutes</label><div class="d-flex flex-wrap gap-2 mb-2" role="group" aria-label="Quick delay choices">@foreach([1,2,3,4] as $hours)<button class="btn btn-outline-primary" type="button" data-rain-minutes="{{ $hours * 60 }}">{{ $hours }} {{ Str::plural('hour', $hours) }}</button>@endforeach</div><input class="form-control" id="rain-minutes" name="minutes" type="number" min="1" max="720" list="rain-durations" value="{{ old('minutes', $values['minutes'] ?? 120) }}" required><datalist id="rain-durations"><option value="60">1 hour</option><option value="120">2 hours</option><option value="180">3 hours</option><option value="240">4 hours</option></datalist><small>Choose hours above or enter custom minutes.</small></div>
    <div class="col-md-6 d-flex align-items-center"><div class="form-check"><input type="checkbox" class="form-check-input" id="rain-all" name="all_draws" value="1" @checked(old('all_draws', $values['all_draws'] ?? false))><label class="form-check-label" for="rain-all">All draws at this venue</label></div></div>
    <div class="col-12"><button class="btn btn-primary" type="submit">Preview rain delay</button></div>
  </form>
  @if($preview)
    <hr><h4>{{ $applied ? 'Rain delay applied' : 'Review rain delay' }}</h4>
    <p><strong>{{ !empty($values['all_draws']) ? 'All affected draws' : $draws->firstWhere('id', (int) $values['draw_id'])?->drawName }}</strong> · {{ $venues->firstWhere('id', (int) $values['venue_id'])?->name }} · {{ $values['date'] }} · from {{ $values['from_time'] }} · delay {{ $values['minutes'] }} minutes · end of play {{ $values['end_time'] }}</p>
    <div class="alert alert-warning">Published times stay unchanged until you publish updates or hide them. {{ $preview['published_count'] }} affected bookings have published times.</div>
    @foreach($preview['blockers'] as $blocker)<div class="alert alert-danger" role="alert">{{ $blocker }}</div>@endforeach
    @foreach(['moved' => 'Matches to delay', 'unscheduled' => 'Needs rescheduling', 'future' => 'Future-day bookings to clear', 'retained' => 'Started or completed matches retained'] as $key => $label)
      <h5 class="mt-4">{{ $applied && $key === 'future' ? 'Future-day bookings cleared' : ($applied && $key === 'moved' ? 'Matches delayed' : $label) }} ({{ count($preview[$key]) }})</h5>
      @if(!$preview[$key])<p class="text-muted">None.</p>@else
        <div class="table-responsive"><table class="table"><thead><tr><th>Draw / match</th><th>Venue / court</th><th>Original time</th><th>{{ $key === 'moved' ? 'New time' : 'Reason' }}</th></tr></thead><tbody>
        @foreach($preview[$key] as $row)<tr><td>{{ $row['draw_name'] }} · {{ $row['match_nr'] }}<small class="d-block">{{ implode(' v ', $row['participants']) }}</small></td><td>{{ $row['venue_name'] }} · {{ $row['court'] }}</td><td>{{ $row['scheduled_at'] }}</td><td>{{ $key === 'moved' ? $row['proposed_at'] : ($row['reason'] ?? ($key === 'retained' ? 'Keep existing booking and results.' : 'Clear future programme for replanning.')) }}@if($key === 'unscheduled')<small class="d-block">Delayed time: {{ $row['proposed_at'] }}</small>@endif</td></tr>@endforeach
        </tbody></table></div>
      @endif
    @endforeach
    <p>Completed and started matches are retained. Fixtures, results and other draws remain intact.</p>
    @if($applied)<a class="btn btn-primary" href="{{ route('backend.event-venue-schedule.index', ['event' => $event->id, 'draw_ids' => array_values(array_unique(array_column(array_merge($preview['moved'], $preview['unscheduled'], $preview['future']), 'draw_id')))]) }}">Reschedule remaining matches</a>
    @elseif(!$preview['blockers'])<p id="rain-preview-stale" class="alert alert-info" role="status" hidden>Choices changed. Preview again to apply the changed choices.</p><form method="post" id="rain-apply-form" action="{{ route('backend.event-venue-schedule.rain-delay.apply', $event) }}">@csrf<input type="hidden" name="token" value="{{ $preview['token'] }}"><button type="submit" class="btn btn-warning">Apply delay and clear listed bookings</button></form>@endif
  @endif
</div></div>
@endsection

@section('page-script')
<script>
document.addEventListener('DOMContentLoaded', function () {
  const form = document.getElementById('rain-preview-form');
  const invalidate = function () {
    const apply = document.getElementById('rain-apply-form');
    if (apply) { apply.hidden = true; apply.querySelector('button').disabled = true; document.getElementById('rain-preview-stale').hidden = false; }
  };
  form.addEventListener('input', invalidate);
  form.addEventListener('change', invalidate);
  document.querySelectorAll('[data-rain-minutes]').forEach(function (button) {
    button.addEventListener('click', function () { document.getElementById('rain-minutes').value = button.dataset.rainMinutes; invalidate(); });
  });
});
</script>
@endsection
