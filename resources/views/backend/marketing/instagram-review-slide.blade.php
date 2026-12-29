<section class="border rounded bg-white p-3" aria-label="{{ $section['label'] }} private review slide">
  <p class="small text-muted mb-1">Saved ratings · {{ \Carbon\CarbonImmutable::parse($section['date'])->format('j F Y') }}</p>
  <h3 class="h5">{{ $section['label'] }}</h3>
  @foreach([false, true] as $estimates)
    @if($estimates && ! collect($groups)->flatten(1)->contains('low', true))
      @continue
    @endif
    @if($estimates)
      <h4 class="h6 mt-3 pt-2 border-top">Low Confidence Estimates</h4>
    @endif
    <div class="row g-2">
      @foreach($groups as $gender => $players)
        @php($rows = collect($players)->filter(fn ($player) => $player['low'] === $estimates)->sortByDesc(fn ($player) => (float) $player['score']))
        <div class="col-6">
          <h5 class="h6">{{ $gender }}</h5>
          @if($rows->isEmpty())
            <p class="small text-muted mb-0">{{ $estimates ? 'No estimates' : 'No ranked ratings' }}</p>
          @else
            <ol class="ps-3 mb-0 small">
              @foreach($rows as $player)
                <li class="mb-1"><span class="d-flex justify-content-between gap-1"><span>{{ $player['name'] }}</span><strong>{{ $player['score'] }}</strong></span></li>
              @endforeach
            </ol>
          @endif
        </div>
      @endforeach
    </div>
  @endforeach
  <p class="small text-muted mt-3 mb-0">{{ \App\Services\Marketing\WeeklyInstagramWrap::LOW_CONFIDENCE_EXPLANATION }}</p>
</section>
