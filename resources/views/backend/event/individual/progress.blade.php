@can('event-draw.view', $event)
  @include('backend.event.individual.checklist', ['checklist' => $dashboard['checklist']])
@endcan
<section class="card mb-4" aria-labelledby="individual-tournament-progress" data-individual-dashboard>
  <div class="card-header">
    <h3 class="h5 mb-1" id="individual-tournament-progress">Tournament progress</h3>
    <p class="text-muted mb-0">Review entries, prepare the draws, save match times and manage results.</p>
  </div>
  <div class="card-body">
    <div class="row g-3">
      @can('event-draw.view', $event)
        <div class="col-12 col-md-6 col-xl-3">
          <div class="border rounded p-3 h-100 d-flex flex-column align-items-start gap-2">
            <h4 class="h6 mb-0">Entries</h4>
            <p class="mb-0">{{ $dashboard['entries'] }} active paid {{ \Illuminate\Support\Str::plural('entry', $dashboard['entries']) }}</p>
            <small class="text-muted">{{ $dashboard['categories'] }} {{ \Illuminate\Support\Str::plural('category', $dashboard['categories']) }}</small>
            <a class="btn btn-outline-primary mt-auto" href="{{ route('admin.events.entries.new', $event) }}">Review entries</a>
          </div>
        </div>
        <div class="col-12 col-md-6 col-xl-3">
          <div class="border rounded p-3 h-100 d-flex flex-column align-items-start gap-2">
            <h4 class="h6 mb-0">Draws</h4>
            <p class="mb-0">{{ $dashboard['generated_draws'] }} of {{ $dashboard['draws'] }} {{ $dashboard['draws'] === 1 ? 'draw has' : 'draws have' }} fixtures</p>
            <small class="text-muted">{{ $dashboard['visible_draws'] }} {{ \Illuminate\Support\Str::plural('draw', $dashboard['visible_draws']) }} marked published</small>
            <a class="btn btn-{{ $dashboard['next'] === 'draws' ? 'primary' : 'outline-primary' }} mt-auto" href="{{ route('headOffice.show', $event) }}">{{ $dashboard['generated_draws'] < $dashboard['draws'] || $dashboard['draws'] === 0 ? 'Prepare draws' : 'Review draws' }}</a>
          </div>
        </div>
      @endcan
      @can('event.manage', $event)
        <div class="col-12 col-md-6 col-xl-3">
          <div class="border rounded p-3 h-100 d-flex flex-column align-items-start gap-2">
            <h4 class="h6 mb-0">Schedule</h4>
            <p class="mb-0">{{ $dashboard['scheduled_matches'] }} saved {{ \Illuminate\Support\Str::plural('match time', $dashboard['scheduled_matches']) }} · {{ $dashboard['matches'] }} {{ \Illuminate\Support\Str::plural('fixture', $dashboard['matches']) }} in total</p>
            <small class="text-muted">Saved times and public times are separate. Automatic byes need no court time.</small>
            <a class="btn btn-{{ $dashboard['next'] === 'schedule' ? 'primary' : 'outline-primary' }} mt-auto" href="{{ route('backend.event-venue-schedule.index', $event) }}">Review schedule</a>
          </div>
        </div>
      @endcan
      @can('event-draw.view', $event)
        <div class="col-12 col-md-6 col-xl-3">
          <div class="border rounded p-3 h-100 d-flex flex-column align-items-start gap-2">
            <h4 class="h6 mb-0">Results</h4>
            <p class="mb-0">{{ $dashboard['played_matches'] }} of {{ $dashboard['matches'] }} {{ $dashboard['matches'] === 1 ? 'fixture has' : 'fixtures have' }} a recorded winner</p>
            <small class="text-muted">Final positions: {{ $dashboard['results_public'] ? 'public' : 'private' }}</small>
            <a class="btn btn-outline-primary mt-auto" href="{{ route('admin.events.results.individual', $event) }}">Review results</a>
          </div>
        </div>
      @endcan
    </div>
  </div>
</section>
