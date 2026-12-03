<div class="draws-workspace" data-draw-hub>
  @include('backend.event.partials.header', [
    'eventWorkspaceActive' => 'draws',
    'eventWorkspaceIcon' => 'ti-tournament',
    'eventWorkspaceSubtitle' => 'Individual draws, schedules and publication',
  ])
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4 no-print">
    <div><h2 class="h4 mb-1">Manage your draws</h2><p class="text-muted mb-0">Open draws, plan match times and manage publication.</p></div>
    <div class="draws-event-actions">
      @if(app(\App\Services\Draw\CtrPlannerAccess::class)->manages(auth()->user(), $event))
        <a class="btn draws-button draws-button-primary" href="{{ route('backend.ctr-planner.show', $event) }}">CTR event planner</a>
      @endif
      @if($event->draws->isNotEmpty())
        <details class="draws-extra-tools"><summary class="btn draws-button draws-button-secondary">Event tools</summary><div class="d-flex flex-wrap gap-2 mt-2">
        <button type="button" class="btn draws-button draws-button-secondary" data-bs-toggle="modal" data-bs-target="#drawSettingsModal">
          <i class="ti ti-settings" aria-hidden="true"></i> Draw settings
        </button>
        @can('event.manage', $event)
          <a class="btn draws-button draws-button-primary" href="{{ route('backend.event-venue-schedule.index', $event) }}"><i class="ti ti-calendar-event me-1"></i> Schedule all draws & matches</a>
        @endcan
        <a class="btn draws-button draws-button-secondary" href="{{ route('headoffice.printOptions', $event) }}">@include('backend.headOffice.partials.draw-icon', ['icon' => 'print']) Print options</a>
        </div></details>
      @endif
      @can('individual-draw.create', $event)<button type="button" class="btn draws-button draws-button-secondary" data-bs-toggle="modal" data-bs-target="#createDrawModal">@include('backend.headOffice.partials.draw-icon', ['icon' => 'plus']) New draw</button>@endcan
    </div>
  </div>

  @if(session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      {{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  @endif

  @if($event->draws->isNotEmpty())
    @php
      $drawCount = $event->draws->count();
      $generatedCount = $event->draws->where('draw_fixtures_count', '>', 0)->count();
      $publishedCount = $event->draws->where('published', true)->count();
      $scheduledCount = $event->draws->filter(fn ($draw) => ($draw->schedule_publication_state['saved'] ?? $draw->order_of_play_count) > 0)->count();
      $schedulePublishedCount = $event->draws->filter(fn ($draw) => ($event->draw_hub_publicly_visible ?? $event->published) && $draw->published && ($draw->schedule_publication_state['status'] ?? '') === 'Published')->count();
      $pendingScheduleCount = $event->draws->filter(fn ($draw) => ($draw->schedule_publication_state['pending'] ?? 0) > 0)->count();
    @endphp
    @if($pendingScheduleCount > 0)
      <div class="alert alert-info" role="status">{{ $pendingScheduleCount }} {{ Str::plural('draw', $pendingScheduleCount) }} with saved times that are not public. This includes deliberately hidden days. Use the day controls below to choose which days players can see.</div>
    @endif
    <details class="card mb-3"><summary class="p-3">Publication summary</summary>
    <section aria-labelledby="release-readiness-heading">
      <div class="card-body">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
          <div>
            <h2 id="release-readiness-heading" class="h5 mb-1">Parent release readiness</h2>
            <p class="text-muted small mb-0">Publishing a draw reveals players and structure. Publishing its schedule separately reveals match times and venues. Neither step happens automatically.</p>
          </div>
          @if($event->published)
            <a class="btn btn-sm btn-outline-primary" href="{{ route('events.show', $event) }}" target="_blank" rel="noopener">
              Preview parent page <i class="ti ti-external-link ms-1" aria-hidden="true"></i>
            </a>
          @else
            <span class="badge bg-label-warning">Event page is not published</span>
          @endif
        </div>
        <div class="row g-2 mt-2">
          <div class="col-6 col-lg-3"><div class="border rounded p-2"><small class="text-muted d-block">Draws generated</small><strong>{{ $generatedCount }}/{{ $drawCount }}</strong></div></div>
          <div class="col-6 col-lg-3"><div class="border rounded p-2"><small class="text-muted d-block">Draws published</small><strong>{{ $publishedCount }}/{{ $drawCount }}</strong></div></div>
          <div class="col-6 col-lg-3"><div class="border rounded p-2"><small class="text-muted d-block">Schedules prepared</small><strong>{{ $scheduledCount }}/{{ $drawCount }}</strong></div></div>
          <div class="col-6 col-lg-3"><div class="border rounded p-2"><small class="text-muted d-block">Schedules published</small><strong>{{ $schedulePublishedCount }}/{{ $drawCount }}</strong></div></div>
        </div>
        @if($pendingScheduleCount > 0)
          <div class="alert alert-warning mt-3 mb-0" role="status">
            <strong>{{ $pendingScheduleCount }} {{ Str::plural('draw', $pendingScheduleCount) }} with saved times that are not public.</strong>
            Hidden days are included. Review the day controls and publish only the days players should see.
          </div>
        @endif
      </div>
    </section>
    </details>
  @endif

  @include('backend.headOffice.partials.whole-day-publication', ['easyDayPublication' => true])

  <section class="draws-overview" aria-labelledby="draws-heading">
    <div class="draws-toolbar">
      <div>
        <h2 id="draws-heading">Tournament draws <span class="draws-total">{{ $event->draws->count() }}</span></h2>
        <p>Player draws, match schedules and publication—all in one place.</p>
      </div>
      @if($event->draws->isNotEmpty())
        <div class="draws-filters">
          @can('event.manage', $event)
            <a class="btn draws-button draws-button-primary" data-schedule-all-event-draws href="{{ route('backend.event-venue-schedule.index', ['event' => $event->id, 'three_day_event' => 1]) }}">Schedule all draws</a>
          @endcan
          <label class="visually-hidden" for="draw-search">Search draws</label>
          <div class="draws-search">@include('backend.headOffice.partials.draw-icon', ['icon' => 'search'])<input id="draw-search" type="search" class="form-control" placeholder="Search draws or formats…" autocomplete="off"></div>
        </div>
      @endif
    </div>
    @if($event->draws->isNotEmpty())
      <div class="draws-list-controls">
        <div class="draws-status-filters" role="group" aria-label="Filter draws by publication status">
          <input type="hidden" id="draw-status" value="">
          <button type="button" data-draw-filter="" aria-pressed="true">All draws <span>{{ $event->draws->count() }}</span></button>
          <button type="button" data-draw-filter="0" aria-pressed="false"><span class="draws-status-dot is-draft" aria-hidden="true"></span>Draft <span>{{ $event->draws->where('published', false)->count() }}</span></button>
          <button type="button" data-draw-filter="1" aria-pressed="false"><span class="draws-status-dot is-published" aria-hidden="true"></span>Published <span>{{ $event->draws->where('published', true)->count() }}</span></button>
        </div>
        <p id="draw-filter-count" role="status" aria-live="polite">Showing {{ $event->draws->count() }} draws</p>
      </div>
      <details class="m-3"><summary>Actions for multiple draws</summary><div class="draws-bulk-actions" aria-label="Actions for selected draws">
        <label class="draws-select-all" for="draw-select-all">
          <input class="form-check-input" id="draw-select-all" type="checkbox">
          <span>Select all visible</span>
        </label>
        <span id="draw-selection-count" class="draws-selection-count" role="status" aria-live="polite">0 selected</span>
        <div class="draws-bulk-buttons">
          <button type="button" class="btn draws-button draws-button-secondary" id="schedule-selected" disabled>
            @include('backend.headOffice.partials.draw-icon', ['icon' => 'calendar']) Schedule selected
          </button>
          @if($event->draws->contains(fn($draw) => Gate::allows('publish', $draw)))
            <button type="button" class="btn draws-button draws-button-primary" id="publish-selected-draws" disabled>
              <i class="ti ti-eye" aria-hidden="true"></i> Publish draws
            </button>
            <button type="button" class="btn draws-button draws-button-secondary" id="unpublish-selected-draws" disabled>
              <i class="ti ti-eye-off" aria-hidden="true"></i> Unpublish draws
            </button>
            <button type="button" class="btn draws-button draws-button-secondary" id="publish-selected-times" disabled>
              <i class="ti ti-clock" aria-hidden="true"></i> Publish times
            </button>
            <button type="button" class="btn draws-button draws-button-secondary" id="unpublish-selected-times" disabled>
              <i class="ti ti-clock-off" aria-hidden="true"></i> Unpublish times
            </button>
          @endif
        </div>
      </div></details>
      <div class="draws-column-headings" aria-hidden="true"><span>Division</span><span>Draw format</span><span>Matches</span><span>Venue</span><span class="draws-actions-label">Actions</span></div>
    @endif
    @forelse($event->draws as $draw)
      @include('backend.headOffice.partials.individual-draw-row')
    @empty
      <div class="text-center p-5">
        <h3 class="h5">Create your first draw</h3>
        <p class="text-muted mb-0">Use New draw to name a division, then choose its format and players.</p>
      </div>
    @endforelse
    @if($event->draws->isNotEmpty())
      <div id="draw-no-results" class="text-center p-4" hidden>
        <p class="mb-2">No draws match these filters.</p>
        <button id="draw-clear-filters" type="button" class="btn btn-sm btn-outline-secondary">Clear filters</button>
      </div>
    @endif
  </section>
  @if($event->isInterprovincialTrials())
    @can('event.manage', $event)
      <details class="card mt-3"><summary class="p-3">Setup help</summary>
        @include('backend.headOffice.partials.organiser-setup')
      </details>
    @endcan
  @endif
  @if($event->relationLoaded('categoryEvents'))
    <details class="card mt-3" data-draw-categories>
      <summary class="p-3">Categories and player counts</summary>
      <section class="card-body pt-0" aria-label="Categories and player counts">
      @forelse($event->categoryEvents as $progressCategory)
        @php
          $categoryDraws = $event->draws->where('category_event_id', $progressCategory->id);
        @endphp
        <div class="border-top py-3 category-draw-action">
          <div>
          <strong>{{ $progressCategory->category?->name ?? 'Category #'.$progressCategory->id }}</strong>
          <span class="d-block text-muted small">{{ $progressCategory->eligible_draw_entries_count }} eligible {{ Str::plural('player', $progressCategory->eligible_draw_entries_count) }}</span>
          </div><div class="d-flex flex-wrap gap-2">
          @if($categoryDraws->isNotEmpty())
            <span class="text-muted small">{{ $categoryDraws->count() }} saved {{ Str::plural('draw', $categoryDraws->count()) }}</span>
          @endif
          @can('individual-draw.create', $event)<button type="button" class="btn btn-primary" data-create-category="{{ $progressCategory->id }}" data-bs-toggle="modal" data-bs-target="#createDrawModal">{{ $categoryDraws->isEmpty() ? 'Create draw' : 'Add another draw' }}</button>@endcan
          </div>
        </div>
      @empty
        <p class="mb-0">No categories created yet. Add event categories before placing players.</p>
        @can('event-category.manage', $event)<a class="btn btn-primary align-self-start mt-3" href="{{ route('admin.events.categories', $event) }}">Add categories</a>@endcan
      @endforelse
      <div class="mt-3">
        @can('event-category.manage', $event)<a href="{{ route('admin.events.categories', $event) }}">Manage event categories</a>@endcan
        <p class="small text-muted mb-0 mt-2">A category can have separate draws, each with its own players and winner. Choose each draw's format and place players separately, then prepare the schedules. Draws and match times are published separately after review.</p>
      </div>
      </section>
    </details>
  @endif

  <p id="draw-seed-display-feedback" class="small mt-3" role="status" aria-live="polite"></p>
  @include('backend.headOffice.partials.draw-seed-display-modal')
</div>
