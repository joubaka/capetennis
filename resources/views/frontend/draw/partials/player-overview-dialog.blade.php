@once
<div data-plus-draw-overview data-context-url="{{ route('public.draw.player-overview.context', $draw) }}" data-card-url="{{ route('public.draw.player-overview', ['draw' => $draw, 'player' => '__PLAYER__']) }}" hidden>
  <dialog class="plus-player-dialog" aria-labelledby="plus-player-dialog-title">
    <header><h2 id="plus-player-dialog-title">Player overview</h2><button type="button" data-plus-close aria-label="Close player overview">Close</button></header>
    <div class="plus-player-context" hidden><label for="plus-player-selected">Compare with your Plus player</label><select id="plus-player-selected" data-plus-selected></select></div>
    <div data-plus-target-choice hidden><label for="plus-player-target">Choose a player</label><select id="plus-player-target"></select></div>
    <div data-plus-status role="status" aria-live="polite"></div>
    <div data-plus-card-body></div>
  </dialog>
</div>
<link rel="stylesheet" href="{{ asset('css/plus-draw-player-overview.css') }}?v={{ filemtime(public_path('css/plus-draw-player-overview.css')) }}">
<script src="{{ asset('js/plus-draw-player-overview.js') }}?v={{ filemtime(public_path('js/plus-draw-player-overview.js')) }}" defer></script>
@endonce
