{{-- resources/views/frontend/event/partials/_draws_and_order_of_play.blade.php --}}
@include('frontend.event.partials._draw-play-styles')
<div class="card event-play-card mb-4">
  <div class="card-header">
    <h5 class="event-play-title">Draws</h5>
  </div>

  <div class="card-body">
    @php
      $publicStandings = $event->isTeam() && $event->published && $event->standings_published;
    @endphp
    @if($publicStandings || ($canViewPrivateStandings ?? false))
      <div class="border rounded p-3 mb-3" data-event-standings-card>
        <h5 class="mb-2">Team standings @unless($publicStandings)<span class="badge bg-label-secondary text-dark">Private</span>@endunless</h5>
        <p class="mb-3">See positions by age group, total points and matches won / lost, with boys’, girls’ and mixed results combined.</p>
        <a class="btn btn-outline-primary" style="min-height:44px" href="{{ route($publicStandings ? 'frontend.events.standings' : 'frontend.events.private-standings', $event) }}">View standings and match statistics</a>
      </div>
    @endif
    @include('frontend.event.partials._venue-scoring')

    {{-- ✅ Published Draws --}}
@include('frontend.event.partials._published-draw-rows')

    {{-- 🚧 Unpublished Draws (Admin / Super-user / Convenor only) --}}
    @if($eventDraws->where('published', false)->count())
      @php
        $drawTypePriority = static fn ($typeName) => match (strtolower(trim(preg_replace('/^team\s*[-–]\s*/iu', '', $typeName)))) {
            'singles' => 0, 'singles reverse', 'reverse singles' => 1, 'doubles' => 2, 'mixed doubles' => 3, default => 4,
        };
        $user = auth()->user();
        $canViewUnpublished = $user && (
          (method_exists($user, 'isConvenorForEvent') && $user->isConvenorForEvent($event->id)) ||
          (method_exists($user, 'is_convenor') && $user->is_convenor($event->id)) ||
          (method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-user')))
        );
      @endphp

      @if($canViewUnpublished)
        <div class="mt-4">
          <h6 class="fw-bold text-danger">Unpublished Draws</h6>

          @foreach($eventDraws->where('published', false)->sortByDesc('drawType_id')->groupBy(fn($d) => $d->draw_types?->drawTypeName ?? 'Other')->sortBy(fn ($draws, $typeName) => $drawTypePriority($typeName)) as $typeName => $draws)
            <h6 class="mt-3">{{ $typeName }}</h6>
            <div class="d-flex flex-wrap gap-2">
              @foreach($draws as $draw)
                <a href="{{ $draw->usesFlexibleMonrad() ? route('public.flexible-monrad.show', $draw) : route('frontend.fixtures.index', $draw->id) }}"
                   class="btn btn-sm btn-outline-{{ $draw->draw_types?->btn_color ?? 'secondary' }}">
                  {{ $draw->drawName }}
                  <span class="badge bg-danger ms-1">Unpublished</span>
                  @if($draw->scheduleIsPublished())<span class="badge bg-info ms-1">Times preview</span>@endif
                </a>
              @endforeach
            </div>
          @endforeach
        </div>
      @endif
    @endif

 

 


   
  </div>
</div>
