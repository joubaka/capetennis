<section hidden data-plus-welcome="{{ hash('sha256', auth()->id().':'.$ratingPlayer->id) }}"
         class="card mb-3 p-3 p-sm-4" style="border-top:4px solid #ff923d" aria-labelledby="plus-welcome-title">
  <div class="d-flex align-items-start justify-content-between gap-2">
    <h2 class="h4 mb-2" id="plus-welcome-title">Welcome to Cape Tennis Plus!</h2>
    <button type="button" data-plus-dismiss class="btn btn-sm btn-outline-primary" style="min-height:44px">Dismiss</button>
  </div>
  <p class="mb-2">Explore the pathway below for <strong>{{ $ratingPlayer->full_name }}</strong> and find suitable tournaments. Check rating trends and compare recent matches to choose your next goal.</p>
  <p class="small mb-3">Ratings refresh overnight after eligible results are published at CTR Approved events. A rating may take several results to appear. Look for assigned opponents’ ratings in published individual draws when available.</p>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-primary" href="{{ route('my.tennis.rating', $ratingPlayer) }}">View rating history</a>
    <a class="btn btn-outline-primary" href="{{ route('my.tennis.record', $ratingPlayer) }}">Explore match history</a>
    <button type="button" data-plus-dismiss class="btn btn-link">Continue to pathway ↓</button>
  </div>
</section>
