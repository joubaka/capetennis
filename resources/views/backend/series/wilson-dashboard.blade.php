<section id="wilson-dashboard" aria-label="Wilson dashboard" class="mb-4">
  <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
    <div class="me-auto">
      <h5 class="mb-1">{{ $seriesEvents->total() }} {{ Str::plural('tournament', $seriesEvents->total()) }} · Best {{ $series->best_num_of_scores }} scores</h5>
      <small class="text-muted">
        @can('manageEvents', $series)
          {{ $series->ownership_configured_at ? 'Series coordinator' : 'Series access through all legs · Coordinators not set' }}
        @else
          Your assigned tournaments · Coordinators manage the series
        @endcan
      </small>
    </div>
    <a class="btn btn-outline-primary" href="{{ route('ranking.series.list', $series) }}">Rankings</a>
    @can('update', $series)
      <a class="btn btn-outline-secondary" href="{{ route('series.settings', $series) }}">Series settings</a>
    @endcan
  </div>

  @can('manageEvents', $series)
    @can('event.create')
      @include('backend.series.wilson-create')
    @endcan
  @endcan

  <div class="card">
    @forelse($seriesEvents as $event)
      @php
        $managed = $wilson['managed']->contains($event);
        $masters = $event->isMasters();
        $batch = $wilson['batches']->get($event->id);
      @endphp
      <article class="p-3 border-bottom" data-wilson-event="{{ $event->id }}">
        <div class="wilson-row">
          <div>
            <small class="text-muted">{{ $event->start_date?->format('d M Y') ?? 'Date not set' }}
              @if($event->end_date && $event->start_date && !$event->end_date->equalTo($event->start_date)) – {{ $event->end_date->format('d M Y') }} @endif
              · {{ $event->eventTypeModel?->name ?? 'Type not set' }}{{ (int) $event->eventType === 6 ? ' (legacy)' : '' }}
            </small>
            <h6 class="my-1">{{ $event->name }}</h6>
            <span class="badge {{ $event->published ? 'bg-label-success' : 'bg-label-secondary' }}">{{ $event->published ? 'Published' : 'Private' }}</span>
            @if($managed)
              <small>{{ ($masters ? $batch?->registration_open : $event->registrationIsOpen()) ? 'Registration open' : 'Registration closed' }}</small>
            @endif
          </div>
          @if($managed)
            <div class="small">
              <strong>{{ $event->categoryEvents->sum('confirmed') }} confirmed entries</strong>
              · {{ $event->categoryEvents->count() }} divisions
              <div>R{{ $event->entryFee ?? '—' }} base · {{ $event->deadline ?? '—' }} days before start</div>
              <div>{{ $event->draws_count }} {{ Str::plural('draw', $event->draws_count) }} · Results {{ $event->results_published ? 'published' : 'unpublished' }}</div>
              @if($masters)
                <div>{{ $batch ? $batch->invitations_count.' invitations in latest batch' : 'Qualification setup · No invitation batch' }}</div>
              @endif
            </div>
          @endif
          <div class="d-flex flex-wrap gap-2">
            @can('event-draw.view', $event)
              <a class="btn btn-primary" href="{{ route('admin.events.overview', $event) }}">Open</a>
            @endcan
            @if($managed)
              <a class="btn btn-outline-secondary" href="{{ route('admin.events.settings', $event) }}">Edit</a>
              @if($masters && auth()->user()->hasAnyRole(['admin','super-user']))
                <a class="btn btn-outline-primary" href="{{ route('backend.masters.setup', $event) }}">Qualification</a>
                @if($batch)
                  <a class="btn btn-outline-primary" href="{{ route('backend.masters.show', $batch) }}">Invitations</a>
                @endif
              @endif
            @endif
          </div>
        </div>
        @if($managed)
          <details>
            <summary class="text-primary small">{{ $masters ? 'Setup checklist' : 'Setup & draw suggestions' }}</summary>
            <div class="rounded border p-3">
              <div class="d-flex flex-wrap gap-3 small mb-2">
                @foreach(['Dates' => $event->start_date && $event->end_date, 'Venue notes' => filled($event->venue_notes),
                  'Divisions' => $event->categoryEvents->isNotEmpty(), 'Closing date' => $event->registrationClosesAt(),
                  'Draws' => $event->draws_count, 'Results published' => $event->results_published] as $label => $ready)
                  <span class="{{ $ready ? 'text-success' : 'text-muted' }}">{{ $ready ? '✓' : '○' }} {{ $label }}</span>
                @endforeach
              </div>
              @unless($masters)
                <small class="text-muted">Singles suggestions use confirmed entries. Check courts and playing time before choosing a format.</small>
                @foreach($event->categoryEvents as $division)
                  <div class="d-flex flex-wrap justify-content-between gap-1 border-bottom py-2 small">
                    <span>{{ $division->category?->name }} · R{{ $division->entry_fee ?? $event->entryFee }}
                      @if($division->pathway_level ?? $event->pathway_level) · {{ $division->pathway_level ?? $event->pathway_level }} @endif
                    </span>
                    <strong>{{ $division->confirmed }} entries · {{ match(true) {
                      $division->confirmed < 2 => 'Await entries',
                      $division->confirmed <= 5 => 'Round robin',
                      $division->confirmed <= 8 => 'Two groups + positional playoffs',
                      $division->confirmed <= 32 => 'Flexible Monrad',
                      default => 'Split sections or larger Monrad',
                    } }}</strong>
                  </div>
                @endforeach
              @endunless
              @if($canManageSeries)
                <div class="d-flex flex-wrap gap-2 mt-3">
                  @can('event.create')
                    <form method="POST" data-next-leg-form action="{{ route('series.events.copy', [$series, $event]) }}"
                          onsubmit="if (this.dataset.submitting || !confirm('Copy this exact setup, including event type, to an undated private draft?')) return false; this.dataset.submitting = '1'; this.querySelector('button').disabled = true;">
                      @csrf
                      <button class="btn btn-outline-secondary">Create next leg</button>
                      <small class="text-muted">Exact copy · retains event type</small>
                    </form>
                  @endcan
                  <form method="POST" action="{{ route('series.events.remove', [$series, $event]) }}"
                        onsubmit="return confirm('Remove this event from the series? The event and records will be kept.')">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline-danger">Remove from series</button>
                  </form>
                </div>
              @endif
            </div>
          </details>
        @endif
      </article>
    @empty
      <p class="p-4 mb-0">No tournaments yet. Add the first leg to set the defaults for later tournaments.</p>
    @endforelse
  </div>
  {{ $seriesEvents->links() }}
</section>
<style>
  #wilson-dashboard { overflow-wrap:anywhere; }
  #wilson-dashboard .wilson-row {display:grid; gap:1rem; align-items:center; grid-template-columns:minmax(0,1.4fr) minmax(0,1fr) minmax(0,1fr)}
  #wilson-dashboard summary {line-height:1.4; padding-block:.75rem}
  @media(max-width:991px){#wilson-dashboard .wilson-row {grid-template-columns:minmax(0,1fr); gap:.65rem}}
</style>
