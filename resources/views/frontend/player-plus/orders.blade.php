@extends('layouts/contentNavbarLayout')
@section('title', 'My Player Plus orders')
@section('content')
<div class="container-xxl container-p-y pp-journey ct-player-workspace" style="max-width:900px">
  @include('frontend.player-plus.styles')
  <x-player-workspace-header :workspace="$workspace ?? null" title="My Player Plus orders" eyebrow="Player Plus · Your memberships" subtitle="Your purchases and payment attempts appear here. Sponsoring a player does not grant access to their private ratings.">
    <x-slot:navigation><nav class="d-flex flex-wrap gap-2" aria-label="Player Plus navigation"><a class="btn btn-outline-primary" href="{{ route('my.tennis', ['player' => $workspace['player']->id ?? null]) }}">My Tennis</a><a class="btn btn-outline-primary" href="{{ route('player-plus.index', ['player' => $workspace['player']->id ?? null]) }}">Player memberships</a></nav></x-slot:navigation>
  </x-player-workspace-header>
  <p class="small text-muted">To stop future payments, open a subscription order and select <strong>Stop automatic renewal</strong>. Check for PayFast confirmation; paid access keeps its original expiry. Once-off wallet purchases do not renew.</p>
  <p class="small text-muted">Unpaid checkouts expire after their payment window. Expired attempts stay in your history; they do not activate membership. Orders on this page are grouped below; use the page links for older orders.</p>
  @php
    $orderGroups = $orders->getCollection()->groupBy(fn ($order) => in_array($order->id, $verifiedOrderIds) ? 'Completed payments' : ($order->status === 'pending' && $order->expires_at->isFuture() ? 'Pending payments' : 'Checkout and payment history'))->sortKeysUsing(fn ($a, $b) => array_search($a, ['Completed payments', 'Pending payments', 'Checkout and payment history']) <=> array_search($b, ['Completed payments', 'Pending payments', 'Checkout and payment history']));
  @endphp
  @forelse($orderGroups as $heading => $groupOrders)
  <h2 class="h5 mt-4">{{ $heading }}</h2>
  <div class="list-group pp-order-list">
    @foreach($groupOrders as $order)
      @php
        $verified = in_array($order->id, $verifiedOrderIds);
        $subscription = \App\Services\Performance\PlayerPlusService::monthlyReady() ? ($order->subscription_order_id ? $order->subscriptionOrder?->subscription : $order->subscription) : null;
        $subscriptionMatches = $subscription && (int) $subscription->order?->player_id === (int) $order->player_id && (int) $subscription->order?->user_id === (int) $order->user_id;
        $label = $verified ? 'Payment completed' : ($order->status === 'completed' || ($order->status === 'pending' && !$order->expires_at->isFuture()) ? 'Payment status needs review' : str_replace('_', ' ', ucfirst($order->status)));
      @endphp
      <a class="list-group-item list-group-item-action pp-order-row" href="{{ route('player-plus.orders.show', $order) }}{{ $subscriptionMatches && !$subscription->cancelled_at ? '#automatic-renewal' : '' }}">
        <span class="pp-order-icon"><i class="ti ti-file-invoice" aria-hidden="true"></i></span>
        <div class="pp-order-copy">
        <strong>P{{ $order->id }} · {{ $order->player?->full_name ?? 'Player profile unavailable' }}</strong>
        <span class="d-block">R{{ \App\Services\Performance\PlayerPlusService::amount($order->price_cents) }} · {{ $order->isMonthly() ? 'Monthly' : 'Annual' }} · {{ $label }}</span>
        @if($verified && $order->term_ends_at)<span class="d-block">Purchased membership term {{ $order->term_ends_at->isFuture() ? 'ends' : 'ended' }} {{ $order->term_ends_at->timezone('Africa/Johannesburg')->format('j M Y') }}</span>@endif
        @if($subscriptionMatches)
          @if($subscription->cancelled_at)<span class="d-block">Automatic renewal stopped · paid access keeps its original expiry.</span>
          @elseif($subscription->cancellation_requested_at)<span class="d-block">Cancellation awaiting PayFast confirmation · charges may continue. Open to retry stopping automatic renewal.</span>
          @else<span class="d-block">Automatically renews{{ $subscription->next_billing_at ? ' · next billing '.$subscription->next_billing_at->timezone('Africa/Johannesburg')->format('j M Y') : '' }}. Open to stop automatic renewal.</span>@endif
        @elseif($verified && !$order->isRecurring())<span class="d-block">Once-off membership · no automatic renewal.</span>@endif
        @if($order->status === 'expired')<span class="d-block">Checkout expired · open for details.</span>@endif
        <span class="d-block text-primary">{{ $subscriptionMatches && !$subscription->cancelled_at ? 'View membership / cancel renewal' : 'View order details' }}</span>
        @if($order->reconciliation_reason)<span class="d-block">Payment review recorded. Open this order for support details.</span>@endif
        </div>
        <i class="ti ti-chevron-right" aria-hidden="true"></i>
      </a>
    @endforeach
  </div>
  @empty<p class="alert alert-info">You have no Player Plus orders yet.</p>@endforelse
  <div class="mt-3">{{ $orders->links() }}</div>
</div>
@endsection
