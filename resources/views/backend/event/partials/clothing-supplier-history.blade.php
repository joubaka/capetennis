<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Invoice / supplier</th><th>Cost</th><th>Supplier payment</th><th>Evidence / correction</th></tr></thead><tbody>
@foreach($invoices as $invoice)
<tr><td>{{ $invoice->invoice_on->format('d M Y') }} · {{ $invoice->supplier }}<br>{{ $invoice->reference }}<small class="d-block">{{ $invoice->description }}</small></td>
<td class="text-nowrap">R {{ number_format($invoice->amount_cents / 100, 2) }}@if($invoice->reversal_of_id)<small class="d-block">Accounting reversal of #{{ $invoice->reversal_of_id }}</small>@elseif($invoice->reversal)<small class="d-block">Reversed by #{{ $invoice->reversal->id }}</small>@endif</td>
<td>@if($invoice->payment)R {{ number_format($invoice->payment->amount_cents / 100, 2) }}<small class="d-block">{{ $invoice->payment->paid_on->format('d M Y') }} · {{ $invoice->payment->reference }}</small>@if($invoice->reversal)<strong class="d-block text-warning">Paid on reversed invoice: reconcile separately; no refund recorded.</strong>@endif @elseif(!$invoice->reversal_of_id && !$invoice->reversal)Unpaid @else No payment returned by this correction @endif</td>
<td><small>Recorded by {{ $invoice->recorder?->name ?? 'Unknown' }} · {{ $invoice->created_at->format('d M Y H:i') }}</small>{{ $invoice->reversal_reason }}
@if(empty($supplierHistoryReadOnly) && auth()->user()?->hasRole('super-user') && !$invoice->reversal_of_id && !$invoice->reversal)
@if(!$invoice->payment)
<details data-super-admin-only><summary>Record full supplier payment already made</summary>
<form data-super-admin-only method="POST" action="{{ route('admin.events.clothing-suppliers.pay', [$event, $invoice]) }}" class="d-grid gap-2">@csrf
<input type="hidden" name="request_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
<label>Actual payment date<input type="date" name="paid_on" max="{{ now()->toDateString() }}" class="form-control" required></label>
<label>Payment reference<input name="reference" maxlength="150" class="form-control" required></label>
<label><input type="checkbox" name="confirmed" value="1" required> I confirm R {{ number_format($invoice->amount_cents / 100, 2) }} was already paid by the convenor from remitted clothing funds.</label>
<button class="btn btn-sm btn-primary ct-super-admin-control">Record evidence (no transfer)</button></form></details>
@endif
<details class="mt-2" data-super-admin-only><summary>Correct invoice record</summary><form data-super-admin-only method="POST" action="{{ route('admin.events.clothing-suppliers.reverse', [$event, $invoice]) }}" class="d-grid gap-2">@csrf
<input type="hidden" name="request_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><label>Correction reason<input name="reason" minlength="5" maxlength="255" required class="form-control"></label>
<label><input type="checkbox" name="confirmed" value="1" required> Append an accounting reversal. Original invoices and payment evidence stay; no money is returned.</label>
<button class="btn btn-sm btn-outline-warning ct-super-admin-control">Record correction</button></form></details>
@endif
</td></tr>
@endforeach
</tbody></table></div>
