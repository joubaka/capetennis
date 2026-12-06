<article class="plus-player-card" data-plus-player-card>
  <div class="plus-player-identity"><h3 tabindex="-1" data-plus-card-heading>{{ $card['name'] }}</h3>
  <span class="plus-player-pool">{{ $card['pool'] ? $card['pool'].' · singles' : 'Ball level cannot be verified for this draw.' }}</span>
  @if($card['preview'])<p class="plus-player-preview">Super User preview · {{ $card['selected_name'] ? 'linked-player comparison' : 'no personal comparison selected' }}.</p>@endif</div>
  <div class="plus-player-ratings">
    @foreach(['target_rating' => $card['name'], 'own_rating' => $card['selected_name']] as $key => $name)
      @if($name)
      @php
        $rating = $card[$key];
        $age = $card[$key === 'target_rating' ? 'age' : 'selected_age'] ?? null;
        $birthYear = $card[$key === 'target_rating' ? 'birth_year' : 'selected_birth_year'] ?? null;
      @endphp
      <section class="plus-player-rating-tile"><h4>{{ $key === 'target_rating' ? 'Player rating' : 'Your selected player: '.$name }}<span class="plus-player-age"> · {{ $age !== null ? 'Age '.$age : 'Age unavailable' }}@if($birthYear !== null) · Born {{ $birthYear }}@endif</span></h4>
        @if($rating)
          <p class="plus-player-score">{{ $rating['suggested'] ? 'Suggested '.$card['rating_label'] : $card['rating_label'] }} <strong>{{ number_format($rating['score'], 1) }}</strong></p>
          <p>{{ $rating['confidence'] }} evidence confidence{{ $rating['historical'] ? ' · historical connection' : '' }}{{ $rating['local'] ? ' · within-group estimate only' : '' }}</p>
        @else<p>No available saved rating in this ball level.</p>@endif
      </section>
      @endif
    @endforeach
  </div>
  @if($card['as_of'])<p class="plus-player-note">Saved rating date: {{ $card['as_of'] }}{{ $card['stale'] ? ' · awaiting an update' : '' }}.</p>@endif
  @if($card['same_player'])
    <p class="plus-player-comparison">This is your selected player.</p>
  @elseif($card['selected_name'])
    @if($card['comparable'])<p class="plus-player-comparison" data-plus-comparable>Both saved ratings use the same {{ $card['pool'] }} comparison scale. @if($card['difference'] === 0.0)Both players have the same saved rating.@else The player’s rating is {{ number_format(abs($card['difference']), 1) }} {{ $card['difference'] > 0 ? 'higher' : 'lower' }} than {{ $card['selected_name'] }}’s rating.@endif</p>
    @else<p class="plus-player-comparison plus-player-comparison-muted" data-plus-not-comparable>A direct rating comparison is unavailable. Both players need supported ratings on the same ball-level comparison scale.</p>@endif
  @endif
  @if($card['meetings'])
  <section><h4>Your recorded meetings · {{ $card['pool'] }}</h4>
    @if(!$card['meetings']['available'])<p>Your saved match record is awaiting an update.</p>
    @elseif(!$card['meetings']['total'])<p>No recorded meetings in this ball level in your available saved history.</p>
    @else
      <p>{{ $card['meetings']['total'] }} recorded {{ $card['meetings']['total'] === 1 ? 'meeting' : 'meetings' }} · {{ $card['meetings']['wins'] }} {{ $card['meetings']['wins'] === 1 ? 'win' : 'wins' }} for {{ $card['selected_name'] }}. Showing up to five latest meetings.</p>
      <ul class="plus-player-meetings">
        @foreach($card['meetings']['rows'] as $meeting)<li class="{{ $meeting['won'] ? 'plus-player-result-win' : 'plus-player-result-loss' }}"><div class="plus-player-result-main"><span class="plus-player-result-event">{{ $meeting['event'] }}</span><strong class="plus-player-result-score">{{ $meeting['score'] }}</strong></div><div class="plus-player-result-meta"><span>{{ $meeting['won'] ? 'Won' : 'Lost' }} by {{ $card['selected_name'] }}</span><time>{{ $meeting['date'] }}</time></div><small>{{ $meeting['date_basis'] }}</small></li>@endforeach
      </ul>
    @endif
    @if($card['meetings']['as_of'] ?? null)<p class="plus-player-note">Saved results through {{ $card['meetings']['as_of'] }}{{ ($card['meetings']['stale'] ?? false) ? ' · awaiting an update' : '' }}. Records may be incomplete.</p>@endif
  </section>
  @endif
  <section><h4>Latest public results · {{ $card['pool'] ?? 'this ball level' }}</h4>
    @php
      $resultPanels = [['key' => 'target', 'name' => $card['name'], 'rows' => $card['recent_results']]];
      if($card['selected_name'] && !$card['same_player']) $resultPanels[] = ['key' => 'selected', 'name' => $card['selected_name'], 'rows' => $card['selected_recent_results'] ?? []];
    @endphp
    <div class="plus-player-results-grid">
    @foreach($resultPanels as $panel)
    <section class="plus-player-results-panel" data-plus-results-player="{{ $panel['key'] }}"><h5>{{ $panel['name'] }}</h5>
    @if(empty($panel['rows']))<p>No recent published results available in this ball level.</p>
    @else
      <ul class="plus-player-meetings">
        @foreach($panel['rows'] as $result)
          <li @class(['plus-player-result-win' => $result['outcome'] === 'Win', 'plus-player-result-loss' => $result['outcome'] === 'Loss'])><div class="plus-player-result-main"><span class="plus-player-result-event">Against {{ $result['opponent'] }}</span><strong class="plus-player-result-score">{{ $result['score'] }}</strong></div>
            <div class="plus-player-result-meta"><span class="plus-player-outcome">{{ $result['outcome'] }}</span><span>{{ $result['event'] }}</span></div>
            <small><time>{{ $result['date'] }}</time> · {{ $result['date_label'] }}</small>
          </li>
        @endforeach
      </ul>
    @endif
    </section>
    @endforeach
    </div>
    <p class="plus-player-note">Up to five latest available public results per player in this ball level. Unpublished results are excluded.</p>
  </section>
  <details class="plus-player-explanation"><summary>How to read these ratings</summary><p class="plus-player-note">Ratings estimate playing strength; confidence describes the supporting evidence, not a guaranteed outcome. Suggested ratings have limited, older or indirect evidence and need more recorded singles results. All ratings remain provisional.</p></details>
</article>
