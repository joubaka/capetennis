@extends('layouts.backend')
@section('title', $series->name)
@section('content')
<div class="container-xl">
  <x-backend.page-header :title="$series->name" subtitle="Manage your event. Series coordinators manage shared rules and ranking publication." icon="ti-layers" />
  @if($series->isWilsonSeries())
    <a class="btn btn-primary mb-3" href="{{ route('series.events', $series) }}">Wilson dashboard</a>
  @endif
  <a class="btn btn-outline-primary mb-3" href="{{ route('ranking.series.list', $series) }}">View series rankings</a>
  @if($series->leaderboard_published)
    <a class="btn btn-outline-primary mb-3" href="{{ route('frontend.ranking.show', $series) }}">Public rankings</a>
  @endif
  <div class="card"><div class="card-body">
    <h2 class="h5">Your events in this series</h2>
    @foreach($series->events as $event)
      @can('event-draw.view', $event)
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 py-3 border-bottom">
          <strong>{{ $event->name }}</strong>
          <a class="btn btn-primary" href="{{ route('admin.events.overview', $event) }}">Open event</a>
        </div>
      @endcan
    @endforeach
  </div></div>
  <a class="btn btn-outline-secondary mt-3" href="{{ route('series.index') }}">My series</a>
</div>
@endsection
