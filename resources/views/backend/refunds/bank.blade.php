@extends('layouts.backend')

@section('title', 'Review bank refunds')

@section('page-style')
@include('backend.refunds._review-styles')
@endsection

@section('content')
<div class="container-xl refund-review">

  <x-backend.page-header title="Review bank refunds" eyebrow="Finance" subtitle="Processed means recorded in Cape Tennis. Check PayFast status separately to verify settlement." icon="ti-receipt-refund">
  <x-slot:meta><div class="d-flex flex-wrap gap-2">
      <span class="badge bg-label-warning">{{ $refunds->total() + $pendingTeamRefunds->count() }} pending</span>
      <span class="badge bg-label-success">{{ $completedRefunds->total() + $completedTeamRefunds->count() }} processed</span>
      <span class="badge bg-label-secondary">{{ $waivedRefunds->total() + $waivedTeamRefunds->count() }} waived</span>
    </div></x-slot:meta>
  <x-slot:actions>
    <a class="btn btn-outline-primary" href="{{ route('admin.registration.refunds.bank.index') }}">Bulk refund processing</a>
  </x-slot:actions>
</x-backend.page-header>

  @if(session('pf_query_result'))
    <div class="alert alert-info alert-dismissible fade show" role="alert">
      <i class="ti ti-search me-1"></i> {{ session('pf_query_result') }}
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  @endif

  @if ($errors->any())
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
      {{ $errors->first() }}
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  @endif

  @if(session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      {{ session('success') }}
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  @endif

  @include('backend.refunds._pending-original-source')

  <h4 class="mb-2">Pending bank refunds</h4><p class="small text-muted">Registration counts cover all pages. Team lists show up to 100 records per status.</p>
  @if((empty($refunds) || $refunds->isEmpty()) && (empty($pendingTeamRefunds) || $pendingTeamRefunds->isEmpty()))
    <div class="alert alert-success">
      <i class="ti ti-circle-check me-1"></i>No pending bank refunds require action.
    </div>
  @else

  <div class="card">
    <div class="table-responsive">
      <table class="table table-striped align-middle">
        <thead>
          <tr>
            <th>Event</th>
            <th>Player(s)</th>
            <th>User</th>
            <th>PayFast ID</th>
            <th>Gross</th>
            <th>Fee</th>
            <th>Net</th>
            <th>Withdrawn</th>
            <th></th>
          </tr>
        </thead>
        <tbody>

        @foreach($refunds as $reg)
          <tr>
            <td data-label="Event">
              <strong>{{ $reg->categoryEvent->event->name }}</strong><br>
              <small class="text-muted">
                {{ $reg->categoryEvent->name ?? '' }}
              </small>
            </td>

            <td data-label="Player(s)">{{ $reg->display_name }}</td>

            <td data-label="User">
              {{ $reg->user->name ?? '—' }}<br>
              <small class="text-muted">
                {{ $reg->user->email ?? '' }}
              </small>
            </td>

            <td data-label="PayFast ID">
              <code>{{ $reg->pf_transaction_id ?? '—' }}</code>
              @if($reg->pf_transaction_id && $reg->refund_account_name)
                <br><small class="text-success"><i class="ti ti-building-bank"></i> Bank details supplied</small>
              @elseif($reg->pf_transaction_id)
                <br><small class="text-warning"><i class="ti ti-alert-triangle"></i> Bank details missing. Review before payment.</small>
              @endif
            </td>

            <td data-label="Gross">R{{ number_format($reg->refund_gross, 2) }}</td>
            <td data-label="Fee" class="text-danger">
              R{{ number_format($reg->refund_fee, 2) }}
            </td>
            <td data-label="Net" class="fw-bold text-success">
              R{{ number_format($reg->refund_net, 2) }}
            </td>

            <td data-label="Withdrawn">
              {{ optional($reg->withdrawn_at)->format('Y-m-d') }}
            </td>

            <td><div class="refund-actions">
              <a href="{{ route('admin.refunds.bank.show', $reg) }}" class="btn btn-sm btn-outline-primary me-1">
                <i class="ti ti-eye me-1" aria-hidden="true"></i>View refund details
              </a>
              @if($reg->pf_transaction_id)
                <a href="{{ route('admin.refunds.bank.payfast-query', $reg) }}"
                   class="btn btn-sm btn-outline-secondary me-1"
                   title="Query PayFast refund status">
                  <i class="ti ti-credit-card me-1" aria-hidden="true"></i>PayFast status
                </a>
                {{-- Request bank details from payer --}}
                <form method="POST"
                      action="{{ route('admin.refunds.bank.request-bank-details', $reg) }}"
                      onsubmit="return confirm('Email the payer about all their pending registration bank refunds across events?');"
                      class="d-inline me-1">
                  @csrf
                  <button class="btn btn-sm btn-outline-info" title="Request bank details from payer">
                    <i class="ti ti-mail me-1" aria-hidden="true"></i>Request bank details by email
                  </button>
                </form>
                <form method="POST"
                      action="{{ route('admin.refunds.bank.complete', $reg) }}"
                      onsubmit="return confirm('Process PayFast refund of R{{ number_format($reg->refund_net, 2) }} for {{ $reg->display_name }}? This will submit the refund to PayFast.');"
                      class="d-inline me-1">
                  @csrf
                  <button class="btn btn-sm btn-warning text-dark" title="Submit refund via PayFast API">
                    <i class="ti ti-credit-card-refund me-1"></i>Submit to PayFast
                  </button>
                </form>
              @else
                <form method="POST"
                      action="{{ route('admin.refunds.bank.complete', $reg) }}"
                      onsubmit="return confirm('Mark this bank refund as manually paid?');"
                      class="d-inline">
                  @csrf
                  <button class="btn btn-sm btn-success">
                    <i class="ti ti-check me-1"></i>Record manual payment
                  </button>
                </form>
              @endif
              <button type="button"
                      class="btn btn-sm btn-outline-danger js-waive-refund"
                      data-waive-url="{{ route('admin.refunds.bank.waive', $reg) }}"
                      data-refund-name="{{ $reg->display_name }}"
                      title="Close without paying">
                <i class="ti ti-ban me-1"></i>Waive
              </button>
            </div></td>
          </tr>
        @endforeach

        {{-- Team refunds appended below --}}
        @if(!empty($pendingTeamRefunds) && $pendingTeamRefunds->count())
          <tr>
            <td colspan="9"><strong>Team Refunds</strong></td>
          </tr>
          @foreach($pendingTeamRefunds as $t)
            <tr>
              <td data-label="Event">
                <strong>{{ optional($t->event)->name ?? 'Event #' . ($t->event_id ?? '') }}</strong><br>
                <small class="text-muted">Team ID: {{ $t->team_id }}</small>
              </td>
              <td data-label="Player(s)">{{ optional($t->player)->name ?? 'Player #' . ($t->player_id ?? '') }}</td>
              <td data-label="User">
                {{ $t->user->name ?? '—' }}<br>
                <small class="text-muted">{{ $t->user->email ?? '' }}</small>
              </td>
              <td data-label="PayFast ID"><code>{{ $t->payfast_pf_payment_id ?? '—' }}</code></td>
              <td data-label="Gross">R{{ number_format($t->refund_gross, 2) }}</td>
              <td data-label="Fee" class="text-danger">R{{ number_format($t->refund_fee, 2) }}</td>
              <td data-label="Net" class="fw-bold text-success">R{{ number_format($t->refund_net, 2) }}</td>
              <td data-label="Withdrawn">{{ optional($t->updated_at)->format('Y-m-d') }}</td>
              <td><div class="refund-actions">
                @if($t->payfast_pf_payment_id)
                  <form method="POST" action="{{ route('admin.refunds.bank.complete.team', $t) }}" onsubmit="return confirm('Process PayFast refund of R{{ number_format($t->refund_net, 2) }}? This will submit to PayFast.');" class="d-inline me-1">
                    @csrf
                    <button class="btn btn-sm btn-warning text-dark" title="Submit refund via PayFast API">
                    <i class="ti ti-credit-card-refund me-1"></i>Submit to PayFast
                    </button>
                  </form>
                @else
                  <form method="POST" action="{{ route('admin.refunds.bank.complete.team', $t) }}" onsubmit="return confirm('Record this team bank refund as manually paid?');" class="d-inline">
                    @csrf
                    <button class="btn btn-sm btn-success"><i class="ti ti-check me-1"></i>Record manual payment</button>
                  </form>
                @endif
                <button type="button"
                        class="btn btn-sm btn-outline-danger js-waive-refund"
                        data-waive-url="{{ route('admin.refunds.bank.waive.team', $t) }}"
                        data-refund-name="{{ optional($t->player)->name ?? 'Team refund #' . $t->id }}"
                        title="Close without paying">
                  <i class="ti ti-ban me-1"></i>Waive
                </button>
              </div></td>
            </tr>
          @endforeach
        @endif

        </tbody>
      </table>
    </div>
  </div>
  @if($refunds->hasPages())
    <div class="mt-3">{{ $refunds->links() }}</div>
  @endif

  @endif

  {{-- Completed Refunds --}}
  @if($completedRefunds->count() + $completedTeamRefunds->count() > 0)
    <details class="mt-4" @if(request()->has('processed_page')) open @endif><summary class="fw-semibold py-3">Processed refund history ({{ $completedRefunds->total() + $completedTeamRefunds->count() }})</summary>
    <h4 class="mt-4 mb-1">Processed Refunds</h4>
    <p class="text-muted">These were recorded as processed by Cape Tennis. PayFast rows should still be checked for their current provider status.</p>
    <div class="card">
      <div class="table-responsive">
        <table class="table table-striped align-middle">
          <thead>
            <tr>
              <th>Event</th>
              <th>Player(s)</th>
              <th>User</th>
              <th>PayFast ID</th>
              <th>Net Refunded</th>
              <th>Recorded At</th>
              <th>Status</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            @foreach($completedRefunds as $reg)
              <tr>
                <td data-label="Event">
                  <strong>{{ optional($reg->categoryEvent?->event)->name ?? '—' }}</strong><br>
                  <small class="text-muted">{{ $reg->categoryEvent->name ?? '' }}</small>
                </td>
                <td data-label="Player(s)">{{ $reg->display_name }}</td>
                <td data-label="User">
                  {{ $reg->user->name ?? '—' }}<br>
                  <small class="text-muted">{{ $reg->user->email ?? '' }}</small>
                </td>
                <td data-label="PayFast ID"><code>{{ $reg->pf_transaction_id ?? '—' }}</code></td>
                <td data-label="Net Refunded" class="fw-bold text-success">R{{ number_format($reg->refund_net, 2) }}</td>
                <td data-label="Recorded At">{{ optional($reg->refunded_at)->format('Y-m-d') }}</td>
                <td data-label="Status">
                  @if($reg->pf_transaction_id)
                    <span class="badge bg-label-info">Processed</span>
                  @else
                    <span class="badge bg-label-success">Processed</span>
                  @endif
                </td>
                <td><div class="refund-actions">
                  @if($reg->pf_transaction_id)
                    <a href="{{ route('admin.refunds.bank.payfast-query', $reg) }}"
                       class="btn btn-sm btn-outline-secondary"
                       title="Query PayFast refund status">
                      <i class="ti ti-credit-card me-1" aria-hidden="true"></i>PayFast status
                    </a>
                  @endif
                </div></td>
              </tr>
            @endforeach
            @foreach($completedTeamRefunds as $order)
              <tr>
                <td data-label="Event">
                  <strong>{{ optional($order->event)->name ?? '—' }}</strong><br>
                  <small class="text-muted">Team refund</small>
                </td>
                <td data-label="Player(s)">{{ optional($order->player)->name ?? 'Team refund #' . $order->id }}</td>
                <td data-label="User">
                  {{ $order->user->name ?? '—' }}<br>
                  <small class="text-muted">{{ $order->user->email ?? '' }}</small>
                </td>
                <td data-label="PayFast ID"><code>{{ $order->payfast_pf_payment_id ?? '—' }}</code></td>
                <td data-label="Net Refunded" class="fw-bold text-success">R{{ number_format($order->refund_net, 2) }}</td>
                <td data-label="Recorded At">{{ optional($order->refunded_at)->format('Y-m-d') }}</td>
                <td data-label="Status">
                  @if($order->payfast_pf_payment_id)
                    <span class="badge bg-label-info">Processed</span>
                  @else
                    <span class="badge bg-label-success">Processed</span>
                  @endif
                </td>
                <td></td>
              </tr>
            @endforeach

          </tbody>
        </table>
      </div>
    </div>
    @if($completedRefunds->hasPages())
      <div class="mt-3">{{ $completedRefunds->links() }}</div>
    @endif
    </details>
  @endif

  @if(($waivedRefunds->count() + $waivedTeamRefunds->count()) > 0)
    <details class="mt-4" @if(request()->has('waived_page')) open @endif><summary class="fw-semibold py-3">Waived refund history ({{ $waivedRefunds->total() + $waivedTeamRefunds->count() }})</summary>
    <h4 class="mt-4 mb-1">Waived Refunds</h4>
    <p class="text-muted">Closed without payment. These records remain visible for audit purposes.</p>
    <div class="card">
      <div class="table-responsive">
        <table class="table table-striped align-middle mb-0">
          <thead>
            <tr>
              <th>Event</th>
              <th>Player</th>
              <th>Amount not paid</th>
              <th>Waived at</th>
              <th>Reason</th>
            </tr>
          </thead>
          <tbody>
            @foreach($waivedRefunds as $reg)
              <tr>
                <td data-label="Event">{{ optional($reg->categoryEvent?->event)->name ?? '—' }}</td>
                <td data-label="Player">{{ $reg->display_name }}</td>
                <td data-label="Amount not paid">R{{ number_format($reg->refund_net, 2) }}</td>
                <td data-label="Waived at">{{ optional($reg->refund_waived_at)->format('Y-m-d H:i') }}</td>
                <td data-label="Reason" class="text-wrap" style="min-width: 16rem">{{ $reg->refund_waiver_reason }}</td>
              </tr>
            @endforeach
            @foreach($waivedTeamRefunds as $order)
              <tr>
                <td data-label="Event">{{ optional($order->event)->name ?? '—' }}</td>
                <td data-label="Player">{{ optional($order->player)->name ?? 'Team refund #' . $order->id }}</td>
                <td data-label="Amount not paid">R{{ number_format($order->refund_net, 2) }}</td>
                <td data-label="Waived at">{{ optional($order->refund_waived_at)->format('Y-m-d H:i') }}</td>
                <td data-label="Reason" class="text-wrap" style="min-width: 16rem">{{ $order->refund_waiver_reason }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
    @if($waivedRefunds->hasPages())
      <div class="mt-3">{{ $waivedRefunds->links() }}</div>
    @endif
    </details>
  @endif

  <div class="modal fade" id="waiveRefundModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <form method="POST" id="waiveRefundForm" class="modal-content">
        @csrf
        <div class="modal-header">
          <h5 class="modal-title">Waive refund</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="alert alert-warning">
            <strong>No money will be paid.</strong> This closes the pending refund and keeps it in the audit history.
          </div>
          <p id="waiveRefundName" class="fw-semibold"></p>
          <label for="waiveReason" class="form-label">Reason <span class="text-danger">*</span></label>
          <textarea id="waiveReason" name="reason" class="form-control" rows="3" minlength="5" maxlength="500" required placeholder="Why is this refund being waived?"></textarea>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-danger"><i class="ti ti-ban me-1"></i>Waive without payment</button>
        </div>
      </form>
    </div>
  </div>

</div>
@endsection

@section('page-script')
<script>
document.addEventListener('DOMContentLoaded', function () {
  const modalElement = document.getElementById('waiveRefundModal');
  const form = document.getElementById('waiveRefundForm');
  const name = document.getElementById('waiveRefundName');
  const reason = document.getElementById('waiveReason');

  document.querySelectorAll('.js-waive-refund').forEach(function (button) {
    button.addEventListener('click', function () {
      form.action = button.dataset.waiveUrl;
      name.textContent = button.dataset.refundName;
      reason.value = '';
      bootstrap.Modal.getOrCreateInstance(modalElement).show();
    });
  });
});
</script>
@endsection
