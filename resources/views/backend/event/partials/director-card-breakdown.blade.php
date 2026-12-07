@php
  $cardExpenses = collect($expenses ?? [])->reject(fn ($expense) => in_array($expense->expense_type, ['payfast', 'cape_tennis_fee'], true))
      ->where('paid_by_convenor_id', $row['convenor']->id)->sortByDesc('id');
  $cardPayments = \App\Domain\Finance\Services\EventDirectorReconciliation::paymentsForDirector(
      $recon->pluck('convenor'), collect($reimbursementPayments ?? []), $row['convenor'])->sortByDesc('id');
  $paymentTableRows = \App\Support\DirectorPaymentTableRows::build($cardPayments, $allocationSources ?? collect());
@endphp
<details class="mt-3 border-top pt-2" data-director-card-breakdown>
<summary class="fw-semibold">Payment and expense details</summary>
<div class="small pt-2">
@if($row['payment_resolution_required'] ?? false)<div class="alert alert-warning py-2">Recipient identity needs review; balance provisional.</div>@endif
<h6 class="small fw-bold">Tournament expenses ({{ $cardExpenses->count() }})</h6>
<div class="table-responsive"><table class="table table-sm" data-director-expense-preview><thead><tr><th>Source / expense</th><th class="text-end">Amount</th></tr></thead><tbody>
@forelse($cardExpenses->take(5) as $expense)<tr><td class="text-break"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'expenses']) }}#director-expense-{{ $expense->id }}">#{{ $expense->id }}</a> {{ $expense->description ?: ($expenseTypes[$expense->expense_type] ?? $expense->expense_type) }}@if($expense->reimbursed_at)<small class="d-block">Reimbursed via expense record</small>@endif</td><td class="text-end text-nowrap">R {{ number_format($expense->calculatedAmount(), 2) }}</td></tr>@empty<tr><td colspan="2">No attributed expenses.</td></tr>@endforelse
</tbody></table></div>
<h6 class="small fw-bold">Payments / corrections ({{ $cardPayments->count() }})</h6>
<div class="table-responsive"><table class="table table-sm" data-director-payment-preview><caption class="small pt-0">Latest five groups. Paid cash − clothing allocation = tournament amount.</caption><thead><tr><th>Payment / allocation</th><th class="text-end">Tournament amount</th></tr></thead><tbody>
@forelse($paymentTableRows->take(5) as $paymentRow)
@php
  $payment = $paymentRow['payment'];
  $allocation = ($allocationSources ?? collect())->get($payment->id);
  $kind = match($payment->purpose) {
      'expense_reimbursement' => 'Expense reimbursement',
      'clothing_allocation_adjustment' => 'Clothing allocation (no new cash)',
      'payout_reversal' => 'Correction (no transfer)',
      default => 'Original recorded payment',
  };
@endphp
@if($paymentRow['allocations']->isNotEmpty())
<tr data-canonical-payment-group><td class="text-break"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'reconciliation']) }}#director-payment-{{ $payment->id }}">Payment #{{ $payment->id }}</a><small class="d-block">Paid: R {{ number_format((float) $payment->amount, 2) }}</small><small class="d-block">Clothing: R {{ number_format($paymentRow['allocated_cents'] / 100, 2) }}</small>@foreach($paymentRow['allocations']->take(5) as $link)<small class="d-block"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'reconciliation']) }}#director-payment-{{ $link->registration_adjustment_id }}">Allocation #{{ $link->id }} · correction #{{ $link->registration_adjustment_id }}</a></small>@endforeach @if($paymentRow['allocations']->count() > 5)<small class="d-block">+ {{ $paymentRow['allocations']->count() - 5 }} more in full source records</small>@endif</td><td class="text-end text-nowrap">R {{ number_format($paymentRow['net_cents'] / 100, 2) }}</td></tr>
@else
<tr><td class="text-break"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'reconciliation']) }}#director-payment-{{ $payment->id }}">#{{ $payment->id }}</a> · {{ $kind }}
@if($allocation)<small class="d-block">Allocation #{{ $allocation->id }} from <a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'reconciliation']) }}#director-payment-{{ $allocation->source_payout_id }}">payment #{{ $allocation->source_payout_id }}</a></small>@endif
<small class="d-block text-muted">{{ $payment->paid_at?->format('d M Y') ?? 'Date unknown' }} · {{ $payment->reference ?: 'No reference' }}</small>
@if(isset($payment->settlement_details['cash_cents']))<small class="d-block">Combined cash: R {{ number_format($payment->settlement_details['cash_cents'] / 100, 2) }} · tournament leg shown</small>@endif
@if($payment->recipient_user_id && (int) $payment->recipient_user_id !== (int) $row['convenor']->user_id)<small class="d-block text-warning">Recipient conflict: user #{{ $payment->recipient_user_id }}</small>@endif
</td><td class="text-end text-nowrap">R {{ number_format((float) $payment->amount, 2) }}</td></tr>
@endif
@empty<tr><td colspan="2">No attributed payments.</td></tr>@endforelse
</tbody><tfoot><tr><th>Reimbursement payments (all records)</th><td class="text-end text-nowrap">R {{ number_format($cardPayments->where('purpose', 'expense_reimbursement')->sum('amount'), 2) }}</td></tr><tr class="fw-bold"><th>General payments / corrections net (all records)</th><td class="text-end text-nowrap">R {{ number_format($row['director_paid'] ?? 0, 2) }}</td></tr></tfoot></table></div>
<a class="btn btn-sm btn-outline-primary" href="{{ route('admin.events.director-breakdown', [$event, $row['convenor']]) }}" aria-label="View full financial breakdown for {{ $row['convenor']->user?->name ?? 'director' }}">Full source records</a>
</div></details>
