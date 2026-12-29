@extends('layouts.backend')
@section('title', 'Instagram event wrap-ups')
@push('page-styles')
  @include('backend.marketing.instagram-event-wrap-preview-style')
@endpush
@section('content')
@include('backend.marketing.header')
@include('backend.marketing.instagram-post-tabs', ['kind' => 'events'])

<div class="row g-3">
  <aside class="col-12 col-lg-4" aria-label="Private event wrap-up queue">
    <div class="card"><div class="card-body">
      <h2 class="h5">Event wrap-up review queue</h2>
      @if(! $ready)
        <p class="mb-0" role="status">The event wrap-up database migration is required.</p>
      @elseif($drafts->isEmpty())
        <p class="mb-0" role="status">No event wrap-ups are queued yet.</p>
      @else
        <div class="list-group mb-3">
          @foreach($drafts as $item)
            @php($publishedResults = $item->event->isTeam() ? $item->event->standings_published : $item->event->results_published)
            <a class="list-group-item list-group-item-action" href="{{ route('superadmin.marketing.instagram.events', ['draft' => $item]) }}"
              @if($draft?->is($item)) aria-current="page" @endif>
              <strong class="d-block">{{ $item->event->name }}</strong>
              <span class="small text-muted">{{ $item->event->isTeam() ? 'Team' : 'Individual' }} · {{ $item->content && $publishedResults ? 'Draft' : 'Waiting for published results' }}</span>
            </a>
          @endforeach
        </div>
        {{ $drafts->links() }}
      @endif
    </div></div>
  </aside>
  <div class="col-12 col-lg-8">
    @if($preview)
      @include('backend.marketing.instagram-event-wrap-preview', ['preview' => $preview, 'carouselId' => $draft->id])
    @elseif($draft)
      <p class="alert alert-info" role="status">Official results are currently unavailable for this event.</p>
    @endif
  </div>
</div>
@endsection
