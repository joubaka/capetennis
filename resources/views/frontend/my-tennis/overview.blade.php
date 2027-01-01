@if($selectedPlayer)
  @include('frontend.partials.ct-number-prompt', ['numberPlayerId' => $selectedPlayer->id])
  <section class="card card-body mb-3" aria-labelledby="overview-next-match">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
      <h2 id="overview-next-match" class="h5 mb-0">Next match</h2>
      <a data-my-tennis-link href="{{ route('my.tennis', ['player' => $selectedPlayer, 'tab' => 'matches']) }}">All matches &amp; entries →</a>
    </div>
    @if($nextMatch)
      <p class="mt-3 mb-1"><strong>{{ $nextMatch->draw?->event?->name ?? 'Published draw' }}</strong></p>
      <p class="mb-1">{{ \Carbon\Carbon::parse($nextMatch->scheduled_at)->format('D j M, H:i') }} · {{ $nextMatch->venue?->name ?? 'Venue to be confirmed' }}</p>
      <a href="{{ route($nextMatch instanceof \App\Models\TeamFixture ? 'frontend.fixtures.show' : 'frontend.showDraw', $nextMatch->draw_id) }}">View fixtures</a>
    @else
      <p class="mt-3 mb-0">No upcoming published match times found.</p>
    @endif
    @if($entries->isNotEmpty())
      @php($latestEntry = $entries->first())
      <p class="small mt-3 mb-0">Latest entry: <strong>{{ $latestEntry->categoryEvent?->event?->name ?? 'Event' }}</strong> · {{ ucfirst($latestEntry->status ?: 'Active') }} · {{ $latestEntry->is_paid ? 'Paid' : 'Unpaid' }}</p>
    @endif
  </section>
  @if(app(\App\Services\PlayerRelationshipAccess::class)->canShareAchievements(auth()->user(), $selectedPlayer))
    <a class="card card-body mb-3 d-flex flex-row align-items-center gap-3" href="{{ route('my.tennis.achievements', $selectedPlayer) }}">
      <i class="ti ti-trophy fs-2 text-primary" aria-hidden="true"></i>
      <span class="flex-grow-1"><strong>My achievements</strong><small class="d-block text-muted">Free player cards to save or share</small></span>
      <span aria-hidden="true">→</span>
    </a>
  @endif
  @include('frontend.my-tennis.player-overview')
  <details class="card card-body mb-3">
    <summary class="py-2">Published event results</summary>
    <div class="mt-2">@include('frontend.my-tennis.recent-results', ['recentResults' => $history['recentResults'] ?? collect()])</div>
  </details>
  @if(($history['seriesRankings'] ?? collect())->isNotEmpty())
    <section class="card card-body mb-3" aria-labelledby="overview-ranking-heading">
      <h2 id="overview-ranking-heading" class="h5">Current rankings</h2>
      @foreach($history['seriesRankings'] as $ranking)<p class="mb-1">{{ $ranking->series?->name ?? 'Series' }} · {{ $ranking->category?->name ?? 'Category' }} · #{{ $ranking->rank_position }} · {{ $ranking->total_points }} points</p>@endforeach
    </section>
  @endif
@else
  <section class="card card-body"><h2 class="h5">Your tennis overview</h2><p>Choose or link a player to see their matches and entries.</p><a href="{{ route('my.tennis', ['tab' => 'manage']) }}" data-my-tennis-link>Manage players</a></section>
@endif
