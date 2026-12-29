@extends('layouts/contentNavbarLayout')
@section('title', 'Player Plus registration')
@section('content')
<div class="container-xxl container-p-y pp-player pp-journey ct-player-workspace" data-plus-player-page data-plus-review-plan="{{ $errors->any() ? old('plan', 'annual_recurring') : '' }}">
  @include('frontend.player-plus.styles')
  @php
    $membershipStatusOnly = ($purchaseBlocked ?? false) || ($adminAccess ?? null)?->mode === 'suspended'
      || (($adminAccess ?? null)?->mode === 'grant' && $adminAccess->starts_at->lte(now()) && $adminAccess->ends_at->isFuture())
      || ($membership && $membership->starts_at->lte(now()) && $membership->ends_at->isFuture());
    $showCheckout = !$membershipStatusOnly && $enabled && \App\Services\Performance\PlayerPlusService::monthlyReady();
    $canPayWithWallet = ($walletAvailableCents ?? 0) >= $priceCents;
    $ordersUrl = route('player-plus.orders.index', ['player' => $workspace['player']->id ?? null]);
    $myTennisUrl = route('my.tennis', [
      'player' => ($linked || $canViewRating) ? $player->id : null,
      'tab' => $canViewRating ? 'rating' : null,
    ]);
  @endphp
  <x-player-workspace-header class="pp-membership-header" :title="'Player Plus for '.$player->full_name" eyebrow="Cape Tennis · Player Plus">
    @if($showCheckout)<p>Choose a plan and review your payment.</p>@endif
    <p class="small">Profile #{{ $player->id }} @if($player->dateOfBirth) · Born {{ substr($player->dateOfBirth, 0, 4) }} @endif</p>
    <x-slot:navigation>
      @if($canViewRating || $linked)
        @include('frontend.my-tennis.player-navigation', ['navigationPlayer' => $player, 'locked' => !$canViewRating, 'compactNavigation' => true, 'membershipNavigation' => true])
      @endif
      <nav class="d-flex flex-wrap gap-2" aria-label="Player Plus navigation">
        @if($canViewRating)
          <a class="btn pp-rating-link" href="{{ $myTennisUrl }}">Back to My Tennis · Rating</a>
        @else
          <a class="btn" href="{{ $myTennisUrl }}">Back to My Tennis</a>
        @endif
        <a class="btn" href="{{ $ordersUrl }}">My Plus orders</a>
        <a class="btn" href="{{ route('player-plus.index', ['player' => $workspace['player']->id ?? null]) }}">Choose another player</a>
      </nav>
    </x-slot:navigation>
  </x-player-workspace-header>
  @if($showCheckout)<x-player-plus-stepper :current="3" />@endif
  @if($errors->any())
    <section class="alert alert-danger pp-error-summary" role="alert" aria-labelledby="pp-error-heading"><h2 class="h6" id="pp-error-heading">Please review your checkout details</h2><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></section>
  @endif
    <section class="pp-checkout" aria-label="Player Plus membership and checkout">
      @unless($linked)<p class="pp-sponsor-note"><strong>You’re buying Plus for {{ $player->name }}.</strong> Linked accounts receive the private benefits. Paying does not link this player to your account or grant private access.</p>@endunless
      @if($purchaseBlocked ?? false)
        <p class="alert alert-info">A new purchase for this player is not currently available. The linked account holder or existing payer can review their own access and orders, or contact Cape Tennis support.</p>
      @elseif(($adminAccess ?? null)?->mode === 'suspended')
        <p class="alert alert-warning">Player Plus access is deactivated. Contact Cape Tennis support. Deactivation does not stop automatic renewal; the payer can manage billing in My Plus orders.</p>
      @elseif(($adminAccess ?? null)?->mode === 'grant' && $adminAccess->starts_at->lte(now()) && $adminAccess->ends_at->isFuture())
        <p class="alert alert-success">This player has admin-granted access until {{ $adminAccess->ends_at->format('j M Y H:i') }}. This grant does not record a payment or change existing subscription billing.</p>
      @elseif($membership && $membership->starts_at->lte(now()) && $membership->ends_at->isFuture())
        <p class="alert alert-success">This player is covered until {{ $membership->ends_at->timezone('Africa/Johannesburg')->format('j M Y H:i') }}. @if($membership->order?->isRecurring())The payer can manage automatic renewal in My Plus orders.@else This existing once-off term has no automatic renewal or charge.@endif</p>
      @else
        @if($membership && $linked)<p class="alert alert-secondary">Membership expired on {{ $membership->ends_at->timezone('Africa/Johannesburg')->format('j M Y H:i') }}. @if($membership->order?->isRecurring())The payer should check payment and renewal status in My Plus orders.@else No renewal payment has been taken automatically.@endif</p>@endif
        @unless($showCheckout)
          <section class="pp-status pp-paused" aria-label="Purchases paused"><h2>Purchases are paused</h2><p>New purchases are currently paused. Existing verified memberships keep their benefits until expiry.</p></section>
        @endunless
      @endif
      @if($readiness)
        <section class="pp-status" aria-label="Rating availability" data-plus-readiness="{{ $readiness['state'] }}"><h2>{{ $readiness['label'] }}</h2><p>{{ $readiness['description'] }}</p></section>
      @endif
      @if($showCheckout)
          <aside class="pp-status" aria-label="Before you buy">
            <h2>For one player</h2>
            <p>Ratings need suitable published results. A rating or selection is not guaranteed. <a href="{{ route('player-plus.terms', ['player' => $workspace['player']->id ?? null]) }}">Benefits &amp; purchase details</a></p>
          </aside>
          <section class="pp-plan-choices" data-plus-plan-choices hidden aria-labelledby="pp-plan-heading">
            <h2 id="pp-plan-heading" tabindex="-1">Choose a plan</h2>
            <p>For {{ $player->full_name }} · One named player</p>
            <button type="button" class="pp-plan-choice" data-plus-choose="annual_recurring"><strong>Annual · PayFast</strong><span class="pp-choice-price">R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} due now</span><span class="pp-choice-terms">Then R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} every year until cancelled.</span><span>Continue <span aria-hidden="true">→</span></span></button>
            @if($canPayWithWallet)<button type="button" class="pp-plan-choice" data-plus-choose="annual"><strong>12 months · Wallet</strong><span class="pp-choice-price">R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} due now</span><span class="pp-choice-terms">No automatic renewal. Available: R{{ \App\Services\Performance\PlayerPlusService::amount($walletAvailableCents) }}.</span><span>Review wallet payment <span aria-hidden="true">→</span></span></button>@endif
            @if($monthlyEnabled)<button type="button" class="pp-plan-choice" data-plus-choose="monthly"><strong>Monthly · PayFast</strong><span class="pp-choice-price">R{{ \App\Services\Performance\PlayerPlusService::amount($monthlyPriceCents) }} due now</span><span class="pp-choice-terms">Then R{{ \App\Services\Performance\PlayerPlusService::amount($monthlyPriceCents) }} every month until cancelled.</span><span>Continue <span aria-hidden="true">→</span></span></button>@endif
          </section>
          <form method="post" action="{{ route('player-plus.store', $player) }}" class="pp-purchase" data-plus-plan="annual_recurring" aria-labelledby="pp-annual-heading">
            @csrf
            <input type="hidden" name="request_token" value="{{ $token }}">
            <input type="hidden" name="terms_version" value="{{ $termsVersion }}">
            <input type="hidden" name="quoted_price_cents" value="{{ $priceCents }}">
            <input type="hidden" name="plan" value="annual_recurring">
            <button type="button" class="btn btn-outline-primary" data-plus-change-plan hidden>← Change plan</button>
            <h2 id="pp-annual-heading" tabindex="-1">Review &amp; pay · Annual Player Plus</h2>
            <p>For {{ $player->full_name }}</p>
            <p class="pp-plan-price">R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} <span>due now · 12 months</span></p>
            <p class="pp-plan-note"><strong>Renews at R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} every year</strong> via PayFast until cancelled. <a href="#pp-renewal-help">How to cancel</a></p>
            @if($canPayWithWallet)<button type="button" class="btn btn-outline-primary" data-plus-choose="annual" hidden data-plus-wallet-alternative>Pay once from wallet instead · No automatic renewal</button>@endif
            <fieldset class="pp-consents"><legend>Confirm your purchase</legend>
              <label class="pp-consent" for="pp-annual-confirm"><input id="pp-annual-confirm" type="checkbox" name="confirm" value="1" required @error('confirm') aria-invalid="true" aria-describedby="pp-annual-confirm-error" @enderror><span>I agree to the <a href="{{ route('player-plus.terms', ['player' => $workspace['player']->id ?? null]) }}">purchase details</a> for {{ $player->full_name }}.</span></label>
              @error('confirm')<p class="pp-field-error" id="pp-annual-confirm-error">{{ $message }}</p>@enderror
              <label class="pp-consent" for="pp-annual-recurring"><input id="pp-annual-recurring" type="checkbox" name="recurring_consent" value="1" required @error('recurring_consent') aria-invalid="true" aria-describedby="pp-annual-recurring-error" @enderror><span>I authorise R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} now and automatic payments of R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} every year via PayFast until I cancel.</span></label>
              @error('recurring_consent')<p class="pp-field-error" id="pp-annual-recurring-error">{{ $message }}</p>@enderror
            </fieldset>
            <button class="btn btn-primary">Continue to PayFast · R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }}</button>
          </form>
          @if($canPayWithWallet)
          <form method="post" action="{{ route('player-plus.store', $player) }}" class="pp-purchase" data-plus-plan="annual" aria-labelledby="pp-wallet-heading">
            @csrf
            <input type="hidden" name="request_token" value="{{ $token }}">
            <input type="hidden" name="terms_version" value="{{ $termsVersion }}">
            <input type="hidden" name="quoted_price_cents" value="{{ $priceCents }}">
            <input type="hidden" name="plan" value="annual">
            <input type="hidden" name="payment_method" value="wallet">
            <button type="button" class="btn btn-outline-primary" data-plus-change-plan hidden>← Change plan</button>
            <h2 id="pp-wallet-heading" tabindex="-1">Review &amp; pay · Wallet</h2>
            <p>For {{ $player->full_name }}</p>
            <p class="pp-plan-price">R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} <span>due now for 12 months</span></p>
            <p class="pp-plan-note">No automatic renewal. Available wallet funds: <strong>R{{ \App\Services\Performance\PlayerPlusService::amount($walletAvailableCents) }}</strong>, after reservations.</p>
            <fieldset class="pp-consents"><legend>Confirm your wallet purchase</legend>
              <label class="pp-consent" for="pp-wallet-confirm"><input id="pp-wallet-confirm" type="checkbox" name="confirm" value="1" required @error('confirm') aria-invalid="true" aria-describedby="pp-wallet-confirm-error" @enderror><span>I agree to the <a href="{{ route('player-plus.terms', ['player' => $workspace['player']->id ?? null]) }}">purchase details</a> for {{ $player->full_name }}.</span></label>
              @error('confirm')<p class="pp-field-error" id="pp-wallet-confirm-error">{{ $message }}</p>@enderror
              <label class="pp-consent" for="pp-wallet-consent"><input id="pp-wallet-consent" type="checkbox" name="wallet_consent" value="1" required @error('wallet_consent') aria-invalid="true" aria-describedby="pp-wallet-consent-error" @enderror><span>I authorise a once-off R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} debit from my wallet for 12 months. There is no automatic renewal.</span></label>
              @error('wallet_consent')<p class="pp-field-error" id="pp-wallet-consent-error">{{ $message }}</p>@enderror
            </fieldset>
            <button class="btn btn-primary">Pay from wallet · R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }}</button>
          </form>
          @endif
          @if($monthlyEnabled)
            <form method="post" action="{{ route('player-plus.store', $player) }}" class="pp-purchase" data-plus-monthly-purchase data-plus-plan="monthly" aria-labelledby="pp-monthly-heading">
              @csrf
              <button type="button" class="btn btn-outline-primary" data-plus-change-plan hidden>← Change plan</button>
              <h2 id="pp-monthly-heading" tabindex="-1">Review &amp; pay · Monthly Player Plus</h2>
              <p>For {{ $player->full_name }}</p>
              <p class="pp-plan-price">R{{ \App\Services\Performance\PlayerPlusService::amount($monthlyPriceCents) }} <span>due now · 1 month</span></p>
              <p class="pp-plan-note"><strong>Renews at R{{ \App\Services\Performance\PlayerPlusService::amount($monthlyPriceCents) }} every month</strong> via PayFast until cancelled. <a href="#pp-renewal-help">How to cancel</a></p>
              <input type="hidden" name="request_token" value="{{ $token }}">
              <input type="hidden" name="terms_version" value="{{ $termsVersion }}">
              <input type="hidden" name="plan" value="monthly">
              <input type="hidden" name="quoted_price_cents" value="{{ $monthlyPriceCents }}">
              <fieldset class="pp-consents"><legend>Confirm your purchase</legend>
                <label class="pp-consent" for="pp-monthly-confirm"><input id="pp-monthly-confirm" type="checkbox" name="confirm" value="1" required @error('confirm') aria-invalid="true" aria-describedby="pp-monthly-confirm-error" @enderror><span>I agree to the <a href="{{ route('player-plus.terms', ['player' => $workspace['player']->id ?? null]) }}">purchase details</a> for {{ $player->full_name }}.</span></label>
                @error('confirm')<p class="pp-field-error" id="pp-monthly-confirm-error">{{ $message }}</p>@enderror
                <label class="pp-consent" for="pp-monthly-recurring"><input id="pp-monthly-recurring" type="checkbox" name="recurring_consent" value="1" required @error('recurring_consent') aria-invalid="true" aria-describedby="pp-monthly-recurring-error" @enderror><span>I authorise R{{ \App\Services\Performance\PlayerPlusService::amount($monthlyPriceCents) }} now and automatic monthly payments of R{{ \App\Services\Performance\PlayerPlusService::amount($monthlyPriceCents) }} via PayFast until I cancel.</span></label>
                @error('recurring_consent')<p class="pp-field-error" id="pp-monthly-recurring-error">{{ $message }}</p>@enderror
              </fieldset>
              <button class="btn btn-primary">Continue to PayFast · R{{ \App\Services\Performance\PlayerPlusService::amount($monthlyPriceCents) }}</button>
            </form>
          @else
            <p class="pp-plan-availability">Monthly purchases are currently unavailable. @if($canPayWithWallet)Annual PayFast and once-off wallet options are available above.@else Annual PayFast is available above.@endif</p>
          @endif
      @endif
    </section>
  <x-player-plus-renewal-help id="pp-renewal-help" />
  @if($showCheckout)
    <script src="{{ asset('assets/js/player-plus-stepper.js') }}?v={{ filemtime(public_path('assets/js/player-plus-stepper.js')) }}" defer></script>
  @endif
</div>
@endsection
