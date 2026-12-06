@extends('layouts/layoutMaster')
@section('title', $payload['title'])
@section('page-style')
<link rel="stylesheet" href="{{ asset('css/event-position-rankings.css') }}?v={{ filemtime(public_path('css/event-position-rankings.css')) }}">
@endsection
@section('content')
<main class="public-ranking-shell" data-event-position-ranking @if(!$preview)data-live-url="{{ route('event-position-rankings.live', $ranking) }}"@endif>
  @if($preview)<div class="alert alert-warning">Private preview · Saving or previewing does not publish this list.</div>@endif
  <div class="card public-ranking-card">
    <header class="public-ranking-hero"><div><span class="public-ranking-hero__eyebrow">Cape Tennis rankings</span><h1>{{ $payload['title'] }}</h1><p class="mb-0">Finishing positions from the selected trials divisions.</p></div><i class="ti ti-trophy fs-1" aria-hidden="true"></i></header>
    <div class="public-ranking-tools">
      <label>View division<select class="form-select mt-1" data-position-division><option value="all">All divisions</option>@foreach($payload['divisions'] as $division)<option value="{{ $division['id'] }}">{{ $division['name'] }}</option>@endforeach</select></label>
      <label>Search players<input class="form-control mt-1" type="search" data-position-search placeholder="Search players" autocomplete="off"></label>
      <button class="btn btn-outline-primary" type="button" data-position-print>Print rankings</button>
    </div>
    <p class="small text-muted px-4" data-position-status aria-live="polite"></p>
    <p class="position-print-context" data-position-print-context></p>
    <div data-position-divisions>
    @foreach($payload['divisions'] as $division)
      <section class="public-ranking-category" data-position-category="{{ $division['id'] }}">
        <h2 class="public-ranking-category__heading">{{ $division['name'] }}</h2>
        @if(!$division['complete'])<p class="px-4 pb-3">Results under review</p>
        @elseif(!$division['rows'])<p class="px-4 pb-3">No ranked players available.</p>
        @else<div class="public-ranking-table-wrap"><table class="table public-ranking-table"><thead><tr><th scope="col">Position</th><th scope="col">Player</th><th scope="col">Draw</th></tr></thead><tbody>
          @foreach($division['rows'] as $row)<tr data-position-name="{{ mb_strtolower($row['name']) }}"><td class="public-ranking-rank">{{ $row['position'] }}</td><td class="public-ranking-player">{{ $row['name'] }}</td><td><a class="position-draw-action" aria-label="View draw for {{ $row['name'] }}" href="{{ $division['draw_url'] }}"><i class="ti ti-tournament position-draw-icon" aria-hidden="true"></i><span class="position-draw-label">View draw</span></a></td></tr>@endforeach
        </tbody></table></div>@endif
      </section>
    @endforeach
    </div>
  </div>
</main>
@endsection
@section('page-script')
<script src="{{ asset('js/event-position-rankings.js') }}?v={{ filemtime(public_path('js/event-position-rankings.js')) }}"></script>
@endsection
