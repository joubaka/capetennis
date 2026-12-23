<details class="event-overview-disclosure mb-4" data-event-checklist>
  <summary>Event setup and finishing checklist</summary>
  <div class="p-3">
    <ol class="ps-3">
      <li class="mb-2">Setup: {{ $checklist['dates_saved'] ? 'dates saved' : 'review event dates' }} · {{ $checklist['category_count'] }} divisions · event {{ $checklist['published'] ? 'published' : 'private' }} · registration {{ $checklist['registration_open'] ? 'open' : 'closed' }}. @can('event.settings.manage', $event)<a href="{{ route('admin.events.settings', $event) }}">Review settings</a>@endcan</li>
      <li class="mb-2">Review confirmed entries and division limits before preparing draws. <a href="{{ route('admin.events.entries.new', $event) }}">Review entries</a></li>
      <li class="mb-2">Prepare players, seeds, scoring formats and fixtures. <a href="{{ route('headOffice.show', $event) }}">Review draws</a></li>
      @can('event.manage', $event)<li class="mb-2">Check courts, player rest and match times. Saved schedules and public schedules are separate. <a href="{{ route('backend.event-venue-schedule.index', $event) }}">Review schedule</a></li>@endcan
      <li>Before publishing final results, review outstanding matches and every division below. <a href="{{ route('admin.events.results.individual', $event) }}">Review final positions</a></li>
    </ol>
    <h4 class="h6 mt-3">Division close-out review</h4>
    <ul class="list-unstyled mb-2">
      @forelse($checklist['categories'] as $division)
        <li class="border-bottom py-2"><strong>{{ $division['name'] }}</strong> · {{ $division['entries'] }} confirmed entries · {{ $division['positions'] }} saved final positions
          @if($division['cancelled'])<span class="d-block text-muted">Cancelled division — review any retained results.</span>
          @elseif($division['entries'] > 0 && $division['positions'] === 0)<span class="d-block text-warning">No final positions saved.</span>
          @elseif($division['entries'] !== $division['positions'])<span class="d-block text-warning">Counts differ — review withdrawals, nonparticipants and intentional omissions.</span>
          @endif
        </li>
      @empty<li>No divisions configured yet.</li>@endforelse
    </ul>
    <small class="text-muted">Review prompts only: matching counts do not prove completion or correct placings. Partial results and intentional omissions remain possible. @if($checklist['category_count'] > 100)Showing the first 100 divisions; review the remaining divisions on the results page.@endif</small>
  </div>
</details>
