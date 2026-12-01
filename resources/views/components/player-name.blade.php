@props(['players', 'context' => null, 'separator' => ' / ', 'fallback' => 'TBD', 'svg' => false])
@forelse(collect($players) as $namedPlayer)
    @unless($loop->first){{ $separator }}@endunless@if($context instanceof \App\Models\Draw && !$svg)<span data-public-draw-player="{{ $namedPlayer->id }}">{{ $namedPlayer->full_name }}</span>@else{{ $namedPlayer->full_name }}@endif<x-player-rating :player-id="$namedPlayer->id" :context="$context" :svg="$svg" />
@empty
    {{ $fallback }}
@endforelse
