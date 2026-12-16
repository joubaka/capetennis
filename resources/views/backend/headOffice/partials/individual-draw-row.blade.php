@php
  $isFlexible = (bool) $draw->is_flexible;
  $scheduleState = $draw->schedule_publication_state ?? ['saved' => (int) $draw->order_of_play_count, 'published' => $draw->oop_published ? (int) $draw->order_of_play_count : 0, 'pending' => $draw->oop_published ? 0 : (int) $draw->order_of_play_count, 'status' => $draw->oop_published ? 'Published' : ($draw->order_of_play_count > 0 ? 'Unpublished' : 'Not scheduled')];
  $hasPublicTimes = $scheduleState['published'] > 0;
  $timesVisible = $draw->published && ($draw->event->draw_hub_publicly_visible ?? $draw->event->published);
  $needsSchedulePublication = $scheduleState['saved'] > 0 && ($scheduleState['pending'] > 0 || ! $hasPublicTimes);
  $drawUrl = route('backend.draw.roundrobin.show', $draw->id);
  $format = \App\Http\Controllers\Backend\DrawSetupController::OPTIONS[$draw->settings?->workflow][0]
    ?? ($isFlexible ? 'Custom Monrad' : null);
  $publishUrl = $isFlexible
    ? route('flexible-monrad.publish', $draw->id)
    : route('draw.toggle.publish', $draw->id);
  $publishRevision = $draw->relationLoaded('flexibleMonrad') ? ($draw->flexibleMonrad?->revision ?? 0) : 0;
  $flexibleGraph = $draw->relationLoaded('flexibleMonrad') ? ($draw->flexibleMonrad?->graph ?? []) : [];
  $pendingLateWithdrawalCount = $draw->getAttribute('pending_late_withdrawal_count');
  $pendingLateWithdrawalCount ??= count(array_diff(
      array_map('intval', array_keys($flexibleGraph['late_withdrawals'] ?? [])),
      array_map('intval', $flexibleGraph['withdrawn'] ?? [])
    ));
  $roundRobinTotal = (int) ($draw->getAttribute('round_robin_fixture_count') ?? 0);
  $roundRobinCompleted = (int) ($draw->getAttribute('round_robin_completed_count') ?? 0);
  $roundRobinRemaining = max(0, $roundRobinTotal - $roundRobinCompleted);
  $playoffFixtureCount = (int) ($draw->getAttribute('playoff_fixture_count') ?? 0);
  $progressReady = $roundRobinTotal > 0 && $roundRobinRemaining === 0 && ! $draw->locked;
  $progressLabel = $draw->locked
    ? 'Locked'
    : ($roundRobinTotal === 0
      ? 'Awaiting fixtures'
      : ($roundRobinRemaining > 0
        ? $roundRobinRemaining.' '.Str::plural('result', $roundRobinRemaining).' left'
        : ($playoffFixtureCount > 0 ? 'Refresh playoffs' : 'Review & progress')));
  if ($draw->isTwoStageRoundRobin()) {
    $sourceIds = $draw->groups()->where('round_robin_phase', 1)->pluck('id');
    $roundRobinTotal = $draw->drawFixtures()->where('stage', 'RR')->whereIn('draw_group_id', $sourceIds)->count();
    $roundRobinCompleted = $draw->drawFixtures()->where('stage', 'RR')->whereIn('draw_group_id', $sourceIds)->whereHas('fixtureResults')->count();
    $roundRobinRemaining = max(0, $roundRobinTotal - $roundRobinCompleted);
    $secondCreated = $draw->hasConfirmedSecondRoundRobin();
    $progressReady = !$draw->locked && !$secondCreated && $roundRobinTotal > 0 && $roundRobinRemaining === 0;
    $progressLabel = $secondCreated ? 'Stage 2 created' : ($progressReady ? 'Review & progress' : 'Stage 1 incomplete');
  }
  $playoffNameRefresh = app(\App\Services\Draw\InterproPlayoffRefreshService::class)->available($draw);
  $progressHelp = $playoffNameRefresh && !$draw->locked
    ? 'Update available playoff names while retaining the confirmed round-robin positions.'
    : ($draw->locked
    ? 'Unlock this draw before progressing it.'
    : ($roundRobinTotal === 0
      ? 'Create the round-robin fixtures before progressing this draw.'
      : ($roundRobinRemaining > 0
        ? 'Complete all round-robin results first. '.$roundRobinRemaining.' of '.$roundRobinTotal.' matches still need a result.'
        : ($draw->isTwoStageRoundRobin() ? 'Review and confirm the first-stage standings before creating the second round robin.' : 'Review and confirm the final standings before creating the playoffs.'))));
@endphp
<article class="draw-overview-row" data-draw-id="{{ $draw->id }}"
         data-name="{{ $draw->drawName }}" data-format="{{ $format ?? '' }}" data-published="{{ $draw->published ? '1' : '0' }}"
         data-schedule="{{ $hasPublicTimes ? '1' : '0' }}" data-has-schedule="{{ $scheduleState['saved'] > 0 ? '1' : '0' }}" data-schedule-pending="{{ $needsSchedulePublication ? '1' : '0' }}"
         data-schedulable="{{ !$draw->locked && !$draw->published ? '1' : '0' }}">
  <div class="draw-overview-info">
    <label class="draw-row-selector" for="draw-select-{{ $draw->id }}">
      <input class="form-check-input draw-select" id="draw-select-{{ $draw->id }}" type="checkbox" value="{{ $draw->id }}">
      <span class="visually-hidden">Select {{ $draw->drawName }}</span>
    </label>
    <span class="draw-division-mark">@include('backend.headOffice.partials.draw-icon', ['icon' => 'bracket'])</span>
    <div class="draw-division-text">
      <h3 class="h6 mb-0 draw-overview-title"><a href="{{ $drawUrl }}" class="draw-overview-name">{{ $draw->drawName }}</a>
        @if($pendingLateWithdrawalCount > 0)
          <a href="{{ $drawUrl }}" class="draw-attention-badge" aria-label="{{ $pendingLateWithdrawalCount }} late {{ Str::plural('withdrawal', $pendingLateWithdrawalCount) }} {{ $pendingLateWithdrawalCount === 1 ? 'requires' : 'require' }} attention in {{ $draw->drawName }}" title="Open draw to review the late withdrawal">
            <i class="ti ti-alert-triangle-filled" aria-hidden="true"></i>
            {{ $pendingLateWithdrawalCount }} {{ Str::plural('late withdrawal', $pendingLateWithdrawalCount) }}
          </a>
        @endif
      </h3>
      <div class="draw-division-state"><span class="draw-publication {{ $draw->published ? 'is-published' : 'is-draft' }}"><span class="draws-status-dot" aria-hidden="true"></span>{{ $draw->published ? 'Published' : 'Draft' }}</span>
      <span class="draw-publication {{ $scheduleState['status'] === 'Published' && $timesVisible ? 'is-published' : 'is-draft' }}">
        <i class="ti ti-calendar-event" aria-hidden="true"></i>
        {{ $scheduleState['status'] === 'Published' ? ($timesVisible ? 'Schedule published' : 'Times prepared · preview only') : $scheduleState['status'] }}{{ $hasPublicTimes && !$timesVisible && $scheduleState['status'] !== 'Published' ? ' · preview only' : '' }}
      </span>
      @if($draw->locked)<span class="draw-lock">@include('backend.headOffice.partials.draw-icon', ['icon' => 'lock']) Locked</span>@endif</div>
    </div>
  </div>
  <div class="draw-format-cell"><span class="draw-column-label">Format</span><span class="{{ $format ? 'draw-format-name' : 'draw-format-unset' }}">{{ $format ?? 'Not specified' }}</span></div>
  <div class="draw-match-cell"><span class="draw-column-label">Matches</span><span class="draw-match-count" aria-label="{{ $draw->draw_fixtures_count }} {{ Str::plural('match', $draw->draw_fixtures_count) }}">{{ $draw->draw_fixtures_count }}</span>
    @if($draw->hasRoundRobinProgression() && $roundRobinTotal > 0)
      <span class="d-block small text-muted">{{ $roundRobinCompleted }}/{{ $roundRobinTotal }} RR results</span>
    @endif
  </div>
  <div class="draw-venue-cell">
      <span class="draw-column-label">Venue</span>
      @if($draw->scheduled_venue_names)
        <span class="d-block draw-scheduled-venues">Scheduled: {{ implode(', ', $draw->scheduled_venue_names) }}</span>
      @endif
      @can('update', $draw)
      <button type="button" class="btn btn-link p-0 text-start btn-add-venues"
              data-draw-id="{{ $draw->id }}" data-draw-name="{{ $draw->drawName }}"
              data-edit-url="{{ route('backend.draw.venues.edit', $draw) }}"
              data-store-url="{{ route('backend.draw.venues.store', $draw) }}"
              aria-label="Assign venues to {{ $draw->drawName }}">
      @endcan
      <span class="d-block small"><span>Planned: </span><span class="draw-venues" data-draw-id="{{ $draw->id }}" data-empty-label="{{ $draw->scheduled_venue_names ? 'Not configured' : 'Venues not set' }}">
        @forelse($draw->venues as $venue)
          <span>{{ $venue->name }} ({{ $venue->pivot->num_courts }} {{ Str::plural('court', $venue->pivot->num_courts) }}){{ !$loop->last ? ', ' : '' }}</span>
        @empty
          {{ $draw->scheduled_venue_names ? 'Not configured' : 'Venues not set' }}
        @endforelse
      </span></span>
      @can('update', $draw)</button>@endcan
  </div>
  <div class="draw-overview-actions">
    @can('event.manage', $draw->event)
      @if(!$draw->setup_complete)
        <a class="btn btn-outline-primary" data-draw-guide-open href="{{ route('draw.guide.show', [$draw->event_id, $draw]) }}">Continue setup</a>
      @endif
      @if($scheduleState['saved'] > 0 && !$draw->locked)<a class="btn btn-outline-primary" href="{{ route('backend.event-venue-schedule.rain-delay', ['event' => $draw->event_id, 'draw_id' => $draw->id]) }}">Rain delay</a>@endif
    @endcan
    <div class="dropdown">
      <button type="button" class="btn draws-button draw-more-button dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside"
              aria-expanded="false" aria-label="Actions for {{ $draw->drawName }}">Actions</button>
      <ul class="dropdown-menu dropdown-menu-end">
    <li><a class="dropdown-item" href="{{ $drawUrl }}">Manage draw</a></li>
    @can('event.manage', $draw->event)
      @if($draw->setup_complete)
        <li><a class="dropdown-item" data-draw-guide-open href="{{ route('draw.guide.show', [$draw->event_id, $draw]) }}">Review setup</a></li>
      @endif
    @endcan
    @if($isFlexible)
      @can('update', $draw)
        <li><a class="dropdown-item" href="{{ $drawUrl }}#edit-starting-positions">Edit draw</a></li>
      @endcan
    @endif
    <li><a class="dropdown-item" href="{{ route('backend.event-venue-schedule.index', ['event' => $draw->event_id, 'draw_ids' => [$draw->id]]) }}">@include('backend.headOffice.partials.draw-icon', ['icon' => 'calendar']) <span>Schedule</span></a></li>
    @if($draw->hasRoundRobinProgression())
      @can('progress', $draw)
        <li><button type="button" class="dropdown-item progress-draw"
                data-url="{{ route('backend.draw.progress', $draw) }}"
                data-review-url="{{ route('backend.draw.progress-review', $draw) }}"
                data-draw-name="{{ $draw->drawName }}"
                data-progress-ready="{{ $progressReady ? '1' : '0' }}"
                @disabled(! $progressReady)
                title="{{ $progressHelp }}"
                aria-label="{{ $progressReady ? 'Review and progress' : 'Cannot progress' }} {{ $draw->drawName }}: {{ $progressHelp }}">
          <i class="ti ti-player-track-next" aria-hidden="true"></i>
          <span>{{ $progressLabel }}</span>
        </button></li>
      @endcan
    @endif
    @can('publish', $draw)
      <li><button type="button" class="dropdown-item toggle-publish"
              data-url="{{ $publishUrl }}" data-draw-name="{{ $draw->drawName }}"
              data-published="{{ $draw->published ? '1' : '0' }}"
              @if($isFlexible) data-revision="{{ $publishRevision }}" @endif
              @if($draw->published && $draw->locked) disabled title="Unlock this draw before unpublishing it" @endif
              @if(!$draw->published && !$format) disabled title="Select a draw format before publishing" @endif
              aria-label="{{ $draw->published ? 'Unpublish' : 'Publish' }} {{ $draw->drawName }}">
        <i class="ti ti-{{ $draw->published ? 'eye-off' : 'eye' }}" aria-hidden="true"></i>
        <span>{{ $draw->published ? 'Unpublish' : 'Publish' }}</span>
      </button></li>
    @endcan
    @can('publish', $draw)
      @if($scheduleState['saved'] > 0 || $hasPublicTimes)
        <li><button type="button"
                class="dropdown-item toggle-schedule-publication"
                data-url="{{ route('draw.toggle.publish.schedule', $draw) }}"
                data-draw-name="{{ $draw->drawName }}"
                data-draw-published="{{ $timesVisible ? '1' : '0' }}"
                data-published="{{ $hasPublicTimes && !$needsSchedulePublication ? '1' : '0' }}" data-action="{{ $needsSchedulePublication ? 'publish' : 'unpublish' }}">
          <i class="ti ti-clock" aria-hidden="true"></i>
          <span>{{ $needsSchedulePublication ? ($hasPublicTimes ? 'Publish updates' : 'Publish times') : 'Unpublish times' }}</span>
        </button></li>
        @if($hasPublicTimes && $needsSchedulePublication)
          <li><button type="button" class="dropdown-item toggle-schedule-publication" data-url="{{ route('draw.toggle.publish.schedule', $draw) }}" data-draw-name="{{ $draw->drawName }}" data-draw-published="{{ $timesVisible ? '1' : '0' }}" data-published="1" data-action="unpublish">Unpublish times</button></li>
        @endif
      @endif
    @endcan
        <li><a class="dropdown-item" href="{{ $drawUrl }}#print">Print draw</a></li>
        @if($isFlexible)
          @can('view', $draw)
            <li><button type="button" class="dropdown-item" data-draw-seed-display="{{ $draw->id }}" data-draw-name="{{ $draw->drawName }}">Show/hide seeds</button></li>
          @endcan
        @endif
        @if($draw->published || $draw->oop_published)<li><a class="dropdown-item" href="{{ $draw->usesFlexibleMonrad() ? route('public.flexible-monrad.show', $draw) : route('public.roundrobin.show', $draw) }}" target="_blank" rel="noopener">{{ $draw->published ? 'Open public draw' : 'Preview times on front page' }}</a></li>@endif
        @if(Gate::allows('super-user') || (!$draw->locked && !$draw->published && Gate::allows('delete', $draw)))
          <li><hr class="dropdown-divider"></li>
          <li><details class="draw-advanced-actions">
            <summary>Advanced</summary>
            <div>
              @can('super-user')
                <a class="dropdown-item" href="{{ route('engine.draw.show', $draw->id) }}"><i class="ti ti-tool me-2" aria-hidden="true"></i>Engine diagnostics</a>
              @endcan
              @if(!$draw->locked && !$draw->published)
                @can('delete', $draw)
                  <button type="button" class="dropdown-item text-danger btn-delete-draw" data-url="{{ route('draws.destroy', $draw->id) }}" data-draw-name="{{ $draw->drawName }}"><i class="ti ti-trash me-2" aria-hidden="true"></i>Delete draw</button>
                @endcan
              @endif
            </div>
          </details></li>
        @endif
      </ul>
    </div>
  </div>
</article>

@include('backend.draw.partials.guide-modal')
