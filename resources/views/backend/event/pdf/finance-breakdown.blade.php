<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Income and expense breakdown</title>
<style>
@page { margin: 30px; } body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #26374a; }
h1 { font-size: 19px; margin-bottom: 5px; } h2 { font-size: 13px; margin-top: 22px; border-bottom: 1px solid #b7d6d0; padding-bottom: 6px; } h2, h3 { page-break-after: avoid; }
table { width: 100%; border-collapse: collapse; margin: 8px 0; } th { background: #edf4f3; text-align: left; } th, td { padding: 7px; border-bottom: 1px solid #e2e7eb; } tr { page-break-inside: avoid; } thead { display: table-header-group; } .amount { text-align: right; white-space: nowrap; } .muted { color: #68798a; } .total { font-weight: bold; } .payee { page-break-inside: avoid; }
.entry-summary-table { table-layout: fixed; }
.entry-summary-table th, .entry-summary-table td { white-space: normal; overflow-wrap: break-word; }
.entry-summary-table th:first-child, .entry-summary-table td:first-child { width: 29%; }
</style></head><body>
<h1>{{ $event->name }}</h1><strong>Income and expense breakdown</strong>
<p class="muted">Generated {{ now()->timezone('Africa/Johannesburg')->format('d M Y H:i') }} SAST · Private financial report</p>
@include('backend.event.partials.entry-withdrawal-summary', ['entrySummaryPdf' => true, 'entrySummaryTotalsOnly' => true])
<h2>Registration income and expenses</h2>
<table><tbody>
<tr><td>Registration gross income</td><td class="amount">R {{ number_format($totalGross, 2) }}</td></tr>
<tr><td>PayFast fees</td><td class="amount">R {{ number_format($totalPayfastFees, 2) }}</td></tr>
<tr><td>Cape Tennis fees</td><td class="amount">R {{ number_format($totalCapeTennisFees, 2) }}</td></tr>
<tr><td>Completed registration refund adjustments</td><td class="amount">R {{ number_format($registrationRefundImpact, 2) }}</td></tr>
<tr><td>Registration net income (after fees and refunds)</td><td class="amount">R {{ number_format($netRegistrationIncome, 2) }}</td></tr>
<tr><td>Tournament operational expenses</td><td class="amount">R {{ number_format($totalExpenses, 2) }}</td></tr>
<tr class="total"><td>Registration {{ $netProfit < 0 ? 'loss' : 'profit' }}</td><td class="amount">R {{ number_format($netProfit, 2) }}</td></tr>
<tr><td>Entries in payment records</td><td class="amount">{{ $totalEntries }}</td></tr>
</tbody></table>
<p class="muted">System fees are already deducted from registration income. Clothing and other event income are kept separate from registration profit.</p>
@include('backend.event.partials.entry-withdrawal-summary', ['entrySummaryPdf' => true, 'entrySummaryDetailsOnly' => true])
<h2>Tournament expense detail</h2>
<table><thead><tr><th>Expense</th><th>Paid by</th><th class="amount">Amount</th></tr></thead><tbody>
@forelse($expenses->reject(fn($expense) => in_array($expense->expense_type, ['payfast', 'cape_tennis_fee'])) as $expense)
<tr><td>{{ $expenseTypes[$expense->expense_type] ?? $expense->expense_type }}@if($expense->description)<br><span class="muted">{{ $expense->description }}</span>@endif</td><td>{{ $expense->paidByConvenor?->user?->name ?? $expense->convenor_name ?? '—' }}</td><td class="amount">R {{ number_format($expense->calculatedAmount(), 2) }}</td></tr>
@empty<tr><td colspan="3">No operational expenses recorded.</td></tr>@endforelse
</tbody></table>
@if($incomeItems->isNotEmpty())
<h2>Other event income (separate)</h2><table><thead><tr><th>Income</th><th class="amount">Amount</th></tr></thead><tbody>
@foreach($incomeItems as $item)<tr><td>{{ $item->label }}</td><td class="amount">R {{ number_format($item->calculatedTotal(), 2) }}</td></tr>@endforeach
<tr class="total"><td>Total other income</td><td class="amount">R {{ number_format($totalIncomeItems, 2) }}</td></tr></tbody></table>
@endif
@if($recon->isEmpty() && $netProfit > 0)<h2>Unallocated tournament profit</h2><p>Allocated profit: R 0.00 · Unallocated profit: R {{ number_format($netProfit, 2) }}. No director shares are configured.</p>@endif
@if($recon->isNotEmpty())<h2>Tournament director balances</h2>
<p class="muted">Tournament balances and regional clothing balances are independent. No clothing amount is automatically deducted from or added to a tournament payment.</p>
@if(isset($profitAllocationSummary))<p>Allocated profit: R {{ number_format($profitAllocationSummary['allocated_cents'] / 100, 2) }} · Unallocated profit: R {{ number_format(max(0, $profitAllocationSummary['unallocated_cents']) / 100, 2) }}. {{ $profitAllocationSummary['over_limit'] ? 'WARNING: saved shares exceed 100%; review required.' : '' }}</p>@endif
@foreach($recon as $row)
<div class="payee"><h3>{{ $row['convenor']->user?->name ?? 'Unknown' }}</h3><table><tbody>
<tr><td>Expenses paid out</td><td class="amount">R {{ number_format($row['total_paid'], 2) }}</td></tr>
<tr><td>Already reimbursed</td><td class="amount">R {{ number_format($row['reimbursed'], 2) }}</td></tr>
<tr><td>Expenses before general payments</td><td class="amount">R {{ number_format($row['owed_back'] - $row['reimbursed'], 2) }}</td></tr>
<tr><td>Profit share ({{ number_format($row['profit_share_pct'], 2) }}% · {{ $row['profit_share_source'] ?? 'Configured' }})</td><td class="amount">R {{ number_format($row['profit_share_amount'], 2) }}</td></tr>
<tr><td>Tournament payments already made</td><td class="amount">R {{ number_format($row['director_paid'] ?? 0, 2) }}</td></tr>
<tr class="total"><td>{{ $row['final_payout'] < 0 ? 'Tournament advance / overpayment' : 'Tournament still owed' }}</td><td class="amount">R {{ number_format(abs($row['final_payout']), 2) }}</td></tr>
</tbody></table></div>
@endforeach @endif
@if($reimbursementPayments->isNotEmpty())
@php
  $pdfAllocationTotals = app(\App\Domain\Finance\Services\DirectorPaymentClothingAllocationService::class)->historyTotals($event, $reimbursementPayments);
@endphp
<h2>Recorded tournament payments and accounting adjustments</h2>
<p class="muted">Original payments retain their recorded amounts. Verified clothing allocations have a separate tournament correction below; they do not represent another cash payment.</p>
<table><thead><tr><th>Director / reference</th><th>Record</th><th class="amount">Recorded amount / correction</th></tr></thead><tbody>
@foreach($reimbursementPayments as $payment)
<tr><td>{{ $payment->recipient_name ?? $payment->convenor?->user?->name ?? 'Unknown' }}<br>{{ $payment->reference }}</td><td>{{ $payment->purpose === 'clothing_allocation_adjustment' ? 'Clothing allocation correction (no new cash)' : ($payment->purpose === 'payout_reversal' ? 'Accounting correction (no transfer)' : ($payment->settlement_details ? 'Combined settlement — tournament portion' : (isset($pdfAllocationTotals[$payment->id]) ? 'Original payment — verified tournament / clothing split' : 'Tournament payment'))) }}@if($payment->settlement_details)<br><span class="muted">Recorded combined transfer: R {{ number_format($payment->settlement_details['cash_cents'] / 100, 2) }}; clothing portion: R {{ number_format(($payment->settlement_details['cash_cents'] - $payment->settlement_details['registration_cents']) / 100, 2) }}. Linked clothing records appear below.</span>@endif @if(isset($pdfAllocationTotals[$payment->id]))<br><span class="muted">Allocated to clothing: R {{ number_format($pdfAllocationTotals[$payment->id] / 100, 2) }}; remaining tournament portion: R {{ number_format((float) $payment->amount - $pdfAllocationTotals[$payment->id] / 100, 2) }}.</span>@endif</td><td class="amount">R {{ number_format((float) $payment->amount, 2) }}</td></tr>
@endforeach
</tbody></table>
@endif
@if($clothingReconciliation->isNotEmpty())
<h2>Regional clothing balances (separate)</h2>
<p class="muted">Clothing receipts, refunds, payments and recorded adjustments remain in each region's clothing ledger. Pending refunds remain reserved. Historical combined transfers are shown in their recorded tournament and clothing portions, without adding another payment.</p>
@foreach($clothingReconciliation as $region)
<div class="payee"><h3>{{ $region['scope']->region?->region_name ?? 'Region not recorded' }}</h3><table><tbody>
<tr><td>Net clothing receipts after completed refunds</td><td class="amount">R {{ number_format($region['net_cents'] / 100, 2) }}</td></tr>
<tr><td>Clothing payments already recorded</td><td class="amount">R {{ number_format($region['payout_cents'] / 100, 2) }}</td></tr>
<tr><td>Clothing recoveries / amounts withheld</td><td class="amount">R {{ number_format($region['recovery_cents'] / 100, 2) }}</td></tr>
<tr><td>Recorded agreed offsets</td><td class="amount">R {{ number_format($region['offset_cents'] / 100, 2) }}</td></tr>
<tr><td>Pending clothing refunds</td><td class="amount">R {{ number_format($region['pending_cents'] / 100, 2) }}</td></tr>
<tr class="total"><td>{{ $region['balance_cents'] < 0 ? 'Clothing to recover separately' : 'Clothing available to pay after pending refunds' }}</td><td class="amount">R {{ number_format(($region['balance_cents'] < 0 ? abs($region['balance_cents']) : $region['available_cents']) / 100, 2) }}</td></tr>
</tbody></table>
@if(($supplierCosts['available'] ?? false) && isset($supplierCosts['regions'][$region['scope']->id]))
@php($supplier = $supplierCosts['regions'][$region['scope']->id])
<h3>Regional supplier costs — remitted funds only</h3>
<p>Recorded supplier costs: R {{ number_format($supplier['cost_cents'] / 100, 2) }} · Supplier payments recorded: R {{ number_format($supplier['paid_cents'] / 100, 2) }} · Unpaid invoices: R {{ number_format($supplier['outstanding_cents'] / 100, 2) }}.</p>
<p>Clothing margin after recorded supplier costs: R {{ number_format(($region['net_cents'] - $supplier['cost_cents']) / 100, 2) }}. This is not Cape Tennis cash available and does not change tournament profit or clothing payout availability.</p>
@if($supplier['reversed_invoice_paid_cents'] > 0)<p>Unreconciled payments on reversed invoices: R {{ number_format($supplier['reversed_invoice_paid_cents'] / 100, 2) }}. Margin is provisional; no refund or freed funds implied.</p>@endif
@if($supplier['paid_cents'] > max(0, $region['payout_cents'] - $region['recovery_cents']))<p>Funding / remittance reconciliation required. Recorded supplier payments exceed recorded net remittances. Bank funding is not verified by this report.</p>@endif
<p>Latest {{ $supplier['invoices']->count() }} of {{ $supplier['history_count'] }} immutable supplier records; all records are included in totals. Complete paginated history is available on the private Clothing page.</p>
<table><thead><tr><th>Supplier / invoice</th><th>Evidence</th><th class="amount">Cost / correction</th></tr></thead><tbody>
@foreach($supplier['invoices'] as $invoice)<tr><td>{{ $invoice->supplier }} · {{ $invoice->reference }}</td><td>{{ $invoice->reversal_of_id ? 'Accounting reversal; no money returned' : ($invoice->reversal ? 'Reversed invoice; retain payment evidence' : ($invoice->payment ? 'Paid by regional convenor' : 'Unpaid')) }}@if($invoice->payment)<br>{{ $invoice->payment->paid_on->format('d M Y') }} · {{ $invoice->payment->reference }}@endif {{ $invoice->reversal_reason }}</td><td class="amount">R {{ number_format($invoice->amount_cents / 100, 2) }}</td></tr>@endforeach
</tbody></table>
@endif
@if($region['entries']->isNotEmpty())<table><thead><tr><th>Clothing record</th><th>Reference</th><th class="amount">Amount</th></tr></thead><tbody>
@foreach($region['entries']->sortBy('occurred_at') as $entry)<tr><td>{{ $entry->occurred_at->format('d M Y') }} · {{ $entry->kind }}{{ $entry->event_payout_id ? ' (linked recorded transfer)' : '' }}</td><td>{{ $entry->reference }}</td><td class="amount">R {{ number_format((float) $entry->amount, 2) }}</td></tr>@endforeach
</tbody></table>@endif</div>
@endforeach
@endif
@if($venueEntrySummary->isNotEmpty())<h2>Venue entry summary</h2><table><thead><tr><th>Venue</th><th class="amount">Entries</th></tr></thead><tbody>@foreach($venueEntrySummary as $venue)<tr><td>{{ $venue->name }}</td><td class="amount">{{ $venue->entry_count }}</td></tr>@endforeach</tbody></table>@endif
</body></html>
