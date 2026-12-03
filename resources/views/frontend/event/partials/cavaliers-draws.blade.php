@include('frontend.event.partials._draw-play-styles')
@php
  $draftActor = auth()->user();
  $staffDraftDraws = $eventDraws->where('published', false)->filter(fn ($draw) =>
      (int) $draw->event_id === (int) $event->id && $draftActor?->hasAnyRole(['admin', 'super-user'])
      && $draftActor->can('view', $draw));
@endphp
<style>
  .cavaliers-draft-draws { display: grid; gap: 8px; list-style: none; padding: 0; margin: 0; }
  .cavaliers-draft-draw-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; min-width: 0; padding: 12px; border: 1px solid #e2e8f0; border-radius: 7px; background: #f8fafc; }
  .cavaliers-draft-draw-name { min-width: 0; overflow-wrap: anywhere; font-size: .875rem; font-weight: 600; color: #243b55; }
  .cavaliers-draft-draw-status { display: block; margin-top: 3px; color: #64748b; font-size: .75rem; font-weight: 400; }
  .cavaliers-draft-draw-actions { display: flex; flex-wrap: wrap; gap: 6px; }
  .cavaliers-draft-draw-actions .btn { min-height: 40px; display: inline-flex; align-items: center; }
</style>
<div id="event-draws-match-times" class="card event-play-card mb-4" tabindex="-1" data-event-draw-section aria-label="Draws">
  <div class="card-header"><h5 class="event-play-title">Draws</h5></div>
  <div class="card-body">
    @include('frontend.event.partials._venue-scoring')
    @include('frontend.event.partials._published-draw-rows', ['publicRoundRobinRoute' => 'public.roundrobin.show'])
    @if($staffDraftDraws->isNotEmpty() || ($unpublishedDrawPlaceholders ?? collect())->isNotEmpty())
      @if($eventDraws->where('published', true)->isNotEmpty())<h6 class="text-muted mt-3">Not published</h6>@endif
      <ul class="cavaliers-draft-draws">
        @foreach($staffDraftDraws as $draw)
          <li class="cavaliers-draft-draw-row">
            <div class="cavaliers-draft-draw-name">{{ $draw->drawName }}<span class="cavaliers-draft-draw-status">Draft · Not published</span></div>
            <div class="cavaliers-draft-draw-actions">
              <a href="{{ $draw->usesFlexibleMonrad() ? route('public.flexible-monrad.show', $draw) : route('public.roundrobin.show', $draw) }}" class="btn btn-sm btn-outline-secondary" data-unpublished-draw-open>Preview draw<span class="visually-hidden">: {{ $draw->drawName }}</span></a>
              <a href="{{ route('backend.draw.roundrobin.show', $draw) }}" class="btn btn-sm btn-outline-primary">Manage<span class="visually-hidden"> draw: {{ $draw->drawName }}</span></a>
            </div>
          </li>
        @endforeach
        @foreach($unpublishedDrawPlaceholders ?? [] as $placeholder)
          <li class="cavaliers-draft-draw-row">
            <div class="cavaliers-draft-draw-name">{{ $placeholder['name'] }}<span class="cavaliers-draft-draw-status">{{ $placeholder['status'] }}</span></div>
          </li>
        @endforeach
      </ul>
    @endif
  </div>
</div>
