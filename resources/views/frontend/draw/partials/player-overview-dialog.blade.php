@once('ct-plus-draw-overview')
@include('frontend.draw.partials.family-focus')
@php
  $hasDrawPlusAccess = auth()->check() && (auth()->user()->hasRole('super-user')
    || !empty(app(\App\Services\Performance\PlusDrawRatingAccess::class)->scope($draw)['anchors']));
@endphp
@if($hasDrawPlusAccess)
@include('draw.partials.player-rating-assets')
<div data-plus-draw-overview data-context-url="{{ route('public.draw.player-overview.context', $draw) }}" data-card-url="{{ route('public.draw.player-overview', ['draw' => $draw, 'player' => '__PLAYER__']) }}" hidden>
  <template data-plus-rating-stamp><x-ctr-badge size="inline" :score="98.7" :stage="app(\App\Services\Performance\BallRatingContext::class)->stage($draw)" /></template>
  <p class="plus-player-draw-hint"><strong>{{ auth()->user()->hasRole('super-user') ? 'Select a rating badge for player details:' : 'Click the CTR badge or “Click here” for Plus details:' }}</strong> see their rating, your matchup comparison and available public results.</p>
  <dialog class="plus-player-dialog" aria-labelledby="plus-player-dialog-title">
    <header class="plus-player-header"><div><span class="plus-player-brand">CAPE TENNIS <b>PLUS</b></span><h2 id="plus-player-dialog-title">Player overview</h2><p>Ratings, comparisons &amp; public results</p></div><button type="button" data-plus-close aria-label="Close player overview">Close <span aria-hidden="true">×</span></button></header>
    <div class="plus-player-context" hidden><label for="plus-player-selected">Compare with</label><select id="plus-player-selected" data-plus-selected></select></div>
    <div data-plus-target-choice hidden><label for="plus-player-target">Choose a player</label><select id="plus-player-target"></select></div>
    <div data-plus-status role="status" aria-live="polite"></div>
    <div data-plus-card-body></div>
  </dialog>
</div>
<link rel="stylesheet" href="{{ asset('css/plus-draw-player-overview.css') }}?v={{ filemtime(public_path('css/plus-draw-player-overview.css')) }}">
<script src="{{ asset('js/plus-draw-player-overview.js') }}?v={{ filemtime(public_path('js/plus-draw-player-overview.js')) }}" defer></script>
@elseif(app(\App\Services\Performance\PublishedDrawPlusDemo::class)->available($draw))
@include('frontend.draw.partials.player-plus-demo')
@endif
@endonce
