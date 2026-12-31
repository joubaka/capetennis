@extends('layouts/layoutMaster')
@section('title', 'Player Plus · Ratings, progress and tournament guidance')
@section('meta-description', 'Follow your Cape Tennis Rating, monthly reports and tournament options with Player Plus. For junior players, beginners and their families.')
@section('page-style')
<link rel="stylesheet" href="{{ asset('assets/css/player-pathway.css') }}?v={{ filemtime(public_path('assets/css/player-pathway.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/css/ctr-landing.css') }}?v={{ filemtime(public_path('assets/css/ctr-landing.css')) }}">
@endsection
@section('content')
<main class="ctr-intro" data-ctr-intro>
  @php $plusSalesOpen = \App\Services\Performance\PlayerPlusService::salesEnabled(); @endphp
  <section class="ctr-intro-hero" aria-labelledby="ctr-title">
    <div>
      <p class="ctr-eyebrow">{{ $plusSalesOpen ? 'Player Plus · Now open' : 'Cape Tennis · Player Plus' }}</p>
      <x-player-plus-coming-soon class="mb-3" />
      <h1 id="ctr-title">Know your game.<br><span>Find your next step.</span></h1>
      <p class="ctr-hero-description">Track your Cape Tennis Rating (CTR), review your matches and explore tournaments in My Tennis.</p>
      @if($plusSalesOpen)
        @php
          $monthly = \App\Services\Performance\PlayerPlusService::monthlyEnabled();
          $offerCents = $monthly ? \App\Services\Performance\PlayerPlusService::monthlyPriceCents() : \App\Services\Performance\PlayerPlusService::priceCents();
        @endphp
        <p class="ctr-start-price">
          <strong>R{{ \App\Services\Performance\PlayerPlusService::amount($offerCents) }}</strong>
          per player / {{ $monthly ? 'month' : 'year' }}
          <a href="#ctr-offer-title">Plans &amp; renewal</a>
          @unless($monthly)
            <x-player-plus-annual-equivalent :annual-cents="$offerCents" />
          @endunless
        </p>
      @endif
      <div class="ctr-intro-actions">
        <a class="btn ctr-primary" href="{{ $plusSalesOpen ? route('player-plus.index') : '#ctr-offer-title' }}">{{ $plusSalesOpen ? 'Choose your player' : 'Discover Player Plus' }} <i class="ti ti-arrow-right" aria-hidden="true"></i></a>
      </div>
      <p class="ctr-hero-note">For one player and their linked parents or guardians.<br>Essential tournament information stays free.</p>
    </div>
    <section class="ctr-sample" aria-labelledby="ctr-sample-title" data-ctr-sample>
      <p class="ctr-eyebrow">Fictional player · Sample data</p>
      <h2 id="ctr-sample-title">Alex’s Green/Yellow CTR</h2>
      <p><strong>62.4</strong> · 8 wins and 4 losses this season</p>
      <fieldset>
        <legend class="visually-hidden">Explore Alex’s Player Plus example</legend>
        @foreach(['progress' => 'Progress', 'opponent' => 'Opponent', 'pathway' => 'Pathway'] as $key => $label)
          <input type="radio" class="visually-hidden" id="sample-{{ $key }}" name="ctr-example" aria-controls="example-{{ $key }}" @checked($loop->first)>
          <label for="sample-{{ $key }}">{{ $label }}</label>
        @endforeach
        <div id="example-progress" class="ctr-sample-panel">
          <h3>Monthly rating history</h3>
          <ol aria-label="Green/Yellow CTR by month">
            @foreach(['Jan' => 56.2, 'Feb' => 58.7, 'Mar' => 57.5, 'Apr' => 60.1, 'May' => 62.4] as $month => $score)
              <li><span>{{ $month }}</span><span class="ctr-sample-bar" style="--score:{{ ($score - 50) * 6 }}%">{{ $score }}</span></li>
            @endforeach
          </ol>
          <p>Up 2.3 points since April. Chart starts at 50.</p>
        </div>
        <div id="example-opponent" class="ctr-sample-panel">
          <h3>Alex vs Sam</h3>
          <p>Alex won 2 of their 3 meetings. Sam won their latest match 6–4, 6–3.</p>
          <p><strong>Overall CTR</strong><br>Alex 62.4 · Sam 61.8</p>
          <p>These comparable ratings suggest a close match. They cannot predict the winner.</p>
        </div>
        <div id="example-pathway" class="ctr-sample-panel">
          <h3>Tournament Pathway</h3>
          @php
            $lower = config('pathway.wilson_a_above');
            $upper = config('pathway.tsa_above');
          @endphp
          @if(is_numeric($lower) && is_numeric($upper) && $lower >= 0 && $lower < 62.4 && $upper >= 62.4 && $upper <= 100)
            <p>Alex’s comparable Green/Yellow CTR of 62.4 falls in the <strong>Wilson A</strong> guidance band.</p>
            <p>Next step · Review Wilson A events with a coach and check the age and entry rules.</p>
          @else
            <p>Explore the tournament levels with a coach and check each event’s age and entry rules.</p>
          @endif
          <a href="#pathway">Explore tournament levels</a>
        </div>
      </fieldset>
    </section>
  </section>

  <section class="ctr-comparison" aria-label="Free and Player Plus comparison">
    <div><h2>Free in My Tennis</h2><p>Check schedules, manage entries and update your player profile without a subscription.</p></div>
    <div><h2>Player Plus adds</h2><p>Track your rating, review progress, compare eligible opponents and explore personal tournament options when results are available.</p></div>
  </section>

  <section class="ctr-offer" aria-labelledby="ctr-offer-title">
    <div><p class="ctr-eyebrow">Optional Player Plus</p><h2 id="ctr-offer-title">Player Plus.<br>One player. More insight.</h2><p class="ctr-offer-copy">One membership, shared with the player’s linked parents or guardians.</p></div>
    <div class="ctr-offer-pricing">
      <x-player-plus-pricing />
      <div class="ctr-intro-actions">
        @if($plusSalesOpen)
          <a class="btn ctr-primary" href="{{ route('player-plus.index') }}">Choose a player <i class="ti ti-arrow-right" aria-hidden="true"></i></a>
        @else
          <button class="btn ctr-primary" type="button" disabled>{{ app(\App\Services\Performance\PlayerRatingAccess::class)->comingSoon() ? 'Coming Soon' : 'Purchases paused' }}</button>
        @endif
      </div>
      <div class="ctr-offer-links"><a href="{{ route('my.tennis', ['tab' => 'rating']) }}">Preview in My Tennis</a><a href="{{ route('rankings.index') }}">View series rankings</a><a href="{{ route('player-plus.terms') }}">Purchase details &amp; payment support</a></div>
    </div>
  </section>
  <div class="ctr-disclosures"><p>A rating needs eligible results and may be provisional or unavailable. Buying Plus does not guarantee a rating or change rankings or selection.</p><p>Private history requires a linked account and active membership. Sponsoring a player does not create that link. Event email updates, including draw alerts, are coming soon and are not included in the current purchase.</p></div>
  <div class="ctr-section-intro"><h2>Frequently asked questions</h2></div>
  <div class="ctr-intro-features">
    <details class="ctr-intro-feature">
      <summary class="ctr-feature-summary"><span class="ctr-feature-icon"><i class="ti ti-route" aria-hidden="true"></i></span><h3>What could I play next?</h3><p>Explore tournament options from Red Ball to Wilson and TSA events. Plan with your coach and check each event’s entry rules.</p>
      <span class="ctr-feature-example">
        <span class="ctr-example-label">Example pathway · event options</span>
        <span class="ctr-example-row">
          <span class="ctr-example-item">Red Ball</span>
          <span class="ctr-example-arrow" aria-hidden="true">→</span>
          <span class="ctr-example-item">Orange Ball</span>
          <span class="ctr-example-arrow" aria-hidden="true">→</span>
          <span class="ctr-example-item">Green / Yellow Ball</span>
        </span>
      </span>
      <span class="ctr-feature-toggle"><span class="ctr-feature-more">More details</span><span class="ctr-feature-less">Show less</span><span class="ctr-feature-chevron" aria-hidden="true"></span></span></summary>
      <div class="ctr-feature-details"><p>See your ball-level progress, development benchmarks and published event suggestions where available.</p><p>Suggestions depend on suitable results. Cape Tennis guidance does not guarantee promotion, selection or entry; confirm dates and requirements with the organiser.</p></div>
    </details>
    <details class="ctr-intro-feature">
      <summary class="ctr-feature-summary"><span class="ctr-feature-icon"><i class="ti ti-chart-dots" aria-hidden="true"></i></span><h3>How am I progressing?</h3><p>Follow monthly reports, recent form and up to 12 months of rating history.</p>
      <span class="ctr-feature-example">
        <span class="ctr-example-label">Example monthly snapshots · Orange Ball</span>
        <span class="ctr-example-row">
          <span class="ctr-example-item">Aug <x-ctr-badge :score="46.8" stage="orange" size="inline" /></span>
          <span class="ctr-example-item">Sep · No rating</span>
          <span class="ctr-example-item">Oct <x-ctr-badge :score="48.2" stage="orange" size="inline" /></span>
        </span>
      </span>
      <span class="ctr-feature-toggle"><span class="ctr-feature-more">More details</span><span class="ctr-feature-less">Show less</span><span class="ctr-feature-chevron" aria-hidden="true"></span></span></summary>
      <div class="ctr-feature-details"><p>Review matches, wins and events in your monthly report. Select a rating month to explore the recorded results behind it; some months may have no rating.</p><p>Ratings can rise or fall as evidence changes. Red, Orange and Green/Yellow ratings stay separate; changes in the comparison group can also affect the number.</p></div>
    </details>
    <details class="ctr-intro-feature">
      <summary class="ctr-feature-summary"><span class="ctr-feature-icon"><x-ctr-mark /></span><h3>What is my rating?</h3><p>See your Cape Tennis Rating (CTR), the results behind it and your age-group position where available.</p>
      <span class="ctr-feature-example">
        <span class="ctr-example-label">Example badges · illustrative scores</span>
        <span class="ctr-example-row">
          <span class="ctr-example-item"><x-ctr-badge :score="48.2" stage="orange" size="inline" /> Orange Ball</span>
          <span class="ctr-example-item"><x-ctr-badge :score="62.4" :overall="true" size="inline" /> Overall CTR</span>
        </span>
      </span>
      <span class="ctr-feature-toggle"><span class="ctr-feature-more">More details</span><span class="ctr-feature-less">Show less</span><span class="ctr-feature-chevron" aria-hidden="true"></span></span></summary>
      <div class="ctr-feature-details"><p>CTR estimates singles playing strength from recorded results. Its update date and confidence label help you judge how much evidence supports it.</p><p>See the age-group Top 10 where comparable ratings exist. Sparse, older or disconnected results may leave a rating provisional or unavailable. Plus does not change rankings or selection.</p></div>
    </details>
    <details class="ctr-intro-feature">
      <summary class="ctr-feature-summary"><span class="ctr-feature-icon"><i class="ti ti-trophy" aria-hidden="true"></i></span><h3>How do I compare with my opponent?</h3><p>Compare available opponent ratings and revisit your recorded head-to-head results.</p>
      <span class="ctr-feature-example">
        <span class="ctr-example-label">Example opponent record · fictional results</span>
        <span class="ctr-example-row">
          <span class="ctr-example-item">3 recorded meetings</span>
          <span class="ctr-example-item">2 wins · 1 loss</span>
        </span>
      </span>
      <span class="ctr-feature-toggle"><span class="ctr-feature-more">More details</span><span class="ctr-feature-less">Show less</span><span class="ctr-feature-chevron" aria-hidden="true"></span></span></summary>
      <div class="ctr-feature-details"><p>Explore past meetings, season records and recent encounters. Some dates may be estimated and the record may be incomplete.</p><p>Opponent ratings appear only for eligible published fixtures or recorded meetings on a comparable scale. They do not predict the next result or unlock another player’s private history.</p></div>
    </details>
  </div>

  @include('frontend.my-tennis.pathway-public')
  <details class="ctr-disclosure"><summary>Coming soon: event email updates</summary><x-player-plus-morning-updates class="mt-3" /></details>
  @if($isSuperUser)<aside class="ctr-admin"><p>Your CTR access is active.</p><a href="{{ route('backend.player-performance.ratings') }}">Open CTR ratings <i class="ti ti-arrow-up-right ms-1" aria-hidden="true"></i></a></aside>@endif
</main>
<x-instagram-follow placement="rankings" />
@endsection

@section('page-script')
<script src="{{ asset('assets/js/pathway-explore.js') }}?v={{ filemtime(public_path('assets/js/pathway-explore.js')) }}" defer></script>
<script src="{{ asset('assets/js/pathway-share.js') }}?v={{ filemtime(public_path('assets/js/pathway-share.js')) }}" defer></script>
@endsection
