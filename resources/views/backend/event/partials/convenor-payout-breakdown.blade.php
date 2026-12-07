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
      <p class="small text-muted mb-3">Tournament expenses, profit shares and payments determine each tournament balance. Regional clothing balances are shown separately and do not automatically reduce or increase tournament payments.</p>
      @php
        $shareSummary = $profitAllocationSummary ?? \App\Domain\Finance\Services\EventProfitAllocation::summary($recon->pluck('convenor'), $netProfit);
      @endphp
      <p class="small">Allocated profit: R {{ number_format($shareSummary['allocated_cents'] / 100, 2) }} · Unallocated profit: R {{ number_format(max(0, $shareSummary['unallocated_cents']) / 100, 2) }}.</p>
      @if($shareSummary['over_limit'])<div class="alert alert-warning">Saved director shares exceed 100%. Allocations require review in Settings → Event directors.</div>@endif
      <div class="row g-3">
        @foreach($recon as $row)
          @php
            $outstanding = $row['owed_back'] - $row['reimbursed'];
            $tournamentBalance = $row['final_payout'];
          @endphp
          <div class="col-md-6 col-xl-4">
            <div class="border rounded p-3 h-100 bg-light">
              <div class="d-flex justify-content-between align-items-start mb-2">
                <div>
                  <div class="fw-bold">{{ $row['convenor']->user->name ?? 'Unknown' }}</div>
                  <span class="badge {{ $row['convenor']->isHoof() ? 'bg-warning text-dark' : 'bg-label-secondary' }} mt-1">
                    {{ $row['convenor']->isHoof() ? 'Head Director' : ($row['convenor']->isHulp() ? 'Assist Director' : ucfirst($row['convenor']->role)) }}
                  </span>
                </div>
                <span class="badge {{ $tournamentBalance < 0 ? 'bg-danger' : 'bg-primary' }} fs-6 flex-shrink-0 ms-2">
                  R {{ number_format(abs($tournamentBalance), 2) }}
                </span>
              </div>
              <ul class="list-unstyled mb-0 small text-muted">
                <li class="d-flex justify-content-between gap-2">
                  <span>Tournament expenses paid out:</span>
                  <span class="fw-semibold text-body text-nowrap flex-shrink-0">R {{ number_format($row['total_paid'], 2) }}</span>
                </li>
                @if($row['reimbursed'] > 0)
                <li class="d-flex justify-content-between gap-2">
                  <span>Already reimbursed:</span>
                  <span class="text-success text-nowrap flex-shrink-0">−R {{ number_format($row['reimbursed'], 2) }}</span>
                </li>
                @endif
                @if($outstanding > 0)
                <li class="d-flex justify-content-between gap-2">
                  <span>Expenses before general payments:</span>
                  <span class="text-danger fw-semibold text-nowrap flex-shrink-0">R {{ number_format($outstanding, 2) }}</span>
                </li>
                @endif
                <li class="d-flex justify-content-between gap-2 mt-1 pt-1 border-top">
                  <span>Profit share ({{ $row['profit_share_source'] ?? 'Configured' }} · {{ number_format($row['profit_share_pct'], 2) }}% of R {{ number_format($netProfit, 2) }}):</span>
                  <span class="text-info fw-semibold text-nowrap flex-shrink-0">R {{ number_format($row['profit_share_amount'], 2) }}</span>
                </li>
                @if(($row['director_paid'] ?? 0) > 0)
                <li class="d-flex justify-content-between gap-2">
                  <span>Tournament payments already made:</span>
                  <span class="text-success text-nowrap flex-shrink-0">−R {{ number_format($row['director_paid'], 2) }}</span>
                </li>
                @endif
                <li class="d-flex justify-content-between gap-2 mt-1 pt-1 border-top fw-semibold text-body">
                  <span>{{ $tournamentBalance < 0 ? 'Tournament advance / overpayment:' : 'Tournament still owed:' }}</span>
                  <span class="text-nowrap flex-shrink-0">R {{ number_format(abs($tournamentBalance), 2) }}</span>
                </li>
              </ul>
              @include('backend.event.partials.director-card-breakdown')
            </div>
          </div>
        @endforeach
      </div>
    </div>
  </section>
  @endif
  @include('backend.event.partials.clothing-breakdown-overview')
