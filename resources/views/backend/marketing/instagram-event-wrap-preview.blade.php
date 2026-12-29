<article class="card" aria-label="{{ $preview['name'] }} Instagram draft">
  <div class="card-body">
    <p class="small text-muted mb-1">{{ $preview['type'] }} · Unpublished draft</p>
    <h2 class="h4">{{ $preview['name'] }}</h2>
    <p>Finished {{ \Carbon\CarbonImmutable::parse($preview['date'])->format('j F Y') }}</p>
    <div class="row g-3">
      @foreach($preview['divisions'] as $division)
        <section class="col-12 col-md-6">
          <div class="h-100 rounded border p-3">
            <h3 class="h6">{{ $division['name'] }}</h3>
            <table class="table table-sm align-middle mb-0">
              <thead><tr><th scope="col">Place</th><th scope="col">{{ $preview['type'] === 'Team' ? 'Team' : 'Player' }}</th>
                @if(! empty($division['points_label']))<th scope="col" class="text-end">{{ $division['points_label'] }}</th>@endif
              </tr></thead>
              <tbody>
                @foreach($division['rows'] as $row)
                  <tr><td>{{ $row['place'] }}</td><td>{{ $row['name'] }}</td>
                    @if(! empty($division['points_label']))<td class="text-end">{{ $row['points'] ?? '—' }}</td>@endif
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </section>
      @endforeach
    </div>
    <section class="mt-4" aria-label="Instagram caption">
      <h3 class="h6">Instagram caption</h3>
      <p>Cape Tennis Event Wrap-Up · {{ $preview['name'] }}</p>
      <p class="mb-0"><a href="{{ $preview['results_url'] }}">Full official {{ $preview['type'] === 'Team' ? 'standings' : 'results' }}</a></p>
    </section>
  </div>
</article>
