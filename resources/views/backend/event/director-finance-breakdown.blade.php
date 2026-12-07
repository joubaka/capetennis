@extends('layouts.backend')
@section('title', $director->user?->name.' — Financial breakdown')
@section('content')
<div class="container-xl" id="director-finance-breakdown">
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3"><div><h4>{{ $director->user?->name ?? 'Unknown director' }}</h4><p class="text-muted mb-0">{{ $event->name }} · Read-only financial breakdown</p></div><a class="btn btn-outline-secondary" href="{{ route('admin.events.finances', $event) }}#finance-convenor-payouts">Back to director balances</a></div>
@if($row['payment_resolution_required'])<div class="alert alert-warning" role="alert">Payment recipient identities require review. Totals retain the canonical assigned records and are provisional. Unassigned records are not attributed by name.</div>@endif
<section class="card mb-4"><div class="card-body"><h5>Tournament balance and earned profit</h5>
<div class="table-responsive"><table class="table table-sm"><tbody>
<tr><td>Net tournament registration income after fees and completed refunds</td><td class="text-end text-nowrap">R {{ number_format($netRegistrationIncome, 2) }}</td></tr>
<tr><td>All tournament operational expenses</td><td class="text-end text-nowrap">− R {{ number_format($totalExpenses, 2) }}</td></tr>
<tr><td>Tournament profit / loss</td><td class="text-end text-nowrap">R {{ number_format($netProfit, 2) }}</td></tr>
<tr><td>Effective director share · {{ $row['profit_share_source'] }}</td><td class="text-end">{{ number_format($row['profit_share_pct'], 2) }}%</td></tr>
<tr class="fw-bold"><td>Profit share earned before payments</td><td class="text-end text-nowrap">R {{ number_format($row['profit_share_amount'], 2) }}</td></tr>
<tr><td>Expenses paid by this director</td><td class="text-end text-nowrap">R {{ number_format($row['total_paid'], 2) }}</td></tr>
<tr><td>Already reimbursed (expense records and reimbursement payments)</td><td class="text-end text-nowrap">− R {{ number_format($row['reimbursed'], 2) }}</td></tr>
<tr><td>Signed general tournament payments and corrections</td><td class="text-end text-nowrap">− R {{ number_format($row['director_paid'], 2) }}</td></tr>
<tr class="fw-bold"><td>{{ $row['final_payout'] < 0 ? 'Tournament advance / overpayment' : 'Tournament still owed' }}</td><td class="text-end text-nowrap">R {{ number_format(abs($row['final_payout']), 2) }}</td></tr>
</tbody></table></div>
<p class="small mb-0">Expenses − reimbursements + earned profit share − signed general payments = tournament balance. General payments are not arbitrarily split between expenses and profit. Clothing and supplier costs below are separate.</p>
</div></section>

<section class="card mb-4" id="director-expense-history"><div class="card-body"><h5>Tournament expense sources ({{ $expenseHistory->total() }})</h5>
<p class="small text-muted">All source records determine the totals above; this page shows at most ten expenses.</p>
<ul class="list-unstyled">@forelse($expenseHistory as $expense)<li class="border-top py-3" id="breakdown-expense-{{ $expense->id }}"><div class="d-flex justify-content-between gap-2"><div class="text-break"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'expenses']) }}#director-expense-{{ $expense->id }}">Expense #{{ $expense->id }}</a> · {{ $expense->expense_type }}<small class="d-block">{{ $expense->description }}</small><small class="d-block text-muted">{{ $expense->date?->format('d M Y') ?? 'Date unknown' }}@if($expense->quantity !== null && $expense->unit_price !== null) · {{ $expense->quantity }} × R {{ number_format((float) $expense->unit_price, 2) }}@endif</small>@if($expense->reimbursed_at)<small class="d-block">Reimbursed via expense record {{ $expense->reimbursed_at->format('d M Y') }}; included once in reimbursements.</small>@endif</div><strong class="text-nowrap">R {{ number_format($expense->calculatedAmount(), 2) }}</strong></div></li>@empty<li>No expenses attributed to this director.</li>@endforelse</ul>
{{ $expenseHistory->fragment('director-expense-history')->links('pagination::bootstrap-5') }}</div></section>

<section class="card mb-4" id="director-payment-history"><div class="card-body"><h5>Tournament payment and correction sources ({{ $paymentHistory->total() }})</h5>
<p class="small text-muted">Amounts are signed tournament ledger amounts. Reimbursement-purpose records are included in reimbursements; other payments and negative corrections are included in signed general payments. Historical combined cash transfers are context only.</p>
<ul class="list-unstyled">@forelse($paymentHistory as $payment)<li class="border-top py-3" id="breakdown-payment-{{ $payment->id }}">@include('backend.event.partials.director-payment-source')</li>@empty<li>No attributed tournament payment records.</li>@endforelse</ul>
{{ $paymentHistory->fragment('director-payment-history')->links('pagination::bootstrap-5') }}</div></section>

<section class="card mb-4" id="director-clothing-balances"><div class="card-body"><h5>Clothing breakdown</h5>
<p>Only unambiguous regional accounts already linked by the canonical financial recipient rules appear here. These balances do not adjust the tournament balance above.</p>
@forelse($regionalReports as $region)
@php
  $supplier = $supplierCosts['regions']->get($region['scope']->id);
@endphp
<div class="border-top pt-3 mt-3"><h6><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']) }}#finance-clothing-region-{{ $region['scope']->region_id }}">{{ $region['scope']->region?->region_name }}</a></h6>
<dl class="row small"><dt class="col-7">Net clothing receipts after completed refunds</dt><dd class="col-5 text-end">R {{ number_format($region['net_cents'] / 100, 2) }}</dd>
<dt class="col-7">Recorded clothing payouts</dt><dd class="col-5 text-end">R {{ number_format($region['payout_cents'] / 100, 2) }}</dd>
<dt class="col-7">Recoveries / amounts withheld</dt><dd class="col-5 text-end">R {{ number_format($region['recovery_cents'] / 100, 2) }}</dd>
<dt class="col-7">Recorded agreed offsets</dt><dd class="col-5 text-end">R {{ number_format($region['offset_cents'] / 100, 2) }}</dd>
<dt class="col-7">Pending refund liability</dt><dd class="col-5 text-end">R {{ number_format($region['pending_cents'] / 100, 2) }}</dd>
<dt class="col-7">{{ $region['balance_cents'] < 0 ? 'Clothing to recover separately' : 'Available clothing after pending refunds' }}</dt><dd class="col-5 text-end fw-bold">R {{ number_format(($region['balance_cents'] < 0 ? abs($region['balance_cents']) : $region['available_cents']) / 100, 2) }}</dd></dl>
@if($supplier)
<p class="small">Supplier costs: R {{ number_format($supplier['cost_cents'] / 100, 2) }} · Supplier payment evidence: R {{ number_format($supplier['paid_cents'] / 100, 2) }} · Unpaid invoices: R {{ number_format($supplier['outstanding_cents'] / 100, 2) }}.</p>
<p class="small text-muted">Supplier costs are paid by the convenor from remitted clothing funds. This is reporting only, not another Cape Tennis debit or cash transfer.</p>
@if($supplier['reversed_invoice_paid_cents'] > 0)<p class="small text-warning fw-semibold">Payments on reversed supplier invoices remain unreconciled: R {{ number_format($supplier['reversed_invoice_paid_cents'] / 100, 2) }}. No refund or freed cash is implied.</p>@endif
<a href="{{ route('admin.events.clothing-suppliers.history', [$event, $region['scope']]) }}">View paginated supplier invoice and payment evidence</a>
@elseif(! $supplierCosts['available'])<p class="small text-muted">Supplier reporting requires its reviewed migration.</p>@else<p class="small text-muted">No supplier invoice costs recorded for this region.</p>@endif
</div>
@empty<p>No unambiguous clothing region is linked to this director. Unmatched regional balances remain on the separate Clothing page.</p>@endforelse
</div></section>

<section class="card mb-4" id="director-clothing-history"><div class="card-body"><h5>Clothing payment / recovery / offset sources ({{ $clothingHistory->total() }})</h5>
<ul class="list-unstyled">@forelse($clothingHistory as $record)@php($entry = $record['entry'])<li class="border-top py-2"><div class="d-flex justify-content-between gap-2"><div class="text-break"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']) }}#finance-clothing-region-{{ $record['region']->region_id }}">{{ $record['region']->region?->region_name }} · record #{{ $entry->id }}</a><small class="d-block">{{ $entry->occurred_at->format('d M Y') }} · {{ $entry->kind }} · {{ $entry->reference }}{{ $entry->event_payout_id ? ' · Linked recorded transfer; no extra cash payment' : '' }}</small></div><span class="text-nowrap">R {{ number_format((float) $entry->amount, 2) }}</span></div></li>@empty<li>No regional clothing settlement records.</li>@endforelse</ul>{{ $clothingHistory->fragment('director-clothing-history')->links('pagination::bootstrap-5') }}</div></section>
<section class="card mb-4" id="director-clothing-refunds"><div class="card-body"><h5>Clothing refund sources ({{ $clothingRefundHistory->total() }})</h5>
<ul class="list-unstyled">@forelse($clothingRefundHistory as $record)@php($refund = $record['refund'])<li class="border-top py-2"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']) }}#finance-clothing-region-{{ $record['region']->region_id }}">{{ $record['region']->region?->region_name }} · refund #{{ $refund->id }} · order #{{ $refund->clothing_order_id }}</a><small class="d-block">{{ ucfirst($refund->refund_status) }} · R {{ number_format((float) $refund->refund_net, 2) }}{{ $refund->refund_status === 'pending' ? ' liability; not a completed refund' : '' }}</small></li>@empty<li>No clothing refund evidence.</li>@endforelse</ul>{{ $clothingRefundHistory->fragment('director-clothing-refunds')->links('pagination::bootstrap-5') }}</div></section>
</div>
@endsection
