@extends('layouts/layoutMaster')
@section('title', 'Event position rankings')
@section('content')
<main class="container-xxl" style="max-width:960px">
  <h1 class="h3">Event position rankings</h1>
  <p>{{ $event->name }} · Source event</p>
  <p class="text-muted">The ranking year and title do not change the source event or players’ age groups. Only complete divisions show ranked players. Saving settings keeps the list private.</p>
  @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
  @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
  <form class="card card-body mb-4" method="POST" action="{{ $ranking ? route('event-position-rankings.update', [$event, $ranking]) : route('event-position-rankings.store', $event) }}">
    @csrf @if($ranking) @method('PUT')<input type="hidden" name="revision" value="{{ $ranking->revision }}">@endif
    <label class="form-label" for="position-ranking-title">Title</label>
    <input class="form-control mb-3" id="position-ranking-title" name="title" maxlength="160" required value="{{ old('title', $ranking?->title ?? 'Cavaliers Primary School Rankings '.$defaultYear) }}">
    <label class="form-label" for="position-ranking-year">Ranking year</label>
    <input class="form-control mb-3" id="position-ranking-year" name="year" type="number" min="2020" max="2100" required value="{{ old('year', $ranking?->year ?? $defaultYear) }}">
    <fieldset class="mb-3"><legend class="h6">Source divisions (up to six)</legend>
      @forelse($draws as $draw)
      <label class="d-flex gap-2 mb-2"><input type="checkbox" class="form-check-input" name="draw_ids[]" value="{{ $draw->id }}" @checked(in_array($draw->id, old('draw_ids', $ranking?->draw_ids ?? [])))><span>{{ $draw->categoryEvent->category->name }} · {{ $draw->drawName }}{{ $draw->published ? '' : ' · Private draw' }}</span></label>
      @empty<p>No eligible Cavaliers individual draws in this event.</p>@endforelse
    </fieldset>
    <button class="btn btn-primary align-self-start" type="submit">Save privately</button>
  </form>
  @if($ranking)
  <div class="card card-body gap-3">
    <strong>{{ $ranking->published ? 'Published' : 'Private draft' }}</strong>
    <div><a class="btn btn-outline-primary" href="{{ route('event-position-rankings.preview', [$event, $ranking]) }}">Preview rankings</a>
    @if($ranking->published)<a class="btn btn-outline-secondary" href="{{ route('event-position-rankings.show', $ranking) }}">Public page</a>@endif</div>
    <form method="POST" action="{{ route('event-position-rankings.publication', [$event, $ranking]) }}">@csrf @method('PUT')
      <input type="hidden" name="revision" value="{{ $ranking->revision }}"><input type="hidden" name="published" value="{{ $ranking->published ? 0 : 1 }}">
      <button class="btn {{ $ranking->published ? 'btn-outline-danger' : 'btn-success' }}" type="submit">{{ $ranking->published ? 'Hide rankings' : 'Publish rankings' }}</button>
    </form>
  </div>
  @else
  @foreach($lists as $list)<p><a href="{{ route('event-position-rankings.edit', [$event, $list]) }}">{{ $list->title }}</a> · {{ $list->published ? 'Published' : 'Private' }}</p>@endforeach
  {{ $lists->links() }}
  @endif
</main>
@endsection
