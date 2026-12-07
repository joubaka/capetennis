@php
  $paymentPurpose = match($payment->purpose) {
    'expense_reimbursement' => 'Expense reimbursement',
    'payout_reversal' => 'Accounting correction (no transfer)',
    'clothing_allocation_adjustment' => 'Verified clothing allocation correction (no new cash)',
    default => 'Tournament payment (no expense / profit split recorded)',
  };
  $recipientConflict = $payment->convenor_id && $payment->recipient_user_id && (int) $payment->recipient_user_id !== (int) $director->user_id;
@endphp
<div class="d-flex justify-content-between align-items-start gap-2"><div class="text-break">
<a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'reconciliation']) }}#director-payment-{{ $payment->id }}">Payment record #{{ $payment->id }}</a> · {{ $paymentPurpose }}
<small class="d-block text-muted">{{ $payment->paid_at?->format('d M Y') ?? 'Payment date unknown' }} · {{ $payment->reference ?: 'No reference recorded' }}</small>
@if($payment->description)<small class="d-block">{{ $payment->description }}</small>@endif
@if($payment->recipient_name)<small class="d-block text-muted">Recorded recipient: {{ $payment->recipient_name }}</small>@endif
@if($recipientConflict)<strong class="d-block text-warning">Recipient identity conflict: assigned director record, recorded recipient user #{{ $payment->recipient_user_id }}. Attribution requires review.</strong>@endif
@if($payment->reversal_of_id)<small class="d-block">Corrects original payout #{{ $payment->reversal_of_id }}; original evidence remains.</small>@endif
@if(isset($payment->settlement_details['cash_cents'], $payment->settlement_details['registration_cents']))
<small class="d-block text-muted">Historical combined transfer: R {{ number_format($payment->settlement_details['cash_cents'] / 100, 2) }}; tournament portion below; separate clothing portion: R {{ number_format(($payment->settlement_details['cash_cents'] - $payment->settlement_details['registration_cents']) / 100, 2) }}. No additional transfer.</small>
@endif
</div><span class="fw-semibold text-nowrap">R {{ number_format((float) $payment->amount, 2) }}</span></div>
