@once('ct-draw-family-focus')
@php
  $familyFocusEligible = $draw->published && !$draw->isTeamDraw() && request()->routeIs('public.flexible-monrad.show', 'public.roundrobin.show', 'frontend.fixtures.index', 'frontend.showDraw');
  $familyFocus = $familyFocusEligible
    ? app(\App\Services\PublishedDrawFamilyFocus::class)->context($draw, auth()->user(), (int) session('my_tennis.selected_player') ?: null) : null;
@endphp
@if($familyFocus)
<div class="ct-family-focus" data-draw-family-focus>
  @if(count($familyFocus['players']) > 1)
    <label for="ct-family-player">Your player</label>
    <select id="ct-family-player" data-family-player>
      @foreach($familyFocus['players'] as $choice)<option value="{{ $choice['id'] }}" @selected($choice['id'] === $familyFocus['selected_player_id'])>{{ $choice['name'] }}</option>@endforeach
    </select>
  @else
    <strong>{{ $familyFocus['players'][0]['name'] }}</strong>
  @endif
  <button type="button" data-family-find>Find my match</button>
  <span data-family-status role="status" aria-live="polite"></span>
  <script type="application/json" data-family-config>{!! json_encode($familyFocus, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
</div>
@endif
@if($familyFocusEligible)
<link rel="stylesheet" href="{{ asset('css/draw-family-focus.css') }}?v={{ filemtime(public_path('css/draw-family-focus.css')) }}">
<script src="{{ asset('js/draw-family-focus.js') }}?v={{ filemtime(public_path('js/draw-family-focus.js')) }}" defer></script>
@endif
@endonce
