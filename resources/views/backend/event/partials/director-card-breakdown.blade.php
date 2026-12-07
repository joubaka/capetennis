@php
  $cardExpenses = collect($expenses ?? [])->reject(fn ($expense) => in_array($expense->expense_type, ['payfast', 'cape_tennis_fee'], true))
      ->where('paid_by_convenor_id', $row['convenor']->id)->sortByDesc('id');
  $cardPayments = \App\Domain\Finance\Services\EventDirectorReconciliation::paymentsForDirector(
      $recon->pluck('convenor'), collect($reimbursementPayments ?? []), $row['convenor'])->sortByDesc('id');
@endphp
<details class="mt-3 border-top pt-2" data-director-card-breakdown>
<summary class="fw-semibold">Breakdown: tournament payments, expenses and profit</summary>
<div class="small pt-2">
@if($row['payment_resolution_required'] ?? false)<p class="text-warning fw-semibold">Recorded payment identities require review. This balance is provisional; no recipient is inferred from names.</p>@endif
<p>R {{ number_format($row['total_paid'], 2) }} expenses − R {{ number_format($row['reimbursed'], 2) }} reimbursements + R {{ number_format($row['profit_share_amount'], 2) }} earned profit share − R {{ number_format($row['director_paid'] ?? 0, 2) }} signed tournament payments = R {{ number_format($row['final_payout'], 2) }} tournament balance.</p>
<p>Earned profit is calculated before payments. General payments have no recorded expense / profit split.</p>
<h6 class="small fw-bold">Tournament expenses ({{ $cardExpenses->count() }})</h6>
<ul class="list-unstyled">@forelse($cardExpenses->take(5) as $expense)<li class="border-top py-2"><div class="d-flex justify-content-between gap-2"><span class="text-break"><a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'expenses']) }}#director-expense-{{ $expense->id }}">Expense #{{ $expense->id }}</a> · {{ $expense->description ?: ($expenseTypes[$expense->expense_type] ?? $expense->expense_type) }}@if($expense->reimbursed_at)<small class="d-block">Already reimbursed via expense record</small>@endif</span><span class="text-nowrap">R {{ number_format($expense->calculatedAmount(), 2) }}</span></div></li>@empty<li>No tournament expenses assigned to this director.</li>@endforelse</ul>
<h6 class="small fw-bold">Recorded tournament payments / corrections ({{ $cardPayments->count() }})</h6>
<ul class="list-unstyled">@forelse($cardPayments->take(5) as $payment)<li class="border-top py-2">@include('backend.event.partials.director-payment-source', ['director' => $row['convenor']])</li>@empty<li>No attributed tournament payment records.</li>@endforelse</ul>
<p class="text-muted">Showing up to five records in each list. The separate Clothing breakdown below does not adjust this tournament balance.</p>
<a class="btn btn-sm btn-outline-primary" href="{{ route('admin.events.director-breakdown', [$event, $row['convenor']]) }}" aria-label="View full financial breakdown for {{ $row['convenor']->user?->name ?? 'director' }}">View full breakdown and source records</a>
</div></details>
