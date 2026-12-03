<div class="mb-3">
  <h6 class="event-play-section-title">Published draws</h6>

  @php
    $drawTypeKey = fn ($typeName) => match (strtolower(trim(preg_replace('/^team\s*[-–]\s*/iu', '', $typeName)))) {
        'singles' => 'singles',
        'singles reverse', 'reverse singles' => 'reverse-singles',
        'doubles' => 'doubles',
        'mixed doubles' => 'mixed-doubles',
        default => 'other',
    };
    // Insertion order sets the display priority for the recognised disciplines.
    $drawFormatLabels = [
        'singles' => 'Singles',
        'reverse-singles' => 'Singles Reverse',
        'doubles' => 'Doubles',
        'mixed-doubles' => 'Mixed Doubles',
    ];
    $drawFormatPriorities = array_flip(array_keys($drawFormatLabels));
    $drawTypePriority = fn ($typeName) => $drawFormatPriorities[$drawTypeKey($typeName)] ?? count($drawFormatPriorities);
    $publicRowsByDraw = $event->exists
        ? app(\App\Services\Scheduling\SchedulePublicationService::class)->publishedRows($event, includeParticipants: false)->groupBy('draw_id')
        : collect();
    $publicStartTimes = $publicRowsByDraw->map(fn ($rows) => $rows->min('scheduled_at'));
    $publishedDayLabels = $publicRowsByDraw->map(function ($rows) {
        $starts = $rows->groupBy(fn ($row) => \Carbon\Carbon::parse($row['scheduled_at'])->toDateString())
            ->map(fn ($dayRows) => $dayRows->min('scheduled_at'))->sortKeys();
        $weekdays = $starts->map(fn ($time) => \Carbon\Carbon::parse($time)->format('l'));
        $dayFormat = $weekdays->unique()->count() === $weekdays->count() ? 'l' : 'l j M';
        return $starts->map(fn ($time) => \Carbon\Carbon::parse($time)->format($dayFormat).' from '.\Carbon\Carbon::parse($time)->format('H:i'))->join(', ');
    });
    $publishedDraws = $eventDraws
        ->where('published', true)
        ->sort(function ($left, $right) use ($publicStartTimes) {
            $timeOrder = strcmp($publicStartTimes->get($left->id, '9999'), $publicStartTimes->get($right->id, '9999'));
            if ($timeOrder !== 0) return $timeOrder;
            $age = function ($draw) {
                return preg_match('/\b(?:u\s*\/?\s*|under\s*[- ]?)(\d{1,2})\b/i', $draw->drawName, $matches)
                    ? (int) $matches[1] : PHP_INT_MAX;
            };
            return ($age($left) <=> $age($right))
                ?: strnatcasecmp($left->drawName, $right->drawName)
                ?: ($left->id <=> $right->id);
        });
    // Discipline order is fixed; public match times still order draws within sections.
    $publishedDrawGroups = $publishedDraws->groupBy(fn ($draw) => $draw->draw_types?->drawTypeName ?? 'Other')
        ->sort(function ($left, $right) use ($publicStartTimes, $drawTypePriority) {
            $firstTime = fn ($draws) => $draws->map(fn ($draw) => $publicStartTimes->get($draw->id))->filter()->min() ?? '9999';
            return ($drawTypePriority($left->first()->draw_types?->drawTypeName ?? 'Other') <=> $drawTypePriority($right->first()->draw_types?->drawTypeName ?? 'Other'))
                ?: strcmp($firstTime($left), $firstTime($right))
                ?: ($right->max('drawType_id') <=> $left->max('drawType_id'))
                ?: strnatcasecmp($left->first()->draw_types?->drawTypeName ?? 'Other', $right->first()->draw_types?->drawTypeName ?? 'Other');
        });
  @endphp

  @forelse(
      $publishedDrawGroups
      as $typeName => $draws
  )
    @php
      $drawFormat = $drawTypeKey($typeName);
    @endphp
    <h6 class="event-play-group-title format-{{ $drawFormat }}">{{ $typeName }}</h6>

    <div class="event-published-draw-list format-{{ $drawFormat }}">
      @foreach($draws as $draw)
        @php
          $publishedDays = $publishedDayLabels->get($draw->id, '');
          // Visual identity follows wording already visible in the draw name only.
          $drawCategory = preg_match('/\b(boys?|girls?|mixed|men|women)\b/i', $draw->drawName, $categoryMatch)
              ? strtolower($categoryMatch[1]) : null;
          $drawPalette = match ($drawCategory) {
              'boy', 'boys', 'men' => 'cobalt',
              'girl', 'girls', 'women' => 'plum',
              'mixed' => 'teal',
              default => 'neutral',
          };
        @endphp
        <article class="event-published-draw-row draw-{{ $drawPalette }} {{ $publishedDays !== '' ? 'is-scheduled' : 'is-unscheduled' }}">
          <a href="{{ $draw->usesFlexibleMonrad() ? route('public.flexible-monrad.show', $draw) : route($publicRoundRobinRoute ?? 'frontend.fixtures.index', $draw->id) }}"
             class="btn btn-sm event-published-draw-link">
            <span class="event-draw-summary">
              <span class="visually-hidden">View draw:</span>
              <span class="event-published-draw-name">{{ $draw->drawName }}</span>
              <span class="event-draw-details">
                <span class="event-published-draw-time">
                  @if($publishedDays !== '')
                    <i class="ti ti-clock me-1" aria-hidden="true"></i>{{ $publishedDays }}
                  @else
                    Times not published
                  @endif
                </span>
                @if(isset($drawFormatLabels[$drawFormat]))
                  <span class="event-draw-format">{{ $drawFormatLabels[$drawFormat] }}</span>
                @endif
              </span>
            </span>
            <i class="ti ti-arrow-right" aria-hidden="true"></i>
          </a>
          @php

            $canScoreEvent = $canScoreEvent ?? (auth()->check() && auth()->user()->can('event.score', $event));
          @endphp
          @if($canScoreEvent)
            <a href="{{ route('frontend.scoring.workspace', ['event' => $event, 'draw' => $draw->id]) }}"
               class="btn btn-sm event-draw-score"
               title="Score {{ $draw->drawName }}">
              <i class="ti ti-clipboard-check me-1" aria-hidden="true"></i>Score<span class="visually-hidden"> draw: {{ $draw->drawName }}</span>
            </a>
          @endif
        </article>
      @endforeach
    </div>
  @empty
    <div class="alert alert-info m-0"><strong>Draws are being finalised.</strong> They will appear here when released; match times may follow later.</div>
  @endforelse

</div>

