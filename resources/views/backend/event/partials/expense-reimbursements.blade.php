@php
  $reimbursementErrors = $errors ?? new \Illuminate\Support\ViewErrorBag();
  $hasClothingFinance = isset($financeTabs) ? isset($financeTabs['clothing']) : (\App\Support\EventCapabilities::clothing($event) || \App\Models\ClothingOrder::where('event_id', $event->id)->exists() || app(\App\Domain\Finance\Services\ClothingSupplierCosts::class)->hasRecords($event));
@endphp
<details class="card mb-4" id="expense-reimbursements" @if($reimbursementErrors->any()) open @endif>
  <summary class="card-header"><h5 class="mb-0">Record payment to director</h5></summary>
  <div class="card-body">
    <p>Record a tournament payment already made for expenses, profit share, or both.@if($hasClothingFinance) Clothing payments are recorded separately in the Clothing tab. Only choose a combined settlement when the actual payment included the reviewed tournament and clothing amounts.@endif</p>
    @if($hasClothingFinance)<p><a href="{{ route('admin.events.finances', ['event' => $event->id, 'tab' => 'clothing']) }}#finance-clothing-settlements">Record or review clothing payments by region</a></p>@endif
    @if($recon->contains('payment_resolution_required', true))
      <div class="alert alert-warning" role="alert">Some recorded payout recipients need reconciliation. New payments for affected directors are blocked until their recorded payment identities are resolved.</div>
    @endif
    @if($reimbursementErrors->any())
      <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($reimbursementErrors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif
    @can('event-finance.manage', $event)
    <form method="POST" action="{{ route('admin.events.expense-reimbursements.store', $event) }}" class="row g-3" data-director-payment-form>
      @csrf
      <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) \Illuminate\Support\Str::uuid()) }}">
      @if(!empty($directorSettlementPreviews))
      <div class="col-12"><label for="director-payment-mode" class="form-label">Payment to record</label>
        <select name="payment_mode" id="director-payment-mode" class="form-select" data-payment-mode>
          <option value="partial" @selected(old('payment_mode', 'partial') === 'partial')>Tournament payment (expenses / profit)</option>
          <option value="full_net" @selected(old('payment_mode') === 'full_net')>Agreed combined settlement — review tournament and clothing split</option>
        </select>
      </div>
      @endif
      <div class="col-md-6"><label for="reimbursement-director" class="form-label">Director</label>
        <select id="reimbursement-director" name="convenor_id" class="form-select" required>
          <option value="">Choose director</option>
          @foreach($recon as $row)
            <option value="{{ $row['convenor']->id }}" data-settlement="{{ json_encode($directorSettlementPreviews[$row['convenor']->id] ?? null) }}" @disabled($row['payment_resolution_required'] ?? false) @selected((string) old('convenor_id') === (string) $row['convenor']->id)>
              {{ $row['convenor']->user->name ?? 'Unknown' }} — {{ ($row['payment_resolution_required'] ?? false) ? 'Review recorded payout identity' : 'R '.number_format(abs($row['final_payout']), 2).($row['final_payout'] < 0 ? ' advance / overpayment' : ' total still owed') }}
            </option>
          @endforeach
        </select>
      </div>
      <div class="col-md-6"><label for="reimbursement-amount" class="form-label">Amount already paid (R)</label><input id="reimbursement-amount" name="amount" type="number" min="0.01" max="99999999.99" step="0.01" value="{{ old('amount') }}" class="form-control" required></div>
      <div class="col-md-6"><label class="form-label">Paid from</label><p class="form-control-plaintext" data-funding-label>Tournament registration funds</p></div>
      <div class="col-12" data-net-settlement hidden>
        <div class="alert alert-info mb-3" data-net-preview aria-live="polite"></div>
        <input type="hidden" name="preview_token" value="{{ old('preview_token') }}" disabled>
        <label for="director-settled-at" class="form-label">Actual payment date and time</label>
        <input id="director-settled-at" name="settled_at" type="datetime-local" value="{{ old('settled_at') }}" max="{{ now()->format('Y-m-d\TH:i') }}" class="form-control mb-3" disabled>
        <label class="form-check-label"><input type="checkbox" name="settlement_confirmed" value="1" class="form-check-input me-2" disabled> I confirm the net amount was already paid and the clothing deductions were withheld from this settlement.</label>
        <small class="d-block text-muted mt-2">This records the payment and reconciles the linked balances. It does not transfer money. Pending clothing refunds remain reserved.</small>
      </div>
      <div class="col-md-6"><label for="reimbursement-date" class="form-label">Payment date (optional)</label><input id="reimbursement-date" name="paid_at" type="date" max="{{ now()->toDateString() }}" value="{{ old('paid_at') }}" class="form-control"><small class="text-muted">Leave blank if the payment date is unknown.</small></div>
      <div class="col-md-6"><label for="reimbursement-reference" class="form-label" data-reference-label>Payment reference (optional)</label><input id="reimbursement-reference" name="reference" maxlength="150" value="{{ old('reference') }}" class="form-control"></div>
      <div class="col-md-6"><label for="reimbursement-note" class="form-label">Note (optional)</label><input id="reimbursement-note" name="description" maxlength="255" value="{{ old('description') }}" class="form-control"></div>
      @if(auth()->user()?->hasRole('super-user'))
      <div class="col-12" data-already-paid-excess>
        <label class="form-check-label"><input type="checkbox" name="already_paid_excess_confirmed" value="1" class="form-check-input ct-super-admin-control me-2" @checked(old('already_paid_excess_confirmed'))> I confirm this money was already paid, even if it exceeds the calculated amount owed.</label>
        <small class="d-block text-muted mt-2">Super Admin: record a completed payment for expenses, profit share, or both. A note is optional (up to 200 characters with this confirmation). The excess remains an advance / overpayment for reconciliation; this does not transfer money or change expenses or profit share.</small>
      </div>
      @endif
      <div class="col-12"><button class="btn btn-primary" type="submit" data-payment-submit>Record payment</button></div>
    </form>
    @endcan
    @if($reimbursementPayments->isNotEmpty())
      @php
        $allocationService = app(\App\Domain\Finance\Services\DirectorPaymentClothingAllocationService::class);
        $allocationActions = auth()->user()?->hasRole('super-user') ? $allocationService->actions($event, auth()->user(), $reimbursementPayments) : [];
        $allocationTotals = $allocationService->historyTotals($event, $reimbursementPayments);
      @endphp
      <h6 class="mt-4" id="director-payment-records">Recorded tournament payments &amp; explicit allocations</h6>
      <div class="table-responsive"><table class="table"><thead><tr><th>Director</th><th>Purpose</th><th>Amount</th><th>Paid from</th><th>Payment date</th><th>Reference / note</th><th>Recorded by</th></tr></thead><tbody>
      @foreach($reimbursementPayments as $payment)
        <tr id="director-payment-{{ $payment->id }}"><td>{{ $payment->recipient_name ?? $payment->convenor?->user?->name ?? 'Unknown' }}</td><td>{{ $payment->purpose === 'clothing_allocation_adjustment' ? 'Clothing allocation (no new cash)' : ($payment->purpose === 'payout_reversal' ? 'Accounting correction (no transfer)' : ($payment->settlement_details ? 'Combined settlement — tournament portion' : (isset($allocationTotals[$payment->id]) ? 'Original payment — verified tournament / clothing split' : ($payment->purpose === 'expense_reimbursement' ? 'Tournament expense reimbursement' : 'Tournament expenses / profit share')))) }}</td><td>R {{ number_format((float) $payment->amount, 2) }}@if($payment->settlement_details)<small class="d-block text-muted">Historical combined transfer: R {{ number_format($payment->settlement_details['cash_cents'] / 100, 2) }}; tournament settled: R {{ number_format((float) $payment->amount, 2) }}; clothing adjustment: R {{ number_format(($payment->settlement_details['cash_cents'] - $payment->settlement_details['registration_cents']) / 100, 2) }}</small>@endif @if(isset($allocationTotals[$payment->id]))<small class="d-block text-muted">Allocated to clothing: R {{ number_format($allocationTotals[$payment->id] / 100, 2) }}; remaining tournament portion: R {{ number_format((float) $payment->amount - $allocationTotals[$payment->id] / 100, 2) }}.</small>@endif</td><td>{{ $payment->settlement_details ? 'Combined tournament and clothing transfer' : ($payment->purpose === 'clothing_allocation_adjustment' ? 'Tournament allocation correction (no new cash)' : 'Tournament registration funds') }}</td><td>{{ $payment->paid_at?->format('d M Y') ?? 'Unknown' }}</td><td>{{ $payment->reference }} {{ $payment->description }} @if(isset($allocationActions[$payment->id]))<a class="btn btn-sm btn-outline-primary mt-2" data-super-admin-only href="{{ route('admin.events.director-clothing-allocations.show', [$event, $payment]) }}">Allocate to outstanding clothing</a>@endif</td><td>{{ $payment->recorded_by_name ?? $payment->paidByUser?->name ?? 'Unknown' }}<small class="d-block">{{ $payment->created_at->format('d M Y H:i') }}</small></td></tr>
      @endforeach
      </tbody></table></div>
    @endif
  </div>
</details>

@once
<script src="{{ asset('js/event-director-payments.js') }}" defer></script>
@endonce
