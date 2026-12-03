@php
  $demoService = app(\App\Services\Performance\PublishedDrawPlusDemo::class);
  $demoChoices = $demoService->choices($draw);
  $demoUsed = $demoService->used(request());
@endphp
<aside class="plus-draw-demo" data-plus-demo data-signed-in="{{ auth()->check() ? '1' : '0' }}" data-used="{{ $demoUsed ? '1' : '0' }}" data-url="{{ route('public.draw.plus-demo', $draw) }}" data-token="{{ csrf_token() }}">
  <div class="plus-draw-demo-prompt">
    <div><strong>See the ratings for a real matchup</strong><p>Choose an assigned match to see both players’ available ratings once, before registering.</p></div>
    <button type="button" data-plus-demo-open hidden>Plus+ · Click here</button>
    <noscript><a href="{{ route('ctr.index') }}">Explore Player Plus</a></noscript>
  </div>
  <p class="plus-draw-demo-note" data-plus-demo-note>One real matchup preview in this browser session. No account needed.</p>
  <script type="application/json" data-plus-demo-choices>@json($demoChoices)</script>
  <dialog class="plus-demo-dialog" aria-labelledby="plus-demo-title">
    <header><div><span>CAPE TENNIS <b>PLUS</b></span><h2 id="plus-demo-title" tabindex="-1">Choose a real matchup</h2></div><button type="button" data-plus-demo-close aria-label="Close Plus preview">Close ×</button></header>
    <div class="plus-demo-content" data-plus-demo-benefit><p>Rating comparisons and available public results are one of the benefits you get when you subscribe to Player Plus for your linked player.</p><p>Ongoing access covers your linked player and their assigned opponents in published individual draws.</p></div>
    <div class="plus-demo-content" data-plus-demo-picker>
      <p>Select the exact assigned match you want to preview. Only a successful preview uses your once-off chance.</p>
      @if($demoChoices)
      <label for="plus-demo-fixture">Assigned matchup</label>
      <select id="plus-demo-fixture" data-plus-demo-fixture>@foreach($demoChoices as $choice)<option value="{{ $choice['id'] }}">{{ $choice['number'] ? 'Match '.$choice['number'].' · ' : '' }}{{ implode(' v ', $choice['names']) }}</option>@endforeach</select>
      <button type="button" data-plus-demo-view>View this matchup</button>
      @else<p>No assigned active singles matchup is available for preview yet.</p>@endif
    </div>
    <div class="plus-demo-content" data-plus-demo-sample hidden>
      <p class="plus-demo-disclaimer"><strong>Once-off real matchup preview</strong> · These are the two players in the selected published match.</p>
      <p data-plus-demo-pool></p><div class="plus-demo-ratings" data-plus-demo-ratings></div>
      <p data-plus-demo-date></p>
      <p>Ratings estimate playing strength and remain provisional. Confidence describes supporting evidence, not a guaranteed outcome.</p>
      <p class="plus-draw-demo-note">This preview includes only these two ratings. It does not unlock private history or ongoing Plus access.</p>
    </div>
    <div class="plus-demo-content" data-plus-demo-gate hidden>
      <h3>You’ve used your free matchup preview</h3>
      @guest<p>Create a free account or sign in to get started. Link your child to your account for their personal tennis information.</p>@else<p>Link your child to your account and explore Player Plus for personal rating and matchup details.</p>@endguest
      <p>Continued rating and matchup details require a linked player with active Plus access. Registration alone does not unlock them.</p>
    </div>
    <p class="plus-demo-content" data-plus-demo-status role="status" aria-live="polite"></p>
    <footer>
      @guest<a class="plus-demo-primary" href="{{ route('register') }}">Create free account</a><a href="{{ route('login') }}">Sign in</a>@endguest
      <a class="{{ auth()->check() ? 'plus-demo-primary' : '' }}" href="{{ route('ctr.index') }}">{{ \App\Services\Performance\PlayerPlusService::salesEnabled() ? 'Explore Player Plus' : 'Player Plus · coming soon' }}</a>
      @if(!\App\Services\Performance\PlayerPlusService::salesEnabled())<p>Plus purchases are not open yet. Creating an account is free.</p>@endif
    </footer>
  </dialog>
</aside>
<link rel="stylesheet" href="{{ asset('css/plus-draw-demo.css') }}?v={{ filemtime(public_path('css/plus-draw-demo.css')) }}">
<script src="{{ asset('js/plus-draw-demo.js') }}?v={{ filemtime(public_path('js/plus-draw-demo.js')) }}" defer></script>
