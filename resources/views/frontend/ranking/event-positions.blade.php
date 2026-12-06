@extends('layouts/layoutMaster')
@section('title', $payload['title'])
@section('page-style')
<link rel="stylesheet" href="{{ asset('css/public-rankings.css') }}?v={{ filemtime(public_path('css/public-rankings.css')) }}">
<link rel="stylesheet" href="{{ asset('css/event-position-rankings.css') }}?v={{ filemtime(public_path('css/event-position-rankings.css')) }}">
@endsection
@section('content')
<main class="public-ranking-shell" data-event-position-ranking @if(!$preview)data-live-url="{{ route('event-position-rankings.live', $ranking) }}"@endif>
  @if($preview)<div class="alert alert-warning">Private preview · Saving or previewing does not publish this list.</div>@endif
  <div class="card public-ranking-card">
    <header class="public-ranking-hero"><div><span class="public-ranking-hero__eyebrow">Cape Tennis leaderboard</span><h1 class="mb-1">{{ $payload['title'] }}</h1><p class="mb-0 text-white-50">Published finishing positions.</p></div><span class="public-ranking-hero__icon" aria-hidden="true"><i class="ti ti-trophy"></i></span></header>
    <div class="public-ranking-summary position-ranking-summary" aria-label="Ranking summary">
      <div class="public-ranking-stat"><span class="public-ranking-stat__value" data-position-summary="divisions">{{ count($payload['divisions']) }}</span><span class="public-ranking-stat__label">Divisions</span></div>
      <div class="public-ranking-stat"><span class="public-ranking-stat__value" data-position-summary="players">{{ collect($payload['divisions'])->sum(fn ($division) => count($division['rows'])) }}</span><span class="public-ranking-stat__label">Players ranked</span></div>
      <div class="public-ranking-stat"><span class="public-ranking-stat__value" data-position-summary="complete">{{ collect($payload['divisions'])->where('complete', true)->count() }}</span><span class="public-ranking-stat__label">Final divisions</span></div>
    </div>
    <div class="public-ranking-tools">
      <div class="public-ranking-division-picker"><label for="position-division-select">View division</label><select id="position-division-select" class="form-select form-select-sm" data-position-division><option value="all">All divisions</option>@foreach($payload['divisions'] as $division)<option value="{{ $division['id'] }}">{{ $division['name'] }}</option>@endforeach</select><div class="small text-muted mt-1" data-position-status aria-live="polite"></div></div>
      <label class="public-ranking-filter input-group input-group-sm" for="position-player-search"><span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span><input id="position-player-search" class="form-control" type="search" data-position-search placeholder="Search players" autocomplete="off"></label>
      <div class="public-ranking-print"><button class="btn btn-outline-primary btn-sm" type="button" data-position-print><i class="ti ti-printer me-1" aria-hidden="true"></i>Print rankings</button><div class="small text-muted mt-1">Prints the current division and search.</div></div>
    </div>
    <p class="public-ranking-print-context" data-position-print-context></p>
    <div data-position-divisions>
    @foreach($payload['divisions'] as $division)
      <section class="public-ranking-category" data-position-category="{{ $division['id'] }}">
        <h2 class="public-ranking-category__heading">{{ $division['name'] }}</h2>
        @if(!$division['complete'])<p class="px-4 pb-3">Results under review</p>
        @elseif(!$division['rows'])<p class="px-4 pb-3">No ranked players available.</p>
        @else<div class="public-ranking-table-wrap"><table class="table public-ranking-table position-ranking-table"><thead><tr><th scope="col">Rank</th><th scope="col">Player</th></tr></thead><tbody>
          @foreach($division['rows'] as $row)<tr class="public-ranking-row" data-position-name="{{ mb_strtolower($row['name']) }}"><td class="public-ranking-rank">#{{ $row['position'] }}</td><td class="public-ranking-player"><div class="position-ranking-identity"><span>{{ $row['name'] }}</span><a class="position-draw-action" aria-label="View draw for {{ $row['name'] }}" href="{{ $division['draw_url'] }}"><span class="public-ranking-player__action">View draw <i class="ti ti-arrow-up-right" aria-hidden="true"></i></span></a></div></td></tr>@endforeach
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
