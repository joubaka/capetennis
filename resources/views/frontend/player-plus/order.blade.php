@extends('layouts/contentNavbarLayout')
@section('title', 'Player Plus checkout')
@section('content')
@php
  $subscription = $subscription ?? null;
  $checkoutOpen = $order->status === 'pending' && $order->expires_at->isFuture();
  $salesPaused = $checkoutOpen && !$order->payfast_handed_off_at && !($testCheckoutAllowed ?? false) && !($retrySalesOpen ?? \App\Services\Performance\PlayerPlusService::salesEnabled());
  $verifiedPayment = $order->hasVerifiedSettlement() && $order->term_starts_at && $order->term_ends_at && $order->term_ends_at->greaterThan($order->term_starts_at);
  $paymentNeedsReview = !$verifiedPayment && ($order->status === 'completed' || $order->pay_status || $order->payfast_paid || $order->wallet_debited || $order->activated_at);
  $stateTone = $paymentNeedsReview || $order->reconciliation_reason || $order->status === 'reconciliation_required' ? 'review' : ($verifiedPayment ? 'verified' : ($checkoutOpen ? 'pending' : 'closed'));
  $stateLabel = $stateTone === 'review' ? 'Payment needs review' : ($stateTone === 'verified' ? 'Payment verified' : ($checkoutOpen ? ($order->payfast_handed_off_at && !$form ? 'Awaiting confirmation' : ($salesPaused ? 'Purchases paused' : 'Payment pending')) : 'Checkout closed'));
@endphp
<div class="container-xxl container-p-y pp-checkout pp-journey ct-player-workspace" data-plus-checkout data-order-state="{{ $stateTone }}">
  @include('frontend.player-plus.styles')
  <x-player-workspace-header :workspace="$workspace ?? null" :title="'Player Plus for '.($order->player?->full_name ?? 'Player profile unavailable')" eyebrow="Cape Tennis · Optional Player Plus" subtitle="Track your payment and manage this order.">
    <x-slot:summary>
    <div class="pp-checkout-meta">
      <span class="pp-order-chip"><i class="ti ti-receipt" aria-hidden="true"></i> Order <strong>P{{ $order->id }}</strong></span>
      <span>Profile #{{ $order->player_id }} @if($order->player?->dateOfBirth) · Born {{ substr($order->player->dateOfBirth, 0, 4) }} @endif</span>
    </div>
    </x-slot:summary>
    <x-slot:navigation><x-player-plus-navigation :player-id="$workspace['player']->id ?? null" /></x-slot:navigation>
  </x-player-workspace-header>
  @if(session('success'))<p class="alert alert-success">{{ session('success') }}</p>@endif
  @if($order->super_user_test)<p class="alert alert-info">Super User payment test · R20.00 once off for 12 months. No automatic renewal. Standard Player Plus prices are unchanged.</p>@endif
  @foreach($errors->all() as $error)<p class="alert alert-danger">{{ $error }}</p>@endforeach
  @if(session('plus_checkout_review'))<p class="alert alert-info" role="status">{{ session('plus_checkout_review') }}</p>@endif
  <section class="pp-payment-card mb-3" aria-labelledby="pp-payment-heading">
    <div class="pp-payment-heading">
      <div>
        <h2 id="pp-payment-heading">Payment status</h2>
        <p class="pp-current-state mb-0">{{ $stateLabel }}</p>
      </div>
      <span>Order P{{ $order->id }}</span>
    </div>
    <div class="pp-next-action" role="group" aria-label="Next action">
      @if($returnFlow ?? false)
        <section class="alert alert-info" role="status" data-plus-payment-return data-status-url="{{ route('player-plus.orders.payment-status', $order) }}">
          <span data-plus-return-message>Checking for verified PayFast confirmation. We’ll take you to the next step when the payment status is available.</span>
          <a class="d-block mt-2" href="{{ route('player-plus.orders.return', $order) }}">Check payment status</a>
        </section>
        <script src="{{ asset('assets/js/player-plus-checkout.js') }}" defer></script>
      @endif
      @if($verifiedPayment)
        <p class="alert alert-{{ $order->term_ends_at->isFuture() ? 'success' : 'secondary' }}">Payment verified. Purchased membership term: {{ $order->term_starts_at->timezone('Africa/Johannesburg')->format('j M Y H:i') }} to {{ $order->term_ends_at->timezone('Africa/Johannesburg')->format('j M Y H:i') }} SAST. @if($order->isRecurring())Subscription payments and purchased terms are recorded separately in My Plus orders.@else {{ $order->term_ends_at->isFuture() ? 'No automatic renewal.' : 'This purchased term has expired. No automatic renewal payment was taken.' }}@endif</p>
        @if($order->reconciliation_reason)<p class="alert alert-warning">An additional payment needs Cape Tennis reconciliation. The original membership term is unchanged. Keep order P{{ $order->id }} as your reference.</p>@endif
      @elseif($order->status === 'reconciliation_required' || $order->reconciliation_reason)
        <p class="alert alert-warning">Your payment was received and needs Cape Tennis reconciliation. Membership was not activated. Keep order P{{ $order->id }} as your reference.</p>
      @elseif($paymentNeedsReview)
        <p class="alert alert-warning">Payment details need Cape Tennis review. A verified membership term cannot be confirmed from this order. Keep order P{{ $order->id }} as your reference.</p>
      @elseif($order->status === 'pending' && $order->expires_at->isFuture())
        @if($form)
          <p>Continue to PayFast to {{ $order->isRecurring() ? 'authorise a subscription at' : 'make a once-off' }} R{{ \App\Services\Performance\PlayerPlusService::amount($order->price_cents) }}{{ $order->isRecurring() ? ($order->isMonthly() ? ' per month until cancelled' : ' per year until cancelled') : '' }}. Membership starts only after verified payment confirmation.</p>
          {!! $form !!}
          <button type="submit" form="payfastForm" class="btn btn-primary" style="min-height:44px">Continue to PayFast · R{{ \App\Services\Performance\PlayerPlusService::amount($order->price_cents) }} <i class="ti ti-arrow-right" aria-hidden="true"></i></button>
        @elseif(!$order->payfast_handed_off_at)
          @unless($salesPaused)
            <form method="post" action="{{ route('player-plus.orders.pay', $order) }}">@csrf
              @if($order->super_user_test)
                <input type="hidden" name="terms_version" value="{{ \App\Http\Controllers\Frontend\PlayerPlusController::TERMS_VERSION }}">
                <div class="form-check mb-3"><input id="test-purchase-confirm" class="form-check-input" type="checkbox" name="confirm" value="1" required><label class="form-check-label" for="test-purchase-confirm">I accept the <a href="{{ route('player-plus.terms') }}" target="_blank" rel="noopener">Player Plus purchase details</a> for this player: R20.00 once off, 12 months after verified payment, with no automatic renewal.</label></div>
              @endif
              <button class="btn btn-primary" style="min-height:44px">Pay R{{ \App\Services\Performance\PlayerPlusService::amount($order->price_cents) }} with PayFast <i class="ti ti-arrow-right" aria-hidden="true"></i></button></form>
          @else<p class="alert alert-info">Purchases are paused. This order cannot begin payment.</p>@endunless
        @else
          @unless($returnFlow ?? false)
            <p class="alert alert-info">
              @if($returnedFromCancel ?? false) <strong>Cancelled or couldn’t finish at PayFast?</strong> @endif
              Awaiting verified PayFast confirmation.
              @if($retrySalesOpen ?? false)
                If you cancelled or could not finish, check back after <time datetime="{{ $order->expires_at->toAtomString() }}">{{ $order->expires_at->timezone('Africa/Johannesburg')->format('H:i:s') }} SAST</time>
                to start a fresh checkout. This gives PayFast time to confirm any payment already made.
              @else
                New purchases for this plan are currently paused.
              @endif
            </p>
            <a href="{{ $statusUrl ?? route('player-plus.orders.show', $order) }}" class="btn btn-outline-primary"
               data-plus-retry-refresh-ms="{{ max(1, $order->expires_at->getTimestamp() - now()->getTimestamp() + 1) * 1000 }}">Check payment status</a>
            <script src="{{ asset('assets/js/player-plus-checkout.js') }}?v={{ filemtime(public_path('assets/js/player-plus-checkout.js')) }}" defer></script>
          @endunless
        @endif
      @else<p>This checkout is closed or expired. A delayed payment will be held for reconciliation with the original payer.</p>@endif
      @if($canRestart ?? false)
        <a href="{{ route('player-plus.player', $order->player) }}" class="btn btn-primary">Start a new checkout</a>
      @endif
      @if($canClose ?? false)
        <form class="mt-3" method="post" action="{{ route('player-plus.orders.cancel', $order) }}">@csrf<button class="btn btn-outline-secondary">Close checkout</button></form>
      @endif
      @if($stateTone === 'review')
        <a class="btn btn-outline-primary mt-2" href="mailto:support@capetennis.co.za?subject=Player%20Plus%20order%20P{{ $order->id }}">Contact payment support</a>
      @elseif($stateTone === 'verified' || ($stateTone === 'closed' && !($canRestart ?? false)) || ($salesPaused && !($canClose ?? false)))
        <a class="btn btn-outline-primary mt-2" href="{{ route('player-plus.orders.index', ['player' => $workspace['player']->id ?? null]) }}">View My Plus orders</a>
      @endif
      @if($checkoutOpen)<div class="pp-payment-trust"><i class="ti ti-lock" aria-hidden="true"></i><span>Payment is handled by PayFast. Cape Tennis activates access only after verified payment.</span></div>@endif
      @if($subscription)
        <section id="automatic-renewal" class="pp-renewal-panel" aria-label="Automatic renewal" data-plus-subscription>
          <h2 class="h5">{{ $order->isMonthly() ? 'Monthly' : 'Annual' }} automatic renewal</h2>
          @if($subscription->cancelled_at)
            <p>Automatic renewal stopped. PayFast confirmed cancellation on {{ $subscription->cancelled_at->timezone('Africa/Johannesburg')->format('j M Y H:i') }} SAST. Verified paid access remains until its paid expiry.</p>
            @if($order->player)
              <p>To buy again or choose a different plan, wait until this player's current paid access expires, then review the available plans and current price. A new purchase needs fresh consent.</p>
              <a class="btn btn-outline-primary" href="{{ route('player-plus.player', $order->player) }}">View player membership and available plans</a>
            @endif
          @else
            @if($subscription->cancellation_requested_at)<p class="alert alert-warning">Cancellation needs PayFast confirmation. Automatic charges may continue until it is confirmed. Retry below or contact support.</p>
            @else<p>R{{ \App\Services\Performance\PlayerPlusService::amount($order->price_cents) }} per {{ $order->isMonthly() ? 'month' : 'year' }}. Next scheduled renewal: {{ $subscription->next_billing_at->timezone('Africa/Johannesburg')->format('j M Y') }}. Access extends only after verified payment.</p>@endif
            <form method="post" action="{{ route('player-plus.orders.stop-renewal', $order) }}" onsubmit="return confirm('Stop future automatic renewals? Your verified paid access remains until its paid expiry.');">
              @csrf<button class="btn btn-outline-danger" style="min-height:44px">{{ $subscription->cancellation_requested_at ? 'Retry stopping automatic renewal' : 'Stop automatic renewal' }}</button>
            </form>
          @endif
          <p class="small text-muted mt-3 mb-0">Stopping renewal does not refund the current term. Billing cannot be paused and resumed; to return later, stop renewal and make a new purchase after paid access expires.</p>
          @if($subscription->cancellation_requested_at && !$subscription->cancelled_at)
            <a class="d-block mt-2" href="mailto:support@capetennis.co.za?subject=Player%20Plus%20cancellation%20P{{ $order->id }}">Contact support about cancellation · P{{ $order->id }}</a>
          @endif
        </section>
      @endif
    </div>
  </section>
  <div class="pp-checkout-grid">
    <section class="pp-checkout-summary pp-payment-card" aria-labelledby="pp-order-details">
      <div class="pp-payment-heading"><h2 id="pp-order-details">Order details</h2></div>
      <div class="pp-checkout-price"><strong>R{{ \App\Services\Performance\PlayerPlusService::amount($order->price_cents) }}</strong><span>{{ $order->isRecurring() ? ($order->isMonthly() ? '/ month' : '/ year') : 'for 12 months' }}</span></div>
      <p class="pp-plan-disclosure">@if($order->isRecurring())@if($subscription?->cancelled_at)Automatic renewal stopped. Saved {{ $order->isMonthly() ? 'monthly' : 'annual' }} subscription price.@else {{ $order->isMonthly() ? 'Monthly' : 'Annual' }} automatic renewal at your agreed price until cancelled.@endif @else Once-off annual purchase. No automatic renewal. @endif For one named player.</p>
      <p class="small text-muted">Eligible results are needed for a rating; purchasing Plus does not guarantee one.</p>
      @if($order->isWalletPurchase())<p class="alert alert-info" data-plus-wallet-paid>Paid from your wallet. This once-off purchase has no automatic renewal.</p>@endif
    </section>
    <div class="pp-checkout-benefit-column">
      <x-player-plus-benefits :show-pricing="false" class="pp-checkout-benefits" />
    </div>
  </div>
  <footer class="pp-checkout-footer">
    @if($order->player)<a href="{{ route('player-plus.player', $order->player) }}">Player membership and benefits</a>@endif
    <a href="{{ route('player-plus.orders.index', ['player' => $workspace['player']->id ?? null]) }}">My Plus orders</a>
    <a href="mailto:support@capetennis.co.za?subject=Player%20Plus%20order%20P{{ $order->id }}">Contact payment support · P{{ $order->id }}</a>
  </footer>
</div>
@endsection
