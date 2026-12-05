@once('matches-today')
<link rel="stylesheet" href="{{ asset('css/matches-today.css') }}?v={{ filemtime(public_path('css/matches-today.css')) }}">
<div class="modal fade" id="matches-today" tabindex="-1" aria-labelledby="matches-today-title" aria-hidden="true"
     data-matches-today-endpoint="{{ route('my.tennis.matches-today') }}" data-account-id="{{ auth()->id() }}">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title h5" id="matches-today-title">Matches today</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close matches today"></button>
      </div>
      <div class="modal-body">
        <div data-matches-today-call hidden role="status" class="matches-today-call"></div>
        <p class="small text-muted">Your linked players’ published matches today. Queue updates follow the convenor’s court list.</p>
        <p data-matches-today-message role="status">Loading matches…</p>
        <div data-matches-today-list></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button></div>
    </div>
  </div>
</div>
<script src="{{ asset('js/matches-today.js') }}?v={{ filemtime(public_path('js/matches-today.js')) }}" defer></script>
@endonce
