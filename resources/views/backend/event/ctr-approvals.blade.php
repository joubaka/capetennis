@extends('layouts.backend')
@section('title', 'CTR event approvals')
@section('page-style')
@include('backend.player-performance.partials.ctr-directory-style')
@endsection
@section('content')
<div class="operational-page">
  @include('backend.partials.operational-controls')
  <div class="ctr-directory">
    <header class="ctr-hero">
      <div>
        <h1>CTR event approvals</h1>
        <p>Only approved, published events count. Ratings update on the next rebuild.</p>
      </div>
      <x-ctr-mark size="heading" />
    </header>
    @include('backend.player-performance.partials.workspace-nav', ['activeRatingView' => 'approvals'])
    <form class="ctr-summary" method="GET">
      <div class="d-flex flex-wrap gap-2 flex-grow-1">
        <select class="form-select w-auto" aria-label="Event period" name="period">
          <option value="upcoming" @selected($period === 'upcoming')>Current &amp; upcoming</option>
          <option value="all" @selected($period === 'all')>All dates</option>
        </select>
        <input class="form-control" style="flex:1 1 12rem;max-width:24rem" type="search" aria-label="Search events" name="search" value="{{ $search }}" maxlength="100" placeholder="Event name">
        <button class="btn btn-primary">Search</button>
      </div>
      <strong>{{ $events->total() }} {{ Str::plural('event', $events->total()) }}</strong>
    </form>
    @forelse($events as $event)
      <article class="d-flex align-items-center justify-content-between flex-wrap gap-3 p-3 border-bottom">
        <div class="text-break">
          <a class="fw-bold" href="{{ route('backend.events.edit', $event) }}">{{ $event->name }}</a>
          <div class="small">{{ $event->start_date?->format('j M Y') ?? 'Undated' }} · #{{ $event->id }}</div>
        </div>
        @include('backend.event.ctr-approval-control', ['shared' => false])
      </article>
    @empty
      <p class="p-4 mb-0">No events match these filters.</p>
    @endforelse
    @if($events->hasPages())
      <div class="p-3">{{ $events->links() }}</div>
    @endif
  </div>
</div>
@endsection
