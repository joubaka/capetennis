@php
  $workspaceUrl = route('backend.draw.roundrobin.show', $draw);
  $flexibleWorkspace = $draw->usesFlexibleMonrad();
  $workspacePublicationSurface = $workspaceSurface ?? ($flexibleWorkspace ? 'flexible' : 'standalone');
  $workspaceHasDayPublication = in_array($workspaceSurface ?? '', ['roundrobin', 'flexible'], true) && auth()->user()?->can('event.manage', $draw->event);
  $workspaceDraws = $draw->event->draws->where('event_id', $draw->event_id)->sort(fn ($left, $right) => strnatcasecmp($left->drawName, $right->drawName) ?: $left->id <=> $right->id)->values();
@endphp
<x-backend.page-header :title="$draw->drawName" :subtitle="$draw->event->name" eyebrow="Draw workspace" icon="ti-tournament" class="draw-workspace-header" data-backend-wide data-workspace-context="{{ $workspaceContext ?? '' }}">
  <x-slot:meta>
    <span class="badge {{ $draw->published ? 'bg-label-success' : 'bg-label-secondary' }}" data-workspace-draw-status>Draw: {{ $draw->published ? 'published' : 'unpublished' }}</span>
    <span class="badge {{ $draw->oop_published ? 'bg-label-success' : 'bg-label-secondary' }}" data-workspace-schedule-status>Schedule: {{ $draw->oop_published ? 'published' : 'unpublished' }}</span>
    <span class="badge bg-label-warning" data-workspace-lock-status @if(!$draw->locked) hidden @endif>Locked</span>
    <span class="small text-muted" role="status" data-share-status></span>
  </x-slot:meta>
  <x-slot:actions>
    @if(\App\Services\Draw\InterproRoundRobinFormat::selected($draw) && !empty($draw->settings?->playoff_config[0]['trials_confirmed']))
      @can('createFourthPlacePlayout', $draw)<a class="btn btn-sm btn-outline-secondary" href="{{ route('draw.fourth-place-playout.review', $draw) }}">Fourth-place play-out</a>@endcan
    @endif
    @if(\App\Services\Draw\FourthPlacePlayoutService::isChild($draw))
      <a class="btn btn-sm btn-outline-secondary" href="{{ route('backend.draw.roundrobin.show', \App\Services\Draw\FourthPlacePlayoutService::metadata($draw)['source_draw_id']) }}">Back to qualifying draw</a>
    @endif
    @can('replacePlayoffLuckyLoser', $draw)
      @if(!\App\Services\Draw\FourthPlacePlayoutService::isChild($draw) && $draw->drawFixtures()->where('stage', 'RR')->exists())
        <a class="btn btn-sm btn-outline-warning" href="{{ route('draw.playoff-lucky-loser.show', $draw) }}">Playoff lucky loser</a>
      @endif
    @endcan
      @can('event.manage', $draw->event)
        <a class="btn btn-sm btn-primary" data-draw-next-schedule @if(!$draw->isTeamDraw() && !$draw->drawFixtures()->exists()) hidden @endif href="{{ route('backend.event-venue-schedule.index', ['event' => $draw->event_id, 'draw_ids' => [$draw->id]]) }}">Schedule matches</a>
      @endcan
      @include('backend.draw.partials.publication-controls', ['publicationDraw' => $draw, 'publicationSurface' => $workspacePublicationSurface, 'publicationDropdown' => true, 'publicationByDay' => $workspaceHasDayPublication])
      <details class="draw-workspace-tools" data-individual-draw-tools><summary class="btn btn-sm btn-outline-secondary">More tools</summary><div class="draw-workspace-tools-panel">
      @unless(\App\Services\Draw\FourthPlacePlayoutService::isChild($draw))
      @can('replaceAlternate', $draw)
        <a class="btn btn-sm btn-outline-secondary" href="{{ route('draw.alternate.show', $draw) }}">Replace with alternate</a>
      @endcan
      @endunless
      @can('event.manage', $draw->event)<a data-draw-guide-open class="btn btn-sm btn-outline-secondary" href="{{ route('draw.guide.show', [$draw->event_id, $draw]) }}">Review setup</a>@endcan
      @if(!empty($rankingReference))
        <div class="dropdown draw-ranking-reference">
          <button class="btn btn-sm btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
            <i class="ti ti-list-numbers me-1" aria-hidden="true"></i>{{ $rankingReference['category']->name }} rankings
          </button>
          <div class="dropdown-menu dropdown-menu-end draw-ranking-menu p-0">
            <div class="draw-ranking-heading">
              <div>
                <span class="draw-ranking-eyebrow">Series ranking reference</span>
                <h2>{{ $rankingReference['category']->name }}</h2>
                <p>{{ $rankingReference['series']->name }}@if($rankingReference['series']->year) · {{ $rankingReference['series']->year }}@endif</p>
              </div>
              <span class="badge bg-label-{{ $rankingReference['status'] === 'published' ? 'success' : ($rankingReference['status'] === 'reviewed' ? 'info' : ($rankingReference['status'] === 'calculated' ? 'warning' : 'secondary')) }}">
                {{ $rankingReference['status'] ? ucfirst($rankingReference['status']) : 'No ranking run' }}
              </span>
            </div>
            @if($rankingReference['rows']->isNotEmpty())
              <div class="draw-ranking-scroll">
                <table class="table table-sm table-hover align-middle mb-0">
                  <thead><tr><th scope="col">Rank</th><th scope="col">Player</th><th scope="col" class="text-end">Points</th></tr></thead>
                  <tbody>
                    @foreach($rankingReference['rows'] as $ranking)
                      <tr>
                        <td class="draw-ranking-position">{{ $ranking->rank_position }}</td>
                        <td>{{ $ranking->player?->full_name ?? 'Unknown player' }}</td>
                        <td class="text-end fw-semibold">{{ number_format($ranking->total_points) }}</td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
            @else
              <p class="draw-ranking-empty">No ranking entries are available for this category in the active series run.</p>
            @endif
            <div class="draw-ranking-footer">
              <span>Reference only · current {{ $rankingReference['status'] ?? 'unavailable' }} run</span>
              <a href="{{ $rankingReference['url'] }}" target="_blank" rel="noopener">Open full rankings</a>
            </div>
          </div>
        </div>
      @endif
      @if(($workspaceSurface ?? '') === 'roundrobin')
        <button class="btn btn-sm btn-outline-primary" type="button" id="rr-open-print">Print</button>
      @else
        <a class="btn btn-sm btn-outline-primary" href="{{ $workspaceUrl }}#print">Print</a>
      @endif
      <a class="btn btn-sm btn-outline-secondary" href="{{ $flexibleWorkspace ? route('public.flexible-monrad.show', $draw) : route('public.roundrobin.show', $draw) }}" target="_blank" rel="noopener" data-workspace-public data-workspace-draw-published="{{ $draw->published ? '1' : '0' }}" data-workspace-schedule-published="{{ $draw->oop_published ? '1' : '0' }}" @if(!$draw->published && !$draw->oop_published) hidden @endif>{{ $draw->published ? 'Public view' : 'Preview times' }}</a>
      <button class="btn btn-sm btn-outline-secondary" type="button" data-share-draw="{{ route('public.roundrobin.show', $draw) }}" @disabled(!$draw->published) title="{{ $draw->published ? 'Share public draw link' : 'Publish the draw before sharing' }}">Share</button>
      @if(($workspaceSurface ?? '') === 'roundrobin')
        @can('lockToggle', $draw)
          <button type="button" class="btn btn-sm {{ $draw->locked ? 'btn-danger' : 'btn-outline-secondary' }}" id="btn-toggle-lock"><span id="lock-label">{{ $draw->locked ? 'Unlock' : 'Lock' }}</span></button>
        @endcan
        <span id="badge-locked" class="d-none" hidden></span><span id="badge-published" class="d-none" hidden></span>
      @endif
      @if($flexibleWorkspace)
        @can('lockToggle', $draw)
          <button type="button" class="btn btn-sm btn-outline-secondary" data-workspace-lock="{{ route('backend.draw.toggle-lock', $draw) }}">{{ $draw->locked ? 'Unlock draw' : 'Lock draw' }}</button>
        @endcan
      @endif
      </div></details>
      @if($workspaceDraws->count() > 1)
        <div class="dropdown">
          <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">Switch draw</button>
          <ul class="dropdown-menu dropdown-menu-end">
            @foreach($workspaceDraws as $otherDraw)
              <li><a class="dropdown-item {{ $otherDraw->id === $draw->id ? 'active' : '' }}" href="{{ route('backend.draw.roundrobin.show', $otherDraw) }}" data-workspace-switch>{{ $otherDraw->drawName }}</a></li>
            @endforeach
          </ul>
        </div>
      @endif
      <a class="btn btn-sm btn-outline-secondary" href="{{ route('headOffice.show', $draw->event_id) }}">Back to draws</a>
  </x-slot:actions>
</x-backend.page-header>
@include('backend.draw.partials.workflow')
@php($qualificationLink = \App\Services\Draw\QualificationDrawService::metadata($draw))
@if($qualificationLink)
  <section class="card card-body mb-3" aria-label="Linked qualification and main draws">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <strong>Qualification → Round robin → Playoffs</strong>
      <a class="btn btn-sm {{ (int) $draw->id === $qualificationLink['source_draw_id'] ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('backend.draw.roundrobin.show', $qualificationLink['source_draw_id']) }}" @if((int) $draw->id === $qualificationLink['source_draw_id']) aria-current="page" @endif>Qualification</a>
      <a class="btn btn-sm {{ (int) $draw->id === $qualificationLink['main_draw_id'] ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('backend.draw.roundrobin.show', $qualificationLink['main_draw_id']) }}" @if((int) $draw->id === $qualificationLink['main_draw_id']) aria-current="page" @endif>Main draw</a>
      <a class="btn btn-sm btn-outline-secondary" href="{{ route('draw.qualification.review', $draw) }}">{{ $qualificationLink['state'] === 'confirmed' ? 'Qualification confirmed' : 'Review qualification winner' }}</a>
    </div>
    @if($qualificationLink['state'] !== 'confirmed')<p class="mb-0 mt-2">Main draw · Group B, place 3: <strong>Qualifier 1</strong>. Waiting for the confirmed qualification winner. Main-draw score entry opens after confirmation.</p>@endif
    <p class="small text-muted mb-0 mt-2">Linked player places and matches are fixed. Schedule each stage separately; saving never publishes either draw.</p>
  </section>
@endif
@if($workspaceHasDayPublication)
  @include('backend.schedule.partials.draw-day-publication', ['publicationDraw' => $draw, 'workspaceDayPublication' => true])
@endif
@once
  <link rel="stylesheet" href="{{ asset('css/draw-workspace-navigation.css') }}?v={{ filemtime(public_path('css/draw-workspace-navigation.css')) }}">
  <script src="{{ asset('js/draw-workspace-navigation.js') }}?v={{ filemtime(public_path('js/draw-workspace-navigation.js')) }}" defer></script>
@endonce

@include('backend.draw.partials.guide-modal')
