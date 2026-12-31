@extends('layouts.backend')

@section('title', $event->name . ' – Finances (Super Admin)')

@section('vendor-style')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css') }}">
@endsection

@section('page-style')
<style>
  td.dt-toggle { cursor:pointer; text-align:center; user-select:none; }
  tr.shown td.dt-toggle i { transform:rotate(90deg); }
  td.dt-toggle i { font-size:1.1rem; color:#696cff; transition:.2s; }

  .child-table { background:#f9fafc; border-radius:.375rem; }
  .child-table thead th { background:#eef1ff; font-size:.75rem; text-transform:uppercase; }
  .child-table td { font-size:.8rem; }

  tr.refund-row      { background:#fff4f4 !important; }
  tr.payout-row      { background:#f0f7ff !important; }
  tr.withdrawal-row  { background:#f9f9f9 !important; opacity:.75; }

  #txTable td.text-end { font-variant-numeric: tabular-nums; }
  #pane-transactions, #pane-transactions .card, #pane-transactions .card-body { min-width: 0; max-width: 100%; }
  #pane-transactions .dataTables_scrollBody { overscroll-behavior-x: contain; }
  #txTable { table-layout: auto; width: 100%; }
  #txTable th, #txTable td { white-space: nowrap; }
  #txTable > tbody > tr > td:nth-child(3), #txTable > tbody > tr > td:nth-child(4), #txTable > tfoot > tr > td { white-space: normal; }
  #txTable > tbody > tr > td:nth-child(3) { min-width: 9rem; }
  #txTable > tbody > tr > td:nth-child(3) .badge { display: block; width: fit-content; margin: .25rem 0 !important; }
  #txTable > tbody > tr > td:nth-child(4) { min-width: 12rem; max-width: 20rem; overflow-wrap: anywhere; }
  #registration-payout-table { min-width: 72rem; }
  #registration-payout-table td { vertical-align: top; }
  #registration-payout-table td:first-child, #registration-payout-table td.text-end { white-space: nowrap; }
  #registration-payout-table .payout-correction { min-width: 18rem; max-width: 22rem; white-space: normal; }

  /* The horizontal Super Admin submenu is positioned over the page. Keep it
     above the content, but move this page down while it is open so long event
     names and finance controls are not hidden underneath it. */
  @media (min-width: 1200px) {
    body:has(#layout-menu .menu-item.open) .event-finances-page {
      padding-top: 510px;
    }
  }
</style>
@endsection

@section('content')
<div class="operational-page">
@include('backend.partials.operational-controls')
<div class="container-xl event-finances-page">

  {{-- HEADER --}}
  <div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
      <h4 class="mb-0">
        <i class="ti ti-report-money me-2 text-warning"></i>
        {{ $event->name }}
      </h4>
      <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('transactions.pdf', $event) }}" class="btn btn-outline-primary btn-sm">
          Export Transactions
        </a>
        <a href="{{ route('superadmin.finances', ['fy' => $event->start_date?->year]) }}" class="btn btn-outline-secondary btn-sm">
          <i class="ti ti-arrow-left me-1"></i>Back to Dashboard
        </a>
      </div>
    </div>
  </div>

  {{-- ALERTS --}}
  @if(session('success'))
    <div role="status" class="alert alert-success alert-dismissible fade show" role="alert">
      <i class="ti ti-circle-check me-1"></i>{{ session('success') }}
      <button type="button" class="btn-close" aria-label="Close" data-bs-dismiss="alert"></button>
    </div>
  @endif

  {{-- SUMMARY CARDS --}}
  <div class="row g-3 mb-4">
    <div class="col-md-3">
      <div class="card border-start border-primary">
        <div class="card-body">
          <small class="text-muted">
            Registration received ({{ $totalEntries }} entries
            @if($registrationRefundCount > 0), {{ $registrationRefundCount }} refund{{ $registrationRefundCount !== 1 ? 's' : '' }}@endif
            @if(isset($noRefundCount) && $noRefundCount > 0), {{ $noRefundCount }} withdrawn (no refund)@endif
            )
          </small>
          <h4>R {{ number_format($totalGross, 2) }}</h4>
          <small class="text-muted d-block">Clothing is reconciled separately in Payouts.</small>
        </div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="card border-start border-warning">
        <div class="card-body">
          <small class="text-muted">Registration PayFast fees</small>
          <h4 class="text-warning">− R {{ number_format(abs($totalPayfastFees), 2) }}</h4>
        </div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="card border-start border-danger">
        <div class="card-body">
          <small class="text-muted">Cape Tennis Fees (net)</small>
          <h4 class="text-danger">− R {{ number_format(abs($totalCapeTennisFees), 2) }}</h4>
        </div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="card border-start border-success">
        <div class="card-body">
          <small class="text-muted">Net registration income</small>
          <h4 class="text-success">R {{ number_format($netTournamentIncome, 2) }}</h4>
        </div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="card border-start border-danger">
        <div class="card-body">
          <small class="text-muted">Entry Payouts to Convenors</small>
          <h4 class="text-danger">− R {{ number_format($totalPaidOut, 2) }}</h4>
        </div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="card border-start border-info">
        <div class="card-body">
          <small class="text-muted">Registration balance</small>
          <h4 class="{{ $balance < 0 ? 'text-danger' : 'text-info' }}">R {{ number_format($balance, 2) }}</h4>
        </div>
      </div>
    </div>
  </div>

  {{-- WITHDRAWAL & REFUND POLICY CARD --}}
  <div class="card mb-3 border-start border-4 {{ $withdrawalOpen ? 'border-warning' : 'border-secondary' }}">
    <div class="card-body py-3">
      <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
        <h6 class="mb-0 fw-semibold">
          <i class="ti ti-info-circle me-1 {{ $withdrawalOpen ? 'text-warning' : 'text-secondary' }}"></i>
          Withdrawal &amp; Refund Policy
        </h6>
        @if($withdrawalOpen)
          <span class="badge bg-success">Withdrawals Open</span>
        @else
          <span class="badge bg-secondary">Withdrawals Closed</span>
        @endif
      </div>
      <div class="row g-3 small">
        <div class="col-6 col-md-3">
          <div class="text-muted">Entry Deadline</div>
          <div class="fw-semibold">{{ $entryDeadline->format('d M Y') }}</div>
        </div>
        <div class="col-6 col-md-3">
          <div class="text-muted">Withdrawal Deadline</div>
          <div class="fw-semibold">{{ $withdrawalDeadline->format('d M Y H:i') }}</div>
        </div>
        <div class="col-6 col-md-3">
          <div class="text-muted">Entry Fee</div>
          <div class="fw-semibold">R {{ number_format($event->entryFee, 2) }}</div>
        </div>
        <div class="col-12 col-md-6">
          <div class="text-muted mb-1">Player-initiated withdrawal refund (before deadline)</div>
          <div class="d-flex flex-wrap gap-2">
            <span class="badge bg-label-success">
              <i class="ti ti-wallet me-1"></i>Wallet — R {{ number_format($walletRefundNet, 2) }}
              <span class="text-muted ms-1">(after {{ $handlingFeePercent }}% handling fee)</span>
            </span>
            <span class="badge bg-label-primary">
              <i class="ti ti-building-bank me-1"></i>Bank — same net, manual EFT
            </span>
          </div>
        </div>
        <div class="col-12 col-md-6">
          <div class="text-muted mb-1">Super-admin full refund (no handling fee)</div>
          <div class="d-flex flex-wrap gap-2">
            <span class="badge bg-label-warning">
              <i class="ti ti-wallet me-1"></i>Wallet — R {{ number_format($event->entryFee, 2) }} instant
            </span>
            <span class="badge bg-label-info">
              <i class="ti ti-building-bank me-1"></i>Bank — marked pending, manual process
            </span>
          </div>
        </div>
        <div class="col-12 col-md-6">
          <div class="text-muted mb-1">Withdrawal after deadline / no refund</div>
          <div class="d-flex flex-wrap gap-2">
            <span class="badge bg-label-secondary">
              <i class="ti ti-ban me-1"></i>No automatic refund
            </span>
          </div>
        </div>
      </div>
    </div>
  </div>

  {{-- TABS --}}
  @php
    $quickPayment = request()->query('tab') === 'payouts';
    $showPayouts = $quickPayment || old('payment_method');
    $selectedConvenor = old('convenor_id', $quickPayment ? null : $defaultConvenor?->id);
    $selectedAdmin = !$selectedConvenor
        ? $eventAdmins->firstWhere('id', old('recipient_user_id', $quickPayment ? null : $defaultAdmin?->id))
        : null;
  @endphp
  <ul class="nav nav-tabs mb-0" id="financesTabs" role="tablist">
    <li class="nav-item" role="presentation">
      <button class="nav-link{{ $showPayouts ? '' : ' active' }}" id="tab-transactions" data-bs-toggle="tab" data-bs-target="#pane-transactions" type="button" role="tab">
        <i class="ti ti-list me-1"></i>Transactions
        <span class="badge bg-secondary ms-1">{{ $transactions->count() }}</span>
      </button>
    </li>
    <li class="nav-item" role="presentation">
      <button class="nav-link{{ $showPayouts ? ' active' : '' }}" id="tab-payouts" data-bs-toggle="tab" data-bs-target="#pane-payouts" type="button" role="tab">
        <i class="ti ti-cash-banknote me-1"></i>Payouts
        @if($payoutModels->count())
          <span class="badge bg-info ms-1">{{ $payoutModels->count() }}</span>
          <span class="badge bg-danger ms-1">R {{ number_format($totalPaidOut, 2) }}</span>
        @endif
      </button>
    </li>
    @if($eligibleForRefund->count() || $eligibleTeamOrders->count())
    <li class="nav-item" role="presentation">
      <button class="nav-link" id="tab-refunds" data-bs-toggle="tab" data-bs-target="#pane-refunds" type="button" role="tab">
        <i class="ti ti-receipt-refund me-1"></i>Full Refunds
        <span class="badge bg-warning text-dark ms-1">{{ $eligibleForRefund->count() + $eligibleTeamOrders->count() }}</span>
      </button>
    </li>
    @endif
  </ul>

  <div class="tab-content border border-top-0 rounded-bottom mb-4">

    {{-- TRANSACTIONS PANE --}}
    <div class="tab-pane fade{{ $showPayouts ? '' : ' show active' }} p-0" id="pane-transactions" role="tabpanel">
      <div class="card border-0 mb-0 rounded-0">
        <div class="card-body p-0">
          <table id="txTable" class="table table-striped mb-0">
        <thead class="table-light">
          <tr>
            <th style="width:32px;"></th>
            <th style="width:90px;">Date</th>
            <th style="width:80px;">Type</th>
            <th style="width:180px;">Participant</th>
            <th style="width:90px;">Method</th>
            <th style="width:80px;" class="text-end">Gross</th>
            <th style="width:100px;" class="text-end">PayFast Fee</th>
            <th style="width:110px;" class="text-end">Cape Tennis Fee</th>
            <th style="width:110px;" class="text-end">Net to Event</th>
            <th style="width:80px;" class="text-center">Action</th>
          </tr>
        </thead>
        <tbody>
        @foreach($transactions as $tx)
          @php
            $payload = collect();
            $awaitingReconciliation = ($tx->subtype ?? null) === 'superseded_payfast_receipt';
            $netToEvent = $awaitingReconciliation ? 0 : $tx->net;

            if ($tx->type === 'payment' && isset($tx->order)) {
              $payload = collect([
                [
                  'mode'           => 'payment_summary',
                  'pf_payment_id'  => $tx->pf_payment_id ?? '—',
                  'entries'        => $tx->entryCount ?? 1,
                  'gross'          => number_format($tx->gross, 2),
                  'payfast_gross'  => number_format($tx->payfastGross ?? $tx->gross, 2),
                  'wallet_used'    => number_format($tx->walletUsed ?? 0, 2),
                  'pf_fee'         => number_format(abs($tx->fee), 2),
                  'cape_fee'       => number_format(abs($tx->capeFee), 2),
                  'net'            => number_format($netToEvent, 2),
                ]
              ])->merge(
                collect($tx->registrationDetails ?? collect($tx->order->items ?? [])->map(fn ($item) => [
                  'player' => trim(($item->player?->name ?? '') . ' ' . ($item->player?->surname ?? '')),
                  'category' => $item->category_event?->category?->name ?? '—',
                  'price' => $item->item_price ?? 0,
                ]))->map(fn ($item) => [
                  'mode'     => 'payment_item',
                  'player'   => $item['player'] ?? '—',
                  'category' => $item['category'] ?? '—',
                  'price'    => number_format($item['price'] ?? 0, 2),
                ])
              );
            }

            if ($tx->type === 'refund') {
              $refundInitiator = ($tx->refund_status ?? '') === 'completed'
                  ? (str_contains(strtolower($tx->method ?? ''), 'admin') ? 'Super-admin full refund (no handling fee)' : 'Player-initiated (' . $handlingFeePercent . '% handling fee deducted)')
                  : 'Pending';
              $payload = collect([[
                'mode'            => 'refund',
                'pf_payment_id'   => $tx->pf_payment_id ?? '—',
                'paid_at'         => optional($tx->paid_at)->format('Y-m-d'),
                'category'        => $tx->category ?? '—',
                'gross_original'  => number_format(abs($tx->gross), 2),
                'payfast_fee'     => number_format(abs($tx->fee), 2),
                'cape_fee'        => number_format(abs($tx->capeFee), 2),
                'refund_total'    => number_format(abs($tx->net), 2),
                'refund_method'   => $tx->method ?? '—',
                'refund_status'   => $tx->refund_status ?? '—',
                'initiator'       => $refundInitiator,
                'handling_fee'    => number_format($handlingFeeExample, 2),
                'handling_pct'    => $handlingFeePercent,
              ]]);
            }

            if ($tx->type === 'withdrawal') {
              $wDeadlinePassed = now()->gt($withdrawalDeadline);
              $payload = collect([[
                'mode'              => 'withdrawal',
                'withdrawn_at'      => \Carbon\Carbon::parse($tx->created_at)->format('Y-m-d H:i'),
                'category'          => $tx->category ?? '—',
                'original_paid'     => ($tx->original_amount_verified ?? true) ? 'R '.number_format($tx->original_gross ?? 0, 2) : 'Unverified',
                'withdrawal_deadline' => $withdrawalDeadline->format('d M Y H:i'),
                'deadline_passed'   => $wDeadlinePassed,
                'refund_status'     => 'No refund issued',
                'reason'            => $wDeadlinePassed ? 'Withdrawal after deadline' : 'Withdrawal before deadline',
                'review'            => $tx->original_amount_requires_review ?? false,
                'admin_can_refund'  => !($tx->original_amount_requires_review ?? false) && ($tx->original_gross ?? 0) > 0,
              ]]);
            }

            if ($tx->type === 'payout') {
              $payload = collect([[
                'mode'        => 'payout',
                'description' => $tx->description ?? '—',
                'reference'   => $tx->reference ?? '—',
                'amount'      => number_format(abs($tx->amount ?? $tx->gross), 2),
              ]]);
            }
          @endphp

          <tr class="{{ $tx->type === 'refund' ? 'refund-row' : ($tx->type === 'withdrawal' ? 'withdrawal-row text-muted' : ($tx->type === 'payout' ? 'payout-row' : '')) }}"
              @if($payload->count()) data-items='@json($payload)' @endif
              @if($tx->type === 'withdrawal') title="Withdrawn — no refund issued" @endif>

            <td class="dt-toggle">
              @if($payload->count())
                <i class="ti ti-chevron-right"></i>
              @endif
            </td>

            <td>{{ \Carbon\Carbon::parse($tx->created_at)->format('Y-m-d') }}</td>

            <td>
              @php
                $badgeClass = match($tx->type) {
                  'payment'    => 'bg-success',
                  'clothing_payment' => 'bg-primary',
                  'refund'     => 'bg-danger',
                  'withdrawal' => 'bg-secondary',
                  'payout'     => 'bg-info',
                  default      => 'bg-secondary',
                };
                $badgeLabel = match($tx->type) {
                  'clothing_payment' => 'Clothing received',
                  'refund'     => ($tx->refund_status ?? '') === 'completed' ? 'Refunded' : 'Refund pending',
                  'withdrawal' => 'Withdrawn',
                  default      => ucfirst($tx->type),
                };
              @endphp
              @if($awaitingReconciliation)
                <span class="badge bg-warning text-dark">{{ $tx->status_label }}</span>
              @else
                <span class="badge {{ $tx->type === 'refund' && ($tx->refund_status ?? '') !== 'completed' ? 'bg-warning text-dark' : $badgeClass }}">{{ $badgeLabel }}</span>
              @endif
              @if($tx->type === 'refund' && ($tx->refund_status ?? '') === 'pending')
                <span class="badge bg-warning text-dark ms-1"><i class="ti ti-clock me-1"></i>Bank Pending</span>
              @endif
            </td>

            <td class="{{ $payload->count() ? 'dt-toggle' : '' }}">
              <span class="{{ $payload->count() ? 'text-primary fw-semibold' : '' }}">{{ $tx->player ?? '—' }}</span>
              @if($payload->count())<small class="text-muted d-block">Click for transaction details</small>@endif
            </td>
            <td>
              @if($tx->type === 'withdrawal')
                <span class="text-muted small">No Refund
                  @if(now()->gt($withdrawalDeadline))
                    <i class="ti ti-clock-x ms-1 text-danger" title="After deadline"></i>
                  @else
                    <i class="ti ti-clock-check ms-1 text-secondary" title="Before deadline — no refund chosen"></i>
                  @endif
                </span>
              @elseif($tx->type === 'refund')
                @php
                  $isAdminRefund = str_contains(strtolower($tx->method ?? ''), 'admin') ||
                                   str_contains(strtolower($tx->method ?? ''), 'wallet') && ($tx->refund_fee ?? 0) == 0;
                @endphp
                <span class="small">
                  {{ ucfirst($tx->method ?? '—') }}
                  @if($isAdminRefund)
                    <i class="ti ti-shield-check ms-1 text-success" title="Admin full refund — no handling fee"></i>
                  @else
                    <i class="ti ti-percentage ms-1 text-warning" title="{{ $handlingFeePercent }}% handling fee deducted"></i>
                  @endif
                </span>
              @else
                {{ $tx->method }}
              @endif
            </td>

            <td class="text-end">
              @if($tx->type === 'withdrawal')
                @if(($tx->original_amount_verified ?? true) === false)
                  <span class="text-muted">Unverified</span>
                @elseif(($tx->original_gross ?? 0) > 0 || ($tx->original_amount_verified ?? false))
                  <span class="text-muted">R {{ number_format($tx->original_gross, 2) }}</span>
                @else
                  <span class="text-muted">—</span>
                @endif
              @elseif($tx->type === 'refund' || $tx->type === 'payout')
                − R {{ number_format(abs($tx->gross), 2) }}
              @else
                R {{ number_format($tx->gross, 2) }}
              @endif
            </td>

            <td class="text-end {{ $tx->fee >= 0 ? 'text-success' : 'text-warning' }}">
              @if($tx->fee != 0)
                {{ $tx->fee > 0 ? '+ ' : '− ' }} R {{ number_format(abs($tx->fee), 2) }}
              @else —
              @endif
            </td>

            <td class="text-end {{ $tx->capeFee >= 0 ? 'text-success' : 'text-danger' }}">
              @if($tx->capeFee != 0)
                {{ $tx->capeFee > 0 ? '+ ' : '− ' }} R {{ number_format(abs($tx->capeFee), 2) }}
              @else —
              @endif
            </td>

            <td class="text-end {{ $netToEvent < 0 ? 'text-danger' : 'text-success' }}">
              {{ $netToEvent < 0 ? '− ' : '' }} R {{ number_format(abs($netToEvent), 2) }}
            </td>
            <td class="text-center">
              @if($tx->original_amount_requires_review ?? false)
                <span class="text-muted small">Review payment</span>
              @elseif($tx->type === 'withdrawal' && ($tx->original_gross ?? 0) > 0 && ($tx->cer_id ?? null))
                <button type="button"
                        class="btn btn-xs btn-outline-warning py-0 px-1"
                        data-bs-toggle="modal"
                        data-bs-target="#fullRefundModal"
                        data-player="{{ $tx->player }}"
                        data-amount="{{ $tx->original_gross }}"
                        data-route="{{ route('superadmin.finances.full-refund.registration', [$event, $tx->cer_id]) }}"
                        title="Issue refund for this withdrawal">
                  <i class="ti ti-cash-banknote" style="font-size:.85rem;"></i>
                </button>
              @endif
            </td>
          </tr>
        @endforeach
        </tbody>
        <tfoot class="table-light fw-bold">
          <tr>
            <td colspan="5" class="text-end">Registration totals (clothing reconciled separately)</td>
            <td class="text-end">R {{ number_format($totalGross, 2) }}</td>
            <td class="text-end text-warning">− R {{ number_format(abs($totalPayfastFees), 2) }}</td>
            <td class="text-end text-danger">− R {{ number_format(abs($totalCapeTennisFees), 2) }}</td>
            <td class="text-end {{ $netTournamentIncome < 0 ? 'text-danger' : 'text-success' }}">R {{ number_format($netTournamentIncome, 2) }}</td>
            <td></td>
          </tr>
          @if($totalPaidOut > 0)
          <tr class="payout-row">
            <td colspan="5" class="text-end">Total Paid Out to Convenors</td>
            <td class="text-end text-danger" colspan="3">− R {{ number_format($totalPaidOut, 2) }}</td>
            <td class="text-end text-danger">− R {{ number_format($totalPaidOut, 2) }}</td>
            <td></td>
          </tr>
          <tr>
            <td colspan="5" class="text-end fw-bold">Registration balance</td>
            <td colspan="4" class="text-end fw-bold {{ $balance < 0 ? 'text-danger' : 'text-success' }}">R {{ number_format($balance, 2) }}</td>
            <td></td>
          </tr>
          @endif
        </tfoot>
      </table>
        </div>
      </div>
    </div>{{-- /pane-transactions --}}

    {{-- PAYOUTS PANE --}}
    <div class="tab-pane fade{{ $showPayouts ? ' show active' : '' }}" id="pane-payouts" role="tabpanel">
      @include('backend.event.partials.clothing-settlements')
      <div class="card border-0 mb-0 rounded-0" id="registration-payment" style="scroll-margin-top: 7rem">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5 class="mb-0"><i class="ti ti-cash-banknote me-2 text-info"></i>Registration convenor payouts</h5>
          <button class="btn btn-success btn-sm" data-bs-toggle="collapse" data-bs-target="#payoutFormCollapse" aria-controls="payoutFormCollapse" aria-expanded="{{ $showPayouts ? 'true' : 'false' }}">
            <i class="ti ti-plus me-1"></i>Add Payout
          </button>
        </div>

    {{-- ADD PAYOUT FORM --}}
    <div class="collapse {{ $showPayouts ? 'show' : '' }}" id="payoutFormCollapse">
      <div class="card-body border-bottom bg-light">
        <form method="POST" action="{{ route('superadmin.finances.payout.store', $event) }}">
          @csrf
          <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) \Illuminate\Support\Str::uuid()) }}">
          <p class="mb-1 fw-semibold">{{ $event->name }} · Registration balance R {{ number_format($balance, 2) }}</p>
          <p class="small text-muted">Record a payout already made. Saving this evidence does not transfer money.</p>
          @if($quickPayment)
            <p class="small">Choose an assigned director or event admin. You can select yourself only if assigned. The event balance is not a personal entitlement.</p>
          @endif
          <div class="row g-3">
            <div class="col-md-6">
              <label for="payoutRecipient" class="form-label">Recipient</label>
              <select id="payoutRecipient" class="form-select" required>
                <option value="">— Select recipient —</option>
                @foreach($convenors as $c)
                  <option value="convenor:{{ $c->id }}"
                          data-convenor-id="{{ $c->id }}"
                          data-recipient-user-id="{{ $c->user_id }}"
                          data-recipient-name=""
                          @selected((string) $selectedConvenor === (string) $c->id)>
                    {{ $c->user->name ?? 'Unknown' }} (Convenor{{ $c->role ? ' · '.ucfirst($c->role) : '' }}){{ $c->user_id == auth()->id() ? ' · You' : '' }}
                  </option>
                @endforeach
                @foreach($eventAdmins->reject(fn ($admin) => $convenors->contains('user_id', $admin->id)) as $admin)
                  <option value="admin:{{ $admin->id }}"
                          data-convenor-id=""
                          data-recipient-user-id="{{ $admin->id }}"
                          data-recipient-name="{{ $admin->name }}"
                          @selected($selectedAdmin?->is($admin))>
                    {{ $admin->name }} (Event admin){{ $admin->id == auth()->id() ? ' · You' : '' }}
                  </option>
                @endforeach
              </select>
              <input type="hidden" id="payoutConvenorId" name="convenor_id" value="{{ $selectedConvenor }}">
              <input type="hidden" id="payoutRecipientName" name="recipient_name" value="{{ $selectedAdmin?->name }}">
              <input type="hidden" id="payoutRecipientUserId" name="recipient_user_id" value="{{ $convenors->firstWhere('id', $selectedConvenor)?->user_id ?? $selectedAdmin?->id }}">
            </div>
            <div class="col-md-2">
              <label for="admin-field-1" class="form-label">Amount (R) <span class="text-danger">*</span></label>
              <input id="admin-field-1" type="number" name="amount" step="0.01" min="0.01" max="99999999.99" class="form-control"
                     value="{{ old('amount', !$quickPayment && $defaultPayoutAmount > 0 ? number_format($defaultPayoutAmount, 2, '.', '') : '') }}" required>
            </div>
            <div class="col-md-2">
              <label for="admin-field-2" class="form-label">Payment Method <span class="text-danger">*</span></label>
              <select id="admin-field-2" name="payment_method" class="form-select" required>
                <option value="bank_transfer" @selected(old('payment_method', 'bank_transfer') === 'bank_transfer')>Bank Transfer</option>
                <option value="cash" @selected(old('payment_method') === 'cash')>Cash</option>
                <option value="eft" @selected(old('payment_method') === 'eft')>EFT</option>
                <option value="other" @selected(old('payment_method') === 'other')>Other</option>
              </select>
            </div>
            <div class="col-md-2">
              <label for="admin-field-3" class="form-label">Date</label>
              <input id="admin-field-3" type="date" name="paid_at" class="form-control" value="{{ old('paid_at', now()->format('Y-m-d')) }}" required>
            </div>
            <div class="col-md-4">
              <label for="admin-field-4" class="form-label">Description</label>
              <input id="admin-field-4" type="text" name="description" class="form-control" value="{{ old('description', 'Entry fees') }}">
            </div>
            <div class="col-md-3">
              <label for="admin-field-5" class="form-label">Reference / Proof</label>
              <input id="admin-field-5" type="text" name="reference" class="form-control" placeholder="e.g. EFT#12345" value="{{ old('reference') }}">
            </div>
            <div class="col-12">
              <button type="submit" class="btn btn-success">
                <i class="ti ti-check me-1"></i>Save Payout
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>

    {{-- PAYOUTS TABLE --}}
    <div class="table-responsive">
      <table class="table table-sm mb-0" id="registration-payout-table">
        <thead class="table-light">
          <tr>
            <th>Date</th>
            <th>Recipient</th>
            <th>Method</th>
            <th>Reference</th>
            <th>Description</th>
            <th class="text-end">Amount</th>
            <th>Paid By</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          @forelse($payoutModels as $payout)
            <tr>
              <td>{{ optional($payout->paid_at)->format('Y-m-d') ?? '—' }}</td>
              <td class="fw-semibold">{{ $payout->recipient_name ?? $payout->convenor?->user?->name ?? '—' }}</td>
              <td>{{ ucfirst(str_replace('_', ' ', $payout->payment_method)) }}</td>
              <td><code>{{ $payout->reference ?? '—' }}</code></td>
              <td>{{ $payout->description ?? '—' }}
                @if($payout->reversal_of_id)
                  <small class="d-block text-muted">{{ $payout->reversal_reason }}</small>
                @endif
              </td>
              <td class="text-end text-danger fw-bold">R {{ number_format($payout->amount, 2) }}</td>
              <td>{{ optional($payout->paidByUser)->name ?? '—' }}</td>
              <td>
                @if($payout->reversal)
                  <span class="badge bg-label-secondary">Corrected by #{{ $payout->reversal->id }}</span>
                @elseif(in_array($payout->purpose, [null, '', 'registration_payout'], true) && !$payout->settlement_details && $payout->amount > 0)
                  <details class="payout-correction">
                    <summary class="text-danger">Correct incorrect record</summary>
                    <form method="POST" action="{{ route('superadmin.finances.payout.destroy', $payout) }}">
                      @csrf @method('DELETE')
                      <p class="small">This appends an opposite accounting entry and keeps the original. It does not return money or reverse a bank transfer. Use only for an incorrectly recorded payout.</p>
                      <label class="form-label" for="payout-reason-{{ $payout->id }}">Correction reason</label>
                      <textarea id="payout-reason-{{ $payout->id }}" name="reason" class="form-control" minlength="5" maxlength="1000" required></textarea>
                      <label class="form-check mt-2"><input class="form-check-input" type="checkbox" name="confirm" value="1" required><span class="form-check-label">I confirm this payout record is incorrect.</span></label>
                      <button type="submit" class="btn btn-sm btn-outline-danger">Record accounting correction</button>
                    </form>
                  </details>
                @else
                  <span class="small text-muted">Immutable record</span>
                @endif
              </td>
            </tr>
          @empty
            <tr>
              <td colspan="8" class="text-center text-muted py-3">No payouts recorded yet.</td>
            </tr>
          @endforelse
        </tbody>
        @if($payoutModels->count())
          <tfoot class="table-light fw-bold">
            <tr>
              <td colspan="5">Total Paid Out</td>
              <td class="text-end text-danger">R {{ number_format($totalPaidOut, 2) }}</td>
              <td colspan="2"></td>
            </tr>
          </tfoot>
        @endif
      </table>
      </div>{{-- /table-responsive --}}
      </div>{{-- /card --}}
    </div>{{-- /pane-payouts --}}

    {{-- REFUNDS PANE --}}
    @if($eligibleForRefund->count() || $eligibleTeamOrders->count())
    <div class="tab-pane fade" id="pane-refunds" role="tabpanel">
      <div class="card border-0 mb-0 rounded-0">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5 class="mb-0">
            <i class="ti ti-receipt-refund me-2 text-warning"></i>
            Full Player Refunds
            <span class="badge bg-warning text-dark ms-2">{{ $eligibleForRefund->count() + $eligibleTeamOrders->count() }}</span>
          </h5>
          <button class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse" data-bs-target="#fullRefundCollapse">
            <i class="ti ti-chevron-down me-1"></i>Show / Hide
          </button>
        </div>

        <div class="collapse show" id="fullRefundCollapse">
          <div class="card-body pb-1">
            <p class="text-muted small mb-3">
              Issue a <strong>full refund (no handling fee deducted)</strong> to a player's wallet or via bank transfer.
              Normal player-initiated refunds deduct a handling fee; this option bypasses that fee.
            </p>
            <div class="input-group input-group-sm" style="max-width:320px;">
              <span class="input-group-text"><i class="ti ti-search"></i></span>
              <input type="text" id="fullRefundSearch" class="form-control" placeholder="Search player or category…">
            </div>
          </div>

          <div class="table-responsive">
        <table class="table table-sm mb-0" id="fullRefundTable">
          <thead class="table-light">
            <tr>
              <th>Player(s)</th>
              <th>Category</th>
              <th>Status</th>
              <th class="text-end">Amount Paid</th>
              <th class="text-end">Refund Status</th>
              <th></th>
            </tr>
          </thead>
          <tbody>

            {{-- Individual registrations --}}
            @php
              $withdrawals = $transactions->where('type', 'withdrawal')->whereNotNull('cer_id')->keyBy('cer_id');
            @endphp
            @foreach($eligibleForRefund as $reg)
              @php
                $withdrawal = $withdrawals->get($reg->id);
                $missingWithdrawal = $reg->status === 'withdrawn' && !$withdrawal;
                $payment = $reg->status === 'withdrawn' ? [] : $reg->paymentInfo();
                $refundGross = $withdrawal->original_gross ?? round(($payment['gross'] ?? 0) + ($payment['wallet_paid'] ?? 0), 2);
              @endphp
              <tr>
                <td class="fw-semibold">{{ $reg->display_name }}</td>
                <td>{{ optional($reg->categoryEvent->category)->name ?? '—' }}</td>
                <td>
                  @if($reg->status === 'withdrawn')
                    <span class="badge bg-secondary">Withdrawn</span>
                  @else
                    <span class="badge bg-success">Active</span>
                  @endif
                </td>
                <td class="text-end">{{ !$missingWithdrawal && ($withdrawal->original_amount_verified ?? true) ? 'R '.number_format($refundGross, 2) : 'Unverified' }}</td>
                <td class="text-end">
                  @if($reg->refund_status === 'pending')
                    <span class="badge bg-warning text-dark">Pending</span>
                  @else
                    <span class="badge bg-light text-muted border">None</span>
                  @endif
                </td>
                <td class="text-end">
                  @if($missingWithdrawal || ($withdrawal->original_amount_requires_review ?? false))
                    <span class="text-muted">Review payment</span>
                  @elseif($withdrawal && $refundGross <= 0)
                    <span class="text-muted">No charge</span>
                  @else
                  <button type="button"
                          class="btn btn-sm btn-outline-warning"
                          data-bs-toggle="modal"
                          data-bs-target="#fullRefundModal"
                          data-player="{{ $reg->display_name }}"
                          data-amount="{{ number_format($refundGross, 2, '.', '') }}"
                          data-route="{{ route('superadmin.finances.full-refund.registration', [$event, $reg]) }}">
                    <i class="ti ti-cash-banknote me-1"></i>Full Refund
                  </button>
                  @endif
                </td>
              </tr>
            @endforeach

            {{-- Team payment orders --}}
            @foreach($eligibleTeamOrders as $order)
              <tr>
                <td class="fw-semibold">{{ optional($order->player)->full_name ?? '—' }}</td>
                <td><span class="badge bg-info">Team</span></td>
                <td><span class="badge bg-success">Active</span></td>
                <td class="text-end">R {{ number_format($order->total_amount, 2) }}</td>
                <td class="text-end">
                  @if($order->refund_status === 'pending')
                    <span class="badge bg-warning text-dark">Pending</span>
                  @else
                    <span class="badge bg-light text-muted border">None</span>
                  @endif
                </td>
                <td class="text-end">
                  <button type="button"
                          class="btn btn-sm btn-outline-warning"
                          data-bs-toggle="modal"
                          data-bs-target="#fullRefundModal"
                          data-player="{{ optional($order->player)->full_name ?? '—' }}"
                          data-amount="{{ number_format($order->total_amount, 2) }}"
                          data-route="{{ route('superadmin.finances.full-refund.team', [$event, $order]) }}">
                    <i class="ti ti-cash-banknote me-1"></i>Full Refund
                  </button>
                </td>
              </tr>
            @endforeach

          </tbody>
        </table>
          </div>{{-- /table-responsive --}}
        </div>{{-- /collapse --}}
      </div>{{-- /card --}}
    </div>{{-- /pane-refunds --}}
    @endif

  </div>{{-- /tab-content --}}

  {{-- FULL REFUND MODAL --}}
  <div class="modal fade" id="fullRefundModal" tabindex="-1" aria-labelledby="fullRefundModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form id="fullRefundForm" method="POST" action="">
          @csrf
          <input type="hidden" name="percentage" id="modalPercentageInput" value="0">
          <input type="hidden" name="preview_token" id="refundPreviewToken">
          <div class="modal-header">
            <h5 class="modal-title" id="fullRefundModalLabel">
              <i class="ti ti-receipt-refund me-2 text-warning"></i>Issue Full Refund
            </h5>
            <button type="button" class="btn-close" aria-label="Close" data-bs-dismiss="modal"></button>
          </div>

          <div class="modal-body">
            <div class="alert alert-warning d-flex align-items-center gap-2 mb-3" id="modalAlertBox">
              <i class="ti ti-alert-triangle fs-5"></i>
              <span id="modalAlertText">This will refund the <strong>full amount</strong> — no handling fee will be deducted.</span>
            </div>

            <dl class="row mb-3">
              <dt class="col-sm-4">Player</dt>
              <dd class="col-sm-8 fw-semibold" id="modalPlayerName">—</dd>
              <dt class="col-sm-4">Original Amount</dt>
              <dd class="col-sm-8 fw-semibold" id="modalOriginalAmount">R 0.00</dd>
              <dt class="col-sm-4">Refund Amount</dt>
              <dd class="col-sm-8">
                <span class="fs-5 text-success fw-bold">R <span id="modalAmount">0.00</span></span>
                <small class="text-muted d-block" id="modalAmountNote">No handling fee deducted</small>
              </dd>
            </dl>

            <hr>

            {{-- Optional percentage deduction --}}
            <div class="mb-3">
              <div class="form-check form-switch mb-2">
                <input class="form-check-input" type="checkbox" id="enablePercentage" role="switch">
                <label class="form-check-label fw-semibold" for="enablePercentage">
                  Deduct a percentage (cancellation / handling fee)
                </label>
              </div>
              <div id="percentageField" class="d-none mt-2">
                <label for="percentageRange" class="form-label">
                  Deduction: <strong><span id="percentageDisplay">0</span>%</strong>
                  <span class="text-muted ms-2">( − R <span id="modalFeeAmount">0.00</span> )</span>
                </label>
                <input type="range" class="form-range" id="percentageRange" min="0" max="100" step="1" value="0">
                <div class="d-flex justify-content-between">
                  <small class="text-muted">0%</small>
                  <small class="text-muted">25%</small>
                  <small class="text-muted">50%</small>
                  <small class="text-muted">75%</small>
                  <small class="text-muted">100%</small>
                </div>
              </div>
            </div>

            <hr>

            <div class="mb-3">
              <label class="form-label fw-semibold">Refund Method <span class="text-danger">*</span></label>

              <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="method" id="methodWallet" value="wallet" required>
                <label class="form-check-label" for="methodWallet">
                  <i class="ti ti-wallet me-1 text-success"></i>
                  <strong>Wallet</strong> — instant credit to the payer's Cape Tennis wallet
                </label>
              </div>

              <div class="form-check">
                <input class="form-check-input" type="radio" name="method" id="methodBank" value="bank">
                <label class="form-check-label" for="methodBank">
                  <i class="ti ti-building-bank me-1 text-primary"></i>
                  <strong>Bank Transfer</strong> — marked as pending; process payment manually (or via PayFast if applicable)
                </label>
              </div>
            </div>
            <div id="walletRefundEmail" class="d-none">
              <label for="refundReason" class="form-label fw-semibold">Reason for refund</label>
              <textarea name="reason" id="refundReason" class="form-control mb-2" maxlength="2000" rows="3"></textarea>
              <button type="button" id="previewRefundEmail" class="btn btn-outline-primary mb-2">Preview refund and email</button>
              <div id="refundPreviewStatus" class="small mb-2" role="status"></div>
              <div id="refundRecipients" class="small mb-2 text-break"></div>
              <iframe id="refundEmailFrame" title="Refund confirmation email preview" class="w-100 border d-none" sandbox="" style="height: 350px"></iframe>
              <div class="form-check mt-2">
                <input type="checkbox" id="confirmRefundEmail" class="form-check-input">
                <label for="confirmRefundEmail" class="form-check-label">I checked the amount, reason and email recipients.</label>
              </div>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" id="fullRefundSubmit" class="btn btn-warning fw-semibold">
              <i class="ti ti-cash-banknote me-1"></i><span id="fullRefundSubmitLabel">Confirm Full Refund</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

</div>

</div>
@endsection

@section('vendor-script')
<script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
@endsection

@section('page-script')
@include('backend.event.partials.clothing-settlement-script')
<script>
$(function () {
  const table = $('#txTable').DataTable({
    order: [[1, 'desc']],
    columnDefs: [{ orderable: false, targets: [0, 9] }],
    autoWidth: false,
    scrollX: true
  });

  function renderItems(items) {
    if (!items.length) return '';

    if (items[0].mode === 'refund') {
      const r = items[0];
      const handlingRow = parseFloat(r.payfast_fee) > 0 || r.initiator.includes('handling')
        ? `<tr><th>Handling Fee (${r.handling_pct}%)</th><td class="text-warning">− R ${r.handling_fee}</td></tr>`
        : `<tr><th>Handling Fee</th><td class="text-success">None (admin full refund)</td></tr>`;
      const statusBadge = r.refund_status === 'completed'
        ? `<span class="badge bg-success">Completed</span>`
        : `<span class="badge bg-warning text-dark">Pending</span>`;
      return `<table class="table table-sm mb-0 child-table">
        <tbody>
          <tr><th>Initiator</th><td>${r.initiator}</td></tr>
          <tr><th>Status</th><td>${statusBadge}</td></tr>
          <tr><th>Method</th><td>${r.refund_method}</td></tr>
          <tr><th>PayFast ID</th><td><code>${r.pf_payment_id}</code></td></tr>
          <tr><th>Original Payment Date</th><td>${r.paid_at}</td></tr>
          <tr><th>Category</th><td>${r.category}</td></tr>
          <tr><th>Gross Paid</th><td>R ${r.gross_original}</td></tr>
          ${handlingRow}
          <tr><th>PayFast Fee (recovered)</th><td>R ${r.payfast_fee}</td></tr>
          <tr><th>Cape Tennis Fee (recovered)</th><td>R ${r.cape_fee}</td></tr>
          <tr class="fw-bold text-danger"><th>${r.refund_status === 'completed' ? 'Total Refunded to Player' : 'Refund Amount Pending'}</th><td>R ${r.refund_total}</td></tr>
        </tbody></table>`;
    }

    if (items[0].mode === 'withdrawal') {
      const w = items[0];
      const deadlineBadge = w.deadline_passed
        ? `<span class="badge bg-danger">After deadline</span>`
        : `<span class="badge bg-secondary">Before deadline — no refund chosen / admin withdrawal</span>`;
      const adminRefundHint = w.review
        ? `<tr><th>Payment review</th><td>Reconcile the original payment before refunding.</td></tr>`
        : w.admin_can_refund
        ? `<tr><th>Super-admin Action</th><td><span class="badge bg-warning text-dark">Use the Refund button on this row to issue a full refund</span></td></tr>`
        : `<tr><th>Super-admin Action</th><td class="text-muted">No payment on file — nothing to refund</td></tr>`;
      return `<table class="table table-sm mb-0 child-table">
        <tbody>
          <tr><th>Withdrawn At</th><td>${w.withdrawn_at}</td></tr>
          <tr><th>Category</th><td>${w.category}</td></tr>
          <tr><th>Original Amount Paid</th><td>${w.original_paid}</td></tr>
          <tr><th>Withdrawal Deadline</th><td>${w.withdrawal_deadline}</td></tr>
          <tr><th>Deadline Status</th><td>${deadlineBadge}</td></tr>
          <tr><th>Refund Status</th><td class="text-muted">${w.refund_status}</td></tr>
          <tr><th>Reason</th><td>${w.reason}</td></tr>
          ${adminRefundHint}
        </tbody></table>`;
    }

    if (items[0].mode === 'payout') {
      const p = items[0];
      return `<table class="table table-sm mb-0 child-table">
        <tbody>
          <tr><th>Description</th><td>${p.description}</td></tr>
          <tr><th>Reference</th><td><code>${p.reference}</code></td></tr>
          <tr class="fw-bold text-info"><th>Amount Paid Out</th><td>R ${p.amount}</td></tr>
        </tbody></table>`;
    }

    if (items[0].mode === 'payment_summary') {
      const s = items[0];
      const players = items.filter(i => i.mode === 'payment_item');

      const walletRow = parseFloat(s.wallet_used) > 0
        ? `<tr><th>Wallet Credit Applied</th><td class="text-info">R ${s.wallet_used}</td></tr>
           <tr><th>PayFast Amount</th><td>R ${s.payfast_gross}</td></tr>`
        : '';

      let html = `<table class="table table-sm mb-0 child-table">
        <tbody>
          <tr><th>PayFast Reference</th><td><code>${s.pf_payment_id}</code></td></tr>
          <tr><th>Entries</th><td>${s.entries}</td></tr>
          <tr><th>Gross Paid</th><td>R ${s.gross}</td></tr>
          ${walletRow}
          <tr><th>PayFast Fee</th><td class="text-danger">− R ${s.pf_fee}</td></tr>
          <tr><th>Cape Tennis Fee</th><td class="text-danger">− R ${s.cape_fee}</td></tr>
          <tr class="fw-bold text-success"><th>Net to Event</th><td>R ${s.net}</td></tr>
        </tbody></table>`;

      if (players.length) {
        html += `<table class="table table-sm mb-0 child-table mt-2">
          <thead><tr><th>Player</th><th>Category</th><th class="text-end">Entry Price</th></tr></thead>
          <tbody>`;
        players.forEach(p => {
          html += `<tr><td>${p.player || '—'}</td><td>${p.category || '—'}</td><td class="text-end">R ${p.price}</td></tr>`;
        });
        html += `</tbody></table>`;
      }
      return html;
    }
    return '';
  }

  $('#txTable tbody').on('click', 'td.dt-toggle', function () {
    const tr = $(this).closest('tr');
    const row = table.row(tr);
    const items = tr.data('items') || [];
    if (!items.length) return;
    row.child.isShown()
      ? (row.child.hide(), tr.removeClass('shown'))
      : (row.child(renderItems(items)).show(), tr.addClass('shown'));
  });
});

// Full Player Refunds search filter
const payoutRecipient = document.getElementById('payoutRecipient');
if (payoutRecipient) {
  const syncPayoutRecipient = () => {
    const option = payoutRecipient.options[payoutRecipient.selectedIndex];
    document.getElementById('payoutConvenorId').value = option?.dataset.convenorId || '';
    document.getElementById('payoutRecipientName').value = option?.dataset.recipientName || '';
    document.getElementById('payoutRecipientUserId').value = option?.dataset.recipientUserId || '';
  };

  payoutRecipient.addEventListener('change', syncPayoutRecipient);
  syncPayoutRecipient();
}

// Full Player Refunds search filter
const fullRefundSearch = document.getElementById('fullRefundSearch');
if (fullRefundSearch) {
  fullRefundSearch.addEventListener('input', function () {
    const term = this.value.toLowerCase().trim();
    document.querySelectorAll('#fullRefundTable tbody tr').forEach(function (row) {
      const text = row.textContent.toLowerCase();
      row.style.display = term === '' || text.includes(term) ? '' : 'none';
    });
  });
}

// Full Refund Modal: populate form action and display fields from button data attributes
const fullRefundModal = document.getElementById('fullRefundModal');
if (fullRefundModal) {
  let modalGrossAmount = 0;
  let individualRefund = false;
  let previewRevision = 0;
  const form = document.getElementById('fullRefundForm');
  const reason = document.getElementById('refundReason');
  const token = document.getElementById('refundPreviewToken');
  const confirmed = document.getElementById('confirmRefundEmail');
  function invalidatePreview() {
    previewRevision++;
    token.value = '';
    confirmed.checked = false;
    document.getElementById('refundEmailFrame').classList.add('d-none');
    document.getElementById('refundRecipients').textContent = '';
    document.getElementById('refundPreviewStatus').textContent = '';
  }
  function walletEmailState() {
    const active = individualRefund && document.getElementById('methodWallet').checked;
    document.getElementById('walletRefundEmail').classList.toggle('d-none', !active);
    reason.required = active;
    document.getElementById('fullRefundSubmit').disabled = active && (!token.value || !confirmed.checked);
  }
  reason.addEventListener('input', () => { invalidatePreview(); walletEmailState(); });
  confirmed.addEventListener('change', walletEmailState);
  fullRefundModal.querySelectorAll('input[name="method"]').forEach(input => input.addEventListener('change', walletEmailState));
  document.getElementById('previewRefundEmail').addEventListener('click', async function () {
    if (!reason.reportValidity()) return;
    invalidatePreview();
    const revision = previewRevision;
    walletEmailState();
    this.disabled = true;
    try {
      const url = new URL(form.action + '/preview', window.location.origin);
      const response = await fetch(url, {
        method: 'POST',
        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value },
        body: JSON.stringify({ reason: reason.value, percentage: document.getElementById('modalPercentageInput').value })
      });
      const data = await response.json();
      if (revision !== previewRevision) return;
      if (!response.ok) throw new Error(Object.values(data.errors || {}).flat().join(' ') || 'Unable to preview refund.');
      token.value = data.token;
      document.getElementById('refundRecipients').textContent = 'To: ' + data.to + ' | CC: ' + data.cc.join(', ') + ' | Reply-To: ' + data.reply_to.join(', ') + ' | Wallet credit: R' + Number(data.net).toFixed(2);
      const frame = document.getElementById('refundEmailFrame');
      frame.srcdoc = data.html;
      frame.classList.remove('d-none');
      document.getElementById('refundPreviewStatus').textContent = 'Review the email below. It will be queued after the wallet credit succeeds.';
    } catch (error) {
      if (revision === previewRevision) document.getElementById('refundPreviewStatus').textContent = error.message;
    } finally {
      this.disabled = false;
      walletEmailState();
    }
  });

  function updateRefundDisplay(percentage) {
    invalidatePreview();
    const fee = Math.round(modalGrossAmount * (percentage / 100) * 100) / 100;
    const net = Math.round((modalGrossAmount - fee) * 100) / 100;

    document.getElementById('modalAmount').textContent = net.toFixed(2);
    document.getElementById('modalFeeAmount').textContent = fee.toFixed(2);
    document.getElementById('percentageDisplay').textContent = percentage;
    document.getElementById('modalPercentageInput').value = percentage;
    walletEmailState();

    if (percentage > 0) {
      document.getElementById('modalAmountNote').textContent = percentage + '% deducted (R ' + fee.toFixed(2) + ' handling fee)';
      document.getElementById('modalAlertText').innerHTML = 'A <strong>' + percentage + '% handling fee</strong> will be deducted — player receives <strong>R ' + net.toFixed(2) + '</strong>.';
      document.getElementById('modalAlertBox').classList.remove('alert-warning');
      document.getElementById('modalAlertBox').classList.add('alert-info');
      document.getElementById('fullRefundSubmitLabel').textContent = 'Confirm Partial Refund (' + percentage + '% deducted)';
    } else {
      document.getElementById('modalAmountNote').textContent = 'No handling fee deducted';
      document.getElementById('modalAlertText').innerHTML = 'This will refund the <strong>full amount</strong> — no handling fee will be deducted.';
      document.getElementById('modalAlertBox').classList.remove('alert-info');
      document.getElementById('modalAlertBox').classList.add('alert-warning');
      document.getElementById('fullRefundSubmitLabel').textContent = 'Confirm Full Refund';
    }
  }

  fullRefundModal.addEventListener('show.bs.modal', function (event) {
    const btn = event.relatedTarget;
    const rawAmount = parseFloat((btn.dataset.amount || '0').replace(/[^0-9.]/g, ''));
    modalGrossAmount = isNaN(rawAmount) ? 0 : rawAmount;

    document.getElementById('modalPlayerName').textContent = btn.dataset.player || '—';
    document.getElementById('modalOriginalAmount').textContent = 'R ' + modalGrossAmount.toFixed(2);
    document.getElementById('fullRefundForm').action = btn.dataset.route || '';
    individualRefund = form.action.includes('/registration/');
    reason.value = '';
    invalidatePreview();

    // Reset percentage controls
    document.getElementById('enablePercentage').checked = false;
    document.getElementById('percentageField').classList.add('d-none');
    document.getElementById('percentageRange').value = 0;
    updateRefundDisplay(0);

    // Reset radio buttons and re-enable submit button on each open
    fullRefundModal.querySelectorAll('input[name="method"]').forEach(r => r.checked = false);
    document.getElementById('fullRefundSubmit').disabled = false;
    walletEmailState();
  });

  document.getElementById('enablePercentage').addEventListener('change', function () {
    const field = document.getElementById('percentageField');
    if (this.checked) {
      field.classList.remove('d-none');
    } else {
      field.classList.add('d-none');
      document.getElementById('percentageRange').value = 0;
      updateRefundDisplay(0);
    }
  });

  document.getElementById('percentageRange').addEventListener('input', function () {
    updateRefundDisplay(parseInt(this.value, 10));
  });

  document.getElementById('fullRefundForm').addEventListener('submit', function (event) {
    if (individualRefund && document.getElementById('methodWallet').checked && (!token.value || !confirmed.checked)) {
      event.preventDefault();
      walletEmailState();
      return;
    }
    document.getElementById('fullRefundSubmit').disabled = true;
  });
}
</script>
@endsection
