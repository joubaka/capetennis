@php
    $projection = $projection ?? app(\App\Services\Draw\StandardBracketPresentation::class)->project($draw, $svgData, $emptyBracket ?? false,
        ($emptyBracket ?? false) ? collect() : app(\App\Services\Draw\InterproBracketScheduleProjection::class)->forDraw($draw));
@endphp
@include('draw.partials.interpro-bracket-assets')
<ct-interpro-bracket class="interpro-board-host"><script type="application/json" data-interpro-payload>{!! json_encode($projection, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script><p data-bracket-loading>Loading playoff bracket…</p></ct-interpro-bracket>
@unless($emptyBracket ?? false)
    @include('draw.partials.final-positions', ['draw' => $draw])
@endunless
