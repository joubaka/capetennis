@php
  $supplierCosts = $supplierCosts ?? app(\App\Domain\Finance\Services\ClothingSupplierCosts::class)->report($event);
@endphp
<section class="card mt-4" id="clothing-supplier-costs"><div class="card-header"><h5>Regional clothing supplier expenses</h5></div><div class="card-body">
@if($errors->any())<div class="alert alert-danger" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
<p>Supplier invoices and payments made by the convenor from clothing funds already received. These costs affect clothing margin only. They do not debit Cape Tennis cash, reserve funds, reduce clothing payout availability or change tournament profit.</p>
@if(!$supplierCosts['available'])
<p class="text-muted">Supplier reporting will be available after its reviewed database migration.</p>
@else
@foreach($clothingReconciliation as $clothing)
@php
  $cost = $supplierCosts['regions']->get($clothing['scope']->id, ['invoices' => collect(), 'history_count' => 0, 'cost_cents' => 0, 'paid_cents' => 0, 'outstanding_cents' => 0, 'reversed_invoice_paid_cents' => 0]);
  $remitted = $clothing['payout_cents'] - $clothing['recovery_cents'];
@endphp
<div class="border-top pt-3 mt-3"><h6>{{ $clothing['scope']->region?->region_name ?? 'Region not recorded' }}</h6>
<p>Recorded supplier costs: R {{ number_format($cost['cost_cents'] / 100, 2) }} · Supplier payments recorded: R {{ number_format($cost['paid_cents'] / 100, 2) }} · Unpaid supplier invoices: R {{ number_format($cost['outstanding_cents'] / 100, 2) }}</p>
<p>Clothing margin after recorded costs: R {{ number_format(($clothing['net_cents'] - $cost['cost_cents']) / 100, 2) }} <small>(net receipts after completed refunds less supplier costs; not Cape Tennis cash available)</small></p>
@if($cost['paid_cents'] > max(0, $remitted))<p class="text-warning">Funding / remittance reconciliation required: supplier payments exceed recorded net remittances by R {{ number_format(($cost['paid_cents'] - max(0, $remitted)) / 100, 2) }}. This is not bank verification or evidence of personal funding.</p>@endif
@if($cost['reversed_invoice_paid_cents'] > 0)<p class="text-warning fw-semibold">R {{ number_format($cost['reversed_invoice_paid_cents'] / 100, 2) }} was paid on reversed invoices and remains unreconciled. Margin is provisional; no supplier refund or freed funds are implied.</p>@endif
@include('backend.event.partials.clothing-supplier-history', ['invoices' => $cost['invoices']])
@if($cost['history_count'] > 50)<p>Showing latest 50 of {{ $cost['history_count'] }} records. <a href="{{ route('admin.events.clothing-suppliers.history', [$event, $clothing['scope']]) }}">View paginated supplier history</a>. Totals include all records.</p>@endif
</div>
@endforeach
@php($recordableSupplierRegions = $clothingReconciliation->where('recording_available', true))
@if(auth()->user()?->hasRole('super-user') && $recordableSupplierRegions->isNotEmpty())
<details class="mt-3" data-super-admin-only @if($errors->any()) open @endif><summary>Record supplier invoice</summary>
<form data-super-admin-only method="POST" action="{{ route('admin.events.clothing-suppliers.store', $event) }}" class="row g-3 mt-1">@csrf
<input type="hidden" name="request_token" value="{{ old('request_token', (string) \Illuminate\Support\Str::uuid()) }}">
<div class="col-md-6"><label class="form-label" for="supplier-event_region_id">Region</label><select id="supplier-event_region_id" name="event_region_id" class="form-select" required>@foreach($recordableSupplierRegions as $clothing)<option value="{{ $clothing['scope']->id }}" @selected((string) old('event_region_id') === (string) $clothing['scope']->id)>{{ $clothing['scope']->region?->region_name }}</option>@endforeach</select></div>
<div class="col-md-6"><label class="form-label" for="supplier-supplier">Supplier</label><input id="supplier-supplier" name="supplier" value="{{ old('supplier') }}" maxlength="150" required class="form-control"></div>
<div class="col-md-6"><label class="form-label" for="supplier-reference">Invoice reference</label><input id="supplier-reference" name="reference" value="{{ old('reference') }}" maxlength="150" required class="form-control"></div>
<div class="col-md-6"><label class="form-label" for="supplier-amount">Total invoice cost (R)</label><input id="supplier-amount" name="amount" value="{{ old('amount') }}" type="number" min="0.01" step="0.01" max="99999999.99" required class="form-control"></div>
<div class="col-md-6"><label class="form-label" for="supplier-invoice_on">Invoice date</label><input id="supplier-invoice_on" name="invoice_on" value="{{ old('invoice_on') }}" type="date" max="{{ now()->toDateString() }}" required class="form-control"></div>
<div class="col-md-6"><label class="form-label" for="supplier-description">Description (optional)</label><input id="supplier-description" name="description" value="{{ old('description') }}" maxlength="255" class="form-control"></div>
<div class="col-12"><label><input type="checkbox" name="already_paid" value="1" @checked(old('already_paid')) class="ct-super-admin-control"> I confirm the convenor already paid this full invoice from remitted clothing funds.</label></div>
<div class="col-md-6"><label class="form-label" for="supplier-paid_on">Actual supplier payment date (if already paid)</label><input id="supplier-paid_on" name="paid_on" value="{{ old('paid_on') }}" type="date" max="{{ now()->toDateString() }}" class="form-control"></div>
<div class="col-md-6"><label class="form-label" for="supplier-payment_reference">Supplier payment reference (if already paid)</label><input id="supplier-payment_reference" name="payment_reference" value="{{ old('payment_reference') }}" maxlength="150" class="form-control"></div>
<div class="col-12"><button class="btn btn-primary ct-super-admin-control">Record supplier invoice (no transfer)</button></div>
</form></details>
@endif
@endif
</div></section>
