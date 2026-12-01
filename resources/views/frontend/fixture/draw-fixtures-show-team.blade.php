@extends(($liveResultsFragment ?? false) ? 'frontend.fixtures.partials.live-results-layout' : 'layouts/layoutMaster')

@section('title', ($draw->drawName ?? 'Tournament') . ' matches')

@section('content')
@if(auth()->check() && $draw->published && !($liveResultsFragment ?? false))@include('frontend.draw.partials.player-overview-dialog')@endif
@include('frontend.fixture.partials.team-schedule')
@endsection
