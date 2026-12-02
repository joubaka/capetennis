@can('event.score', $event)
  @once
    <style>
      .event-venue-scoring { padding: 16px; border: 0; border-radius: 8px; background: #f2f6fb; color: #173f7a; }
      .event-venue-scoring-intro { margin-bottom: 12px; }
      .event-venue-scoring-intro p { color: #52647a; line-height: 1.5; }
      .event-venue-scoring-list { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr)); gap: 10px; }
      .event-venue-scoring-link.btn { display: flex; align-items: center; gap: 12px; min-width: 0; min-height: 48px; padding: 12px; border: 1px solid transparent; border-radius: 6px; background: #fff; color: #173f7a; text-align: left; white-space: normal; font-weight: 600; line-height: 1.5; }
      .event-venue-scoring-name { flex: 1; min-width: 0; overflow-wrap: anywhere; }
      .event-venue-scoring-link > .ti { flex-shrink: 0; font-size: 1.125rem; }
      .event-venue-scoring-link > .event-venue-scoring-arrow { font-size: 1rem; }
      .event-venue-scoring-link.btn:hover, .event-venue-scoring-link.btn:focus-visible { border-color: #173f7a; background: #173f7a; color: #fff; }
      .event-venue-scoring-link.btn:focus-visible { outline: 3px solid #6b9cd3; outline-offset: 3px; }
    </style>
  @endonce
  <section class="event-venue-scoring mb-4" aria-label="Score fixtures by venue">
      <div class="event-venue-scoring-intro">
        <h6 class="mb-1 fw-bold">
          <i class="ti ti-clipboard-check me-1" aria-hidden="true"></i> Score fixtures by venue
        </h6>
        <p class="small mb-0">Choose a venue to enter or update match scores.</p>
      </div>

      @if(!auth()->user()->is_event_score_keeper($event->id) || auth()->user()->scoringVenueIdForEvent($event->id) === null)
        <a href="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => 'working', 'queue' => 'unscheduled', 'all_venues' => 1]) }}" class="btn event-venue-scoring-link mb-3" data-event-unscheduled-scoring>
          <i class="ti ti-calendar-off" aria-hidden="true"></i>
          <span class="event-venue-scoring-name">Unscheduled matches<span class="d-block small fw-normal">Enter results for draw matches without a scheduled time.</span></span>
          <i class="ti ti-chevron-right event-venue-scoring-arrow" aria-hidden="true"></i>
        </a>
      @endif

      @if(($scoringVenues ?? collect())->isNotEmpty())
        <div class="event-venue-scoring-list">
          @foreach($scoringVenues as $scoringVenue)
            <a href="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => 'working', 'venue' => $scoringVenue->id]) }}"
               class="btn event-venue-scoring-link">
              <i class="ti ti-map-pin" aria-hidden="true"></i>
              <span class="event-venue-scoring-name">{{ $scoringVenue->name }}
                @if(($scoringVenue->today_fixture_count ?? 0) > 0)
                  <span class="d-block small fw-normal mt-1">{{ \Carbon\Carbon::parse($scoringVenue->scoring_date)->format('l') }}: {{ $scoringVenue->today_scored_count }} of {{ $scoringVenue->today_fixture_count }} resolved</span>
                @endif
                <span class="d-block small fw-normal">{{ $scoringVenue->fixture_count }} scheduled total</span>
              </span>
              <i class="ti ti-chevron-right event-venue-scoring-arrow" aria-hidden="true"></i>
            </a>
          @endforeach
        </div>
      @else
        <a href="{{ route('frontend.scoring.workspace', $event) }}" class="btn event-venue-scoring-link">
          Open scoring workspace
        </a>
      @endif
  </section>
@endcan
