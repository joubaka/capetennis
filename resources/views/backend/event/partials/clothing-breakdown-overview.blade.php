@php
  $matchedRegions = collect($convenorPayoutProjection['cards'] ?? [])->flatMap(fn ($card) => $card['regions']);
  $clothingSummaryRows = isset($clothingReconciliation) ? $clothingReconciliation->map(fn ($region) => [
      'region_id' => $region['scope']->region_id, 'region_name' => $region['scope']->region?->region_name ?? 'Region not recorded',
      'event_region_id' => $region['scope']->id, 'net_cents' => $region['net_cents'],
      'projection' => $matchedRegions->firstWhere('region_id', $region['scope']->region_id),
  ] + $region) : $matchedRegions->map(fn ($region) => ['event_region_id' => null, 'net_cents' => null, 'projection' => $region] + $region);
  $supplierSummary = $supplierCosts ?? (isset($clothingReconciliation) ? app(\App\Domain\Finance\Services\ClothingSupplierCosts::class)->report($event) : ['available' => false, 'regions' => collect()]);
@endphp
@if($clothingSummaryRows->isNotEmpty() || ($convenorPayoutProjection['unmatched_regions'] ?? collect())->isNotEmpty())
<section class="card mb-4 no-print" id="finance-regional-clothing-summary" aria-labelledby="regional-clothing-summary-title">
<div class="card-header"><h5 class="mb-0" id="regional-clothing-summary-title">Clothing breakdown</h5></div>
<div class="card-body"><p class="small text-muted">Independent regional clothing receipts, refunds, payments and supplier costs. These balances are not netted into tournament director payments.</p>
@foreach($clothingSummaryRows as $clothing)
@php
  $projection = $clothing['projection'];
  $supplier = $supplierSummary['regions']->get($clothing['event_region_id']);
  $available = $clothing['balance_cents'] < 0 ? $clothing['balance_cents'] : $clothing['available_cents'];
@endphp
<div class="border-top pt-3 mt-3" data-clothing-breakdown-region>
<div class="d-flex justify-content-between gap-2"><h6>Clothing — {{ $clothing['region_name'] }}</h6><strong class="text-nowrap">R {{ number_format(abs($available) / 100, 2) }}</strong></div>
<p class="small {{ $available < 0 ? 'text-danger' : 'text-muted' }}">{{ $available < 0 ? 'Clothing to recover separately' : 'Clothing still payable, after pending refund reserve' }}</p>
<dl class="row small mb-2">
@if($clothing['net_cents'] !== null)<dt class="col-7">Net clothing receipts after completed refunds</dt><dd class="col-5 text-end">R {{ number_format($clothing['net_cents'] / 100, 2) }}</dd>@endif
<dt class="col-7">Already paid out</dt><dd class="col-5 text-end">R {{ number_format($clothing['payout_cents'] / 100, 2) }}</dd>
<dt class="col-7">Already recovered / withheld</dt><dd class="col-5 text-end">R {{ number_format($clothing['recovery_cents'] / 100, 2) }}</dd>
<dt class="col-7">Recorded agreed offsets</dt><dd class="col-5 text-end">R {{ number_format($clothing['offset_cents'] / 100, 2) }}</dd>
<dt class="col-7">Pending refund liability</dt><dd class="col-5 text-end">R {{ number_format($clothing['pending_cents'] / 100, 2) }}</dd>
</dl>
@if($clothing['shortfall_cents'] > 0)<p class="small">Original payout difference: R {{ number_format($clothing['shortfall_cents'] / 100, 2) }}</p>@endif
@if($supplier)
<p class="small">Supplier costs: R {{ number_format($supplier['cost_cents'] / 100, 2) }} · Supplier payments recorded: R {{ number_format($supplier['paid_cents'] / 100, 2) }} · Unpaid invoices: R {{ number_format($supplier['outstanding_cents'] / 100, 2) }}.</p>
<p class="small">Clothing margin after recorded costs: R {{ number_format(($clothing['net_cents'] - $supplier['cost_cents']) / 100, 2) }}. Supplier costs are reporting only, paid from remitted regional funds; this is not another Cape Tennis cash debit or cash available.</p>
@if($supplier['reversed_invoice_paid_cents'] > 0)<p class="small text-warning fw-semibold">Payments on reversed supplier invoices remain unreconciled: R {{ number_format($supplier['reversed_invoice_paid_cents'] / 100, 2) }}. Margin is provisional; no refund or freed funds implied.</p>@endif
@endif
<a class="small" href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']) }}#finance-clothing-region-{{ $clothing['region_id'] }}">View clothing breakdown<span class="visually-hidden"> for {{ $clothing['region_name'] }}</span> and source records</a>
@if($projection && $projection['refunds']->isNotEmpty())
<details class="mt-2"><summary class="small">Completed refund details ({{ $projection['refunds']->count() }})</summary>
<p class="small text-muted">Completed refunds: R {{ number_format($projection['completed_refund_cents'] / 100, 2) }} · {{ $projection['refunded_line_count'] }} refunded {{ $projection['refunded_line_count'] === 1 ? 'line' : 'lines' }}@if($projection['recorded_quantity'] > 0) · {{ $projection['recorded_quantity'] }} {{ $projection['recorded_quantity'] === 1 ? 'unit' : 'units' }}@endif.</p>
@if($projection['partial_amount_lines'] > 0)<p class="small">Includes {{ $projection['partial_amount_lines'] }} partial amount {{ $projection['partial_amount_lines'] === 1 ? 'line' : 'lines' }} with no recorded unit quantity.</p>@endif
@foreach($projection['refunds']->take(5) as $refund)
<div class="border rounded p-2 my-2 small text-break"><strong>{{ $refund['player_name'] }}</strong><small class="d-block">{{ $refund['refunded_at']?->format('d M Y') }}{{ $refund['after_payout'] ? ' · After recorded payout' : '' }}{{ $refund['after_deadline'] ? ' · After recorded deadline' : '' }}</small>
@foreach($refund['items']->take(5) as $item)<small class="d-block">{{ $item['quantity'] > 0 ? $item['quantity'].' × ' : 'Partial amount: ' }}{{ $item['name'] }}{{ $item['size'] ? ' · '.$item['size'] : '' }} — R {{ number_format($item['amount_cents'] / 100, 2) }}</small>@endforeach</div>
@endforeach
<p class="small text-muted">Showing up to five refunds and five lines each. The linked Clothing page retains the source history.</p>
</details>
@elseif(isset($clothing['refunds']) && $clothing['refunds']->isNotEmpty())
<details class="mt-2"><summary class="small">Clothing refund sources ({{ $clothing['refunds']->count() }})</summary><ul class="small list-unstyled">@foreach($clothing['refunds']->sortByDesc('id')->take(5) as $refund)<li class="border-top py-2"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']) }}#finance-clothing-region-{{ $clothing['region_id'] }}">Refund #{{ $refund->id }} · order #{{ $refund->clothing_order_id }}</a> · {{ ucfirst($refund->refund_status) }} · R {{ number_format((float) $refund->refund_net, 2) }}</li>@endforeach</ul><p class="small text-muted">Showing up to five sources. Pending refunds are liabilities, not completed refunds.</p></details>
@endif
</div>
@endforeach
@if(($convenorPayoutProjection['unmatched_regions'] ?? collect())->isNotEmpty())<div class="alert alert-warning mt-3"><strong>Regional clothing kept separate from these director totals</strong><ul class="mb-0">@foreach($convenorPayoutProjection['unmatched_regions'] as $unmatched)<li>{{ $unmatched['region_name'] }}@if($clothingSummaryRows->isEmpty()): R {{ number_format(abs($unmatched['projected_cents']) / 100, 2) }} {{ $unmatched['balance_cents'] < 0 ? 'to recover separately' : 'available to pay after pending refunds' }}.@if($unmatched['pending_cents'] > 0) Pending refund liability: R {{ number_format($unmatched['pending_cents'] / 100, 2) }}.@endif @endif · {{ $unmatched['reason'] }}</li>@endforeach</ul></div>@endif
</div></section>
@endif
