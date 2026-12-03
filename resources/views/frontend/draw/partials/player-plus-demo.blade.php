<aside class="plus-draw-demo" data-plus-demo data-signed-in="{{ auth()->check() ? '1' : '0' }}">
  <div class="plus-draw-demo-prompt">
    <div><strong>What could Player Plus show you?</strong><p>Try a matchup demo: your rating, an opponent’s rating and example results. No account needed.</p></div>
    <button type="button" data-plus-demo-open hidden>Try one free matchup demo</button>
    <noscript><a href="{{ route('ctr.index') }}">Explore Player Plus</a></noscript>
  </div>
  <p class="plus-draw-demo-note" data-plus-demo-note>Fictional example, not these players’ ratings. One demo in this browser.</p>
  <dialog class="plus-demo-dialog" aria-labelledby="plus-demo-title">
    <header><div><span>CAPE TENNIS <b>PLUS</b></span><h2 id="plus-demo-title" tabindex="-1">Your free matchup demo</h2></div><button type="button" data-plus-demo-close aria-label="Close Plus demo">Close ×</button></header>
    <div class="plus-demo-content" data-plus-demo-sample>
      <p class="plus-demo-disclaimer"><strong>Fictional demo</strong> · These are sample players and scores, not your child or the player you tapped.</p>
      <h3>See both ratings at a glance</h3>
      <p>Example comparison · Green/Yellow ball CTR</p>
      <div class="plus-demo-ratings"><section><h4>Your player · example</h4><strong>57.2</strong><span>CTR / 100</span></section><section><h4>Assigned opponent · example</h4><strong>63.4</strong><span>CTR / 100</span></section></div>
      <p>The example opponent’s rating is 6.2 higher. Ratings estimate playing strength; they do not predict a guaranteed winner.</p>
      <h3>Example recorded meeting</h3><p>Example player won <strong>6–3 6–4</strong>.</p>
      <p>With active Plus access, a linked player’s published draw can show their available rating and their actual assigned opponents’ ratings in the same ball level, plus available public results.</p>
      <p class="plus-draw-demo-note">This preview does not unlock real player ratings or private history.</p>
    </div>
    <div class="plus-demo-content" data-plus-demo-gate hidden>
      <h3>You’ve tried your free matchup demo</h3>
      @guest<p>Create a free account or sign in to get started. Link your child to your account for their personal tennis information.</p>@else<p>Link your child to your account and explore Player Plus for personal rating and matchup details.</p>@endguest
      <p>Real rating and matchup details require a linked player with active Plus access. Registration alone does not unlock them.</p>
    </div>
    <footer>
      @guest<a class="plus-demo-primary" href="{{ route('register') }}">Create free account</a><a href="{{ route('login') }}">Sign in</a>@endguest
      <a class="{{ auth()->check() ? 'plus-demo-primary' : '' }}" href="{{ route('ctr.index') }}">{{ \App\Services\Performance\PlayerPlusService::salesEnabled() ? 'Explore Player Plus' : 'Player Plus · coming soon' }}</a>
      @if(!\App\Services\Performance\PlayerPlusService::salesEnabled())<p>Plus purchases are not open yet. Creating an account is free.</p>@endif
    </footer>
  </dialog>
</aside>
<link rel="stylesheet" href="{{ asset('css/plus-draw-demo.css') }}?v={{ filemtime(public_path('css/plus-draw-demo.css')) }}">
<script src="{{ asset('js/plus-draw-demo.js') }}?v={{ filemtime(public_path('js/plus-draw-demo.js')) }}" defer></script>
