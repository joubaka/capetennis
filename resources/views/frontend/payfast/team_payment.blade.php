@extends('layouts/layoutMaster')

@section('title', 'Checkout')

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">
  <div class="row justify-content-center">
    <div class="col-xl-8 col-lg-10 mb-3">
      <div class="card shadow-sm">
        <div class="card-header">
          Payment for
        </div>
        <div class="card-body">
          <h5 class="card-title">{{ $payfast->item_name }}</h5>
          <h6 class="card-subtitle text-muted">{{ $payfast->custom_str4 }}</h6>

          <div class="border rounded bg-label-primary p-3 mt-3" aria-label="Registration details">
            <div class="row g-3">
              <div class="col-md-6">
                <div class="text-muted small mb-1">Player</div>
                <div class="fw-semibold">{{ $player->name }} {{ $player->surname }}</div>
                <div class="text-muted small">Profile #{{ $player->id }}</div>
              </div>
              <div class="col-md-6">
                <div class="text-muted small mb-1">Team</div>
                <div class="fw-semibold">{{ $team->name }}</div>
              </div>
            </div>
          </div>

          <ul class="list-group list-group-flush my-3">
            @unless($order->payfast_handed_off_at)
            <li class="list-group-item d-flex justify-content-between">
              <span>Entry Fee</span>
              <span>R{{ number_format($event->entryFee, 2) }}</span>
            </li>
            @if(!empty($regionFee) && $regionFee > 0)
              <li class="list-group-item d-flex justify-content-between">
                <span>Provincial Region Fee</span>
                <span>R{{ number_format($regionFee, 2) }}</span>
              </li>
            @endif
            @endunless
            <li class="list-group-item d-flex justify-content-between fw-bold">
              <span>Total</span>
              <span>R{{ number_format($total, 2) }}</span>
            </li>
          </ul>

          @php
            $region = $team->regions;
          @endphp
          @if(!$autoSubmitPayfast && $event->published && $team->published && $region?->clothingOrdersAvailable())
          <section class="border rounded p-3 mt-3" aria-label="Optional team clothing">
            <h6>Clothing (optional)</h6>
            <p class="small mb-1">Order clothing for this player using the team catalogue. Clothing has its own checkout and payment; your registration total stays the same.</p>
            @include('frontend.event.partials.player-clothing-controls', ['playerName' => trim($player->name.' '.$player->surname)])
          </section>
          @endif
          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <div class="border rounded p-3 h-100">
                <p class="text-muted mb-1">Wallet Balance Available:</p>
                <h5 class="mb-0">R{{ number_format($walletBalance, 2) }}</h5>
              </div>
            </div>
            <div class="col-md-6">
              <div class="border rounded p-3 h-100">
                <p class="text-muted mb-1">PayFast Amount Due:</p>
                <h5 class="mb-0 {{ $payfastDue > 0 ? 'text-danger' : 'text-success' }}" id="payfastDueDisplay">R{{ number_format($payfastDue, 2) }}</h5>
              </div>
            </div>
          </div>

          @if($walletReserved > 0)
            <div class="alert alert-success mb-3" role="alert">
              <i class="ti ti-circle-check me-2"></i>
              <strong>Wallet Applied:</strong> R{{ number_format($walletReserved, 2) }}
              <div class="small mt-1 ms-4">
                <strong>Wallet Balance After Payment:</strong>
                R{{ number_format(max(0, $walletBalance - $walletReserved), 2) }}
              </div>
            </div>
          @endif

          @unless($autoSubmitPayfast)
            <section class="border rounded p-3 mb-3" aria-label="Registration terms and refund policy">
              @include('frontend.partials.registration-terms', ['refundTermsEvent' => $event, 'refundTermsFunding' => 'team'])
            </section>
            @error('terms_accepted')<div class="alert alert-danger" role="alert">{{ $message }}</div>@enderror
          @endunless

          @if($payfastDue > 0 && round($walletBalance - $walletReserved, 2) > 0)
            <form id="teamHybridForm" action="{{ route('team.hybrid.pay') }}" method="post" class="mb-3">
              @csrf
              <input type="hidden" name="custom_int5" value="{{ $order->id }}">
              <input type="hidden" name="wallet_applied" value="{{ number_format(min($walletBalance, $total), 2, '.', '') }}">
              <input type="hidden" name="remaining_amount" value="{{ number_format(max(0, $total - min($walletBalance, $total)), 2, '.', '') }}">
              <input type="hidden" name="type" value="team">
              <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="terms_accepted" value="1" id="teamWalletTerms" required>
                <label class="form-check-label" for="teamWalletTerms">I have read and accept the terms and conditions, including the withdrawal and refund policy.</label>
              </div>
              <button type="submit" class="btn btn-primary w-100" id="applyWalletBtn">
                <i class="ti ti-wallet me-1"></i>
                {{ $walletBalance >= $total ? 'Use Wallet for Full Payment' : 'Apply Updated Wallet Balance' }}
              </button>
            </form>
          @endif

          @php
            $returnUrl = route('event.success', ['id' => $event->id]);
            $cancelUrl = $cancelUrl ?? route('team.payment.payfast', ['team' => $team->id, 'player' => $player->id, 'event' => $event->id]);
            $notifyUrl = \App\Support\PayfastCallbackUrl::for('notify_team');
          @endphp

          @if($payfastDue > 0)
            <div class="alert alert-warning" role="alert">
              Complete your payment within {{ \App\Domain\Payments\Services\CheckoutExpiryPolicy::MINUTES }} minutes of being sent to PayFast. If payment confirmation arrives after checkout expires, including a provider delay, it will need an administrator's review before registration is confirmed. If money has left your account, do not pay again; contact Cape Tennis with your payment reference.
            </div>
            <div class="border rounded p-4">
              @if(config('services.payfast.onsite_enabled') && $autoSubmitPayfast)
                {!! $payfast->getForm() !!}
                <p role="status">Opening secure payment…</p>
                <button type="submit" form="payfastForm" class="btn btn-danger btn-lg w-100">Continue to PayFast</button>
                <script>document.getElementById('payfastForm').requestSubmit();</script>
              @elseif(config('services.payfast.onsite_enabled'))
                <form method="post" action="{{ route('team.payment.payfast.handoff', ['team' => $team->id, 'player' => $player->id, 'event' => $event->id]) }}">
                  @csrf
                  <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="terms_accepted" value="1" id="teamPayfastTerms" required>
                    <label class="form-check-label" for="teamPayfastTerms">I have read and accept the terms and conditions, including the withdrawal and refund policy.</label>
                  </div>
                  <button class="btn btn-danger btn-lg w-100">Pay now with Payfast</button>
                </form>
              @else
              <form id="teamPayfastForm" action="{{ $autoSubmitPayfast ? $payfast->url : route('team.payment.payfast.handoff', ['team' => $team->id, 'player' => $player->id, 'event' => $event->id]) }}" method="post">
                @unless($autoSubmitPayfast)
                  @csrf
                @endunless
                <input type="hidden" name="merchant_id" value="{{ $payfast->id }}">
                <input type="hidden" name="merchant_key" value="{{ $payfast->key }}">
                <input type="hidden" name="return_url" value="{{ $returnUrl }}">
                <input type="hidden" name="cancel_url" value="{{ $cancelUrl }}">
                <input type="hidden" name="notify_url" value="{{ $notifyUrl }}">
                <input type="hidden" name="amount" value="{{ number_format($payfastDue, 2, '.', '') }}">
                <input type="hidden" name="item_name" value="{{ $payfast->item_name }}">

                @if($payfast->custom_int1)
                  <input type="hidden" name="custom_int1" value="{{ $payfast->custom_int1 }}">
                @endif
                @if($payfast->custom_str1)
                  <input type="hidden" name="custom_str1" value="{{ $payfast->custom_str1 }}">
                @endif
                @if($payfast->custom_int2)
                  <input type="hidden" name="custom_int2" value="{{ $payfast->custom_int2 }}">
                @endif
                @if($payfast->custom_str2)
                  <input type="hidden" name="custom_str2" value="{{ $payfast->custom_str2 }}">
                @endif
                @if($payfast->custom_int3)
                  <input type="hidden" name="custom_int3" value="{{ $payfast->custom_int3 }}">
                @endif
                @if($payfast->custom_str3)
                  <input type="hidden" name="custom_str3" value="{{ $payfast->custom_str3 }}">
                @endif
                @if($payfast->custom_int4)
                  <input type="hidden" name="custom_int4" value="{{ $payfast->custom_int4 }}">
                @endif
                @if($payfast->custom_str4)
                  <input type="hidden" name="custom_str4" value="{{ $payfast->custom_str4 }}">
                @endif
                @if($payfast->custom_int5)
                  <input type="hidden" name="custom_int5" value="{{ $payfast->custom_int5 }}">
                @endif
                <input type="hidden" name="custom_str5" value="TeamOrder">

                @php
                  $formFields = array_filter([
                    'merchant_id'  => $payfast->id,
                    'merchant_key' => $payfast->key,
                    'return_url'   => $returnUrl,
                    'cancel_url'   => $cancelUrl,
                    'notify_url'   => $notifyUrl,
                    'amount'       => number_format($payfastDue, 2, '.', ''),
                    'item_name'    => $payfast->item_name,
                    'custom_int1'  => $payfast->custom_int1 ? (string)$payfast->custom_int1 : null,
                    'custom_str1'  => $payfast->custom_str1 ?: null,
                    'custom_int2'  => $payfast->custom_int2 ? (string)$payfast->custom_int2 : null,
                    'custom_str2'  => $payfast->custom_str2 ?: null,
                    'custom_int3'  => $payfast->custom_int3 ? (string)$payfast->custom_int3 : null,
                    'custom_str3'  => $payfast->custom_str3 ?: null,
                    'custom_int4'  => $payfast->custom_int4 ? (string)$payfast->custom_int4 : null,
                    'custom_str4'  => $payfast->custom_str4 ?: null,
                    'custom_int5'  => $payfast->custom_int5 ? (string)$payfast->custom_int5 : null,
                    'custom_str5'  => 'TeamOrder',
                  ], fn($v) => $v !== null && $v !== '');
                @endphp
                <input type="hidden" name="signature" value="{{ $payfast->generateFormSignature($formFields) }}">

                @unless($autoSubmitPayfast)
                  <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="terms_accepted" value="1" id="teamPayfastTerms" required>
                    <label class="form-check-label" for="teamPayfastTerms">I have read and accept the terms and conditions, including the withdrawal and refund policy.</label>
                  </div>
                  <button class="btn btn-danger btn-lg w-100">Pay now with Payfast</button>
                @endunless
              </form>
              @if($autoSubmitPayfast)
                <div class="text-center text-muted" role="status">Redirecting securely to PayFast…</div>
                <script>document.getElementById('teamPayfastForm').submit();</script>
              @endif
              @endif
            </div>
          @else
            <div class="alert alert-success mb-3">
              <i class="ti ti-circle-check me-2"></i>
              No additional payment required. Your wallet covers the full amount.
            </div>
            <form action="{{ route('team.hybrid.complete', ['order' => $order->id]) }}" method="post">
              @csrf
              <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="terms_accepted" value="1" id="teamCompleteTerms" required>
                <label class="form-check-label" for="teamCompleteTerms">I have read and accept the terms and conditions, including the withdrawal and refund policy.</label>
              </div>
              <button type="submit" class="btn btn-success btn-lg w-100">Confirm Wallet Payment</button>
            </form>
          @endif
        </div>
      </div>
    </div>
  </div>
</div>
@include('frontend.event.partials._clothing_order_modal')
@endsection

@section('page-script')
@include('frontend.event.partials.player-clothing-script')
@endsection
