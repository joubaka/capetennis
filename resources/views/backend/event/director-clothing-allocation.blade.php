@extends('layouts.backend')
@section('title', 'Allocate existing director payment')
@section('content')
<div class="container-xl">
  @include('backend.event.partials.header', ['eventWorkspaceActive' => 'finances'])
  <section class="card" aria-labelledby="clothing-allocation-title">
    <div class="card-body">
      <h2 class="h4" id="clothing-allocation-title">Allocate to outstanding clothing</h2>
      <p>Recorded payment #{{ $payout->id }} to {{ $review['director']->user->name }}: <strong>R {{ number_format((float) $payout->amount, 2) }}</strong>.</p>
      <p>Unallocated original payment: <strong>R {{ number_format($review['remaining_cents'] / 100, 2) }}</strong>. The original payment stays unchanged. This moves accounting evidence from registration to clothing; it makes no new payment.</p>
      @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
      @if(isset($review['review_token']))
        <div class="border rounded bg-white text-body p-3 mb-3" data-clothing-allocation-preview>
          <strong>Review allocation: R {{ number_format($review['allocation_cents'] / 100, 2) }} to {{ $review['selected_region']['name'] }}</strong>
          <ul class="mb-0 mt-2">
            <li>Current clothing payable after pending refunds: R {{ number_format($review['selected_region']['available_cents'] / 100, 2) }}.</li>
            <li>Registration payment evidence decreases by this amount; clothing payout evidence increases by the same amount.</li>
            <li>Registration reconciliation balance: R {{ number_format($review['registration_balance_cents'] / 100, 2) }} → R {{ number_format(($review['registration_balance_cents'] + $review['allocation_cents']) / 100, 2) }}.</li>
            <li>Clothing payable after pending refunds: R {{ number_format($review['selected_region']['available_cents'] / 100, 2) }} → R {{ number_format(($review['selected_region']['available_cents'] - $review['allocation_cents']) / 100, 2) }}.</li>
            <li>Combined reconciliation balance stays R {{ number_format($review['combined_balance_cents'] / 100, 2) }}. A negative balance remains an amount to recover.</li>
            <li>Combined cash paid and event profit stay unchanged.</li>
            <li>Actual payment date: {{ $review['actual_paid_on'] }} (date only; time unknown). {{ $payout->paid_at ? 'Retained from the original payment.' : 'Verified separately for this allocation; the original unknown date stays unchanged.' }}</li>
          </ul>
        </div>
        <form method="POST" action="{{ route('admin.events.director-clothing-allocations.store', [$event, $payout]) }}">
          @csrf
          <input type="hidden" name="review_token" value="{{ $review['review_token'] }}">
          <label class="form-check-label d-block mb-3"><input class="form-check-input me-2" type="checkbox" name="confirmed" value="1" required> I verified that this clothing amount was included in this original payment to this recipient on the stated payment date. Record the allocation without making another payment.</label>
          <button class="btn btn-primary" type="submit">Confirm accounting allocation</button>
          <a class="btn btn-outline-secondary" href="{{ route('admin.events.director-clothing-allocations.show', [$event, $payout]) }}">Review different details</a>
        </form>
      @elseif($review['remaining_cents'] > 0 && $review['regions'])
        <form method="POST" action="{{ route('admin.events.director-clothing-allocations.preview', [$event, $payout]) }}">
          @csrf
          <div class="row g-3">
            <div class="col-md-6"><label class="form-label" for="allocation-region">Clothing region for this recipient</label><select class="form-select" id="allocation-region" name="event_region_id" required>@foreach($review['regions'] as $region)<option value="{{ $region['event_region_id'] }}" @selected((string) old('event_region_id') === (string) $region['event_region_id'])>{{ $region['name'] }} — R {{ number_format($region['available_cents'] / 100, 2) }} outstanding</option>@endforeach</select></div>
            <div class="col-md-6"><label class="form-label" for="allocation-amount">Amount included in the original payment</label><input class="form-control" id="allocation-amount" name="amount" type="number" min="0.01" step="0.01" max="{{ number_format($review['remaining_cents'] / 100, 2, '.', '') }}" value="{{ old('amount') }}" required></div>
            @if(!$payout->paid_at)
              <div class="col-md-6"><label class="form-label" for="allocation-date">Verified actual payment date</label><input class="form-control" type="date" id="allocation-date" name="actual_paid_on" max="{{ now()->toDateString() }}" value="{{ old('actual_paid_on') }}" required><small class="text-muted">The original date is unknown. Use actual payment evidence, not the recording date.</small></div>
            @else
              <div class="col-12"><p class="text-muted mb-0">Original payment date: {{ $payout->paid_at->format('d M Y') }} (date only; time unknown).</p></div>
            @endif
            <div class="col-12"><p class="text-muted">Historical clothing funds and pending refunds are checked at confirmation. Later receipts cannot fund an earlier payment.</p><button class="btn btn-primary" type="submit">Preview allocation</button></div>
          </div>
        </form>
      @else
        <div class="alert alert-warning">No unallocated payment or eligible outstanding clothing for this exact recipient is available. Review the payment, regional recipient assignments and actual clothing receipt dates.</div>
      @endif
      <a class="d-block mt-3" href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'reconciliation']).'#director-payment-records' }}">Back to recorded director payments</a>
    </div>
  </section>
</div>
@endsection
