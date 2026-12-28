@extends('layouts.contentNavbarLayout')
@section('title', 'Cape Tennis events')
@section('content')
<div class="container py-4">
  <h1 class="h3 mb-4">Cape Tennis events</h1>
  <h2 class="h5">Open for entries</h2>
  <div class="list-group mb-4">
    @forelse($entries as $event)
      <a class="list-group-item list-group-item-action" href="{{ route('events.show', $event) }}">
        <strong>{{ $event->name }}</strong>
        <span class="d-block">{{ $event->start_date->format('j M Y') }}
          @if($close = $event->registrationClosesAt()) · Entries close {{ $close->format('j M H:i') }} @endif
        </span>
      </a>
    @empty
      <p>There are currently no open events in this list.</p>
    @endforelse
  </div>
  @if($results)
    <h2 class="h5">Published results</h2>
    <div class="list-group mb-4">
      @foreach($results as $event)
        <a class="list-group-item list-group-item-action" href="{{ route($event['route'], $event['id']) }}">{{ $event['name'] }}</a>
      @endforeach
    </div>
  @endif
  <h2 class="h5">Who appears in the Green/Yellow rankings?</h2>
  <p>{{ \App\Services\Marketing\WeeklyInstagramWrap::GREEN_YELLOW_RANKINGS_ELIGIBILITY }}</p>
  <p>Eligible published results from events such as regional trials and the Wilson Series can contribute to CTR.</p>
  <p>Academies can propose an event for Cape Tennis to review. <a href="{{ route('host-events.index') }}">Learn how to host a CTR event</a>.</p>
  <a href="{{ route('events.index') }}">View the event calendar</a>
</div>
@endsection
