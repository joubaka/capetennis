<section class="card mb-3" aria-label="Cape Tennis fees">
  <div class="card-body">
    <h5>Cape Tennis · {{ $financeYear }} events</h5>
    <dl class="row g-3 mb-3">
      @foreach(['fees' => 'Fees on paid entries', 'registration_admin' => 'Admin fees assessed', 'registration_held' => 'Awaiting payer reconciliation', 'owed' => 'Owed to convenors', 'overpaid' => 'Event shortfalls', 'pending' => 'Pending refunds (net)'] as $key => $label)
        <div class="col-12 col-sm-6 col-lg-4">
          <dt class="small text-muted">{{ $label }}</dt>
          <dd class="fs-5 fw-semibold mb-0 {{ $key === 'fees' ? 'text-success' : '' }}">R {{ number_format($financeSummary[$key], 2) }}</dd>
        </div>
      @endforeach
    </dl>
    <p class="small text-muted mb-0">Fees use recorded charges or the event rate where missing. Admin fees have no entry receipt. Pending refunds have not reduced balances. Business costs and bank settlements are outside this report, so profit is unknown.</p>
  </div>
  @if($ctr !== null)
    <div class="card-footer border-top">
      <h6>CTR · Player Plus activated in {{ $financeYear }}</h6>
      <div class="d-flex flex-wrap gap-3">
        <span>PayFast gross <strong>R {{ number_format($ctr['payfast'] / 100, 2) }}</strong></span>
        <span>Wallet purchases <strong>R {{ number_format($ctr['wallet'] / 100, 2) }}</strong></span>
        @if($ctr['review'])<span>Excluded for review ({{ $ctr['review'] }})</span>@endif
      </div>
      <small class="text-muted">Separate from event fees. Wallet purchases use existing funds. Test orders excluded.</small>
    </div>
  @endif
</section>
