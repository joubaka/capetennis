@php
  $slides = collect($preview['divisions'])->flatMap(function (array $division) {
      $pages = array_chunk($division['rows'], 5);
      return collect($pages)->map(fn (array $rows, int $index) => [
          'title' => $division['name'].(count($pages) > 1 ? ' · '.($index + 1).'/'.count($pages) : ''),
          'points_label' => $division['points_label'] ?? null,
          'rows' => $rows,
      ]);
  })->chunk(4)->values();
  $isTeam = $preview['type'] === 'Team';
  $finished = \Carbon\CarbonImmutable::parse($preview['date'])->format('j F Y');
  $track = 'event-wrap-'.($carouselId ?? 'draft');
@endphp
<article class="event-wrap-preview card" aria-label="{{ $preview['name'] }} Instagram draft">
  <div class="card-body">
    <p class="small text-muted mb-1">{{ $preview['type'] }} · Unpublished draft</p>
    <h2 class="h4 mb-3">{{ $preview['name'] }}</h2>
    <div class="event-wrap-track" role="region" aria-label="Swipeable Instagram slides" tabindex="0">
      @foreach($slides as $slide)
        <section id="{{ $track }}-{{ $loop->iteration }}" class="event-wrap-slide" aria-label="Slide {{ $loop->iteration }} of {{ $loop->count }}">
          <div class="event-wrap-slide-header">
            <img src="{{ $previewLogo ?? asset('assets/img/pwa/cape-tennis-app-512.png') }}" alt="" width="48" height="48">
            <strong>Cape Tennis<br>Event Wrap-Up</strong>
            @if($slides->count() > 1)<span class="event-wrap-slide-count">{{ $loop->iteration }} / {{ $loop->count }}</span>@endif
          </div>
          <div class="event-wrap-slide-body">
            <p>{{ $preview['name'] }} · {{ $finished }}</p>
            <div class="event-wrap-divisions @if($slide->count() === 1) event-wrap-divisions-single @endif">
              @foreach($slide as $division)
                <section class="event-wrap-division">
                  <h3>{{ $division['title'] }}</h3>
                  <table class="event-wrap-places" aria-label="{{ $division['title'] }}">
                    <thead><tr><th scope="col">Place</th><th scope="col">{{ $isTeam ? 'Team' : 'Player' }}</th>
                      @if($division['points_label'])<th scope="col" class="text-end">{{ $division['points_label'] }}</th>@endif
                    </tr></thead>
                    <tbody>
                      @foreach($division['rows'] as $row)
                        <tr><td>{{ $row['place'] }}</td><td>{{ $row['name'] }}</td>
                          @if($division['points_label'])<td class="text-end">{{ $row['points'] ?? '—' }}</td>@endif
                        </tr>
                      @endforeach
                    </tbody>
                  </table>
                </section>
              @endforeach
            </div>
          </div>
        </section>
      @endforeach
    </div>
    @if($slides->count() > 1)
      <nav class="event-wrap-jumps" aria-label="Jump to a slide">
        @foreach($slides as $slide)
          <a href="#{{ $track }}-{{ $loop->iteration }}" aria-label="Slide {{ $loop->iteration }} · {{ $slide->pluck('title')->implode(', ') }}">{{ $loop->iteration }}</a>
        @endforeach
      </nav>
    @endif
    <section class="event-wrap-caption" aria-label="Instagram caption">
      <h3 class="h6">Instagram caption</h3>
      <p><strong>Cape Tennis Event Wrap-Up</strong><br>{{ $preview['name'] }} · {{ $finished }}</p>
      <p>{{ $isTeam ? 'Final team standings and official points where available.' : 'Official podium results in each division.' }}</p>
      <p class="mb-0">Full official {{ $isTeam ? 'standings' : 'results' }}<br><a href="{{ $preview['results_url'] }}">{{ $preview['results_url'] }}</a></p>
    </section>
  </div>
</article>
