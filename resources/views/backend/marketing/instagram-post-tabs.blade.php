@php
  $today = \Carbon\CarbonImmutable::today(\App\Services\Marketing\WeeklyInstagramWrap::TIMEZONE)->toDateString();
  $activeKind = ($kind ?? 'weekly') === 'weekly-auto' ? 'weekly' : ($kind ?? 'weekly');
  $posts = [
      'weekly' => ['Monday Wrap', 'Mondays · 08:00–09:00', route('superadmin.marketing.instagram.scheduled', 'weekly-auto'), 'weekly'],
      'friday' => ['Friday Entry Deadlines', 'Fridays · 08:00–09:00', route('superadmin.marketing.instagram.scheduled', 'friday'), 'friday'],
      'monthly' => ['Monthly Biggest Movers', '1st of each month · 08:00–09:00', route('superadmin.marketing.instagram.scheduled', 'monthly'), 'monthly'],
      'events' => ['Event Wrap-Ups', 'Review from day two', route('superadmin.marketing.instagram.events'), null],
  ];
@endphp
<nav class="mb-3" aria-label="Instagram post types">
  <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-2">
    @foreach($posts as $key => [$title, $description, $url, $cadence])
      @php($start = $cadence ? config('instagram.'.$cadence.'_auto_publish_from') : null)
      @php($optedIn = is_string($start) && \Carbon\CarbonImmutable::canBeCreatedFromFormat($start, 'Y-m-d'))
      <div class="col">
        <a href="{{ $url }}" class="d-block h-100 rounded border px-3 py-2 {{ $activeKind === $key ? 'border-primary bg-label-primary' : 'bg-white' }}"
          @if($activeKind === $key) aria-current="page" @endif>
          <strong class="d-block">{{ $title }}</strong>
          <span class="small d-block">{{ $description }}{{ $cadence ? ' SAST' : '' }}</span>
          <span class="small d-block">{{ ! $cadence ? 'Private review' : (! $optedIn ? 'Automatic posting off' : ($start > $today ? 'Starts '.$start : 'Automatic posting enabled')) }}</span>
        </a>
      </div>
    @endforeach
  </div>
</nav>
