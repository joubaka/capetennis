<aside id="instagram-private-rankings" class="col-12 col-lg-5 col-xl-4 order-first order-lg-last" aria-label="Full Red and Orange rankings">
  <div class="border rounded p-3">
    <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
      <div>
        <h3 class="h5 mb-1">Full Red and Orange rankings</h3>
        <p class="small text-muted mb-0">Private preview · {{ $reportDate->format('j F Y') }}</p>
      </div>
      <a href="{{ route('superadmin.marketing.instagram.index', $previewUpcoming ? ['preview' => 'next'] : []) }}" class="btn-close" aria-label="Close full rankings"></a>
    </div>
    @if($rankingsUnavailable)
      <p role="status" class="mb-0">No eligible saved ratings for {{ $reportDate->format('j F Y') }}.</p>
    @else
      @if(collect($privateRankings)->contains(fn ($groups) => collect($groups)->contains(fn ($players) => $players->getCollection()->contains('low_confidence', true))))
        <p class="small text-muted">{{ \App\Services\Marketing\WeeklyInstagramWrap::LOW_CONFIDENCE_EXPLANATION }}</p>
      @endif
      @foreach(['red' => 'Red ball', 'orange' => 'Orange ball'] as $pool => $label)
        <details open class="mb-3">
          <summary class="h6">{{ $label }}</summary>
          @foreach($privateRankings[$pool] as $gender => $players)
            <h4 class="h6 mt-3 mb-1">{{ $gender }}</h4>
            <table class="table table-sm align-middle mb-2" aria-label="{{ $label }} {{ $gender }} rankings">
              <thead><tr><th scope="col">#</th><th scope="col">Player</th><th scope="col" class="text-end">Rating</th></tr></thead>
              <tbody>
                @forelse($players as $player)
                  <tr>
                    <td>{{ $players->firstItem() + $loop->index }}</td>
                    <td>{{ $player['name'] }}@if(! empty($player['low_confidence'])) <span class="text-muted small">(low confidence)</span>@endif</td>
                    <td class="text-end text-nowrap">{{ $player['value'] }}</td>
                  </tr>
                @empty
                  <tr><td colspan="3">No eligible players</td></tr>
                @endforelse
              </tbody>
            </table>
            {{ $players->links('pagination::simple-bootstrap-5') }}
          @endforeach
        </details>
      @endforeach
    @endif
  </div>
</aside>
