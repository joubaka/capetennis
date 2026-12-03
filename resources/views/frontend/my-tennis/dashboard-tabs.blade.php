@php
  $activeTab = match ($workspaceTab ?? 'overview') {
      'profile', 'manage', 'overview' => 'overview',
      'activity', 'matches', 'record', 'opponents' => 'matches',
      'pathway', 'tournaments' => 'pathway',
      'events' => 'rating',
      default => $workspaceTab ?? 'overview',
  };
  $tabs = [
      'overview' => ['Overview', route('my.tennis', $headerQuery + ['tab' => 'overview'])],
      'matches' => ['Matches', route('my.tennis', $headerQuery + ['tab' => 'matches'])],
  ];
  if ($headerPlayer && $headerCanViewRating) {
      $tabs += ['rating' => ['Rating', $headerRatingUrl], 'pathway' => ['Tournaments', route('my.tennis.pathway', $headerPlayer)]];
  } elseif ($headerPlayer && $headerRelated) {
      foreach (['rating' => 'Rating', 'pathway' => 'Tournaments'] as $feature => $label) {
          $tabs[$feature] = [$label, route('my.tennis.feature-preview', ['player' => $headerPlayer, 'feature' => $feature])];
      }
  }
@endphp
<nav class="ct-my-tennis-nav" id="my-tennis-tabs" aria-label="My Tennis views">
  @foreach($tabs as $tab => [$label, $url])
    @php($isPreviewTab = !$headerCanViewRating && in_array($tab, ['rating', 'pathway'], true))
    <a @if($isPreviewTab) data-plus-preview-tab @else data-my-tennis-link @endif href="{{ $url }}" @if($tab === $activeTab) aria-current="page" @endif
      @if($tab === 'rating' && $headerCanViewRating) id="my-tennis-rating-tab" @endif><span>{{ $label }}</span>@if($isPreviewTab)<i class="ti ti-lock" aria-hidden="true"></i><span class="visually-hidden"> · Plus preview</span>@endif</a>
  @endforeach
</nav>
