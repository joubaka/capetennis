@extends(($liveResultsFragment ?? false) ? 'frontend.fixtures.partials.live-results-layout' : 'layouts/layoutMaster')

@section('title', ($draw->drawName ?? 'Tournament') . ' matches')

@section('content')
@if(auth()->check() && $draw->published && !($liveResultsFragment ?? false))@include('frontend.draw.partials.player-overview-dialog')@endif
@if($draw->published)
  @include('frontend.fixtures.partials.live-results-status')
@endif
<div @if($draw->published) data-live-results="individual-fixtures" @endif>
  @include('frontend.fixture.fixture-table')
</div>
@include('frontend.fixtures.partials.live-results-script')
@endsection
