@extends('layouts/contentNavbarLayout')
@section('title', 'R20 test checkout authorized')
@section('content')
<main class="container py-4" style="max-width:680px">
  <h1 class="h3">R20.00 test checkout authorized</h1>
  <p>{{ $player->full_name }} · Profile #{{ $player->id }}</p>
  <p>Payer: {{ $payer->email }}</p>
  <p>The payer must sign in to that account, review the unchecked purchase confirmation, and continue to PayFast. No payment or membership activation has occurred.</p>
  <p><a href="{{ route('player-plus.orders.show', $order) }}">Payer’s R20.00 payment link · Order P{{ $order->id }}</a></p>
  <p class="text-break">{{ route('player-plus.orders.show', $order) }}</p>
  <p>12 months after verified payment. No automatic renewal. This link does not transfer order ownership.</p>
</main>
@endsection
