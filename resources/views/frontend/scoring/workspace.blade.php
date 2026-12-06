@extends('layouts/layoutMaster')

@section('title', 'Venue scoring — ' . $event->name)

@section('page-style')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.css') }}">
<style>
  .scoring-shell { max-width: 1280px; margin-inline: auto; }
  .scoring-shell.is-refreshing { opacity: .65; pointer-events: none; }
  .scoring-hero {
    position: relative;
    overflow: hidden;
    color: #fff;
    background: linear-gradient(135deg, var(--ct-ink, #172e45) 0%, #0e5360 72%, var(--ct-accent, #14796e) 145%);
    border: 0;
  }
  .scoring-hero::after {
    position: absolute;
    top: -7rem;
    right: -4.5rem;
    width: 13rem;
    height: 13rem;
    border: 1px solid rgba(255, 255, 255, .16);
    border-radius: 50%;
    content: '';
  }
  .scoring-hero-main { position: relative; z-index: 1; display: grid; grid-template-columns: minmax(0, 1fr) minmax(12rem, 17rem) auto; align-items: center; gap: 1.5rem; }
  .scoring-hero-copy { min-width: 0; }
  .scoring-hero-copy .scoring-title { color: #fff !important; }
  .scoring-hero-eyebrow { color: rgba(255, 255, 255, .72); font-size: .72rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
  .scoring-hero-context { color: rgba(255, 255, 255, .8); }
  .scoring-venue { display: block; color: #fff; font-size: 1.05rem; font-weight: 700; overflow-wrap: anywhere; }
  .scoring-hero-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: .5rem; max-width: 24rem; }
  .scoring-hero-actions .btn { min-height: 44px; max-width: 100%; white-space: normal; }
  .scoring-hero .btn-light { color: var(--ct-ink, #172e45); }
  .scoring-hero .btn-outline-light { color: #fff; border-color: rgba(255, 255, 255, .55); background: rgba(255, 255, 255, .06); }
  .scoring-hero .btn-outline-light:hover { color: var(--ct-ink, #172e45) !important; background: #fff !important; border-color: #fff !important; }
  .scoring-progress { height: .45rem; background: rgba(255,255,255,.22); }
  .scoring-progress .progress-bar { background: #78d8b2; }
  .scoring-section-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; }
  .scoring-filter { min-height: 44px; flex: 0 0 auto; white-space: nowrap; padding-inline: .9rem; padding-block: .45rem; }
  .scoring-select-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; }
  .scoring-select-grid > div { min-width: 0; }
  .scoring-context-summary { display: flex; align-items: center; justify-content: space-between; gap: .75rem; min-height: 52px; cursor: pointer; list-style: none; }
  .scoring-context-summary::-webkit-details-marker { display: none; }
  .scoring-filter-card > .scoring-context-summary { background: #eef7f5; color: #145e55; }
  .scoring-filter-card > .scoring-context-summary:hover { background: #dff0ec; }
  .scoring-context-summary:focus-visible { outline: 2px solid var(--ct-accent, #14796e); outline-offset: -2px; }
  .scoring-context-toggle { display: inline-flex; align-items: center; gap: .4rem; flex-shrink: 0; padding: .3rem .65rem; border: 1px solid #9fcac1; border-radius: 6px; background: #fff; font-size: .82rem; font-weight: 700; }
  .scoring-context-close { display: none; }
  .scoring-filter-card[open] > .scoring-context-summary .scoring-context-open { display: none; }
  .scoring-filter-card[open] > .scoring-context-summary .scoring-context-close { display: inline; }
  .scoring-context-summary .ti-chevron-down { transition: transform .2s ease; }
  .scoring-filter-card[open] > .scoring-context-summary .ti-chevron-down { transform: rotate(180deg); }
  .scoring-filter-label { color: var(--ct-muted, #66788a); font-size: .72rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; }
  .scoring-select { min-height: 44px; font-weight: 600; color: var(--ct-ink, #172e45); }
  .scoring-status-strip { display: flex; flex-wrap: wrap; gap: .4rem; min-width: 0; }
  .scoring-queue-toolbar > .scoring-status-strip { flex: 1; }
  .scoring-status-strip .scoring-filter-unscheduled { margin-inline-start: auto; border: 2px solid #d97706 !important; }
  .scoring-filter-unscheduled:focus-visible { outline: 2px solid var(--ct-ink, #172e45); outline-offset: 2px; }
  .scoring-operator { border-top: 1px solid var(--ct-border, #e1e8ee); }
  .scoring-operator .operator-summary { min-height: 52px; padding: .7rem 1rem; }
  .operator-change { margin-left: auto; color: var(--ct-accent, #14796e); font-size: .82rem; font-weight: 700; }
  .scoring-operator .operator-summary > span { min-width: 0; overflow-wrap: anywhere; }
  .scoring-operator .operator-change { flex-shrink: 0; }
  .scoring-operator .form-control, .scoring-operator .btn { min-height: 44px; }
  .scoring-queue-toolbar { display: flex; align-items: center; gap: .75rem; padding: .55rem; background: var(--ct-soft, #eef3f6); border: 1px solid var(--ct-border, #e1e8ee); border-radius: 12px; }
  .scoring-queue-summary { color: var(--ct-muted, #66788a); font-size: .875rem; white-space: nowrap; }
  .match-card { border-left: 5px solid #8aa0b2; transition: background-color .2s ease, border-color .2s ease; }
  .match-card.is-playing { background: #fff8ed; border-left-color: #d98b10; }
  .match-card.is-completed { background: #f0f8f5; border-left-color: var(--ct-accent, #14796e); }
  .match-card.is-waiting { border-left-color: #aebbc6; }
  .match-card .card-body { padding: .85rem 1rem; }
  .match-card-header { display: flex; justify-content: space-between; align-items: center; gap: .75rem; margin-bottom: .4rem; }
  .match-meta { display: flex; flex-wrap: wrap; gap: .35rem .8rem; color: var(--ct-muted, #66788a); font-size: .86rem; }
  .match-status { flex: 0 0 auto; }
  .match-status-light { display: inline-block; width: .55rem; height: .55rem; margin-right: .3rem; border-radius: 50%; background: currentColor; vertical-align: .03rem; }
  .match-card-main { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; align-items: center; gap: 1rem; }
  .match-identity { min-width: 0; }
  .match-players { display: flex; align-items: baseline; gap: .55rem; min-width: 0; }
  .match-player { font-size: .96rem; font-weight: 650; min-width: 0; overflow-wrap: anywhere; }
  .match-player.is-winner { color: #166534; }
  .match-player.is-loser { color: #b91c1c; }
  .match-versus { color: var(--ct-muted, #66788a); font-size: .8rem; font-weight: 700; text-transform: uppercase; }
  .match-score { min-width: 90px; font-size: .96rem; font-weight: 750; color: var(--ct-ink, #172e45); text-align: right; }
  .match-score.is-empty { color: var(--ct-muted, #66788a); font-size: .82rem; font-weight: 600; }
  .score-action { min-height: 44px; white-space: normal; }
  .match-actions { display: flex; align-items: center; justify-content: flex-end; gap: .45rem; }
  .court-label.is-playing { color: #8b5600; font-weight: 750; }
  .court-label.is-completed { color: var(--ct-accent, #14796e); font-weight: 750; }
  .score-input { min-height: 48px; font-size: 1.05rem; text-align: center; }
  .operator-summary { cursor: pointer; list-style: none; }
  .operator-summary::-webkit-details-marker { display: none; }
  #score-filter-empty { border: 1px dashed var(--ct-border, #e1e8ee); background: var(--ct-surface, #fff); }
  .next-court-panel { width: min(92vw, 390px) !important; }
  .next-court-match { border-left: 4px solid var(--ct-accent, #14796e); }
  .next-court-match .card-body, .next-court-panel .offcanvas-header > div { min-width: 0; overflow-wrap: anywhere; }
  .next-court-match .badge { flex-shrink: 0; align-self: flex-start; }
  #score-entry-modal .modal-header > div { min-width: 0; }
  #score-match-title, #score-home-label, #score-away-label { overflow-wrap: anywhere; }
  #score-entry-modal .btn { min-height: 44px; white-space: normal; }
  #score-entry-modal .btn-close, .next-court-panel .btn-close { min-width: 44px; min-height: 44px; padding: 0; margin: 0; flex-shrink: 0; }
  .scoring-activity summary { min-height: 54px; cursor: pointer; list-style: none; }
  .scoring-activity summary::-webkit-details-marker { display: none; }
  @media (max-width: 991.98px) {
    .scoring-hero-main { grid-template-columns: minmax(0, 1fr) minmax(12rem, 16rem); }
    .scoring-hero-actions { grid-column: 1 / -1; justify-content: flex-start; }
  }
  @media (max-width: 575.98px) {
    .scoring-shell { margin-inline: 0; }
    .scoring-title { font-size: 1rem; line-height: 1.35; overflow-wrap: anywhere; }
    .scoring-hero-eyebrow { display: none; }
    .scoring-venue { font-size: 1.2rem; line-height: 1.3; margin-bottom: .2rem; }
    .scoring-hero { margin-bottom: 1rem !important; }
    .scoring-hero .card-body { padding: 1rem !important; }
    .scoring-hero-main { grid-template-columns: minmax(0, 1fr); gap: .75rem; }
    .scoring-hero-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .scoring-hero-actions .btn { min-width: 0; white-space: normal; padding-inline: .5rem; }
    .scoring-hero-actions .scoring-next-action { grid-column: 1 / -1; grid-row: 1; }
    .scoring-hero-actions .btn:only-child { grid-column: 1 / -1; }
    .scoring-filter-card { margin-inline: -.75rem; border-radius: 0; border-inline: 0; }
    .scoring-filter-card .card-body { padding-inline: .75rem !important; }
    .scoring-select-grid { grid-template-columns: minmax(0, 1fr); gap: .65rem; }
    .scoring-status-strip {
      flex-wrap: nowrap;
      overflow-x: auto;
      max-width: calc(100% + 1.5rem);
      margin-inline: -.75rem;
      padding: .125rem .75rem .5rem;
      scroll-padding-inline: .75rem;
      scrollbar-width: thin;
      -webkit-overflow-scrolling: touch;
    }
    .scoring-section-heading { display: block; }
    .scoring-queue-summary { margin-top: .35rem; white-space: normal; }
    .scoring-queue-toolbar { margin-inline: -.75rem; padding-inline: .75rem; overflow: hidden; border-inline: 0; border-radius: 0; }
    .match-card-header { align-items: flex-start; flex-wrap: wrap; }
    .match-meta { min-width: 0; overflow-wrap: anywhere; }
    .match-card-main { grid-template-columns: minmax(0, 1fr); gap: .65rem; }
    .match-identity { grid-column: 1 / -1; }
    .match-players { display: grid; grid-template-columns: minmax(0, 1fr); gap: .15rem; }
    .match-score { min-width: 0; text-align: left; }
    .match-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); width: 100%; }
    .match-actions .btn { min-width: 0; padding-inline: .5rem; }
    .match-actions .btn:only-child { grid-column: 1 / -1; }
    #score-entry-modal { padding: 0 !important; }
    #score-entry-modal .modal-dialog { margin: 0; padding: 0; width: 100%; height: 100vh; height: 100dvh; min-height: 0; }
    #score-entry-modal .btn-close { transform: none !important; transition: none; }
    #score-entry-modal .modal-content { width: 100%; height: 100%; min-height: 0; margin: 0; border: 0; border-radius: 0; }
    #score-entry-modal .modal-header { padding: .75rem; flex-shrink: 0; align-items: flex-start; }
    #score-entry-modal .modal-title { font-size: 1rem; line-height: 1.35; }
    #score-entry-modal .modal-body { min-height: 0; overflow-y: auto; padding: .75rem; }
    #score-entry-modal .modal-footer { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .5rem; padding: .75rem; padding-bottom: max(.75rem, env(safe-area-inset-bottom)); flex-shrink: 0; }
    #score-entry-modal .modal-footer > * { margin: 0 !important; min-width: 0; }
    #score-clear { grid-column: 1 / -1; grid-row: 2; }
  }
</style>
@endsection

@section('content')
<meta name="csrf-token" content="{{ csrf_token() }}">

<div class="container-xxl py-3 py-md-4">
  <div class="scoring-shell"
       data-playoff-progression='@json($playoffProgression)'
       data-selected-venue="{{ $selectedVenue?->id }}"
       data-available-venues='@json($venues->pluck('id')->map(fn($id) => (int) $id)->values())'
       data-force-all-venues="{{ request()->boolean('all_venues') ? '1' : '0' }}">
    @include('frontend.scoring.partials.draw-preview')
    @foreach($playoffProgression as $progressDrawId => $progress)
      @if($progress['pending'] && $progress['total'] > 0 && $progress['completed'] === $progress['total'] && (!$selectedDraw || $selectedDraw->id === $progressDrawId))
        <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2" role="status">
          <span><strong>{{ $progress['drawName'] }}</strong>: {{ $progress['ready'] ? 'all group results are complete. Review the standings to confirm progression to the '.$progress['destination'].'.' : $progress['message'] }}</span>
          <button type="button" class="btn btn-primary progress-draw" data-url="{{ $progress['url'] }}" data-review-url="{{ $progress['reviewUrl'] }}" data-draw-name="{{ $progress['drawName'] }}" @disabled(!$progress['ready'])>Review &amp; progress to {{ $progress['destination'] }}</button>
        </div>
      @endif
    @endforeach
    <div class="offcanvas offcanvas-end next-court-panel" tabindex="-1" id="next-on-court-panel"
         aria-labelledby="next-on-court-title">
      <div class="offcanvas-header border-bottom">
        <div>
          <div class="small text-muted text-uppercase fw-semibold">{{ $selectedVenue?->name ?? 'All venues' }}</div>
          <h2 class="offcanvas-title h5 mb-0" id="next-on-court-title">Next two matches</h2>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
      </div>
      <div class="offcanvas-body bg-light">
        @forelse($nextMatches as $nextMatch)
          @php
            $nextIsTeam = $nextMatch instanceof \App\Models\TeamFixture;
            if ($nextIsTeam) {
              $nextHomePlayers = collect($nextMatch->lineup_display['home']['players'])->pluck('name');
              $nextAwayPlayers = collect($nextMatch->lineup_display['away']['players'])->pluck('name');
              $nextHome = $nextHomePlayers->isNotEmpty() ? $nextHomePlayers->implode(' + ') : ($nextMatch->homeTeam?->name ?? $nextMatch->region1Name?->name ?? 'To be decided');
              $nextAway = $nextAwayPlayers->isNotEmpty() ? $nextAwayPlayers->implode(' + ') : ($nextMatch->awayTeam?->name ?? $nextMatch->region2Name?->name ?? 'To be decided');
              $nextTime = $nextMatch->scheduled_at;
              $nextVenue = $nextMatch->venue?->name;
            } else {
              [$nextHome, $nextAway] = $nextMatch->scoring_participant_labels;
              $nextTime = $nextMatch->orderOfPlay?->time;
              $nextVenue = $nextMatch->orderOfPlay?->venue?->name;
            }
            $nextNumber = $nextMatch->match_nr ?: ($nextIsTeam ? $nextMatch->home_rank_nr : null) ?: $nextMatch->id;
          @endphp
          <article class="card next-court-match shadow-sm mb-3" data-next-fixture="{{ $nextMatch->id }}">
            <div class="card-body">
              <div class="d-flex justify-content-between gap-2 mb-2">
                <strong>{{ $nextMatch->draw?->drawName }}</strong>
                <span class="badge bg-label-primary">Match {{ $nextNumber }}</span>
              </div>
              <div class="fw-semibold">{{ $nextHome }}</div>
              <div class="small text-muted my-1">versus</div>
              <div class="fw-semibold">{{ $nextAway }}</div>
              <div class="small text-muted mt-3 d-flex flex-wrap gap-2">
                @if($nextTime)<span><i class="ti ti-clock"></i> {{ \Carbon\Carbon::parse($nextTime)->format('D H:i') }}</span>@endif
                @if($nextVenue && !$selectedVenue)<span><i class="ti ti-map-pin"></i> {{ $nextVenue }}</span>@endif
              </div>
            </div>
          </article>
        @empty
          <div class="text-center py-5">
            <i class="ti ti-circle-check fs-1 text-success" aria-hidden="true"></i>
            <h3 class="h6 mt-3">No matches waiting to go on</h3>
            <p class="small text-muted mb-0">Playing, completed, unresolved and unscheduled matches are excluded.</p>
          </div>
        @endforelse
      </div>
    </div>

    <header class="card scoring-hero mb-4" aria-labelledby="scoring-workspace-title">
      <div class="card-body p-4">
        @php
          $progress = $matches->count() ? (int) round(($completed / $matches->count()) * 100) : 0;
        @endphp
        <div class="scoring-hero-main">
          <div class="scoring-hero-copy">
            <div class="scoring-hero-eyebrow mb-2">Tournament operations</div>
            <h1 class="scoring-title h3 mb-2" id="scoring-workspace-title">{{ $event->name }}</h1>
            <div class="scoring-hero-context small">
              <strong class="scoring-venue">{{ request('queue') === 'unscheduled' ? 'Unscheduled matches' : ($selectedVenue?->name ?? ($selectedDraw ? $selectedDraw->drawName : 'All venues')) }}</strong>
              <i class="ti ti-device-mobile me-1" aria-hidden="true"></i> {{ $selectedDraw && !$selectedVenue ? 'Draw scoring' : 'Venue scoring' }}
              @if($selectedDraw && $selectedVenue) · {{ $selectedDraw->drawName }} @endif
              @if($selectedDraw && !$selectedVenue) · No schedule required @endif
            </div>
          </div>
          <div class="scoring-hero-progress">
            <div class="d-flex justify-content-between mb-1 small">
              <span><strong>{{ $completed }}</strong> of {{ $matches->count() }} resolved</span>
              <span>{{ $progress }}%</span>
            </div>
            <div class="progress scoring-progress" role="progressbar" aria-label="Scoring progress" aria-valuenow="{{ $progress }}" aria-valuemin="0" aria-valuemax="100">
              <div class="progress-bar" style="width: {{ $progress }}%"></div>
            </div>
          </div>
          <div class="scoring-hero-actions">
            @if($selectedVenue)
              <a href="{{ route('frontend.scoring.print', ['event' => $event, 'venue' => $selectedVenue, 'source' => $scheduleSource, 'date' => $scheduleDate]) }}"
                 class="btn btn-outline-light" target="_blank" rel="noopener" aria-label="Print options for {{ $selectedVenue->name }}">
                <i class="ti ti-printer me-1" aria-hidden="true"></i> Print options
              </a>
              <a href="{{ route('frontend.scoring.email', ['event' => $event, 'venue' => $selectedVenue, 'source' => $scheduleSource,
                    'date' => $scheduleDate, 'draw' => $selectedDraw?->id, 'draw_ids' => $scheduleDrawIds ?: null]) }}"
                 class="btn btn-outline-light"><i class="ti ti-mail me-1" aria-hidden="true"></i> Email order of play</a>
            @endif
            <a href="{{ route('events.show', $event) }}" class="btn btn-light">
              <i class="ti ti-arrow-left me-1" aria-hidden="true"></i> Tournament
            </a>
            <button type="button" class="btn btn-outline-light scoring-next-action d-flex align-items-center justify-content-center gap-2"
                    data-bs-toggle="offcanvas" data-bs-target="#next-on-court-panel"
                    aria-controls="next-on-court-panel">
              <i class="ti ti-player-play" aria-hidden="true"></i>
              <span>Next on court</span>
              <span class="badge bg-white text-primary">{{ $nextMatches->count() }}</span>
            </button>
          </div>
        </div>
      </div>
    </header>

    @if(session('success'))
      <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if(session('error'))<div class="alert alert-danger" role="alert">{{ session('error') }}</div>@endif

    <details class="card scoring-filter-card mb-4" aria-labelledby="scoring-context-title" @if($errors->has('operator')) open @endif>
      <summary class="card-header scoring-context-summary py-3">
        <span class="fw-semibold" id="scoring-context-title">Choose which matches to show</span>
        <span class="scoring-context-toggle" aria-hidden="true">
          <span class="scoring-context-open">Open</span>
          <span class="scoring-context-close">Close</span>
          <i class="ti ti-chevron-down"></i>
        </span>
      </summary>
      <div class="card-body p-3 border-top">
          <p class="small text-muted mb-0">{{ ($scheduleSource ?? 'working') === 'published' ? 'Published order of play · matches the public venue page and printed packs.' : 'Private scoring schedule · saved matches remain available when public times are hidden.' }}</p>
          @if(($scheduleSource ?? 'working') === 'published')
            <a class="btn btn-outline-primary mt-2" href="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => 'working', 'date' => $scheduleDate, 'venue' => $selectedVenue?->id, 'draw' => $selectedDraw?->id, 'draw_ids' => $scheduleDrawIds]) }}">Open private scoring schedule</a>
          @endif
          @if($scheduleDate ?? null)<p class="small mb-0">{{ \Carbon\Carbon::parse($scheduleDate)->format('l, d M Y') }}</p>@endif
      </div>
      <div class="card-body p-3">
        <div class="scoring-select-grid">
        <div>
          <label class="scoring-filter-label mb-1" for="day-filter">Day</label>
          <select class="form-select scoring-select" id="day-filter" data-nav-select>
            <option value="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => $scheduleSource, 'venue' => $selectedVenue?->id, 'draw' => $selectedDraw?->id, 'draw_ids' => $scheduleDrawIds]) }}" @selected(!$scheduleDate)>All days</option>
            @foreach($availableDates->concat($scheduleDate ? [$scheduleDate] : [])->unique()->sort() as $date)
              <option value="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => $scheduleSource, 'date' => $date, 'venue' => $selectedVenue?->id, 'draw' => $selectedDraw?->id, 'draw_ids' => $scheduleDrawIds]) }}" @selected($scheduleDate === $date)>{{ \Carbon\Carbon::parse($date)->format('l, d M Y') }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label class="scoring-filter-label mb-1" for="venue-filter">Venue</label>
          <select class="form-select scoring-select" id="venue-filter" data-nav-select>
            @unless($venueRestricted ?? false)
              <option value="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => $scheduleSource ?? 'working', 'date' => $scheduleDate ?? null, 'draw_ids' => $scheduleDrawIds ?? [], 'draw' => $selectedDraw?->id, 'all_venues' => 1]) }}" @selected(!$selectedVenue)>{{ $selectedDraw ? 'All venues / unscheduled' : 'All venues' }}</option>
            @endunless
            @foreach($venues as $venue)
              <option value="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => $scheduleSource ?? 'working', 'date' => $scheduleDate ?? null, 'draw_ids' => $scheduleDrawIds ?? [], 'venue' => $venue->id, 'draw' => $selectedDraw?->id]) }}" @selected($selectedVenue?->id === $venue->id)>{{ $venue->name }}</option>
            @endforeach
          </select>
        </div>

        <div>
          <label class="scoring-filter-label mb-1" for="draw-filter">Draw</label>
          <select class="form-select scoring-select" id="draw-filter" data-nav-select>
            <option value="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => $scheduleSource ?? 'working', 'date' => $scheduleDate ?? null, 'draw_ids' => $scheduleDrawIds ?? [], 'venue' => $selectedVenue?->id, 'queue' => request('queue'), 'all_venues' => request()->boolean('all_venues') ? 1 : null]) }}" @selected(!$selectedDraw)>All draws</option>
            @foreach($draws as $draw)
              <option value="{{ route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => $scheduleSource ?? 'working', 'date' => $scheduleDate ?? null, 'draw_ids' => $scheduleDrawIds ?? [], 'venue' => $selectedVenue?->id, 'draw' => $draw->id, 'queue' => request('queue'), 'all_venues' => request()->boolean('all_venues') ? 1 : null]) }}" @selected($selectedDraw?->id === $draw->id)>{{ $draw->drawName }}</option>
            @endforeach
          </select>
        </div>
        </div>
      </div>
      @include('frontend.scoring.partials.lucky-prize', ['luckyPrizeDraws' => $selectedDraw ? collect([$selectedDraw]) : $draws])
      <details class="scoring-operator" @if(!$operatorName || $errors->has('operator')) open @endif>
        <summary class="operator-summary d-flex align-items-center gap-2">
          <i class="ti ti-device-mobile text-primary" aria-hidden="true"></i>
          <span><span class="text-muted">Scoring as</span> <strong>{{ $operatorName ?: 'Add operator name' }}</strong></span>
          <span class="operator-change">{{ $operatorName ? 'Change' : 'Add' }}</span>
        </summary>
        <div class="card-body border-top p-3">
          <form method="POST" action="{{ route('frontend.scoring.operator', $event) }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-12 col-sm">
              <label for="scoring-operator" class="form-label fw-semibold mb-1">Who is using this device?</label>
              <input id="scoring-operator" name="operator" class="form-control" maxlength="80" required
                     value="{{ old('operator', $operatorName) }}" placeholder="Name or initials">
              @error('operator')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
            </div>
            <div class="col-12 col-sm-auto">
              <button class="btn btn-outline-primary w-100" type="submit">Remember on this device</button>
            </div>
          </form>
        </div>
      </details>
    </details>

    @php
      $queueFilter = request('queue') ?: 'uncompleted';
      $unscheduledCount = $matches->filter(fn ($match) => !$match->scoring_resolved && !($match instanceof \App\Models\TeamFixture ? $match->scheduled_at : $match->orderOfPlay?->time))->count() + $unscheduledPrerequisites->count();
      $queueCount = $queueFilter === 'unscheduled' ? $unscheduledCount : ($queueFilter === 'completed' ? $completed : ($queueFilter === 'all' ? $matches->count() + $unscheduledPrerequisites->count() : $matches->count() - $completed + $unscheduledPrerequisites->count()));
    @endphp
    <section aria-labelledby="match-queue-title">
    <div class="scoring-section-heading mb-3 px-1">
      <div>
        <h2 class="h5 mb-1" id="match-queue-title">Match queue</h2>
        <p class="small text-muted mb-0">Uncompleted includes matches waiting to start and playing now. Unscheduled lists matches without a start time; enter their results directly. Completed includes walkovers, retirements and voided matches.</p>
      </div>
      <div class="scoring-queue-summary" aria-live="polite">
        <strong id="score-visible-count">{{ $queueCount }}</strong>
        <span id="score-visible-label">{{ $queueFilter === 'all' ? 'matches' : $queueFilter.' matches' }}</span>
        <span> · {{ $ready }} ready to score</span>
      </div>
    </div>
    <div class="scoring-queue-toolbar mb-3">
      <div class="scoring-status-strip" role="group" aria-label="Filter match queue">
        <a href="{{ request()->fullUrlWithQuery(['queue' => 'uncompleted']) }}" role="button" class="btn {{ $queueFilter === 'uncompleted' ? 'btn-primary' : 'btn-outline-primary' }} scoring-filter" data-score-filter="uncompleted" aria-pressed="{{ $queueFilter === 'uncompleted' ? 'true' : 'false' }}">Uncompleted matches</a>
        <a href="{{ request()->fullUrlWithQuery(['queue' => 'completed']) }}" role="button" class="btn {{ $queueFilter === 'completed' ? 'btn-primary' : 'btn-outline-primary' }} scoring-filter" data-score-filter="completed" aria-pressed="{{ $queueFilter === 'completed' ? 'true' : 'false' }}">Completed matches</a>
        <a href="{{ request()->fullUrlWithQuery(['queue' => 'all']) }}" role="button" class="btn {{ $queueFilter === 'all' ? 'btn-primary' : 'btn-outline-primary' }} scoring-filter" data-score-filter="all" aria-pressed="{{ $queueFilter === 'all' ? 'true' : 'false' }}">All matches</a>
        @if(!$venueRestricted && $scheduleSource === 'working')
        <a href="{{ request()->fullUrlWithQuery(['queue' => 'unscheduled', 'venue' => null, 'date' => null, 'all_venues' => 1]) }}" role="button" class="btn {{ $queueFilter === 'unscheduled' ? 'btn-primary' : 'btn-outline-primary' }} scoring-filter scoring-filter-unscheduled" data-score-filter="unscheduled" aria-pressed="{{ $queueFilter === 'unscheduled' ? 'true' : 'false' }}">Unscheduled matches</a>
        @endif
      </div>
    </div>

    <div id="score-match-list" class="d-grid gap-2">
      @include('frontend.scoring.unscheduled-prerequisites')
      @forelse($matches as $match)
        @php
          $isTeamFixture = $match instanceof \App\Models\TeamFixture;
          $draw = $match->draw;
          $isTimed = !$isTeamFixture && $draw->settings?->scoreFormatForStage($match->stage) === 'timed';
          $isWalkover = !$isTeamFixture && ($match->isWalkover() || $match->scoring_automatic_walkover);
          $isRetired = !$isTeamFixture && $match->isRetired();
          $hasScore = (bool) $match->scoring_resolved;
          $noMatchRequired = (bool) $match->scoring_no_match_required;
          $isPlaying = !$hasScore && (int) ($match->match_status ?? 0) === \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL;
          $isFlexible = !$isTeamFixture && $draw->usesFlexibleMonrad();

          if ($isTeamFixture) {
            $playerNames = function (array $side) {
              $shortName = $side['region_short_name'] ?? '';
              return collect($side['players'])->map(fn ($player) => $player['name'].($shortName !== '' ? ' ('.$shortName.')' : ''));
            };
            $homePlayers = $playerNames($match->lineup_display['home']);
            $awayPlayers = $playerNames($match->lineup_display['away']);
            $home = $homePlayers->isNotEmpty() ? $homePlayers->implode(' + ') : ($match->homeTeam?->name ?? $match->region1Name?->name ?? 'To be decided');
            $away = $awayPlayers->isNotEmpty() ? $awayPlayers->implode(' + ') : ($match->awayTeam?->name ?? $match->region2Name?->name ?? 'To be decided');
            $hasPlayers = $match->fixturePlayers->isNotEmpty() || ($match->homeTeam && $match->awayTeam);
            $sets = $match->fixtureResults->sortBy('set_nr')->map(fn($set) => [(int) $set->team1_score, (int) $set->team2_score])->values();
            $scheduleTime = $match->scheduled_at;
            $venueName = $match->venue?->name;
            $stageLabel = 'Team fixture';
            $matchNumber = $match->match_nr ?: $match->home_rank_nr ?: $match->id;
            $canWrite = auth()->user()->can('team-fixture.saveScore', $match) && !$draw->locked;
            $normalStore = route('frontend.fixtures.score.store', $match->id);
            $normalDelete = route('frontend.fixtures.score.delete', $match->id);
            $playingUrl = route('frontend.scoring.team-fixtures.playing', ['event' => $event, 'fixture' => $match->id]);
            $engine = 'team';
          } else {
            $schedule = $match->orderOfPlay;
            [$home, $away] = $match->scoring_participant_labels;
            $assignedPair = $match->scoring_assigned_pair ?: [$match->registration1_id, $match->registration2_id];
            $hasPlayers = $assignedPair[0] && $assignedPair[1];
            $sets = $match->fixtureResults->sortBy('set_nr')->map(fn($set) => [(int) $set->registration1_score, (int) $set->registration2_score])->values();
            $originalBooking = $match->scoring_original_booking;
            $scheduleTime = $schedule?->time ?? ($originalBooking['time'] ?? null);
            $venueName = $schedule?->venue?->name ?? (!empty($originalBooking['venue_id']) ? $venues->firstWhere('id', $originalBooking['venue_id'])?->name : null);
            $stageLabel = $match->stage ?: 'Draw';
            $matchNumber = $match->match_nr ?: $match->id;
            $canWrite = auth()->user()->can('saveScore', $draw)
              && !$draw->locked;
            $normalStore = route('api.draws.fixtures.score.store', ['draw' => $match->draw_id, 'fixture' => $match->id]);
            $normalDelete = route('api.draws.fixtures.score.delete', ['draw' => $match->draw_id, 'fixture' => $match->id]);
            $playingUrl = route('frontend.scoring.fixtures.playing', ['event' => $event, 'fixture' => $match->id]);
            $engine = $isFlexible ? 'flexible' : 'standard';
          }
          $flexibleUrl = $isFlexible ? route('flexible-monrad.score', ['draw' => $match->draw_id, 'fixture' => $match->id]) : null;
          $isVoided = !$isTeamFixture && $match->isRoundRobinVoided();
          $canWrite = $canWrite && !$match->scoring_venue_changed && !$isVoided && !$noMatchRequired && !$match->scoring_blocked;
          if ($match->scoring_automatic_walkover) $canWrite = $canWrite && auth()->user()->can('recordEventAbsence', $draw);
          $scheduledMoment = $scheduleTime ? \Carbon\Carbon::parse($scheduleTime) : null;
          $timing = $scheduledMoment && !$hasScore && !$isPlaying
            ? ($scheduledMoment->isFuture() ? 'upcoming' : 'past')
            : ($hasScore ? 'completed' : 'unscheduled');
          $state = $hasScore ? 'completed' : ($isPlaying ? 'playing' : 'outstanding');
          $winnerSide = null;
          if ($hasScore) {
            if ($isTeamFixture) {
              $outcome = app(\App\Services\TeamRubberResultService::class)->outcome($match);
              $winnerSide = $outcome['complete'] ? $outcome['winner'] : null;
            } else {
              $winnerRegistration = app(\App\Services\IndividualMatchOutcomeService::class)->winner($match);
              $winnerSide = $winnerRegistration !== null
                ? ($winnerRegistration === (int) ($assignedPair[0] ?? $match->registration1_id) ? 'home' : 'away')
                : null;
              if ($match->scoring_automatic_walkover) $winnerSide = (int) $match->winner_registration === (int) $assignedPair[0] ? 'home' : 'away';
            }
          }
          $isTimedDraw = $isTimed && $hasScore && !$isRetired && !$isWalkover && !$isVoided && strtoupper((string) $match->stage) === 'RR'
            && $sets->count() === 1 && $sets[0][0] === $sets[0][1];
          $matchTiming = null;
          $timingNeedsReview = false;
          if ($isTimed && $match instanceof \App\Models\Fixture) {
            try {
              $matchTiming = app(\App\Services\Scheduling\MatchTimingService::class)->forBookedFixture($match);
            } catch (\InvalidArgumentException $exception) {
              $timingNeedsReview = true;
              $canWrite = false;
            }
          }
        @endphp
        <article class="card match-card {{ $hasScore ? 'is-completed' : ($isPlaying ? 'is-playing' : ($hasPlayers ? '' : 'is-waiting')) }} {{ ($queueFilter === 'uncompleted' && $hasScore) || ($queueFilter === 'completed' && !$hasScore) || ($queueFilter === 'unscheduled' && ($hasScore || $scheduleTime)) ? 'd-none' : '' }}"
                 data-score-state="{{ $state }}" data-score-timing="{{ $timing }}" data-score-unscheduled="{{ $scheduleTime ? 'false' : 'true' }}" data-score-fixture="{{ $match->id }}">
          <div class="card-body">
            <div class="match-card-header">
              <div class="match-meta">
                @unless($scheduleTime)<span>Unscheduled</span>@endunless
                @if($scheduleTime)<span><i class="ti ti-clock"></i> {{ \Carbon\Carbon::parse($scheduleTime)->format('D H:i') }}</span>@endif
                @if($venueName)<span><i class="ti ti-map-pin"></i> {{ $venueName }}</span>@endif
              </div>
              <span class="badge match-status {{ $hasScore ? 'bg-label-success' : ($isPlaying || $match->scoring_pending_challenge_decline ? 'bg-label-warning' : ($hasPlayers ? 'bg-label-primary' : 'bg-label-secondary')) }}">
                <span class="match-status-light" aria-hidden="true"></span>{{ $match->scoring_pending_challenge_decline ? 'Challenge declined' : ($match->scoring_blocked ? 'Review required' : ($noMatchRequired ? 'No match required' : ($hasScore ? ($isTimedDraw ? 'Completed · Draw' : 'Completed') : ($isPlaying ? 'Playing now' : ($hasPlayers ? 'Awaiting court' : 'Waiting for players'))))) }}
              </span>
            </div>
            <div class="match-card-main">
              <div class="match-identity">
                <div class="small text-muted mb-1">{{ $draw->drawName }} · {{ $stageLabel }} · Match {{ $matchNumber }}</div>
                @if($isTimed && $matchTiming)
                  <div class="small text-muted mb-1">
                    {{ $matchTiming['duration_minutes'] }} minutes of play
                    @if($matchTiming['court_gap_minutes'] !== null)
                      · {{ $matchTiming['court_gap_minutes'] }} minutes changeover
                    @endif
                  </div>
                @endif
                <div class="match-players">
                  <div class="match-player{{ $winnerSide ? ($winnerSide === 'home' ? ' is-winner' : ' is-loser') : '' }}">{{ $home }}@if($winnerSide)<span class="visually-hidden"> ({{ $winnerSide === 'home' ? 'Winner' : 'Loser' }})</span>@endif</div>
                  <div class="match-versus">vs</div>
                  <div class="match-player{{ $winnerSide ? ($winnerSide === 'away' ? ' is-winner' : ' is-loser') : '' }}">{{ $away }}@if($winnerSide)<span class="visually-hidden"> ({{ $winnerSide === 'away' ? 'Winner' : 'Loser' }})</span>@endif</div>
                </div>
                @if($match->scoring_challenge_decline_notice)<p class="small text-warning mt-2 mb-0">{{ $match->scoring_challenge_decline_notice }}</p>@endif
              </div>
              <div class="match-score {{ $sets->isNotEmpty() || $hasScore ? '' : 'is-empty' }}" @if($isVoided) style="text-decoration:line-through;text-decoration-color:#b91c1c;text-decoration-thickness:2px" @endif>
                {{ $noMatchRequired || $match->scoring_blocked ? $match->scoring_outcome_label : ($isWalkover ? 'W/O' : ($sets->isNotEmpty() || $hasScore ? $sets->map(fn($set) => $set[0].'–'.$set[1])->implode('  ').($isRetired ? ' RET' : '') : ($isRetired ? 'RET' : 'Not scored'))) }}
              </div>
              @if($isVoided)<strong class="text-danger">Void · withdrawn from group</strong>@endif
              @php($canDeclareChallenge = $isFlexible && !$draw->locked && !$match->scoring_venue_changed && auth()->user()->can('saveScore', $draw)
                && (!empty($match->scoring_decline_candidates) || !empty($match->scoring_challenge_declines)))
              @if(($canWrite && $hasPlayers) || $canDeclareChallenge)
              <div class="match-actions">
                @if($canWrite && $hasPlayers)
                @unless($hasScore || $match->fixtureResults->isNotEmpty())
                <button type="button" class="btn btn-sm {{ $isPlaying ? 'btn-outline-secondary' : 'btn-outline-warning' }} score-action js-toggle-match"
                        data-playing-url="{{ $playingUrl }}" data-participant-revision="{{ $engine === 'team' ? app(\App\Services\TeamParticipantHistoryService::class)->revision($match) : ($match->scoring_participant_revision ?? '') }}" data-score-revision="{{ $engine === 'team' ? app(\App\Services\TeamFixtureScoreService::class)->revision($match) : '' }}"
                        data-playing="{{ $isPlaying ? 'false' : 'true' }}"
                        aria-label="Mark {{ $home }} versus {{ $away }} as {{ $isPlaying ? 'off' : 'on' }} court">
                  {{ $isPlaying ? 'Mark off court' : 'Mark as on court' }}
                </button>
                @endunless
                @include('frontend.scoring.score-button')
                @endif
                @if($canDeclareChallenge)
                  <button type="button" class="btn btn-sm btn-outline-secondary score-action js-challenge-decline"
                          data-decline-url="{{ route('frontend.scoring.fixtures.challenge-decline', [$event, $match]) }}"
                          data-decline-revision="{{ $match->scoring_challenge_revision }}"
                          data-decline-candidates='@json($match->scoring_decline_candidates ?? [])'
                          data-decline-recorded='@json($match->scoring_challenge_declines ?? [])'
                          data-decline-title="{{ $draw->drawName }} · Match {{ $matchNumber }}">Challenge declined</button>
                @endif
              </div>
              @elseif($timingNeedsReview)
                <span class="small text-warning">Review timed settings before entering this unscheduled match.</span>
              @elseif($match->scoring_venue_changed)
                <span class="small text-warning">Venue assignment changed. Ask the tournament organiser to confirm scoring access.</span>
              @elseif($draw->locked)
                <span class="badge bg-label-secondary">Draw locked</span>
              @endif
            </div>
          </div>
        </article>
      @empty
        <div class="card"><div class="card-body text-center py-5">
          <i class="ti ti-calendar-off fs-1 text-muted"></i>
          <h2 class="h5 mt-2">No matches in this queue</h2>
          <p class="text-muted mb-0">Choose another venue, draw or queue filter. Unscheduled results do not require a booking.</p>
        </div></div>
      @endforelse
    </div>
    <div id="score-filter-empty" class="rounded text-center px-3 py-5 {{ $queueCount ? 'd-none' : '' }}" role="status">
      <i class="ti ti-filter-off fs-2 text-muted" aria-hidden="true"></i>
      <h2 class="h6 mt-2 mb-1">No matches in this view</h2>
      <p class="small text-muted mb-0">Try another queue filter, venue, or draw.</p>
    </div>
    </section>



    @if($recentActivity->isNotEmpty())
      <details class="card scoring-activity mt-4">
        <summary class="card-header d-flex align-items-center gap-2 fw-semibold">
          <i class="ti ti-history text-primary" aria-hidden="true"></i>
          <span>Recent scoring activity</span>
          <i class="ti ti-chevron-down ms-auto text-muted" aria-hidden="true"></i>
        </summary>
        <div class="list-group list-group-flush">
          @foreach($recentActivity as $activity)
            <div class="list-group-item small">
              <strong>{{ $activity->payload['operator'] ?? $activity->user?->name ?? 'Scorer' }}</strong>
              · {{ str_replace('_', ' ', $activity->action) }}
              · {{ $activity->draw?->drawName }}
              <span class="text-muted">{{ $activity->created_at?->diffForHumans() }}</span>
            </div>
          @endforeach
        </div>
      </details>
    @endif
  </div>
</div>

<div class="modal fade" id="score-entry-modal" tabindex="-1" aria-labelledby="score-match-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down">
    <form class="modal-content" id="score-entry-form">
      <div class="modal-header">
        <div>
          <div class="small text-muted" id="score-entry-guidance">Enter completed sets</div>
          <h2 class="modal-title h5" id="score-match-title">Match score</h2>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div id="score-entry-error" class="alert alert-danger d-none" role="alert"></div>
        <div id="score-result-type-panel" class="mb-3">
          <label class="form-label" for="score-result-type">Result type</label>
          <select id="score-result-type" class="form-select">
            <option value="played">Played match</option>
            <option value="walkover">Walkover (W/O)</option>
            <option value="medical_walkover">Walkover — medical reason</option>
            <option value="retired">Retired (RET)</option>
          </select>
        </div>
        <div id="score-walkover-panel" class="mb-3" hidden>
          <label class="form-label" for="score-walkover-winner">Walkover winner</label>
          <select id="score-walkover-winner" class="form-select" disabled>
            <option value="">Choose the winner</option>
          </select>
          <p class="small text-muted mt-2 mb-0">The selected player advances without set scores. Choose how long the other player is unavailable below.</p>
        </div>
        <div id="score-retired-panel" class="mb-3" hidden>
          <label class="form-label" for="score-retired-player">Who retired?</label>
          <select id="score-retired-player" class="form-select" disabled>
            <option value="">Choose the player</option>
          </select>
          <p class="small text-muted mt-2 mb-0">Enter the score when play stopped, including any unfinished set. The opponent wins this match.</p>
        </div>
        <div id="score-absence-panel" class="mb-3" hidden>
          <label for="score-absence-scope" class="form-label">Unavailable for</label>
          <select id="score-absence-scope" class="form-select"><option value="match">This match only</option><option value="event">Rest of this event</option></select>
          <p class="small text-muted">Applies to the retired player or player conceding the walkover. Completed results remain.</p>
        </div>
        @include('shared.scoring.set-grid', ['scoreGridPrefix' => 'score'])
        <div id="score-deciding-point" class="mt-3" hidden>
          <label class="form-label" for="score-deciding-winner">Who won the deciding point?</label>
          <p class="small text-muted mb-2">Games are level at time. Record the deciding-point winner without adding a game to the score.</p>
          <select id="score-deciding-winner" class="form-select">
            <option value="">Choose the winner</option>
          </select>
        </div>
      </div>
      <div class="modal-footer d-flex flex-nowrap">
        <button type="button" class="btn btn-outline-danger me-auto d-none" id="score-clear">Clear result</button>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="score-save">Save score</button>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="mark-off-court-modal" tabindex="-1" aria-labelledby="mark-off-court-title" aria-describedby="mark-off-court-description" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title h5" id="mark-off-court-title">Mark this match off court?</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Keep match on court"></button>
      </div>
      <div class="modal-body">
        <p class="fw-semibold" id="mark-off-court-match"></p>
        <p class="mb-0" id="mark-off-court-description">This match will return to Awaiting court. Other on-court matches will stay on court.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="mark-off-court-cancel">Keep on court</button>
        <button type="button" class="btn btn-warning" id="mark-off-court-confirm">Yes, mark off court</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="challenge-decline-modal" tabindex="-1" aria-labelledby="challenge-decline-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" id="challenge-decline-form">
      <div class="modal-header">
        <h2 class="modal-title h5" id="challenge-decline-title">Challenge declined</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p id="challenge-decline-match" class="fw-semibold"></p>
        <div id="challenge-decline-error" class="alert alert-danger d-none" role="alert"></div>
        <label for="challenge-decline-player" class="form-label">Player declining this challenge</label>
        <select id="challenge-decline-player" class="form-select" required></select>
        <p class="small text-muted mt-3 mb-0">This challenge only. Once both players qualify, the opponent advances by walkover. Previous results still stand.</p>
        <p id="challenge-decline-recorded" class="small text-warning mt-2 mb-0" hidden>This player has declined. You can cancel the pending declaration.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-danger me-auto d-none" id="challenge-decline-cancel" hidden>Cancel declaration</button>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
        <button type="submit" class="btn btn-primary" id="challenge-decline-save">Save challenge declined</button>
      </div>
    </form>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const venueStorageKey = 'cape-tennis.scoring.venue.{{ $event->id }}';
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const declineElement = document.getElementById('challenge-decline-modal');
  const declineModal = bootstrap.Modal.getOrCreateInstance(declineElement);
  const declinePlayer = document.getElementById('challenge-decline-player');
  const declineSave = document.getElementById('challenge-decline-save');
  const declineCancel = document.getElementById('challenge-decline-cancel');
  const declineError = document.getElementById('challenge-decline-error');
  let declineActive = null;
  function syncDeclineChoice() {
    const id = Number(declinePlayer.value);
    const recorded = declineActive?.recorded.some(player => Number(player.id) === id);
    document.getElementById('challenge-decline-recorded').hidden = !recorded;
    declineCancel.hidden = !recorded;
    declineCancel.classList.toggle('d-none', !recorded);
    declineCancel.disabled = false;
    declineSave.disabled = !id || recorded || !declineActive?.candidates.some(player => Number(player.id) === id);
  }
  declinePlayer.addEventListener('change', syncDeclineChoice);
  async function saveChallengeDecline(declined) {
    if (!declineActive || !Number(declinePlayer.value)) return;
    declineSave.disabled = true; declineCancel.disabled = true;
    declineError.classList.add('d-none');
    try {
      const result = await request(declineActive.url, 'PUT', {revision: Number(declineActive.revision), registration_id: Number(declinePlayer.value), declined: declined});
      declineModal.hide();
      await refreshWorkspace(window.location.href);
      showWorkspaceNotice(result.message, 'success');
    } catch (failure) {
      declineError.textContent = failure.message;
      declineError.classList.remove('d-none');
      syncDeclineChoice();
    }
  }
  document.getElementById('challenge-decline-form').addEventListener('submit', function (event) { event.preventDefault(); saveChallengeDecline(true); });
  declineCancel.addEventListener('click', function () { saveChallengeDecline(false); });
  const modalElement = document.getElementById('score-entry-modal');
  const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
  const offCourtElement = document.getElementById('mark-off-court-modal');
  const offCourtModal = bootstrap.Modal.getOrCreateInstance(offCourtElement);
  const offCourtConfirm = document.getElementById('mark-off-court-confirm');
  let pendingOffCourt = null;
  let offCourtOpener = null;
  const form = document.getElementById('score-entry-form');
  const error = document.getElementById('score-entry-error');
  const clearButton = document.getElementById('score-clear');
  const saveButton = document.getElementById('score-save');
  const decidingPanel = document.getElementById('score-deciding-point');
  const decidingWinner = document.getElementById('score-deciding-winner');
  const resultType = document.getElementById('score-result-type');
  const walkoverPanel = document.getElementById('score-walkover-panel');
  const walkoverWinner = document.getElementById('score-walkover-winner');
  const retiredPanel = document.getElementById('score-retired-panel');
  const retiredPlayer = document.getElementById('score-retired-player');
  const scoreGuidance = document.getElementById('score-entry-guidance');
  let active = null;
  let workspaceRequestSequence = 0;
  const workspaceOverlayStates = new WeakMap();
  ['modal', 'offcanvas'].forEach(function (kind) {
    ['show', 'shown', 'hide', 'hidden'].forEach(function (phase) {
      document.addEventListener(phase + '.bs.' + kind, function (event) {
        workspaceOverlayStates.set(event.target, phase);
      });
    });
  });

  async function closeWorkspaceOverlays(shell) {
    // Let Bootstrap restore its own backdrop, focus trap and scroll lock before
    // removing their owning elements. A modal can still be entering when the
    // refresh response arrives, in which case hide() must wait for shown.
    function isOpen(element) {
      const kind = element.classList.contains('modal') ? 'modal' : 'offcanvas';
      const owner = kind === 'modal' ? bootstrap.Modal : bootstrap.Offcanvas;
      const phase = workspaceOverlayStates.get(element);
      return owner.getInstance(element) && phase !== 'hidden'
        && (phase || element.matches('.show, .showing, .hiding') || element.getAttribute('aria-modal') === 'true');
    }
    // A hidden listener can open another panel. Recheck after each completed
    // lifecycle rather than detaching a newly opened overlay with the shell.
    let overlays;
    while ((overlays = Array.from(shell.querySelectorAll('.modal, .offcanvas')).filter(isOpen)).length) {
      await Promise.all(overlays.map(function (element) {
        const kind = element.classList.contains('modal') ? 'modal' : 'offcanvas';
        const owner = kind === 'modal' ? bootstrap.Modal : bootstrap.Offcanvas;
        const instance = owner.getInstance(element);
        const phase = workspaceOverlayStates.get(element);
        return new Promise(function (resolve, reject) {
          const shownEvent = 'shown.bs.' + kind;
          const hiddenEvent = 'hidden.bs.' + kind;
          let timeout;
          function cleanup() {
            clearTimeout(timeout);
            element.removeEventListener(shownEvent, hide);
            element.removeEventListener(hiddenEvent, finished);
          }
          function finished() { cleanup(); resolve(); }
          function hide() { instance.hide(); }
          element.addEventListener(shownEvent, hide);
          element.addEventListener(hiddenEvent, finished, {once: true});
          timeout = setTimeout(function () {
            cleanup();
            reject(new Error('Close the open scoring window before refreshing the page.'));
          }, 5000);
          if (phase !== 'show' && phase !== 'hide') hide();
        });
      }));
    }
  }

  function updatePlaying(toggleButton, playing) {
    toggleButton.disabled = true;
    return request(toggleButton.dataset.playingUrl, 'POST', {playing: playing, participant_revision: toggleButton.dataset.participantRevision || undefined})
      .then(async function (result) {
        await refreshWorkspace(window.location.href);
        showWorkspaceNotice(result.message, playing ? 'success' : 'warning');
      })
      .catch(function (failure) {
        showWorkspaceError(failure.message);
        if (toggleButton.isConnected) toggleButton.disabled = false;
      });
  }

  offCourtElement.addEventListener('shown.bs.modal', function () {
    document.getElementById('mark-off-court-cancel').focus();
  });
  offCourtElement.addEventListener('hidden.bs.modal', function () {
    pendingOffCourt = null;
    if (offCourtOpener?.isConnected) offCourtOpener.focus();
    offCourtOpener = null;
  });
  offCourtConfirm.addEventListener('click', function () {
    const button = pendingOffCourt;
    if (!button?.isConnected || button.disabled) return;
    pendingOffCourt = null;
    offCourtModal.hide();
    updatePlaying(button, false);
  });

  function venueNeedsDecidingPoint(match, sets) {
    return match?.scoreFormat === 'timed' && match.engine !== 'team'
      && String(match.stage || '').toUpperCase() !== 'RR'
      && sets.length === 1 && sets[0][0] === sets[0][1];
  }

  function venueScorePayload(match, sets, decidingId, walkoverId, retiredId) {
    if (retiredId !== undefined) {
      const id = Number(retiredId);
      if (walkoverId !== undefined || match.engine === 'team' || !Number.isSafeInteger(id) || !id || ![Number(match.homeRegistration), Number(match.awayRegistration)].includes(id)) {
        throw new Error('Choose the player who retired from this match.');
      }
      return {sets: sets, retired_registration_id: id};
    }
    if (walkoverId !== undefined) {
      const id = Number(walkoverId);
      if (match.engine === 'team' || !Number.isSafeInteger(id) || !id || ![Number(match.homeRegistration), Number(match.awayRegistration)].includes(id)) {
        throw new Error('Choose the walkover winner from this match.');
      }
      return {walkover_winner_id: id};
    }
    const payload = {sets: sets};
    if (venueNeedsDecidingPoint(match, sets)) {
      const id = Number(decidingId);
      if (!id || ![Number(match.homeRegistration), Number(match.awayRegistration)].includes(id)) {
        throw new Error('Choose who won the deciding point for this tied playoff.');
      }
      payload.deciding_point_winner_id = id;
    }
    return payload;
  }

  function syncTimedDecision() {
    const values = Array.from(modalElement.querySelector('[data-score-row]').querySelectorAll('input')).map(input => input.value.trim());
    const complete = values.every(value => /^\d+$/.test(value));
    const required = resultType.value === 'played' && complete && venueNeedsDecidingPoint(active, [values.map(Number)]);
    decidingPanel.hidden = !required;
    decidingWinner.disabled = !required;
    if (!required) decidingWinner.value = '';
  }
  modalElement.querySelector('[data-set-score-grid]').addEventListener('input', syncTimedDecision);

  function syncResultType() {
    const walkover = active?.engine !== 'team' && ['walkover', 'medical_walkover'].includes(resultType.value);
    document.getElementById('score-absence-panel').hidden = active?.engine !== 'flexible' || resultType.value === 'played';
    const retired = active?.engine !== 'team' && resultType.value === 'retired';
    retiredPanel.hidden = !retired;
    retiredPlayer.disabled = !retired;
    retiredPlayer.required = retired;
    walkoverPanel.hidden = !walkover;
    walkoverWinner.disabled = !walkover;
    walkoverWinner.required = walkover;
    const grid = modalElement.querySelector('[data-set-score-grid]');
    CTSetScoreGrid.setCompletionEnabled(grid, !walkover && !retired);
    grid.hidden = walkover;
    grid.querySelectorAll('[data-score-row]').forEach(row => {
      row.querySelectorAll('input').forEach(input => { input.disabled = walkover || row.hidden; });
    });
    saveButton.textContent = walkover ? 'Save walkover' : (retired ? 'Save retired result' : 'Save score');
    scoreGuidance.textContent = retired ? (String(active?.stage).toUpperCase() === 'RR' ? 'Leave scores empty if no points were played; otherwise enter the score when play stopped.' : 'Enter the score when play stopped') : (walkover ? 'Choose the walkover winner' : scoreGuidance.dataset.played);
    syncTimedDecision();
    if (walkover || retired) {
      decidingPanel.hidden = true;
      decidingWinner.disabled = true;
      decidingWinner.value = '';
    }
  }
  resultType.addEventListener('change', syncResultType);

  function currentFilter() {
    return document.querySelector('[data-score-filter][aria-pressed="true"]')?.dataset.scoreFilter || 'uncompleted';
  }

  function applyScoreFilter(filter, scrollButton) {
    let selectedButton = null;
    document.querySelectorAll('[data-score-filter]').forEach(function (item) {
      const isActive = item.dataset.scoreFilter === filter;
      item.classList.toggle('btn-primary', isActive);
      item.classList.toggle('btn-outline-primary', !isActive);
      item.setAttribute('aria-pressed', String(isActive));
      if (isActive) selectedButton = item;
    });
    let visible = 0;
    document.querySelectorAll('[data-score-state]').forEach(function (card) {
      // Completion follows the recorded outcome, never the scheduled time.
      const matches = filter === 'all'
        || (filter === 'uncompleted' && card.dataset.scoreState !== 'completed')
        || (filter === 'completed' && card.dataset.scoreState === 'completed')
        || (filter === 'unscheduled' && card.dataset.scoreState !== 'completed' && card.dataset.scoreUnscheduled === 'true');
      card.classList.toggle('d-none', !matches);
      if (matches) visible++;
    });
    document.getElementById('score-visible-count').textContent = visible;
    document.getElementById('score-visible-label').textContent = filter === 'all' ? 'matches' : filter + ' matches';
    document.getElementById('score-filter-empty').classList.toggle('d-none', visible !== 0);
    if (scrollButton && selectedButton) selectedButton.scrollIntoView({behavior: 'smooth', block: 'nearest', inline: 'center'});
  }

  function syncRememberedVenue(allowRedirect) {
    const shell = document.querySelector('.scoring-shell');
    const selectedVenue = Number(shell.dataset.selectedVenue || 0);
    const availableVenues = JSON.parse(shell.dataset.availableVenues || '[]');
    if (shell.dataset.forceAllVenues === '1') {
      localStorage.removeItem(venueStorageKey);
    } else if (selectedVenue) {
      localStorage.setItem(venueStorageKey, String(selectedVenue));
    } else if (allowRedirect) {
      const rememberedVenue = Number(localStorage.getItem(venueStorageKey));
      if (rememberedVenue && availableVenues.includes(rememberedVenue)) {
        const target = new URL(window.location.href);
        target.searchParams.set('venue', rememberedVenue);
        refreshWorkspace(target.toString(), {pushState: false});
      }
    }
  }

  function showWorkspaceNotice(message, level) {
    document.querySelector('.js-workspace-notice')?.remove();
    const alert = document.createElement('div');
    alert.className = 'alert alert-' + (level || 'danger') + ' js-workspace-notice';
    alert.setAttribute('role', 'alert');
    alert.textContent = message;
    document.querySelector('.scoring-shell')?.prepend(alert);
  }

  function showWorkspaceError(message) {
    showWorkspaceNotice(message, 'danger');
  }

  async function refreshWorkspace(url, options) {
    options = options || {};
    if (window.CTLuckyPrize?.pending()) {
      showWorkspaceError('Retrieve the pending lucky-prize result before refreshing or changing the scoring view.');
      return;
    }
    const sequence = ++workspaceRequestSequence;
    const filter = options.filter || currentFilter();
    const shell = document.querySelector('.scoring-shell');
    shell.classList.add('is-refreshing');
    shell.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(url, {
        method: options.method || 'GET',
        credentials: 'same-origin',
        headers: {'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest'},
        body: options.body
      });
      const html = await response.text();
      if (!response.ok) throw new Error('The scoring workspace could not be refreshed.');
      if (sequence !== workspaceRequestSequence) return;
      if (window.CTLuckyPrize?.pending()) {
        shell.classList.remove('is-refreshing');
        shell.removeAttribute('aria-busy');
        showWorkspaceError('Retrieve the pending lucky-prize result before refreshing or changing the scoring view.');
        return;
      }
      const replacement = new DOMParser().parseFromString(html, 'text/html').querySelector('.scoring-shell');
      if (!replacement) throw new Error('The scoring workspace returned an unexpected response.');
      await closeWorkspaceOverlays(shell);
      if (sequence !== workspaceRequestSequence) return;
      shell.replaceWith(replacement);
      window.CTLuckyPrize?.init();
      if (options.pushState) history.pushState({}, '', options.historyUrl || url);
      syncRememberedVenue(false);
      applyScoreFilter(filter, false);
    } catch (failure) {
      if (sequence !== workspaceRequestSequence) return;
      shell.classList.remove('is-refreshing');
      shell.removeAttribute('aria-busy');
      showWorkspaceError(failure.message);
      throw failure;
    }
  }

  document.addEventListener('change', function (event) {
    const select = event.target.closest('[data-nav-select]');
    if (!select || !select.value) return;
    refreshWorkspace(select.value, {pushState: true}).catch(function () {});
  });

  document.addEventListener('click', function (event) {
    const declineButton = event.target.closest('.js-challenge-decline');
    if (declineButton) {
      declineActive = {url: declineButton.dataset.declineUrl, revision: declineButton.dataset.declineRevision,
        candidates: JSON.parse(declineButton.dataset.declineCandidates || '[]'), recorded: JSON.parse(declineButton.dataset.declineRecorded || '[]')};
      const players = [...new Map([...declineActive.candidates, ...declineActive.recorded].map(player => [Number(player.id), player])).values()];
      declinePlayer.replaceChildren(new Option('Choose the player', ''), ...players.map(player => new Option(player.name, player.id)));
      if (players.length === 1) declinePlayer.value = String(players[0].id);
      document.getElementById('challenge-decline-match').textContent = declineButton.dataset.declineTitle;
      declineError.classList.add('d-none');
      syncDeclineChoice(); declineModal.show();
      return;
    }
    const filterButton = event.target.closest('[data-score-filter]');
    if (filterButton) {
      if (filterButton.dataset.scoreFilter === 'unscheduled' || currentFilter() === 'unscheduled') return;
      event.preventDefault();
      applyScoreFilter(filterButton.dataset.scoreFilter, true);
      return;
    }

    const scoreButton = event.target.closest('.js-open-score');
    if (scoreButton) {
      active = scoreButton.dataset;
      saveButton.disabled = false;
      saveButton.classList.toggle('d-none', active.automaticWalkover === '1');
      clearButton.disabled = false;
      error.classList.add('d-none');
      document.getElementById('score-entry-guidance').textContent =
        active.scoreFormat === 'timed'
          ? active.matchMinutes + ' minutes of play. Enter games won at time. ' + (String(active.stage).toUpperCase() === 'RR' ? 'Equal games are a draw.' : 'If games are level, play a deciding point.')
          : active.engine === 'flexible' && active.requireFullSets === '0'
          ? 'Custom set scores allowed'
          : (active.scoreGuidance || 'Enter completed sets');
      if (active.requiresWinner === '1') {
        scoreGuidance.textContent += ' Every played match requires a winner. Finish the deciding set when sets are level.';
      } else if (active.engine !== 'team' && String(active.stage).toUpperCase() === 'RR') {
        scoreGuidance.textContent += ' Round-robin draws such as 3–3 or 5–5 are allowed: 1 point each (win 2, loss 0).';
      }
      document.getElementById('score-match-title').textContent = active.home + ' vs ' + active.away;
      scoreGuidance.dataset.played = scoreGuidance.textContent;
      const scores = JSON.parse(active.scores || '[]');
      CTSetScoreGrid.populate(modalElement.querySelector('[data-set-score-grid]'), {
        names: [active.home, active.away], maxSets: active.scoreFormat === 'timed' ? 1 : (active.numSets || 3), scores: scores,
        setTypes: JSON.parse(active.setTypes || '[]')
      });
      modalElement.querySelectorAll('[data-score-row]').forEach(function (row, index) {
        row.querySelector('span').textContent = active.scoreFormat === 'timed' ? 'Games' : 'Set ' + (index + 1);
        row.querySelectorAll('input').forEach(function (input, side) {
          input.setAttribute('aria-label', active.scoreFormat === 'timed'
            ? 'Games won by ' + (side ? active.away : active.home)
            : 'Set ' + (index + 1) + ' ' + (side ? 'away' : 'home') + ' score');
        });
      });
      decidingWinner.replaceChildren(new Option('Choose the winner', ''), new Option(active.home, active.homeRegistration), new Option(active.away, active.awayRegistration));
      document.getElementById('score-result-type-panel').hidden = active.engine === 'team';
      resultType.querySelector('[value=medical_walkover]').hidden = active.medicalSupported !== '1';
      resultType.value = active.retiredRegistration ? 'retired' : (active.walkoverWinner ? (active.walkoverReason === 'medical' ? 'medical_walkover' : 'walkover') : 'played');
      walkoverWinner.replaceChildren(new Option('Choose the winner', ''), new Option(active.home, active.homeRegistration), new Option(active.away, active.awayRegistration));
      walkoverWinner.value = active.walkoverWinner || '';
      document.getElementById('score-absence-scope').querySelector('[value="event"]').hidden = active.canEventAbsence !== '1';
      document.getElementById('score-absence-scope').value = active.absenceScope || 'match';
      document.getElementById('score-absence-scope').disabled = active.absenceScope === 'event';
      retiredPlayer.replaceChildren(new Option('Choose the player', ''), new Option(active.home, active.homeRegistration), new Option(active.away, active.awayRegistration));
      retiredPlayer.value = active.retiredRegistration || '';
      syncResultType();
      syncTimedDecision();
      if (!decidingPanel.hidden && resultType.value === 'played') decidingWinner.value = active.decidingWinner || '';
      clearButton.classList.toggle('d-none', scores.length === 0 && !active.walkoverWinner && !active.retiredRegistration);
      if (active.absenceScope === 'event' && active.canEventAbsence !== '1') clearButton.classList.add('d-none');
      modal.show();
      return;
    }

    const toggleButton = event.target.closest('.js-toggle-match');
    if (toggleButton) {
      const playing = toggleButton.dataset.playing === 'true';
      if (!playing) {
        pendingOffCourt = toggleButton;
        offCourtOpener = toggleButton;
        document.getElementById('mark-off-court-match').textContent = Array.from(toggleButton.closest('.match-card').querySelectorAll('.match-player')).map(player => player.textContent.trim()).join(' vs ');
        offCourtModal.show();
        return;
      }
      updatePlaying(toggleButton, true);
    }
  });

  document.addEventListener('submit', function (event) {
    const operatorForm = event.target.closest('.scoring-operator form');
    if (!operatorForm) return;
    event.preventDefault();
    const submit = operatorForm.querySelector('[type="submit"]');
    submit.disabled = true;
    refreshWorkspace(operatorForm.action, {
      method: 'POST',
      body: new FormData(operatorForm),
      historyUrl: window.location.href
    }).catch(function () {
      submit.disabled = false;
    });
  });

  window.addEventListener('popstate', function () {
    refreshWorkspace(window.location.href, {pushState: false}).catch(function () {});
  });

  function setsFromForm() {
    if (resultType.value === 'retired' && String(active?.stage).toUpperCase() === 'RR') {
      const scoreInputs = active?.scoreFormat === 'timed'
        ? modalElement.querySelector('[data-score-row]').querySelectorAll('input')
        : modalElement.querySelector('[data-set-score-grid]').querySelectorAll('input');
      if (Array.from(scoreInputs).every(input => input.value.trim() === '')) return [];
    }
    if (active?.scoreFormat === 'timed') {
      const values = Array.from(modalElement.querySelector('[data-score-row]').querySelectorAll('input')).map(input => input.value.trim());
      if (!values.every(value => /^\d+$/.test(value) && Number.isSafeInteger(Number(value)))) {
        throw new Error('Enter both games scores as non-negative whole numbers.');
      }
      return [values.map(Number)];
    }
    try {
      return CTSetScoreGrid.read(modalElement.querySelector('[data-set-score-grid]'));
    } catch (failure) {
      if (resultType.value === 'retired' && failure.message === 'Enter at least one completed set.') {
        const startingScore = JSON.parse(active?.setTypes || '[]').includes('full_start_2') ? '2–2' : '0–0';
        throw new Error('Enter the score when play stopped. Use ' + startingScore + ' if no games were completed.');
      }
      throw failure;
    }
  }

  async function request(url, method, body) {
    const response = await fetch(url, {
      method: method,
      credentials: 'same-origin',
      headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'Content-Type': 'application/json'},
      body: body === undefined ? undefined : JSON.stringify(body)
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      const validation = data.errors ? Object.values(data.errors).flat().join(' ') : null;
      const exception = new Error(validation || data.message || 'The score could not be saved.');
      exception.status = response.status;
      throw exception;
    }
    return data;
  }

  form.addEventListener('submit', async function (event) {
    event.preventDefault();
    if (!active) return;
    error.classList.add('d-none');
    saveButton.disabled = true;
    let scoreSaved = false;
    try {
      const savedMatch = {...active};
      const progressionBefore = window.CTScoringPlayoffs.state(savedMatch.drawId);
      const walkover = active.engine !== 'team' && ['walkover', 'medical_walkover'].includes(resultType.value);
      const retired = active.engine !== 'team' && resultType.value === 'retired';
      const sets = walkover ? [] : setsFromForm();
      const scorePayload = venueScorePayload(active, sets, decidingWinner.value, walkover ? walkoverWinner.value : undefined, retired ? retiredPlayer.value : undefined);
      if (active.engine === 'flexible' && walkover) scorePayload.walkover_reason = resultType.value === 'medical_walkover' ? 'medical' : null;
      if (active.engine === 'flexible' && (walkover || retired)) scorePayload.absence_scope = document.getElementById('score-absence-scope').value;
      if (active.engine === 'flexible') {
        try {
          await request(active.store, 'PUT', {...scorePayload, revision: Number(active.revision)});
        } catch (failure) {
          if (failure.status !== 409 || !failure.message.includes('later scored matches') || !confirm(failure.message + '\n\nReset those later results and continue?')) throw failure;
          await request(active.store, 'PUT', {...scorePayload, revision: Number(active.revision), reset_dependents: true});
        }
      } else if (active.engine === 'team') {
        const teamPayload = {participant_revision: active.participantRevision, score_revision: active.scoreRevision};
        sets.forEach(function (set, index) {
          teamPayload['set' + (index + 1) + '_home'] = set[0];
          teamPayload['set' + (index + 1) + '_away'] = set[1];
        });
        await request(active.store, 'POST', teamPayload);
      } else {
        await request(active.store, 'POST', walkover ? {...scorePayload, score_revision: active.scoreRevision} : {...scorePayload, score_revision: active.scoreRevision, sets: sets.map(set => set[0] + '-' + set[1])});
      }
      scoreSaved = true;
      const modalHidden = modalElement.classList.contains('show')
        ? new Promise(resolve => modalElement.addEventListener('hidden.bs.modal', resolve, {once: true}))
        : Promise.resolve();
      modal.hide();
      active = null;
      await refreshWorkspace(window.location.href);
      await modalHidden;
      await window.CTScoringPlayoffs.afterSave(savedMatch, progressionBefore, () => refreshWorkspace(window.location.href));
    } catch (failure) {
      if (scoreSaved) {
        showWorkspaceError('The score was saved. ' + failure.message);
        return;
      }
      error.textContent = failure.message;
      error.classList.remove('d-none');
      saveButton.disabled = false;
    }
  });

  clearButton.addEventListener('click', async function () {
    if (!active || !confirm(active.clearWalkover === '1'
      ? 'Clear this walkover? Any competition absence for this player will be removed, their original pairing and available original schedule restored, and unplayed routes recalculated. Later played results are protected. The action will be recorded.'
      : 'Clear this result? The action will be recorded.')) return;
    clearButton.disabled = true;
    error.classList.add('d-none');
    try {
      if (active.engine === 'flexible') {
        await request(active.delete, 'PUT', {sets: null, revision: Number(active.revision), ...(active.clearWalkover === '1' ? {clear_walkover: true} : {})});
      } else {
        await request(active.delete, 'DELETE', {score_revision: active.scoreRevision});
      }
      modal.hide();
      active = null;
      await refreshWorkspace(window.location.href);
    } catch (failure) {
      error.textContent = failure.message;
      error.classList.remove('d-none');
      clearButton.disabled = false;
    }
  });

  syncRememberedVenue(true);
  applyScoreFilter(currentFilter(), false);
});
</script>
@endsection

@section('page-script')
<link rel="stylesheet" href="{{ asset('css/scoring-draw-preview.css') }}?v={{ filemtime(public_path('css/scoring-draw-preview.css')) }}">
<script src="{{ asset('js/scoring-draw-preview.js') }}?v={{ filemtime(public_path('js/scoring-draw-preview.js')) }}"></script>
<script src="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
<script src="{{ asset('js/draw-progression.js') }}?v={{ filemtime(public_path('js/draw-progression.js')) }}"></script>
<script src="{{ asset('js/scoring-playoff-prompt.js') }}?v={{ filemtime(public_path('js/scoring-playoff-prompt.js')) }}"></script>
@endsection
