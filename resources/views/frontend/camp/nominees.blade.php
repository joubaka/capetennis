<section class="card mb-4" id="camp-nominations" aria-labelledby="camp-nominations-title">
  <div class="card-body">
    <h2 class="h5" id="camp-nominations-title">{{ app(\App\Services\Camps\CampAdmission::class)->configuration((int)$event->id)?->participation_fees ? 'Camp and capping nominations' : 'Camp nominations' }}</h2>
    <p>Open a division and select a player to register or review their response.</p>
    @unless($event->published)<p class="alert alert-info">Private organiser preview. Registration and nomination responses remain closed.</p>@endunless
    @if($campNominees && $campNominees->isNotEmpty())
      @foreach($campNominees->getCollection()->groupBy('division') as $division=>$rows)
        <x-event.category-list :title="$division" :count="$rows->count()" label="View nominations">
          <ul class="list-group list-group-flush mt-2">
            @foreach($rows->sortBy(fn ($row) => [$row['position'] ?? PHP_INT_MAX, $row['name']]) as $row)
              <li class="list-group-item"><a class="d-flex gap-2 py-2" href="{{ $row['url'] }}" style="min-height:44px;overflow-wrap:anywhere">@if($row['position'])<span class="text-muted">{{ $row['position'] }}.</span>@endif<span>{{ $row['name'] }}</span></a></li>
            @endforeach
          </ul>
        </x-event.category-list>
      @endforeach
      {{ $campNominees->fragment('camp-nominations')->links('pagination::bootstrap-5') }}
    @else
      <p class="text-muted mb-0">No camp nominees are available yet.</p>
    @endif
  </div>
</section>
