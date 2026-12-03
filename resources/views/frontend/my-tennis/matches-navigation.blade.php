@php
  $matchPlayer = $selectedPlayer ?? $recordPlayer ?? $ratingPlayer ?? $workspace['player'] ?? null;
  $matchAllowed = $canViewRating ?? $workspace['canViewRating'] ?? false;
  $matchQuery = ['player' => $matchPlayer?->id, 'preview_non_plus' => ($previewNonPlus ?? false) ? 1 : null];
@endphp
@if($matchPlayer)
<nav class="ct-matches-nav" aria-label="Match views">
  <a data-my-tennis-link href="{{ route('my.tennis', $matchQuery + ['tab' => 'matches']) }}" @if(($matchSection ?? '') === 'upcoming') aria-current="page" @endif>Upcoming &amp; entries</a>
  @foreach(['record' => 'Results', 'opponents' => 'Opponents'] as $matchKey => $matchLabel)
    <a @if($matchAllowed) data-my-tennis-link @else data-plus-preview-tab @endif href="{{ $matchAllowed ? route('my.tennis.record', ['player' => $matchPlayer, 'section' => $matchKey === 'record' ? null : $matchKey]) : route('my.tennis.feature-preview', ['player' => $matchPlayer, 'feature' => $matchKey]) }}" @if(($matchSection ?? '') === $matchKey) aria-current="page" @endif>{{ $matchLabel }}@unless($matchAllowed)<span class="visually-hidden"> · Plus preview</span><i class="ti ti-lock" aria-hidden="true"></i>@endunless</a>
  @endforeach
</nav>
@endif
