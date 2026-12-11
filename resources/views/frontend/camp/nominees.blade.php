<section class="card mb-4" id="camp-nominations" aria-labelledby="camp-nominations-title">
  <div class="card-body">
    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <h2 class="h5" id="camp-nominations-title">{{ app(\App\Services\Camps\CampAdmission::class)->configuration((int)$event->id)?->participation_fees ? 'Camp and capping nominations' : 'Camp nominations' }}</h2>
    <p>Open a division, then choose Register or Decline beside the player.</p>
    @unless($event->published)<p class="alert alert-info">Private organiser preview. Registration and nomination responses remain closed.</p>@endunless
    @if($campNominees && $campNominees->isNotEmpty())
      @foreach($campNominees->getCollection()->groupBy('division') as $division=>$rows)
        <x-event.category-list :title="$division" :count="$rows->count()" label="View nominations">
          <ul class="list-group list-group-flush mt-2">
            @foreach($rows->sortBy(fn ($row) => [$row['position'] ?? PHP_INT_MAX, $row['name']]) as $row)
              <li class="list-group-item" style="overflow-wrap:anywhere">@if($row['position'])<span class="text-muted">{{ $row['position'] }}.</span>@endif {{ $row['name'] }}
                <x-event.nomination-actions :registered="$row['registered']" :register-url="$row['register_url']" :decline-url="$row['decline_url']" :notice="$row['notice']" />
              </li>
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
