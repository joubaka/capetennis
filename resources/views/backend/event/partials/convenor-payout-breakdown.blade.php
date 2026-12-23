  @if($recon->isEmpty() && $netProfit > 0)
  <section class="card mb-4"><div class="card-body"><h5>Unallocated tournament profit</h5><p>Allocated profit: R 0.00 · Unallocated profit: R {{ number_format($netProfit, 2) }}. Configure director shares in Settings → Event directors.</p></div></section>
  @endif
  @if($recon->count())
  <section class="card mb-4 no-print" id="finance-convenor-payouts" aria-labelledby="convenor-payout-title">
    <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
      <h5 class="mb-0" id="convenor-payout-title"><i class="ti ti-cash me-2"></i>Tournament director balances</h5>
      <small class="text-muted">Registration {{ $netProfit >= 0 ? 'profit' : 'loss' }}: <strong class="{{ $netProfit >= 0 ? 'text-success' : 'text-danger' }}">R {{ number_format(abs($netProfit), 2) }}</strong></small>
    </div>
    <div class="card-body">
      @if(isset($totalGross, $grandTotalIncome, $totalSystemFees, $totalExpenses, $registrationReceipts))
      @php
        $otherIncomeAdjustments = round($grandTotalIncome - ($totalGross - $totalSystemFees - $registrationReceipts['totals']['completed_refund_net']), 2);
      @endphp
      <h6>Tournament income breakdown</h6>
      <div class="table-responsive mb-3"><table class="table table-sm mb-0" aria-label="Tournament income summary"><tbody>
        <tr><th scope="row">Gross registration receipts (including held funds)</th><td class="text-end text-nowrap">R {{ number_format($totalGross, 2) }}</td></tr>
        <tr><th scope="row">System fees</th><td class="text-end text-nowrap">− R {{ number_format($totalSystemFees, 2) }}</td></tr>
        <tr><th scope="row">Completed registration refunds</th><td class="text-end text-nowrap">− R {{ number_format($registrationReceipts['totals']['completed_refund_net'], 2) }}</td></tr>
        @if($otherIncomeAdjustments !== 0.0)<tr><th scope="row">Held funds / other ledger adjustments</th><td class="text-end text-nowrap">{{ $otherIncomeAdjustments < 0 ? '−' : '+' }} R {{ number_format(abs($otherIncomeAdjustments), 2) }}</td></tr>@endif
        <tr class="fw-bold"><th scope="row">Net tournament income</th><td class="text-end text-nowrap">R {{ number_format($grandTotalIncome, 2) }}</td></tr>
        <tr><th scope="row">Tournament expenses</th><td class="text-end text-nowrap">− R {{ number_format($totalExpenses, 2) }}</td></tr>
        <tr class="fw-bold"><th scope="row">Tournament profit / loss</th><td class="text-end text-nowrap">R {{ number_format($netProfit, 2) }}</td></tr>
        <tr class="text-muted"><th scope="row">Pending registration refunds (liability)</th><td class="text-end text-nowrap">R {{ number_format($registrationReceipts['totals']['pending_refund_net'], 2) }}</td></tr>
      </tbody></table></div>
      @endif
      @php
        $shareSummary = $profitAllocationSummary ?? \App\Domain\Finance\Services\EventProfitAllocation::summary($recon->pluck('convenor'), $netProfit);
      @endphp
      <table class="table table-sm small mb-3" aria-label="Profit allocation totals"><tbody><tr><th scope="row">Allocated profit</th><td class="text-end text-nowrap">R {{ number_format($shareSummary['allocated_cents'] / 100, 2) }}</td></tr><tr><th scope="row">Unallocated profit</th><td class="text-end text-nowrap">R {{ number_format(max(0, $shareSummary['unallocated_cents']) / 100, 2) }}</td></tr></tbody></table>
      @if($shareSummary['over_limit'])<div class="alert alert-warning">Saved director shares exceed 100%. Allocations require review in Settings → Event directors.</div>@endif
      <div class="row g-3">
        @foreach($recon as $row)
          @php
            $outstanding = $row['owed_back'] - $row['reimbursed'];
            $tournamentBalance = $row['final_payout'];
            $overpaid = $tournamentBalance < 0;
            $tournamentBalanceLabel = ($overpaid ? '− ' : '').'R '.number_format(abs($tournamentBalance), 2).($overpaid ? ' (Overpaid)' : '');
          @endphp
          <div class="col-12 col-lg-6">
            <div class="border rounded p-3 h-100 bg-light">
              <div class="d-flex justify-content-between align-items-start mb-2">
                <div>
                  <div class="fw-bold">{{ $row['convenor']->user->name ?? 'Unknown' }}</div>
                  <span class="badge {{ $row['convenor']->isHoof() ? 'bg-warning text-dark' : 'bg-label-secondary' }} mt-1">
                    {{ $row['convenor']->isHoof() ? 'Head Director' : ($row['convenor']->isHulp() ? 'Assist Director' : ucfirst($row['convenor']->role)) }}
                  </span>
                </div>
                <span class="badge {{ $overpaid ? 'bg-danger' : 'bg-primary' }} fs-6 flex-shrink-0 ms-2">
                  {{ $tournamentBalanceLabel }}
                </span>
              </div>
              <table class="table table-sm small mb-0" aria-label="Director balance summary"><tbody>
                <tr><th scope="row">Expenses paid</th><td class="text-end text-nowrap">R {{ number_format($row['total_paid'], 2) }}</td></tr>
                <tr><th scope="row">Reimbursements</th><td class="text-end text-nowrap">− R {{ number_format($row['reimbursed'], 2) }}</td></tr>
                <tr><th scope="row">Profit share <small class="d-block text-muted">{{ number_format($row['profit_share_pct'], 2) }}% · {{ $row['profit_share_source'] ?? 'Configured' }}</small></th><td class="text-end text-nowrap">R {{ number_format($row['profit_share_amount'], 2) }}</td></tr>
                <tr><th scope="row">General payments / corrections (net)</th><td class="text-end text-nowrap">− R {{ number_format($row['director_paid'] ?? 0, 2) }}</td></tr>
                <tr class="fw-bold"><th scope="row">{{ $overpaid ? 'Tournament balance:' : 'Tournament still owed:' }}</th><td class="text-end text-nowrap">{{ $tournamentBalanceLabel }}</td></tr>
              </tbody></table>
              @include('backend.event.partials.director-card-breakdown')
            </div>
          </div>
        @endforeach
      </div>
    </div>
  </section>
  @endif
  @include('backend.event.partials.clothing-breakdown-overview')
