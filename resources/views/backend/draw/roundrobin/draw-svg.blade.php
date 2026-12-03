@php
    $emptyBracket = $emptyBracket ?? request()->boolean('empty');
    $projection = app(\App\Services\Draw\LegacyBracketPresentation::class)->project($draw, $svg, $emptyBracket,
        $emptyBracket ? collect() : app(\App\Services\Draw\InterproBracketScheduleProjection::class)->forDraw($draw));
@endphp
@include('draw.partials.standard-bracket', ['projection' => $projection])
