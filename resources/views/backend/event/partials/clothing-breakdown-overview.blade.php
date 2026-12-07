@php
  $matchedRegions = collect($convenorPayoutProjection['cards'] ?? [])->flatMap(fn ($card) => $card['regions']);
  $supplierSummary = $supplierCosts ?? (isset($clothingReconciliation) ? app(\App\Domain\Finance\Services\ClothingSupplierCosts::class)->report($event) : ['available' => false, 'regions' => collect()]);
  $clothingSummaryRows = isset($clothingReconciliation) ? $clothingReconciliation->filter(fn ($region) =>
      ($region['receipt_count'] ?? 0) > 0 || $region['entries']->isNotEmpty() || $region['refunds']->isNotEmpty()
      || $region['net_cents'] !== 0 || $region['balance_cents'] !== 0 || $region['pending_cents'] !== 0
      || $region['payout_cents'] !== 0 || $region['recovery_cents'] !== 0 || $region['offset_cents'] !== 0
      || ($supplierSummary['regions']->get($region['scope']->id)['history_count'] ?? 0) > 0)
      ->map(fn ($region) => ['region_id' => $region['scope']->region_id, 'region_name' => $region['scope']->region?->region_name ?? 'Region not recorded',
      'event_region_id' => $region['scope']->id, 'net_cents' => $region['net_cents'],
      'projection' => $matchedRegions->firstWhere('region_id', $region['scope']->region_id)] + $region)
      : $matchedRegions->map(fn ($region) => ['event_region_id' => null, 'net_cents' => null, 'projection' => $region] + $region);
  $unmatchedClothingRows = collect($convenorPayoutProjection['unmatched_regions'] ?? [])->filter(fn ($region) =>
      isset($clothingReconciliation) ? $clothingSummaryRows->contains('region_id', $region['region_id'] ?? null) : ($region['has_activity'] ?? false));
@endphp
@if($clothingSummaryRows->isNotEmpty() || $unmatchedClothingRows->isNotEmpty())
<section class="card mb-4 no-print" id="finance-regional-clothing-summary" aria-labelledby="regional-clothing-summary-title">
<div class="card-header"><h5 class="mb-0" id="regional-clothing-summary-title">Clothing breakdown</h5></div>
<div class="card-body">
@foreach($clothingSummaryRows as $clothing)
@php
  $projection = $clothing['projection'];
  $supplier = $supplierSummary['regions']->get($clothing['event_region_id']);
  $available = $clothing['balance_cents'] < 0 ? $clothing['balance_cents'] : $clothing['available_cents'];
@endphp
<div class="border-top pt-3 mt-3" data-clothing-breakdown-region>
<div class="d-flex justify-content-between gap-2"><h6>Clothing — {{ $clothing['region_name'] }}</h6><strong class="text-nowrap">R {{ number_format(abs($available) / 100, 2) }}</strong></div>
<div class="table-responsive"><table class="table table-sm small" aria-label="Regional clothing figures"><tbody>
@if($clothing['net_cents'] !== null)<tr><th>Net clothing receipts after completed refunds</th><td class="text-end text-nowrap">R {{ number_format($clothing['net_cents'] / 100, 2) }}</td></tr>@endif
<tr><th>Already paid out</th><td class="text-end text-nowrap">R {{ number_format($clothing['payout_cents'] / 100, 2) }}</td></tr>
<tr><th>Already recovered / withheld</th><td class="text-end text-nowrap">R {{ number_format($clothing['recovery_cents'] / 100, 2) }}</td></tr>
<tr><th>Recorded agreed offsets</th><td class="text-end text-nowrap">R {{ number_format($clothing['offset_cents'] / 100, 2) }}</td></tr>
<tr><th>Pending refund liability</th><td class="text-end text-nowrap">R {{ number_format($clothing['pending_cents'] / 100, 2) }}</td></tr>
@if($clothing['shortfall_cents'] > 0)<tr><th>Original payout difference</th><td class="text-end text-nowrap">R {{ number_format($clothing['shortfall_cents'] / 100, 2) }}</td></tr>@endif
@if($supplier)
<tr><th>Supplier costs</th><td class="text-end text-nowrap">R {{ number_format($supplier['cost_cents'] / 100, 2) }}</td></tr>
<tr><th>Supplier payments recorded (remitted funds)</th><td class="text-end text-nowrap">R {{ number_format($supplier['paid_cents'] / 100, 2) }}</td></tr>
<tr><th>Unpaid supplier invoices</th><td class="text-end text-nowrap">R {{ number_format($supplier['outstanding_cents'] / 100, 2) }}</td></tr>
<tr><th>Clothing margin after costs (not central cash)</th><td class="text-end text-nowrap">R {{ number_format(($clothing['net_cents'] - $supplier['cost_cents']) / 100, 2) }}</td></tr>
@if($supplier['reversed_invoice_paid_cents'] > 0)<tr class="text-warning"><th>Paid on reversed invoices — unreconciled / margin provisional</th><td class="text-end text-nowrap">R {{ number_format($supplier['reversed_invoice_paid_cents'] / 100, 2) }}</td></tr>@endif
@endif
<tr class="fw-bold"><th>{{ $available < 0 ? 'Clothing to recover separately' : 'Available clothing after pending refunds' }}</th><td class="text-end text-nowrap">R {{ number_format(abs($available) / 100, 2) }}</td></tr>
</tbody></table></div>
<a class="small" href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']) }}#finance-clothing-region-{{ $clothing['region_id'] }}">View clothing breakdown<span class="visually-hidden"> for {{ $clothing['region_name'] }}</span> and source records</a>
@if($projection && $projection['refunds']->isNotEmpty())
<details class="mt-2"><summary class="small">Completed refund details ({{ $projection['refunds']->count() }})</summary>
<div class="table-responsive"><table class="table table-sm small"><caption>Latest five refunds / five lines each</caption><thead><tr><th>Player / source</th><th>Refund</th></tr></thead><tbody>
@foreach($projection['refunds']->take(5) as $refund)<tr><td class="text-break">{{ $refund['player_name'] }}<small class="d-block">{{ $refund['refunded_at']?->format('d M Y') }}{{ $refund['after_payout'] ? ' · After recorded payout' : '' }}{{ $refund['after_deadline'] ? ' · After recorded deadline' : '' }}</small>@foreach($refund['items']->take(5) as $item)<small class="d-block">{{ $item['quantity'] > 0 ? $item['quantity'].' × ' : 'Partial amount: ' }}{{ $item['name'] }}{{ $item['size'] ? ' · '.$item['size'] : '' }} — R {{ number_format($item['amount_cents'] / 100, 2) }}</small>@endforeach</td><td class="text-end text-nowrap">R {{ number_format($refund['amount_cents'] / 100, 2) }}</td></tr>@endforeach
</tbody><tfoot><tr><th>Completed refunds (all records)</th><td class="text-end text-nowrap">R {{ number_format($projection['completed_refund_cents'] / 100, 2) }}</td></tr><tr><th>Refunded lines / recorded units</th><td class="text-end">{{ $projection['refunded_line_count'] }} / {{ $projection['recorded_quantity'] }}</td></tr>@if($projection['partial_amount_lines'] > 0)<tr><th>Partial amount lines (no recorded unit quantity)</th><td class="text-end">{{ $projection['partial_amount_lines'] }}</td></tr>@endif</tfoot></table></div>
</details>
@elseif(isset($clothing['refunds']) && $clothing['refunds']->isNotEmpty())
<details class="mt-2"><summary class="small">Clothing refund sources ({{ $clothing['refunds']->count() }})</summary><ul class="small list-unstyled">@foreach($clothing['refunds']->sortByDesc('id')->take(5) as $refund)<li class="border-top py-2"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']) }}#finance-clothing-region-{{ $clothing['region_id'] }}">Refund #{{ $refund->id }} · order #{{ $refund->clothing_order_id }}</a> · {{ ucfirst($refund->refund_status) }} · R {{ number_format((float) $refund->refund_net, 2) }}</li>@endforeach</ul><p class="small text-muted">Showing up to five sources. Pending refunds are liabilities, not completed refunds.</p></details>
@endif
</div>
@endforeach
@if($unmatchedClothingRows->isNotEmpty())<div class="alert alert-warning mt-3"><strong>Regional clothing kept separate from these director totals</strong><ul class="mb-0">@foreach($unmatchedClothingRows as $unmatched)<li>{{ $unmatched['region_name'] }}@if($clothingSummaryRows->isEmpty()): R {{ number_format(abs($unmatched['projected_cents']) / 100, 2) }} {{ $unmatched['balance_cents'] < 0 ? 'to recover separately' : 'available to pay after pending refunds' }}.@if($unmatched['pending_cents'] > 0) Pending refund liability: R {{ number_format($unmatched['pending_cents'] / 100, 2) }}.@endif @endif · {{ $unmatched['reason'] }}</li>@endforeach</ul></div>@endif
</div></section>
@endif
