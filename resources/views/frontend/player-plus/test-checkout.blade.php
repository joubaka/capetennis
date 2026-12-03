@extends('layouts/contentNavbarLayout')
@section('title', 'Review R20 Player Plus test checkout')
@section('content')
<main class="container py-4" style="max-width:680px">
  <h1 class="h3">Review Player Plus test checkout</h1>
  <p class="alert alert-info">Super User payment test · R{{ \App\Services\Performance\PlayerPlusService::amount($priceCents) }} once off. Standard prices and public sales availability remain unchanged.</p>
  <dl class="row"><dt class="col-sm-4">Player</dt><dd class="col-sm-8">{{ $player->full_name }} · Profile #{{ $player->id }}@if($player->dateOfBirth) · Born {{ substr($player->dateOfBirth, 0, 4) }}@endif</dd>
  <dt class="col-sm-4">Payer</dt><dd class="col-sm-8">{{ $payer->email }}</dd>
  <dt class="col-sm-4">Purchase</dt><dd class="col-sm-8">R20.00 · 12 months of Player Plus after verified PayFast payment. No automatic renewal. No wallet payment.</dd></dl>
  <p>Payment sponsorship does not create a family link or grant the payer access to this player’s private information. Existing membership, admin access and pending-payment protections still apply.</p>
  @foreach($errors->all() as $error)<p class="alert alert-danger">{{ $error }}</p>@endforeach
  <form method="post" action="{{ route('superadmin.player-plus.test-checkout.store', $player) }}">
    @csrf
    <input type="hidden" name="request_token" value="{{ old('request_token', $token) }}">
    <input type="hidden" name="terms_version" value="{{ $termsVersion }}">
    <div class="form-check mb-3"><input class="form-check-input" id="test-confirm" type="checkbox" name="confirm" value="1" required><label class="form-check-label" for="test-confirm">I confirm this player and payer and accept the <a href="{{ route('player-plus.terms') }}" target="_blank" rel="noopener">Player Plus purchase details</a> for a once-off R20.00 test purchase covering 12 months, without automatic renewal.</label></div>
    <button class="btn btn-primary" type="submit">Create R20.00 checkout</button>
  </form>
  <p class="text-muted mt-3">Reviewing this page creates no order. Creating a checkout does not activate Plus; payment must be verified first.</p>
</main>
@endsection
