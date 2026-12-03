@php
    $legacy = (new \App\Services\BracketEngine($draw))->build();
    $projection = app(\App\Services\Draw\LegacyBracketPresentation::class)->project($draw, $legacy, false,
        app(\App\Services\Draw\InterproBracketScheduleProjection::class)->forDraw($draw), 'Plate');
@endphp
@include('draw.partials.standard-bracket', ['projection' => $projection])
