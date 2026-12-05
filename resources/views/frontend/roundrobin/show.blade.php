@extends('layouts/contentNavbarLayout')

@section('title', ($draw->hasHybridRoundRobin() ? 'Round Robin & Playoffs' : ($draw->isTwoStageRoundRobin() ? 'Round Robin → Round Robin' : ($draw->isRoundRobinOnly() ? 'Round Robin' : 'Round Robin & Playoffs'))) . ' — ' . ($draw->drawName ?? 'Draw'))

@section('content')
@if(request()->boolean('scoring_embed'))
  <link rel="stylesheet" href="{{ asset('css/scoring-draw-embed.css') }}?v={{ filemtime(public_path('css/scoring-draw-embed.css')) }}">
@endif
@php($defaultDrawTab = $defaultDrawTab ?? 'standings')
<link rel="stylesheet" href="{{ asset('css/public-draw.css') }}?v={{ filemtime(public_path('css/public-draw.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/css/draw-roundrobin.css') }}?v={{ filemtime(public_path('assets/css/draw-roundrobin.css')) }}">
<style>
  /* Keep the player-facing schedule readable and make start times easy to scan. */
  #oop-pane .card-body { overflow-x: auto; }
  #rr-order-table { min-width: 1050px; }
  #rr-order-table th,
  #rr-order-table td { vertical-align: middle; }
  #rr-order-table td[data-label="Player 1"],
  #rr-order-table td[data-label="Player 2"] { font-weight: 650; }
  #rr-order-table td[data-label="Date"],
  #rr-order-table td[data-label="Time"] { white-space: nowrap; }
  #rr-order-table td[data-label="Time"] {
    color: #0d675e;
    font-size: 1rem;
    font-weight: 800;
  }

  /* ==============================================
     MOBILE IMPROVEMENTS
     ============================================== */
  @media (max-width: 576px) {

    #round-robin-app { margin-inline: -.25rem; }
    #rrTabs .nav-link { display: grid; place-items: center; }

    #matrix-pane .card,
    #oop-pane .card,
    #standings-pane .card,
    #main-bracket-pane .card { border-radius: .75rem; }
    #matrix-pane .card-header,
    #oop-pane .card-header,
    #standings-pane .card-header,
    #main-bracket-pane .card-header { padding: .85rem; }

    /* Compact schedule rows keep start times beside both player names. */
    #rr-order-table, #rr-order-table tbody { display:block; width:100%; min-width:0; }
    #rr-order-table thead { display:none; }
    #rr-order-table tbody { padding:0; }
    #rr-order-table tr {
      display:grid; grid-template-columns:4.5rem minmax(0,1fr) auto;
      gap:.125rem .5rem; padding:.5rem .625rem;
      border-bottom:1px solid #dbe5ec; background:#fff;
      font-size:.8125rem; line-height:1.35;
    }
    #rr-order-table tr:nth-child(even) { background:#f7faf9; }
    #rr-order-table td {
      display:block; min-width:0; padding:0 !important; border:0;
      background:transparent; box-shadow:none; text-align:left !important;
      white-space:normal; overflow-wrap:anywhere;
    }
    #rr-order-table td[data-label="Time"] { grid-column:1; grid-row:1 / 3; font-size:.9375rem; line-height:1.4; white-space:normal; }
    #rr-order-table td[data-label="Player 1"] { grid-column:2 / -1; grid-row:1; }
    #rr-order-table td[data-label="Player 2"] { grid-column:2 / -1; grid-row:2; }
    #rr-order-table td[data-label="Date"] { grid-column:1; grid-row:3 / 5; }
    #rr-order-table td[data-label="Venue"] { grid-column:2 / -1; grid-row:3; }
    #rr-order-table td[data-label="Match"] { grid-column:1; grid-row:5; }
    #rr-order-table td[data-label="Round"] { grid-column:2; grid-row:4; }
    #rr-order-table td[data-label="Stage"] { grid-column:3; grid-row:4; }
    #rr-order-table td[data-label="Score"] { grid-column:2 / -1; grid-row:5; }
    #rr-order-table td[data-label="Date"], #rr-order-table td[data-label="Venue"],
    #rr-order-table td[data-label="Match"], #rr-order-table td[data-label="Round"],
    #rr-order-table td[data-label="Stage"], #rr-order-table td[data-label="Score"] { color:#536479; font-size:.6875rem; }
    #rr-order-table td[data-label="Match"]::before { content:"#"; }
    #rr-order-table td[data-label="Round"]::before { content:"Round "; }
    #rr-order-table td[data-label="Score"]::before { content:"Score: "; font-weight:400; }
    /* Standings mobile */
    #rr-standings-wrapper table {
      font-size: 12px;
    }
    #rr-standings-wrapper th,
    #rr-standings-wrapper td {
      white-space: nowrap;
      padding: 4px 6px !important;
    }

    .bracket-zoom-controls { gap: .25rem !important; }
    .bracket-zoom-controls .btn { min-width: 38px; min-height: 38px; }
    .bracket-zoom-label { display: none; }
    .bracket-zoom-scroll { margin-inline: -.25rem; padding: .5rem .25rem; }
  }

  /* ==============================================
     BRACKET WRAPPERS
     ============================================== */
  .bracket-zoom-outer {
    position: relative;
  }
  .bracket-zoom-scroll {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    touch-action: pan-x pan-y pinch-zoom;
    padding: 8px;
  }
  .bracket-zoom-inner {
    transform-origin: top left;
    display: inline-block;
    min-width: 100%;
  }
  .bracket-zoom-inner svg {
    display: block;
  }

</style>


@if($draw->published)
  @include('frontend.fixtures.partials.live-results-status')
@endif
<div id="round-robin-app" class="rr-public-view"
     @if(!empty($liveResultsRevision)) data-live-results="round-robin" data-live-results-reload data-live-results-url="{{ route('frontend.fixtures.index', $draw) }}" @endif
     data-draw-id="{{ $draw->id }}" data-default-tab="{{ $defaultDrawTab }}">

  @include('frontend.draw.partials.public-header')

  @if($draw->hasHybridRoundRobin())
    <p class="alert alert-info">Top-four playoffs: A1 plays B2 and B1 plays A2. Winners play for positions 1–2; losers play for 3–4. Positions 5 onward use one round robin with mutual first-stage results carried forward once. Only opponents who have not yet met play new matches.</p>
  @elseif($draw->isTwoStageRoundRobin())
    <p class="alert alert-info">Round robin → round robin. Equal first-stage finishing positions qualify into second-stage groups. Results start afresh; Stage 2 Group 1 decides the highest final positions, followed by Group 2 and the remaining groups.</p>
  @endif

  {{-- ============================
       TAB NAVIGATION
     ============================ --}}
 <ul class="nav nav-tabs ct-public-draw-nav" id="rrTabs" role="tablist">

  <li class="nav-item" role="presentation">
    <button class="nav-link"
            id="oop-tab"
            data-bs-toggle="tab"
            data-bs-target="#oop-pane"
            type="button" role="tab" aria-controls="oop-pane" aria-selected="false">
      Fixtures
    </button>
  </li>

  <li class="nav-item" role="presentation">
    <button class="nav-link {{ $defaultDrawTab === 'standings' ? 'active' : '' }}"
            id="standings-tab"
            data-bs-toggle="tab"
            data-bs-target="#standings-pane"
            type="button" role="tab" aria-controls="standings-pane" aria-selected="{{ $defaultDrawTab === 'standings' ? 'true' : 'false' }}">
      Round-robin standings
    </button>
  </li>
  @unless($draw->isRoundRobinOnly())
   <li class="nav-item" role="presentation">
    <button class="nav-link {{ $defaultDrawTab === 'playoffs' ? 'active' : '' }}"
            id="main-bracket-tab"
            data-bs-toggle="tab"
            data-bs-target="#main-bracket-pane"
            type="button"
            role="tab" aria-controls="main-bracket-pane" aria-selected="{{ $defaultDrawTab === 'playoffs' ? 'true' : 'false' }}">
      Playoff bracket
    </button>
</li>
  @endunless


</ul>

  {{-- ============================
       TAB CONTENT
     ============================ --}}
  <div class="tab-content" id="rrTabsContent">

    {{-- ============================
         FIXTURES
       ============================ --}}
    <div class="tab-pane fade"
         id="oop-pane" 
         role="tabpanel" aria-labelledby="oop-tab">
       <div class="col-12">
            <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <div>
            <h5 class="card-title mb-1">Fixtures &amp; results</h5>
            <div class="small text-muted">
              Find your name, then confirm the date, time and venue.
              @if($draw->settings?->showsFirstMatchOnly()) Later matches are marked <strong>Followed by</strong> until their times are released. @endif
            </div>
          </div>
       
        </div>
        <div class="card-body p-0">
        @unless($publicDrawSummary['available'] ?? app(\App\Services\PublicDrawPresentation::class)->summary($draw)['available'])
          <div class="alert alert-info rounded-0 mb-0" role="status">
            <div class="fw-semibold">Match times and venues have not been published yet.</div>
            <div class="small">Fixtures and results are shown below. Match times will appear here once published.</div>
          </div>
        @endunless
         <table class="table table-sm table-hover mb-0" id="rr-order-table">
    <caption class="visually-hidden">Player match dates, start times, venues and scores</caption>
    <thead class="table-light">
        <tr>
            <th class="text-center">Match</th>
            <th>Player 1</th>
            <th>Player 2</th>
            <th class="text-center">Round</th>
            <th class="text-center">Stage</th>
            <th class="text-center">Date</th>
            <th class="text-center">Time</th>
            <th>Venue</th>
            <th class="text-center">Score</th>
           
        </tr>
    </thead>
    <tbody></tbody>
</table>
        </div>
      </div>
        </div>
     
    </div>

  {{-- ============================
     TAB 4 — STANDINGS
   ============================ --}}
<div class="tab-pane fade {{ $defaultDrawTab === 'standings' ? 'show active' : '' }}" id="standings-pane" role="tabpanel" aria-labelledby="standings-tab">

  <div class="card">
    <div class="card-header">
      <h5 class="card-title mb-0">Round-robin standings</h5>
    </div>

    <div class="card-body">
      <div id="rr-standings-wrapper">
        <div class="text-center text-muted py-4" id="rr-standings-loading">
          <div class="spinner-border spinner-border-sm"></div>
          <div class="mt-2">Loading standings…</div>
        </div>
      </div>
      <details class="mt-4 rr-matrix-details" id="matrix-pane">
        <summary class="fw-semibold">Round-robin results grid</summary>
        <p class="text-muted small mt-2">See each group’s head-to-head results.</p>
        <div id="rr-matrix-wrapper" class="rr-public-matrices"></div>
      </details>
    </div>
  </div>

</div>





  @unless($draw->isRoundRobinOnly())
   <!-- =========================================
     Brackets
========================================= -->

  <div class="tab-pane fade {{ $defaultDrawTab === 'playoffs' ? 'show active' : '' }}" id="main-bracket-pane" role="tabpanel" aria-labelledby="main-bracket-tab">
    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center py-2">
        <h5 class="card-title mb-0">Playoff bracket</h5>
        <div class="bracket-zoom-controls d-flex gap-2 align-items-center">
          <button type="button" class="btn btn-sm btn-outline-secondary btn-bracket-zoom" data-dir="out" style="width:30px;height:30px;padding:0;">−</button>
          <button type="button" class="btn btn-sm btn-outline-secondary btn-bracket-zoom" data-dir="in" style="width:30px;height:30px;padding:0;">+</button>
          <button type="button" class="btn btn-sm btn-outline-secondary btn-bracket-zoom" data-dir="fit" style="font-size:11px;padding:0 10px;height:30px;">Fit</button>
          <small class="text-muted bracket-zoom-label">100%</small>
        </div>
      </div>
      <div class="card-body p-0">
        <div class="bracket-zoom-outer">
          <div class="bracket-zoom-scroll" style="background:#f8fafc;border-radius:0 0 6px 6px;">
            <div class="bracket-zoom-inner" id="main-bracket-wrapper">
              <div class="text-center text-muted py-5">
                <div class="spinner-border spinner-border-sm"></div>
                <div>Loading…</div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
  @endunless

  </div> {{-- END TABS --}}
</div> {{-- END APP --}}
@endsection



@section('page-script')
@include('frontend.fixtures.partials.live-results-script')

<script>
    window.RR_FIXTURES  = @json($rrFixtures);
    window.RR_GROUPS    = @json($groupsJson);   // THE ONLY CORRECT ONE
    window.RR_OOP       = @json($oops);
    window.RR_STANDINGS = @json($standings);
    window.RR_SCHEDULE_AVAILABLE = @json($publicDrawSummary['available'] ?? false);
    window.RR_SCORE_FORMAT = @json($draw->settings?->score_format);

    window.RR_MAIN_BRACKET_URL = "{{ route('public.roundrobin.main-bracket', $draw) }}";
</script>
<script src="{{ asset('assets/js/roundrobin-standings.js') }}?v={{ md5_file(public_path('assets/js/roundrobin-standings.js')) }}"></script>
<script src="{{ asset('assets/js/roundrobin-public.js') }}?v={{ md5_file(public_path('assets/js/roundrobin-public.js')) }}"></script>
@unless($draw->isRoundRobinOnly())
  @include('draw.partials.interpro-bracket-assets')
@endunless

<script>
(function(){
  var zoom = 1;
  var minZ = 0.3;
  var maxZ = 1.5;
  var step = 0.15;

  function applyZoom(outer) {
    if (!outer) return;
    var inner = outer.querySelector('.bracket-zoom-inner');
    var label = outer.querySelector('.bracket-zoom-label');
    if (!label) label = outer.closest('.card')?.querySelector('.bracket-zoom-label');
    if (inner && inner.querySelector('ct-interpro-bracket')) {
      var scroll = outer.querySelector('.bracket-zoom-scroll');
      var scrollStyle = getComputedStyle(scroll);
      var available = scroll.clientWidth - parseFloat(scrollStyle.paddingLeft) - parseFloat(scrollStyle.paddingRight);
      inner.style.width = zoom === 1 ? '100%' : available + 'px';
    }
    if (inner) inner.style.zoom = zoom;
    if (label) label.textContent = Math.round(zoom * 100) + '%';
  }

  function fitZoom(outer) {
    var scroll = outer.querySelector('.bracket-zoom-scroll');
    var inner  = outer.querySelector('.bracket-zoom-inner');
    var svg    = inner ? inner.querySelector('svg') : null;
    if (!svg || !scroll) return;
    if (inner.querySelector('ct-interpro-bracket')) {
      zoom = 1;
      applyZoom(outer);
      var scrollStyle = getComputedStyle(scroll);
      var available = scroll.clientWidth - parseFloat(scrollStyle.paddingLeft) - parseFloat(scrollStyle.paddingRight);
      var board = inner.querySelector('.fm-board');
      zoom = Math.max(minZ, Math.min(1, available / (board ? board.getBoundingClientRect().width : svg.getBoundingClientRect().width)));
      applyZoom(outer);
      return;
    }
    var vb = svg.getAttribute('viewBox');
    if (!vb) return;
    var parts = vb.split(/[\s,]+/).map(Number);
    var svgW = parts[2] || svg.getBoundingClientRect().width;
    if (svgW <= 0) return;
    zoom = Math.max(minZ, Math.min(maxZ, scroll.clientWidth / svgW));
    applyZoom(outer);
  }

  $(document).on('click', '.btn-bracket-zoom', function(){
    var dir = $(this).data('dir');
    var outer = $(this).closest('.bracket-zoom-outer')[0];
    if (!outer) outer = $(this).closest('.card').find('.bracket-zoom-outer')[0];
    if (!outer) return;
    if (dir === 'in')  zoom = Math.min(maxZ, zoom + step);
    if (dir === 'out') zoom = Math.max(minZ, zoom - step);
    if (dir === 'fit') { fitZoom(outer); return; }
    applyZoom(outer);
  });

  // Auto-fit on mobile after bracket loads
  var observer = new MutationObserver(function(mutations){
    mutations.forEach(function(m){
      if (m.addedNodes.length) {
        var outer = m.target.closest('.bracket-zoom-outer');
        if (outer && m.target.querySelector('svg')) {
          zoom = 1;
          setTimeout(function(){ applyZoom(outer); }, 50);
        }
      }
    });
  });
  document.querySelectorAll('.bracket-zoom-inner').forEach(function(el){
    observer.observe(el, { childList: true, subtree: true });
  });
})();
</script>

@endsection

