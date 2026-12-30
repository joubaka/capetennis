@extends('layouts.backend')

@section('title', 'Bulk refund processing')

@section('page-style')
@include('backend.refunds._review-styles')
@endsection

@section('content')
<div class="container-xl refund-review">

  <x-backend.page-header title="Bulk refund processing" eyebrow="Finance" icon="ti-receipt-refund"
      subtitle="Select registrations for bulk processing. Process team refunds individually.">
    <x-slot:actions>
      <a href="{{ route('admin.refunds.bank.index') }}" class="btn btn-outline-primary">Review bank refunds</a>
    </x-slot:actions>
  </x-backend.page-header>
  <div class="card mb-4">
    <div class="card-header">
      <h5 class="mb-0">Pending Bank Refunds</h5>
    </div>

    <div class="card-body">

      <div class="mb-3 d-flex flex-wrap gap-2">
        <span class="badge bg-label-info">Registration pending: {{ $pendingRefunds->count() ?? 0 }}</span>
        <span class="badge bg-label-primary">Team pending: {{ $pendingTeamRefunds->count() ?? 0 }}</span>
      </div>

      <p class="small">Processing can submit PayFast refunds and credit wallets. For manual refunds, record payment only after paying through your bank.</p>
      <form id="bulk-complete-form"
            method="POST"
            action="{{ route('admin.refunds.bank.bulk-complete') }}"
            onsubmit="return confirm('Process all selected registrations? This can submit PayFast refunds and credit wallets.');">
        @csrf
      </form>

      <div class="mb-2 d-flex flex-wrap justify-content-between gap-2">
        <label class="refund-select"><input type="checkbox" id="select-all">Select all registrations</label>
        <button type="submit" form="bulk-complete-form" class="btn btn-sm btn-success">
          <i class="ti ti-checks me-1"></i> Process selected refunds
        </button>
      </div>

      <div class="table-responsive"><table class="table align-middle">
        <thead>
          <tr>
            <th>Select</th>
            <th>ID</th>
            <th>Player</th>
            <th>PayFast ID</th>
            <th>Amount</th>
            <th>Account Name</th>
            <th>Bank</th>
            <th>Actions</th>
          </tr>
        </thead>

        <tbody>
          {{-- Registration refunds --}}
          @forelse($pendingRefunds as $refund)
          <tr>
            <td data-label="Select"><label class="refund-select"><input type="checkbox" name="registration_ids[]" value="{{ $refund->id }}" form="bulk-complete-form" class="reg-checkbox"><span class="visually-hidden">Select registration {{ $refund->id }}</span></label></td>
            <td data-label="ID">R-REG-{{ $refund->id }}</td>
            <td data-label="Player">{{ $refund->display_name }}</td>
            <td data-label="PayFast ID"><code>{{ $refund->pf_transaction_id ?? '—' }}</code></td>
            <td data-label="Amount">R{{ number_format($refund->refund_net, 2) }}</td>
            <td data-label="Account Name">{{ $refund->refund_account_name }}</td>
            <td data-label="Bank">{{ $refund->refund_bank_name }}</td>
            <td>
              <a href="{{ route('admin.registration.refunds.bank.show', $refund) }}" class="btn btn-sm btn-primary">View refund details</a>
            </td>
          </tr>
          @empty
          @endforelse

          {{-- Team refunds --}}
          @if(!empty($pendingTeamRefunds) && $pendingTeamRefunds->count())
            <tr>
              <td colspan="8"><strong>Team Refunds</strong></td>
            </tr>
            @foreach($pendingTeamRefunds as $t)
              <tr>
                <td class="d-none d-xl-table-cell" aria-hidden="true"></td>
                <td data-label="ID">R-TEAM-{{ $t->id }}</td>
                <td data-label="Player">{{ optional($t->player)->name ?? 'Player #' . ($t->player_id ?? 'N/A') }}</td>
                <td data-label="PayFast ID"><code>{{ $t->payfast_pf_payment_id ?? '—' }}</code></td>
                <td data-label="Amount">R{{ number_format($t->refund_net, 2) }}</td>
                <td data-label="Account Name">{{ $t->refund_account_name }}</td>
                <td data-label="Bank">{{ $t->refund_bank_name }}</td>
                <td>
                  <form method="POST" action="{{ route('admin.registration.refunds.bank.complete.team', $t) }}" onsubmit="return confirm('{{ $t->payfast_pf_payment_id ? 'Submit this team refund to PayFast?' : 'Mark this team bank refund as paid?' }}');">
                    @csrf
                    <button class="btn btn-sm btn-success">{{ $t->payfast_pf_payment_id ? 'Submit to PayFast' : 'Record manual payment' }}</button>
                  </form>
                </td>
              </tr>
            @endforeach
          @else
            @if($pendingRefunds->isEmpty())
              <tr>
                <td colspan="8" class="text-center">No pending refunds</td>
              </tr>
            @endif
          @endif
        </tbody>
      </table></div>

    </div>
  </div>


  {{-- ================= COMPLETED ================= --}}
  <div class="card">
    <div class="card-header">
      <h5 class="mb-0">Completed Bank Refunds</h5>
    </div>

    <div class="card-body">

      <div class="table-responsive"><table class="table align-middle">
        <thead>
          <tr>
            <th>ID</th>
            <th>Player</th>
            <th>Amount</th>
            <th>Completed At</th>
          </tr>
        </thead>

        <tbody>
          @forelse($completedRefunds as $refund)
          <tr>
            <td data-label="ID">{{ $refund->id }}</td>
            <td data-label="Player">{{ $refund->display_name }}</td>
            <td data-label="Amount">R{{ number_format($refund->refund_net, 2) }}</td>
            <td data-label="Completed At">{{ $refund->refunded_at?->format('d M Y H:i') }}</td>
          </tr>
          @empty
          <tr>
            <td colspan="4" class="text-center">No completed refunds</td>
          </tr>
          @endforelse
        </tbody>
      </table></div>

      {{-- Completed team refunds --}}
      @if(!empty($completedTeamRefunds) && $completedTeamRefunds->count())
        <hr>
        <h6 class="mt-3">Completed Team Refunds</h6>
        <div class="table-responsive"><table class="table align-middle mt-2">
          <thead>
            <tr>
              <th>ID</th>
              <th>Player</th>
              <th>Amount</th>
              <th>Completed At</th>
            </tr>
          </thead>
          <tbody>
            @foreach($completedTeamRefunds as $t)
              <tr>
                <td data-label="ID">R-TEAM-{{ $t->id }}</td>
                <td data-label="Player">{{ optional($t->player)->name ?? 'Player #' . ($t->player_id ?? '') }}</td>
                <td data-label="Amount">R{{ number_format($t->refund_net, 2) }}</td>
                <td data-label="Completed At">{{ optional($t->refunded_at)->format('d M Y H:i') }}</td>
              </tr>
            @endforeach
          </tbody>
        </table></div>
      @endif

    </div>
  </div>

</div>
@endsection

@section('page-script')
<script>
document.getElementById('select-all')?.addEventListener('change', function () {
  document.querySelectorAll('.reg-checkbox').forEach(cb => cb.checked = this.checked);
});
</script>
@endsection
