@php
  $configData = Helper::appClasses();
@endphp

@extends('layouts.backend')

@section('title', 'Super Admin workspace')

@section('vendor-style')
@if($selectedTab === 'audit')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css') }}">
@endif
@if($selectedTab === 'settings')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/quill/typography.css') }}" />
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/quill/katex.css') }}" />
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/quill/editor.css') }}" />
@endif
@endsection

@section('vendor-script')
@if($selectedTab === 'audit')
<script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
@endif
@if($selectedTab === 'settings')
<script src="{{ asset('assets/vendor/libs/quill/katex.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/quill/quill.js') }}"></script>
@endif
@endsection

@section('page-style')
<style>
  .divide-x .col + .col { border-left: 1px solid rgba(0,0,0,.07); }
  .sa-shell { --sa-border: rgba(75, 70, 92, .10); }
  .sa-hero { background: linear-gradient(135deg, rgba(105,108,255,.12), rgba(40,199,111,.06)); border: 1px solid rgba(105,108,255,.14); }
  .sa-hero .sa-title { font-size: 1.4rem; letter-spacing: -.02em; }
  .sa-kpi-grid { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: .75rem; }
  .sa-kpi { position: relative; min-height: 112px; padding: 1rem; border: 1px solid var(--sa-border); border-radius: .75rem; background: var(--bs-card-bg); transition: transform .15s ease, box-shadow .15s ease; }
  .sa-kpi:hover { transform: translateY(-2px); box-shadow: 0 .35rem 1rem rgba(75,70,92,.09); }
  .sa-kpi-icon { width: 2rem; height: 2rem; display: inline-flex; align-items: center; justify-content: center; border-radius: .55rem; margin-bottom: .65rem; }
  .sa-kpi-value { font-size: 1.35rem; font-weight: 700; line-height: 1; color: var(--bs-heading-color); }
  .sa-kpi-label { margin-top: .35rem; color: var(--bs-secondary-color); font-size: .78rem; }
  .sa-kpi-meta { position: absolute; right: .75rem; top: .75rem; font-size: .68rem; }
  .sa-main-card { border: 1px solid var(--sa-border); overflow: hidden; }
  .sa-tabs-wrap { overflow: visible; }
  #sa-main-tabs { flex-wrap: wrap !important; min-width: 0; }
  #sa-main-tabs .nav-link { white-space: nowrap; padding: .9rem 1rem; border: 0; border-bottom: 2px solid transparent; }
  #sa-main-tabs .nav-link.active { border-bottom-color: var(--bs-primary); background: rgba(105,108,255,.06); }
  .sa-status-grid { display: grid; grid-template-columns: repeat(4, minmax(0,1fr)); gap: .65rem; }
  .sa-status-item { display: flex; align-items: center; gap: .65rem; padding: .75rem; border-radius: .65rem; border: 1px solid var(--sa-border); background: var(--bs-card-bg); }
  .sa-action-grid { display: grid; grid-template-columns: repeat(2, minmax(0,1fr)); gap: .65rem; }
  .sa-action { display: flex; align-items: center; gap: .75rem; padding: .8rem; border: 1px solid var(--sa-border); border-radius: .65rem; color: inherit; background: var(--bs-card-bg); text-align: left; }
  .sa-action:hover { color: var(--bs-primary); border-color: rgba(105,108,255,.35); background: rgba(105,108,255,.04); }
  .sa-action > i { font-size: 1.2rem; width: 1.4rem; text-align: center; }
  @media (max-width: 1199.98px) { .sa-kpi-grid { grid-template-columns: repeat(3, 1fr); } }
  @media (max-width: 991.98px) {
    #sa-main-tabs { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,12rem),1fr)); margin:0; padding:0 !important; }
    #sa-main-tabs .nav-link { white-space:normal; width:100%; justify-content:flex-start; }
  }
  @media (max-width: 767.98px) { .sa-kpi-grid, .sa-status-grid { grid-template-columns: repeat(2, 1fr); } .sa-action-grid { grid-template-columns: 1fr; } }
  @media (max-width: 767.98px) {
    .sa-main-card > .tab-content, #sa-settings-form > .tab-content { padding: 0; }
    #sa-settings-form .card-body { padding: 0 .75rem .75rem; }
    #sa-settings-form .card-header { padding: .75rem; }
  }
  @media (max-width: 419.98px) { .sa-kpi { padding: .75rem; } .sa-kpi-meta { position: static; display: block; width: fit-content; margin-bottom: .4rem; } }
</style>
@endsection

@section('content')
<div class="operational-page">
@include('backend.partials.operational-controls')

{{-- ═══════════════ PAGE HEADER ═══════════════ --}}
@php $totalPending = $pendingWithdrawals; @endphp
<div class="sa-shell">
@php
  $workspaceNames = ['overview'=>'Overview', 'finance'=>'Finance summary', 'withdrawals'=>'Refunds & withdrawals',
    'agreements'=>'Agreement status', 'players'=>'Profile reviews', 'audit'=>'Login & activity',
    'mails'=>'Mail history', 'settings'=>'Site Settings', 'wallets'=>'Wallets', 'disciplinary'=>'Disciplinary overview'];
@endphp
<x-backend.page-header :title="$workspaceNames[$selectedTab]" eyebrow="Super Admin" icon="ti-shield-check">
  <x-slot:actions>
    <a class="btn btn-outline-secondary" href="{{ route('backend.superadmin.index') }}">Dashboard</a>
    @if($selectedTab === 'settings')
      <a class="btn btn-outline-primary" href="{{ route('settings.index') }}">Pricing, fees & content</a>
    @endif
  </x-slot:actions>
</x-backend.page-header>

{{-- ═══════════════ STAT STRIP ═══════════════ --}}
<details class="mb-3" @if($selectedTab === 'overview') open @endif>
<summary class="fw-semibold">Platform totals</summary>
<div class="sa-kpi-grid mb-3">
  <a href="{{ url('backend/user') }}" class="sa-kpi text-decoration-none"><span class="sa-kpi-icon bg-label-primary"><i class="ti ti-users"></i></span><span class="badge bg-label-success sa-kpi-meta">+{{ $newUsersThisWeek }} wk</span><div class="sa-kpi-value">{{ number_format($totalUsers) }}</div><div class="sa-kpi-label">Users</div></a>
  <a href="{{ url('backend/player') }}" class="sa-kpi text-decoration-none"><span class="sa-kpi-icon bg-label-success"><i class="ti ti-user-check"></i></span><span class="badge bg-label-success sa-kpi-meta">+{{ $newPlayersThisWeek }} wk</span><div class="sa-kpi-value">{{ number_format($totalPlayers) }}</div><div class="sa-kpi-label">Player profiles</div></a>
  <a href="{{ route('backend.dashboard') }}#tab-events" class="sa-kpi text-decoration-none"><span class="sa-kpi-icon bg-label-info"><i class="ti ti-calendar-event"></i></span><span class="badge bg-label-secondary sa-kpi-meta">{{ number_format($totalEvents) }} total</span><div class="sa-kpi-value">{{ number_format($activeEvents) }}</div><div class="sa-kpi-label">Active events</div></a>
  <div class="sa-kpi"><span class="sa-kpi-icon bg-label-warning"><i class="ti ti-ticket"></i></span><span class="badge bg-label-info sa-kpi-meta">+{{ $recentRegistrations }} 30d</span><div class="sa-kpi-value">{{ number_format($totalRegistrations) }}</div><div class="sa-kpi-label">Registrations</div></div>
  <a class="sa-kpi text-start"  href="{{ route('backend.superadmin.workspace', ['tab' => 'withdrawals']) }}"><span class="sa-kpi-icon {{ $totalPending > 0 ? 'bg-label-danger' : 'bg-label-success' }}"><i class="ti ti-cash-banknote"></i></span><div class="sa-kpi-value {{ $totalPending > 0 ? 'text-danger' : '' }}">{{ $totalPending }}</div><div class="sa-kpi-label">Pending refunds</div></a>
  <a class="sa-kpi text-start"  href="{{ route('backend.superadmin.workspace', ['tab' => 'agreements']) }}"><span class="sa-kpi-icon bg-label-primary"><i class="ti ti-file-certificate"></i></span>@if($agreementStats['pending_players'] > 0)<span class="badge bg-label-warning sa-kpi-meta">{{ number_format($agreementStats['pending_players']) }} pending</span>@endif<div class="sa-kpi-value">{{ number_format($agreementStats['total_acceptances']) }}</div><div class="sa-kpi-label">Conduct accepted</div></a>
</div>
</details>

{{-- ═══════════════ MAIN TABS ═══════════════ --}}
<div class="card sa-main-card">
  <details class="card-header px-3 py-1 border-bottom-0 sa-tabs-wrap" @if($selectedTab === 'overview') open @endif>
    <summary class="fw-semibold">Switch workspace</summary>
    <ul class="nav nav-tabs card-header-tabs px-3 pt-2 flex-wrap" id="sa-main-tabs" aria-label="Administration workspaces">
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'overview' ? 'active' : '' }}" id="sa-tab-overview"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'overview']) }}" @if($selectedTab === 'overview') aria-current="page" @endif>
          <i class="ti ti-layout-dashboard me-1 text-primary"></i>Overview
        </a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'finance' ? 'active' : '' }}" id="sa-tab-finance"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'finance']) }}" @if($selectedTab === 'finance') aria-current="page" @endif>
          <i class="ti ti-report-money me-1 text-warning"></i>Finance
        </a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'withdrawals' ? 'active' : '' }}" id="sa-tab-withdrawals"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'withdrawals']) }}" @if($selectedTab === 'withdrawals') aria-current="page" @endif>
          <i class="ti ti-cash-banknote me-1 text-danger"></i>Withdrawals
          @if($totalPending > 0)
            <span class="badge bg-danger ms-1">{{ $totalPending }}</span>
          @endif
        </a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'agreements' ? 'active' : '' }}" id="sa-tab-agreements"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'agreements']) }}" @if($selectedTab === 'agreements') aria-current="page" @endif>
          <i class="ti ti-file-certificate me-1 text-primary"></i>Agreements
        </a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'players' ? 'active' : '' }}" id="sa-tab-players"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'players']) }}" @if($selectedTab === 'players') aria-current="page" @endif>
          <i class="ti ti-alert-triangle me-1 text-warning"></i>Players
          @if($playersAttentionCount > 0)
            <span class="badge bg-warning text-dark ms-1">{{ number_format($playersAttentionCount) }}</span>
          @endif
        </a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'audit' ? 'active' : '' }}" id="sa-tab-audit"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'audit']) }}" @if($selectedTab === 'audit') aria-current="page" @endif>
          <i class="ti ti-history me-1 text-secondary"></i>Audit &amp; Activity
        </a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'mails' ? 'active' : '' }}" id="sa-tab-mails" href="{{ route('backend.superadmin.workspace', ['tab' => 'mails']) }}" @if($selectedTab === 'mails') aria-current="page" @endif><i class="ti ti-mail me-1"></i>Mail history</a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'settings' ? 'active' : '' }}" id="sa-tab-settings"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'settings']) }}" @if($selectedTab === 'settings') aria-current="page" @endif>
          <i class="ti ti-settings me-1 text-secondary"></i>Settings
        </a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'wallets' ? 'active' : '' }}" id="sa-tab-wallets"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'wallets']) }}" @if($selectedTab === 'wallets') aria-current="page" @endif>
          <i class="ti ti-wallet me-1 text-success"></i>Wallets
        </a>
      </li>
      <li class="nav-item" role="presentation">
        <a class="nav-link {{ $selectedTab === 'disciplinary' ? 'active' : '' }}" id="sa-tab-disciplinary"
                href="{{ route('backend.superadmin.workspace', ['tab' => 'disciplinary']) }}" @if($selectedTab === 'disciplinary') aria-current="page" @endif>
          <i class="ti ti-gavel me-1 text-danger"></i>Disciplinary
          @if($activeSuspensionCount > 0)
            <span class="badge bg-danger ms-1">{{ $activeSuspensionCount }}</span>
          @endif
        </a>
      </li>
    </ul>
  </details>

  <div class="tab-content">
    @if($selectedTab === 'mails')
    <div class="tab-pane show active p-3" id="sa-pane-mails" role="region" aria-labelledby="sa-tab-mails">
      @include('backend.superadmin.partials.mail-history')
    </div>
    @endif

    {{-- ══ TAB: OVERVIEW ══ --}}
    @if($selectedTab === 'overview')
    <div class="tab-pane show active p-3" id="sa-pane-overview" role="region" aria-labelledby="sa-tab-overview">

      {{-- Profile Status compact strip --}}
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h6 class="mb-0">Player profile health</h6>
        <div class="d-flex gap-2">
          <a href="{{ route('superadmin.player-duplicates.index') }}" class="btn btn-sm btn-outline-warning"><i class="ti ti-user-search me-1"></i>Check duplicates</a>
          <a href="{{ url('backend/player') }}" class="btn btn-sm btn-outline-secondary">Manage players</a>
        </div>
      </div>
      <div class="sa-status-grid mb-4">
        <div class="sa-status-item"><span class="avatar avatar-sm bg-label-success"><i class="ti ti-circle-check"></i></span><div><strong>{{ number_format($profileStats['up_to_date']) }}</strong><small class="d-block text-muted">Up to date</small></div></div>
        <div class="sa-status-item"><span class="avatar avatar-sm bg-label-warning"><i class="ti ti-clock"></i></span><div><strong>{{ number_format($profileStats['needs_update']) }}</strong><small class="d-block text-muted">Needs update</small></div></div>
        <div class="sa-status-item"><span class="avatar avatar-sm bg-label-danger"><i class="ti ti-alert-circle"></i></span><div><strong>{{ number_format($profileStats['incomplete']) }}</strong><small class="d-block text-muted">Incomplete</small></div></div>
        <div class="sa-status-item"><span class="avatar avatar-sm bg-label-secondary"><i class="ti ti-user-off"></i></span><div><strong>{{ number_format($profileStats['never_updated']) }}</strong><small class="d-block text-muted">Never updated</small></div></div>
      </div>

      <div class="row">
        <div class="col-md-6 mb-3">
          <div class="card h-100">
            <div class="card-header d-flex align-items-center">
              <i class="ti ti-bolt me-2 text-warning"></i>
              <h5 class="mb-0">Quick Actions</h5>
            </div>
            <div class="card-body">
              <div class="sa-action-grid">
                <a href="{{ url('backend/user') }}" class="sa-action text-decoration-none">
                  <i class="ti ti-users me-1"></i>Manage Users
                </a>
                <a href="{{ url('backend/player') }}" class="sa-action text-decoration-none">
                  <i class="ti ti-user-check me-1"></i>Manage Players
                </a>
                <a href="{{ route('backend.dashboard') }}#tab-events" class="sa-action text-decoration-none">
                  <i class="ti ti-calendar-event me-1"></i>Events
                </a>
                <a href="{{ url('backend/series') }}" class="sa-action text-decoration-none">
                  <i class="ti ti-timeline me-1"></i>Series
                </a>
                <a href="{{ url('backend/league') }}" class="sa-action text-decoration-none">
                  <i class="ti ti-trophy me-1"></i>League
                </a>
                <a class="sa-action"
                         href="{{ route('backend.superadmin.workspace', ['tab' => 'settings']) }}">
                  <i class="ti ti-settings me-1"></i>Site Settings
                </a>
                <a href="{{ url('backend/eventPhoto') }}" class="sa-action text-decoration-none">
                  <i class="ti ti-photo me-1"></i>Photos
                </a>
                <a href="{{ route('admin.refunds.bank.index') }}" class="sa-action text-decoration-none">
                  <i class="ti ti-cash-banknote me-1"></i>Review bank refunds
                  @if($totalPending > 0)
                    <span class="badge bg-danger ms-1">{{ $totalPending }}</span>
                  @endif
                </a>
                <a href="{{ route('platform.health') }}" class="sa-action text-decoration-none">
                  <i class="ti ti-heart-rate-monitor me-1"></i>Platform Health
                </a>
                <a href="{{ route('superadmin.api-integrations.index') }}" class="sa-action text-decoration-none">
                  <i class="ti ti-plug-connected me-1"></i>API Connections
                </a>
                <a class="sa-action"
                         href="{{ route('backend.superadmin.workspace', ['tab' => 'disciplinary']) }}">
                  <i class="ti ti-gavel me-1"></i>Disciplinary
                  @if($activeSuspensionCount > 0)
                    <span class="badge bg-danger ms-1">{{ $activeSuspensionCount }}</span>
                  @endif
                </a>
              </div>
              </div>
            <div class="card-footer">
              <h6 class="mb-1"><i class="ti ti-headset me-2"></i>Support</h6>
              <a href="mailto:support@capetennis.co.za" class="btn btn-sm btn-outline-primary">
                <i class="ti ti-mail me-1"></i>support@capetennis.co.za
              </a>
            </div>
          </div>
        </div>
        <div class="col-md-6 mb-3">
          <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
              <div class="d-flex align-items-center">
                <i class="ti ti-user-plus me-2"></i>
                <h5 class="mb-0">Recent Users</h5>
              </div>
              <a href="{{ url('backend/user') }}" class="btn btn-sm btn-outline-primary">View All</a>
            </div>
            <ul class="list-group list-group-flush">
              @forelse($recentUsers as $user)
                <li class="list-group-item d-flex justify-content-between align-items-center">
                  <div>
                    <a href="{{ route('user.show', $user) }}" class="fw-bold text-primary">{{ $user->name }}</a>
                    <small class="d-block text-muted">{{ $user->email }}</small>
                  </div>
                  <small class="text-muted text-nowrap">{{ $user->created_at->diffForHumans() }}</small>
                </li>
              @empty
                <li class="list-group-item text-center text-muted py-3">No users yet.</li>
              @endforelse
            </ul>
          </div>
        </div>
      </div>

    </div>{{-- /overview --}}
    @endif


    {{-- ══ TAB: FINANCE ══ --}}
    @if($selectedTab === 'finance')
    <div class="tab-pane show active p-3" id="sa-pane-finance" role="region" aria-labelledby="sa-tab-finance">
      <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
        <span class="text-muted small"><i class="ti ti-filter me-1"></i>Year:</span>
        @foreach($financeYears as $yr)
          <a href="{{ route('backend.superadmin.workspace', ['tab' => 'finance', 'finance_year' => $yr]) }}"
             class="btn btn-sm {{ $yr == $financeYear ? 'btn-warning' : 'btn-outline-secondary' }}">
            {{ $yr }}
          </a>
        @endforeach
        <a href="{{ route('superadmin.finances') }}" class="btn btn-sm btn-outline-warning ms-auto">
          <i class="ti ti-report-money me-1"></i>Full Financial Dashboard
        </a>
      </div>

      {{-- Finance summary strip --}}
      <div class="card mb-3">
        <div class="card-body py-2 px-3">
          <div class="row g-0 text-center divide-x">
            <div class="col py-2">
              <div class="fw-bold text-success">R {{ number_format($financeSummary['total_gross'], 2) }}</div>
              <small class="text-muted">Gross Income</small>
            </div>
            <div class="col py-2">
              <div class="fw-bold">R {{ number_format($financeSummary['total_income'], 2) }}</div>
              <small class="text-muted">Net Income</small>
            </div>
            <div class="col py-2">
              <div class="fw-bold text-danger">R {{ number_format($financeSummary['total_paid_out'] ?? 0, 2) }}</div>
              <small class="text-muted">Paid Out</small>
            </div>
            <div class="col py-2">
              <div class="fw-bold {{ ($financeSummary['balance'] ?? 0) < 0 ? 'text-danger' : 'text-success' }}">R {{ number_format($financeSummary['balance'] ?? 0, 2) }}</div>
              <small class="text-muted">Balance</small>
            </div>
            <div class="col py-2">
              <div class="fw-bold">{{ number_format($financeSummary['total_entries']) }}</div>
              <small class="text-muted">Entries</small>
            </div>
          </div>
        </div>
      </div>
      <div class="card mb-0">
        <div class="card-header d-flex align-items-center">
          <i class="ti ti-calendar-stats me-2 text-warning"></i>
          <h6 class="mb-0">Per-Event Summary – {{ $financeYear }}</h6>
        </div>
        <div class="table-responsive">
          <table class="table table-hover mb-0">
            <thead class="table-light">
              <tr>
                <th>Event</th>
                <th>Date</th>
                <th class="text-end">Gross Income</th>
                <th class="text-end">Net Income</th>
                <th class="text-end">Paid Out</th>
                <th class="text-end">Balance</th>
                <th class="text-center">Entries</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              @forelse($financeByEvent as $row)
                <tr>
                  <td>
                    <a href="{{ route('superadmin.finances.event', $row['event']) }}" class="fw-semibold text-primary">
                      {{ $row['event']->name }}
                    </a>
                  </td>
                  <td>
                    <small class="text-muted">
                      {{ $row['event']->start_date ? \Carbon\Carbon::parse($row['event']->start_date)->format('d M Y') : '—' }}
                    </small>
                  </td>
                  <td class="text-end text-success">R {{ number_format($row['total_gross'], 2) }}</td>
                  <td class="text-end">R {{ number_format($row['total_income'], 2) }}</td>
                  <td class="text-end text-danger">
                    {{ ($row['combined_paid_out'] ?? 0) > 0 ? 'R ' . number_format($row['combined_paid_out'], 2) : '—' }}
                  </td>
                  <td class="text-end {{ ($row['balance'] ?? 0) < 0 ? 'balance-negative' : 'balance-positive' }}">
                    R {{ number_format($row['balance'] ?? 0, 2) }}
                  </td>
                  <td class="text-center">{{ number_format($row['total_entries']) }}</td>
                  <td>
                    <a href="{{ route('superadmin.finances.event', $row['event']) }}" class="btn btn-icon btn-sm btn-outline-warning" title="View Finances" aria-label="View Finances">
                      <i class="ti ti-report-money"></i>
                    </a>
                  </td>
                </tr>
              @empty
                <tr>
                  <td colspan="8" class="text-center text-muted py-3">No events found.</td>
                </tr>
              @endforelse
            </tbody>
            <tfoot class="table-light fw-bold">
              <tr>
                <td colspan="2">Totals</td>
                <td class="text-end text-success">R {{ number_format($financeSummary['total_gross'], 2) }}</td>
                <td class="text-end">R {{ number_format($financeSummary['total_income'], 2) }}</td>
                <td class="text-end text-danger">R {{ number_format($financeSummary['total_paid_out'] ?? 0, 2) }}</td>
                <td class="text-end">R {{ number_format($financeSummary['balance'] ?? 0, 2) }}</td>
                <td class="text-center">{{ number_format($financeSummary['total_entries']) }}</td>
                <td></td>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>
      <p class="small text-muted mt-3">Totals cover the full selected year; the table shows one page of events.</p>
      {{ $financeEvents->links() }}
    </div>{{-- /finance --}}
    @endif


    {{-- ══ TAB: WITHDRAWALS ══ --}}
    @if($selectedTab === 'withdrawals')
    <div class="tab-pane show active p-3" id="sa-pane-withdrawals" role="region" aria-labelledby="sa-tab-withdrawals">
      <p class="small text-muted">Review one refund queue at a time. Individual and team records have separate pagination; totals cover the complete queue.</p>

      @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
          {{ session('success') }}
          <button type="button" class="btn-close" aria-label="Close" data-bs-dismiss="alert"></button>
        </div>
      @endif
      @if($errors->any())
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
          @foreach($errors->all() as $error) {{ $error }}<br>@endforeach
          <button type="button" class="btn-close" aria-label="Close" data-bs-dismiss="alert"></button>
        </div>
      @endif

      <div class="d-flex gap-2 flex-wrap mb-4">
        <span class="badge bg-danger fs-6 px-3 py-2">
          <i class="ti ti-clock me-1"></i>
          {{ $pendingWithdrawals }} Pending Bank Refunds
        </span>
        <span class="badge bg-success fs-6 px-3 py-2">
          <i class="ti ti-check me-1"></i>
          {{ $completedRefundCount }} Completed Bank Refunds
        </span>
        <span class="badge bg-info fs-6 px-3 py-2">
          <i class="ti ti-wallet me-1"></i>
          {{ $walletRefundCount }} Wallet Withdrawals
        </span>
        <a href="{{ route('admin.refunds.bank.index') }}" class="btn btn-sm btn-outline-secondary ms-auto">
          <i class="ti ti-external-link me-1"></i>Full Refunds Page
        </a>
        <a href="{{ route('superadmin.orphans.index') }}" class="btn btn-sm btn-outline-danger ms-2">
          <i class="ti ti-alert-triangle me-1"></i>Orphaned Registrations
        </a>
      </div>

      <ul class="nav nav-pills mb-3" id="sa-withdrawal-tabs" aria-label="Refund queues">
        <li class="nav-item" role="presentation">
          <a class="nav-link {{ $withdrawalTab === 'pending' ? 'active' : '' }}" id="sa-wtab-pending"
                  href="{{ route('backend.superadmin.workspace', ['tab' => 'withdrawals', 'withdrawal_tab' => 'pending']) }}">
            <i class="ti ti-clock me-1"></i>Pending Bank Refunds
            @if($pendingWithdrawals > 0)
              <span class="badge bg-danger ms-1">
                {{ $pendingWithdrawals }}
              </span>
            @endif
          </a>
        </li>
        <li class="nav-item" role="presentation">
          <a class="nav-link {{ $withdrawalTab === 'completed' ? 'active' : '' }}" id="sa-wtab-completed"
                  href="{{ route('backend.superadmin.workspace', ['tab' => 'withdrawals', 'withdrawal_tab' => 'completed']) }}">
            <i class="ti ti-check me-1"></i>Completed Bank
            <span class="badge bg-label-success ms-1">
              {{ $completedRefundCount }}
            </span>
          </a>
        </li>
        <li class="nav-item" role="presentation">
          <a class="nav-link {{ $withdrawalTab === 'wallet' ? 'active' : '' }}" id="sa-wtab-wallet"
                  href="{{ route('backend.superadmin.workspace', ['tab' => 'withdrawals', 'withdrawal_tab' => 'wallet']) }}">
            <i class="ti ti-wallet me-1"></i>Wallet Withdrawals
            <span class="badge bg-label-info ms-1">{{ $walletRefundCount }}</span>
          </a>
        </li>
      </ul>

      <div class="tab-content">

        @if($withdrawalTab === 'pending')
        <div class="tab-pane show active" id="sa-wpane-pending" role="region">
          @if($pendingWithdrawals === 0)
            <div class="alert alert-success border-0 rounded-0 mb-0" role="status">
              <i class="ti ti-check-circle me-1"></i> All clear — no pending bank refunds.
            </div>
          @endif
          <div class="table-responsive">
            <table class="table table-hover mb-0" id="dt-w-pending">
              <thead class="table-light">
                <tr>
                  <th>Ref</th>
                  <th>Player</th>
                  <th>Event</th>
                  <th>Amount</th>
                  <th>Account Name</th>
                  <th>Bank</th>
                  <th>Submitted</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                @foreach($withdrawalPendingRefunds as $refund)
                  <tr>
                    <td><span class="badge bg-label-secondary">REG-{{ $refund->id }}</span></td>
                    <td>{{ $refund->display_name }}</td>
                    <td><small>{{ optional(optional($refund->categoryEvent)->event)->name ?? '—' }}</small></td>
                    <td class="text-danger fw-semibold">R{{ number_format($refund->refund_net, 2) }}</td>
                    <td>{{ $refund->refund_account_name ?? '—' }}</td>
                    <td>{{ $refund->refund_bank_name ?? '—' }}</td>
                    <td><small class="text-muted">{{ $refund->updated_at?->format('d M Y') }}</small></td>
                    <td>
                      <div class="d-flex gap-1">
                        <a href="{{ route('admin.refunds.bank.show', $refund) }}"
                           class="btn btn-icon btn-sm btn-outline-primary" title="View" aria-label="View">
                          <i class="ti ti-eye"></i>
                        </a>
                      </div>
                    </td>
                  </tr>
                @endforeach
                @foreach($withdrawalPendingTeamRefunds as $t)
                  <tr>
                    <td><span class="badge bg-label-warning">TEAM-{{ $t->id }}</span></td>
                    <td>{{ optional($t->player)->name ?? 'Unknown Player' }}</td>
                    <td><small>{{ optional($t->event)->name ?? '—' }}</small></td>
                    <td class="text-danger fw-semibold">R{{ number_format($t->refund_net, 2) }}</td>
                    <td>{{ $t->refund_account_name ?? '—' }}</td>
                    <td>{{ $t->refund_bank_name ?? '—' }}</td>
                    <td><small class="text-muted">{{ $t->updated_at?->format('d M Y') }}</small></td>
                    <td>
                      <a class="btn btn-outline-primary" href="{{ route('admin.refunds.bank.index') }}">Review bank refund</a>
                    </td>
                  </tr>
                @endforeach

              </tbody>
            </table>
          </div>
          <div class="mt-3"><p class="small text-muted">Individual bank refunds: {{ $withdrawalPendingRefunds->total() }}</p>{{ $withdrawalPendingRefunds->links() }}</div>
          <div class="mt-3"><p class="small text-muted">Team bank refunds: {{ $withdrawalPendingTeamRefunds->total() }}</p>{{ $withdrawalPendingTeamRefunds->links() }}</div>
        </div>
        @endif

        @if($withdrawalTab === 'completed')
        <div class="tab-pane show active" id="sa-wpane-completed" role="region">
          <div class="table-responsive">
            <table class="table table-hover mb-0" id="dt-w-completed">
              <thead class="table-light">
                <tr>
                  <th>Ref</th>
                  <th>Player</th>
                  <th>Event</th>
                  <th>Amount</th>
                  <th>Bank</th>
                  <th>Completed</th>
                </tr>
              </thead>
              <tbody>
                @forelse($withdrawalCompletedRefunds as $refund)
                  <tr>
                    <td><span class="badge bg-label-secondary">REG-{{ $refund->id }}</span></td>
                    <td>{{ $refund->display_name }}</td>
                    <td><small>{{ optional(optional($refund->categoryEvent)->event)->name ?? '—' }}</small></td>
                    <td class="text-success fw-semibold">R{{ number_format($refund->refund_net, 2) }}</td>
                    <td>{{ $refund->refund_bank_name ?? '—' }}</td>
                    <td><small class="text-muted">{{ $refund->refunded_at?->format('d M Y H:i') ?? '—' }}</small></td>
                  </tr>
                @empty
                @endforelse
                @foreach($withdrawalCompletedTeamRefunds as $t)
                  <tr>
                    <td><span class="badge bg-label-warning">TEAM-{{ $t->id }}</span></td>
                    <td>{{ optional($t->player)->name ?? 'Unknown Player' }}</td>
                    <td><small>{{ optional($t->event)->name ?? '—' }}</small></td>
                    <td class="text-success fw-semibold">R{{ number_format($t->refund_net, 2) }}</td>
                    <td>{{ $t->refund_bank_name ?? '—' }}</td>
                    <td><small class="text-muted">{{ optional($t->refunded_at)->format('d M Y H:i') ?? '—' }}</small></td>
                  </tr>
                @endforeach

              </tbody>
            </table>
          </div>
          <div class="mt-3"><p class="small text-muted">Individual completed refunds: {{ $withdrawalCompletedRefunds->total() }}</p>{{ $withdrawalCompletedRefunds->links() }}</div>
          <div class="mt-3"><p class="small text-muted">Team completed refunds: {{ $withdrawalCompletedTeamRefunds->total() }}</p>{{ $withdrawalCompletedTeamRefunds->links() }}</div>
        </div>
        @endif

        @if($withdrawalTab === 'wallet')
        <div class="tab-pane show active" id="sa-wpane-wallet" role="region">
          <div class="table-responsive">
            <table class="table table-hover mb-0" id="dt-w-wallet">
              <thead class="table-light">
                <tr>
                  <th>Ref</th>
                  <th>Player</th>
                  <th>Event</th>
                  <th>Refund Method</th>
                  <th>Status</th>
                  <th>Reason</th>
                  <th>Withdrawn At</th>
                </tr>
              </thead>
              <tbody>
                @foreach($withdrawalWalletRefunds as $refund)
                  @php
                    $refundEvent = optional($refund->categoryEvent)->event;
                    $withdrawnAt = $refund->withdrawn_at;
                    if ($refund->refund_status === 'completed') {
                      $reason = '<span class="badge bg-success">Refunded to wallet</span>';
                    } elseif (!$refund->is_paid) {
                      $reason = '<span class="badge bg-label-secondary">Not paid</span>';
                    } elseif ($refundEvent && $withdrawnAt && $withdrawnAt->gt($refundEvent->withdrawalCloseAt())) {
                      $deadline = $refundEvent->withdrawalCloseAt()->format('d M Y H:i');
                      $reason = '<span class="badge bg-danger" title="Deadline: ' . $deadline . '">Late withdrawal</span>';
                    } elseif ($refund->refund_status === 'pending') {
                      $reason = '<span class="badge bg-warning text-dark">Awaiting processing</span>';
                    } elseif (in_array($refund->refund_status, [null, '', 'not_refunded'])) {
                      $reason = '<span class="badge bg-label-warning">Refund not chosen</span>';
                    } else {
                      $reason = '—';
                    }
                  @endphp
                  <tr>
                    <td><span class="badge bg-label-info">REG-{{ $refund->id }}</span></td>
                    <td>{{ $refund->display_name }}</td>
                    <td><small>{{ $refundEvent->name ?? '—' }}</small></td>
                    <td><span class="badge bg-label-info">{{ $refund->refund_method ?? 'wallet' }}</span></td>
                    <td>
                      @if($refund->refund_status === 'completed')
                        <span class="badge bg-success">Completed</span>
                      @elseif($refund->refund_status === 'pending')
                        <span class="badge bg-warning text-dark">Pending</span>
                      @else
                        <span class="badge bg-label-secondary">{{ $refund->refund_status ?? 'N/A' }}</span>
                      @endif
                    </td>
                    <td>{!! $reason !!}</td>
                    <td><small class="text-muted">{{ $withdrawnAt?->format('d M Y H:i') ?? '—' }}</small></td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          <div class="mt-3">{{ $withdrawalWalletRefunds->links() }}</div>
        </div>
        @endif

      </div>
    </div>{{-- /withdrawals --}}
    @endif


    {{-- ══ TAB: AGREEMENTS ══ --}}
    @if($selectedTab === 'agreements')
    <div class="tab-pane show active p-3" id="sa-pane-agreements" role="region" aria-labelledby="sa-tab-agreements">
      <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0"><i class="ti ti-file-certificate me-2 text-primary"></i>Code of Conduct Agreements</h5>
        <a href="{{ route('backend.agreements.create') }}" class="btn btn-primary btn-sm">
          <i class="ti ti-plus me-1"></i>New Agreement
        </a>
      </div>
      @if($agreementStats['active_agreement'])
        <div class="card border-success mb-3">
          <div class="card-body py-3">
            <div class="row align-items-center">
              <div class="col-md-6">
                <h6 class="text-primary mb-1"><i class="ti ti-check-circle me-1"></i>Active Agreement</h6>
                <p class="mb-0">
                  <strong>{{ $agreementStats['active_agreement']->title }}</strong>
                  <span class="badge bg-success ms-2">{{ $agreementStats['active_agreement']->version }}</span>
                </p>
              </div>
              <div class="col-md-6 text-md-end mt-2 mt-md-0">
                <span class="badge bg-label-success me-2">
                  <i class="ti ti-check me-1"></i>{{ $agreementStats['total_acceptances'] }} Accepted
                </span>
                <span class="badge bg-label-warning">
                  <i class="ti ti-clock me-1"></i>{{ $agreementStats['pending_players'] }} Pending
                </span>
              </div>
            </div>
          </div>
        </div>
      @else
        <div class="alert alert-warning mb-3">
          <i class="ti ti-alert-triangle me-2"></i>
          No active agreement. Players can register without accepting a Code of Conduct.
          <a href="{{ route('backend.agreements.create') }}" class="alert-link">Create one now</a>.
        </div>
      @endif
      <div class="table-responsive">
        <table class="table table-hover mb-0">
          <thead class="table-light">
            <tr>
              <th>Title</th><th>Version</th><th>Status</th><th>Acceptances</th><th>Created</th><th>Actions</th>
            </tr>
          </thead>
          <tbody>
            @forelse($agreements as $agreement)
              <tr>
                <td>{{ $agreement->title }}</td>
                <td><span class="badge bg-label-secondary">{{ $agreement->version }}</span></td>
                <td>
                  @if($agreement->is_active)
                    <span class="badge bg-success">Active</span>
                  @else
                    <span class="badge bg-label-secondary">Inactive</span>
                  @endif
                </td>
                <td>{{ number_format($agreement->player_agreements_count) }}</td>
                <td>{{ $agreement->created_at->format('d M Y') }}</td>
                <td>
                  <div class="d-flex gap-1">
                    <a href="{{ route('backend.agreements.show', $agreement) }}" class="btn btn-icon btn-sm btn-outline-info" title="View" aria-label="View">
                      <i class="ti ti-eye"></i>
                    </a>
                    @unless($agreement->is_active)
                      <a href="{{ route('backend.agreements.edit', $agreement) }}" class="btn btn-icon btn-sm btn-outline-primary" title="Edit" aria-label="Edit">
                        <i class="ti ti-pencil"></i>
                      </a>
                      <form action="{{ route('backend.agreements.setActive', $agreement) }}" method="POST" class="d-inline">
                        @csrf
                        <button type="submit" class="btn btn-icon btn-sm btn-outline-success" title="Set Active" aria-label="Set Active">
                          <i class="ti ti-check"></i>
                        </button>
                      </form>
                    @endunless
                    <form action="{{ route('backend.agreements.duplicate', $agreement) }}" method="POST" class="d-inline">
                      @csrf
                      <button type="submit" class="btn btn-icon btn-sm btn-outline-secondary" title="Duplicate" aria-label="Duplicate">
                        <i class="ti ti-copy"></i>
                      </button>
                    </form>
                  </div>
                </td>
              </tr>
            @empty
              <tr>
                <td colspan="6" class="text-center text-muted py-3">
                  No agreements found. <a href="{{ route('backend.agreements.create') }}">Create one</a>.
                </td>
              </tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <div class="mt-3">{{ $agreements->links() }}</div>
    </div>{{-- /agreements --}}
    @endif


    {{-- ══ TAB: PLAYERS ══ --}}
    @if($selectedTab === 'players')
    <div class="tab-pane show active p-3" id="sa-pane-players" role="region" aria-labelledby="sa-tab-players">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="mb-0"><i class="ti ti-alert-triangle me-2 text-warning"></i>Players Needing Profile Update</h5>
        <a href="{{ url('backend/player') }}" class="btn btn-sm btn-outline-warning">View All</a>
      </div>
      <div class="table-responsive">
        <table class="table table-hover mb-0">
          <thead class="table-light">
            <tr>
              <th>Player</th><th>Parent / Guardian</th><th>Profile Status</th><th>Last Updated</th><th></th>
            </tr>
          </thead>
          <tbody>
            @forelse($playersNeedingAttention as $player)
              @php $status = $player->getProfileStatus(); @endphp
              <tr>
                <td>
                  <a href="{{ route('player.show', $player->id) }}" class="fw-bold text-primary">
                    {{ $player->name }} {{ $player->surname }}
                  </a>
                  @if($player->isMinor())
                    <span class="badge bg-label-info ms-1" title="Minor"><i class="ti ti-user-heart"></i></span>
                  @endif
                </td>
                <td>
                  @if($player->user)
                    <a href="{{ route('user.show', $player->user->id) }}" class="text-muted">{{ $player->user->name }}</a>
                    <small class="d-block text-muted">{{ $player->user->email }}</small>
                  @else
                    <span class="text-muted">N/A</span>
                  @endif
                </td>
                <td>
                  <span class="badge bg-{{ $status['badge'] }}">
                    <i class="ti {{ $status['icon'] }} me-1"></i>{{ $status['message'] }}
                  </span>
                </td>
                <td>
                  @if($player->profile_updated_at)
                    {{ $player->profile_updated_at->format('d M Y') }}
                    <small class="d-block text-muted">{{ $player->profile_updated_at->diffForHumans() }}</small>
                  @else
                    <span class="text-danger">Never</span>
                  @endif
                </td>
                <td>
                  <a href="{{ route('player.edit', $player->id) }}" class="btn btn-icon btn-sm btn-outline-primary" title="Edit">
                    <i class="ti ti-pencil"></i>
                  </a>
                </td>
              </tr>
            @empty
              <tr>
                <td colspan="5" class="text-center py-4">
                  <i class="ti ti-check-circle ti-lg text-success d-block mb-2"></i>
                  <span class="text-muted">All player profiles are up to date!</span>
                </td>
              </tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <p class="small text-muted mt-3">{{ number_format($playersAttentionCount) }} profiles need attention.</p>
      {{ $playersNeedingAttention->links() }}
    </div>{{-- /players --}}
    @endif

    {{-- ══ TAB: AUDIT & ACTIVITY ══ --}}
    @if($selectedTab === 'audit')
    <div class="tab-pane show active p-3" id="sa-pane-audit" role="region" aria-labelledby="sa-tab-audit">
      <div class="d-flex justify-content-end px-3 pt-3">
        <a href="{{ route('superadmin.audit.index') }}" class="btn btn-primary btn-sm">
          <i class="ti ti-shield-search me-1"></i>Open full Audit Centre
        </a>
      </div>
      <ul class="nav nav-tabs px-3 pt-2" id="sa-audit-tabs" role="tablist">
        <li class="nav-item" role="presentation">
          <button class="nav-link active" id="sa-tab-login" data-bs-toggle="tab"
                  data-bs-target="#sa-pane-login" type="button" role="tab">
            <i class="ti ti-lock me-1 text-danger"></i>Login Audit
            <span class="badge bg-label-secondary ms-1">{{ count($loginAuditLogs) }}</span>
          </button>
        </li>
        <li class="nav-item" role="presentation">
          <button class="nav-link" id="sa-tab-activity" data-bs-toggle="tab"
                  data-bs-target="#sa-pane-activity" type="button" role="tab">
            <i class="ti ti-history me-1 text-primary"></i>Activity Log
            <span class="badge bg-label-secondary ms-1">{{ count($activityLogs) }}</span>
          </button>
        </li>
      </ul>
      <div class="tab-content">
        <div class="tab-pane fade show active" id="sa-pane-login" role="tabpanel">
          <div class="table-responsive">
            <table class="table table-hover table-striped w-100 mb-0" id="dt-login-audit">
              <thead>
                <tr>
                  <th>Date / Time</th><th>User</th><th>Email</th>
                  <th>IP Address</th><th>Status</th><th>Logout At</th><th>User Agent</th>
                </tr>
              </thead>
              <tbody>
                @forelse($loginAuditLogs as $log)
                  <tr>
                    <td>{{ $log->login_at ? \Carbon\Carbon::parse($log->login_at)->format('d M Y H:i') : '—' }}</td>
                    <td>{{ $log->name ?? '—' }}</td>
                    <td>{{ $log->email ?? '—' }}</td>
                    <td><code>{{ $log->ip_address ?? '—' }}</code></td>
                    <td>
                      @if($log->login_successful)
                        <span class="badge bg-success">Success</span>
                      @else
                        <span class="badge bg-danger">Failed</span>
                      @endif
                    </td>
                    <td>{{ $log->logout_at ? \Carbon\Carbon::parse($log->logout_at)->format('d M Y H:i') : '—' }}</td>
                    <td>
                      <span class="text-truncate d-inline-block" style="max-width:180px;" title="{{ $log->user_agent }}">
                        {{ $log->user_agent ?? '—' }}
                      </span>
                    </td>
                  </tr>
                @empty
                  <tr><td colspan="7" class="text-center text-muted py-3">No login records found.</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
        </div>
        <div class="tab-pane fade" id="sa-pane-activity" role="tabpanel">
          <div class="d-flex align-items-center gap-2 px-3 py-2 border-bottom">
            <label for="sa-activity-filter" class="small mb-0">Filter</label>
            <select id="sa-activity-filter" class="form-select form-select-sm" style="width:auto;">
              <option value="">All</option>
              @foreach($logNames as $ln)
                <option value="{{ $ln }}">{{ $ln }}</option>
              @endforeach
            </select>
            <div class="form-check form-switch mb-0 ms-2">
              <input class="form-check-input" type="checkbox" id="sa-activity-toggle" checked>
              <label class="form-check-label small" for="sa-activity-toggle">Grouped</label>
            </div>
          </div>
          <div id="sa-activity-grouped-wrap" class="table-responsive">
            <table class="table table-hover table-striped w-100 mb-0" id="dt-activity">
              <thead>
                <tr>
                  <th>Last Active</th><th>User</th><th>Actions</th><th>Last Action</th>
                  <th class="d-none">Log Names</th><th class="no-sort"></th>
                </tr>
              </thead>
              <tbody>
                @foreach($activityByUser as $row)
                  @php
                    $showGrpBtn = in_array($row->last_log_name ?? '', ['withdrawal','refund','wallet']);
                  @endphp
                  <tr>
                    <td>{{ optional($row->last_at)->format('d M Y H:i') ?? '—' }}</td>
                    <td>{{ $row->causer?->userName ?? $row->causer?->name ?? 'System' }}</td>
                    <td><span class="badge bg-label-primary">{{ $row->count }}</span></td>
                    <td>{{ $row->example_description ?? '—' }}</td>
                    <td class="d-none">{{ implode(',', $row->log_names ?? []) }}</td>
                    <td class="text-center">
                      @if($showGrpBtn)
                        <button type="button" class="btn btn-sm btn-icon btn-outline-info btn-activity-detail"
                          data-log="{{ $row->last_log_name }}"
                          data-desc="{{ $row->example_description }}"
                          data-user="{{ $row->causer?->userName ?? $row->causer?->name ?? 'System' }}"
                          data-date="{{ optional($row->last_at)->format('d M Y H:i') }}"
                          data-props='@json($row->last_properties ?? [])'
                          title="View detail"><i class="ti ti-info-circle"></i></button>
                      @endif
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
          <div id="sa-activity-raw-wrap" class="table-responsive d-none">
            <table class="table table-hover table-striped w-100 mb-0" id="dt-activity-raw">
              <thead>
                <tr><th>Date</th><th>User</th><th>Log</th><th>Action</th><th class="no-sort"></th></tr>
              </thead>
              <tbody>
                @foreach($activityLogs as $log)
                  @php $showRawBtn = in_array($log->log_name, ['withdrawal','refund','wallet']); @endphp
                  <tr>
                    <td>{{ $log->created_at->format('d M Y H:i') }}</td>
                    <td>{{ $log->causer?->userName ?? $log->causer?->name ?? 'System' }}</td>
                    <td>{{ $log->log_name }}</td>
                    <td>{{ $log->description }}</td>
                    <td class="text-center">
                      @if($showRawBtn)
                        <button type="button" class="btn btn-sm btn-icon btn-outline-info btn-activity-detail"
                          data-log="{{ $log->log_name }}"
                          data-desc="{{ $log->description }}"
                          data-user="{{ $log->causer?->userName ?? $log->causer?->name ?? 'System' }}"
                          data-date="{{ $log->created_at->format('d M Y H:i') }}"
                          data-props='@json($log->properties)'
                          title="View detail"><i class="ti ti-info-circle"></i></button>
                      @endif
                    </td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>{{-- /audit --}}
    @endif


    {{-- ══ TAB: SETTINGS ══ --}}
    @if($selectedTab === 'settings')
    <div class="tab-pane show active p-3" id="sa-pane-settings" role="region" aria-labelledby="sa-tab-settings">
      <div class="d-flex justify-content-end mb-3"><a class="btn btn-outline-secondary btn-sm" href="{{ route('superadmin.audit.index', ['category' => 'business', 'action' => 'settings.updated']) }}"><i class="ti ti-history me-1"></i>Settings change history</a></div>

      <div id="sa-settings-toast" class="alert alert-dismissible fade d-none mb-3" role="alert">
        <span id="sa-settings-toast-msg"></span>
        <button type="button" class="btn-close" id="sa-settings-toast-close" aria-label="Close"></button>
      </div>

      <form action="{{ route('settings.store') }}" method="POST" id="sa-settings-form">
        @csrf
        <input type="hidden" name="_settings_origin" value="superadmin">

        {{-- ════ Settings sub-tabs ════ --}}
        <ul class="nav nav-pills mb-3 gap-1" id="sa-settings-tabs" role="tablist">
          <li class="nav-item" role="presentation">
            <button class="nav-link active" id="sa-stab-email" data-bs-toggle="pill"
                    data-bs-target="#sa-spane-email" type="button" role="tab">
              <i class="ti ti-mail me-1"></i>Email
            </button>
          </li>
          <li class="nav-item" role="presentation">
            <button class="nav-link" id="sa-stab-registration" data-bs-toggle="pill"
                    data-bs-target="#sa-spane-registration" type="button" role="tab">
              <i class="ti ti-ticket me-1"></i>Registration
            </button>
          </li>
          <li class="nav-item" role="presentation">
            <button class="nav-link" id="sa-stab-payfast" data-bs-toggle="pill"
                    data-bs-target="#sa-spane-payfast" type="button" role="tab">
              <i class="ti ti-credit-card me-1"></i>PayFast Fees
            </button>
          </li>
          <li class="nav-item" role="presentation">
            <button class="nav-link" id="sa-stab-access" data-bs-toggle="pill"
                    data-bs-target="#sa-spane-access" type="button" role="tab">
              <i class="ti ti-file-check me-1"></i>Access &amp; Conduct
            </button>
          </li>
        </ul>

        <div class="tab-content" id="sa-settings-tab-content">

          {{-- ════ A: EMAIL NOTIFICATIONS ════ --}}
          <div class="tab-pane fade show active" id="sa-spane-email" role="tabpanel">
            <div class="card mb-3">
              <div class="card-header">
                <h5 class="mb-0"><i class="ti ti-mail me-1 text-primary"></i> Email Notifications</h5>
                <small class="text-muted">Control which events trigger an admin notification email.</small>
              </div>
              <div class="card-body">
                <div class="row g-3">

                  <div class="col-md-12 mb-2">
                    <label class="form-label" for="sa-brand-logo-url">Capez Logo URL or Public Path</label>
                    <input type="text" class="form-control" id="sa-brand-logo-url" name="brand_logo_url"
                           value="{{ old('brand_logo_url', $generalSettings['brand_logo_url'] ?? 'assets/img/logos/cape-tennis-logo-transparent.png') }}"
                           placeholder="assets/img/logos/cape-tennis-logo-transparent.png">
                    <small class="text-muted">Used on the dashboard/navigation and email headers. Leave the default path to keep the current Capez logo. A full HTTPS image URL is also supported.</small>
                  </div>

                  <div class="col-md-12 mb-2">
                    <label class="form-label" for="sa-admin-notification-email">Admin Notification Email</label>
                    <input type="email" class="form-control" id="sa-admin-notification-email"
                           name="admin_notification_email"
                           value="{{ old('admin_notification_email', $emailSettings['admin_notification_email'] ?? 'support@capetennis.co.za') }}">
                    <small class="text-muted">All system notification emails are sent to this address.</small>
                  </div>

                  @php
                    $emailToggles = [
                      'email_on_registration'        => 'Player Registration',
                      'email_on_withdrawal'          => 'Player Withdrawal',
                      'email_on_team_withdrawal'     => 'Team Player Withdrawal',
                      'email_on_wallet_topup'        => 'Wallet Top-Up',
                      'email_on_bank_refund_request' => 'Bank Refund Request',
                      'email_on_violation'           => 'Disciplinary Violation',
                    ];
                  @endphp

                  @foreach($emailToggles as $key => $label)
                    <div class="col-md-6">
                      <div class="d-flex align-items-center justify-content-between border rounded p-3">
                        <div>
                          <label class="form-label mb-0" for="sa-{{ $key }}">{{ $label }}</label>
                          <br><small class="text-muted">Send admin email when a {{ strtolower($label) }} occurs.</small>
                        </div>
                        <div class="form-check form-switch ms-3">
                          <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                                 id="sa-{{ $key }}" name="{{ $key }}" value="1"
                                 data-setting-key="{{ $key }}"
                                 {{ old($key, $emailSettings[$key] ?? '1') == '1' ? 'checked' : '' }}>
                        </div>
                      </div>
                    </div>
                  @endforeach

                </div>
              </div>
            </div>

            {{-- Player confirmation emails card --}}
            <div class="card mb-3">
              <div class="card-header">
                <h5 class="mb-0"><i class="ti ti-user-check me-1 text-success"></i> Player Confirmation Emails</h5>
                <small class="text-muted">Control which events trigger a confirmation email sent directly to the player. Click <strong>Edit Template</strong> to customise the subject and body.</small>
              </div>
              <div class="card-body">

                @php
                  $playerEmailDefs = [
                    'registration' => [
                      'toggle_key'      => 'player_email_on_registration',
                      'label'           => 'Registration Confirmation',
                      'desc'            => 'Sent when the player\'s registration payment is confirmed.',
                      'placeholders'    => ['{user_name}', '{event_name}', '{app_name}'],
                      'default_subject' => 'Registration Confirmation – {event_name}',
                      'default_body'    => "Hi {user_name},\n\nYour registration for **{event_name}** has been confirmed.\n\nIf you have any questions, please contact us at support@capetennis.co.za.",
                    ],
                    'withdrawal' => [
                      'toggle_key'      => 'player_email_on_withdrawal',
                      'label'           => 'Withdrawal Confirmation',
                      'desc'            => 'Sent when a player withdraws from an event.',
                      'placeholders'    => ['{player_name}', '{event_name}', '{category_name}', '{withdrawn_at}', '{initiated_by}', '{app_name}'],
                      'default_subject' => 'Withdrawal Confirmation – {event_name}',
                      'default_body'    => "Hi {player_name},\n\nYour withdrawal from **{event_name}** ({category_name}) has been confirmed.\n\n**Withdrawn on:** {withdrawn_at}  \n**Initiated by:** {initiated_by}\n\nIf you have any questions, please contact us at support@capetennis.co.za.",
                    ],
                    'move' => [
                      'toggle_key'      => 'player_email_on_move',
                      'label'           => 'Category Move Confirmation',
                      'desc'            => 'Sent when a player\'s category is changed.',
                      'placeholders'    => ['{player_name}', '{event_name}', '{old_category}', '{new_category}', '{changed_by}', '{app_name}'],
                      'default_subject' => 'Category Changed – {event_name}',
                      'default_body'    => "Hi {player_name},\n\nYour category for **{event_name}** has been changed.\n\n- **Previous Category:** {old_category}\n- **New Category:** {new_category}\n\nThis change was made by {changed_by}.\n\nIf you did not request this change, please contact support at support@capetennis.co.za.",
                    ],
                  ];
                @endphp

                @foreach($playerEmailDefs as $type => $def)
                  @php
                    $toggleKey   = $def['toggle_key'];
                    $subjectKey  = "player_email_subject_{$type}";
                    $bodyKey     = "player_email_body_{$type}";
                    $collapseId  = "sa-template-{$type}";
                  @endphp
                  <div class="border rounded p-3 mb-3">
                    {{-- Toggle row --}}
                    <div class="d-flex align-items-center justify-content-between">
                      <div>
                        <label class="form-label mb-0 fw-semibold" for="sa-{{ $toggleKey }}">{{ $def['label'] }}</label>
                        <br><small class="text-muted">{{ $def['desc'] }}</small>
                      </div>
                      <div class="d-flex align-items-center gap-2 ms-3">
                        <button type="button" class="btn btn-sm btn-outline-secondary"
                                data-bs-toggle="collapse" data-bs-target="#{{ $collapseId }}"
                                aria-expanded="false" aria-controls="{{ $collapseId }}">
                          <i class="ti ti-pencil me-1"></i>Edit Template
                        </button>
                        <div class="form-check form-switch mb-0">
                          <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                                 id="sa-{{ $toggleKey }}" name="{{ $toggleKey }}" value="1"
                                 data-setting-key="{{ $toggleKey }}"
                                 {{ old($toggleKey, $emailSettings[$toggleKey] ?? '1') == '1' ? 'checked' : '' }}>
                        </div>
                      </div>
                    </div>

                    {{-- Collapsible template editor --}}
                    <div class="collapse mt-3" id="{{ $collapseId }}">
                      <hr class="mt-0">

                      <div class="mb-3">
                        <label class="form-label" for="{{ $subjectKey }}">Subject</label>
                        <input type="text" class="form-control" id="{{ $subjectKey }}"
                               name="{{ $subjectKey }}" maxlength="255"
                               value="{{ old($subjectKey, $emailSettings[$subjectKey] ?? $def['default_subject']) }}"
                               placeholder="Email subject…">
                      </div>

                      <div class="mb-2">
                        <label class="form-label" for="{{ $bodyKey }}">
                          Body
                          <small class="text-muted fw-normal ms-1">(Markdown supported)</small>
                        </label>
                        <textarea class="form-control font-monospace" id="{{ $bodyKey }}"
                                  name="{{ $bodyKey }}" rows="8"
                                  placeholder="Email body…">{{ old($bodyKey, $emailSettings[$bodyKey] ?? $def['default_body']) }}</textarea>
                      </div>

                      <div class="mb-3">
                        <small class="text-muted">Available placeholders (click to copy):</small><br>
                        @foreach($def['placeholders'] as $ph)
                          <code class="sa-placeholder-badge badge bg-light text-dark border me-1 mt-1"
                                style="cursor:pointer" title="Click to copy">{{ $ph }}</code>
                        @endforeach
                      </div>

                      <button type="button" class="btn btn-primary btn-sm sa-save-template"
                              data-type="{{ $type }}"
                              data-subject-id="{{ $subjectKey }}"
                              data-body-id="{{ $bodyKey }}">
                        <i class="ti ti-device-floppy me-1"></i>Save Template
                      </button>
                    </div>
                  </div>
                @endforeach

              </div>
            </div>

            <div class="card mb-3">
              <div class="card-header">
                <h5 class="mb-0"><i class="ti ti-adjustments me-1 text-info"></i> Automated Action Emails</h5>
                <small class="text-muted">Global on/off controls for transactional and scheduled emails. Turning a switch off stops future messages of that type.</small>
              </div>
              <div class="card-body">
                @php
                  $automatedEmailToggles = [
                    'player_email_on_reinstatement' => ['Registration reinstated', 'Player', 'Sent after an administrator cancels a withdrawal.'],
                    'player_email_on_team_registration' => ['Team registration confirmed', 'Payer', 'Sent when a team-player payment is confirmed.'],
                    'player_email_on_team_withdrawal' => ['Team withdrawal confirmation', 'Payer', 'Sent when a player is removed from a team entry.'],
                    'player_email_on_team_refund_request' => ['Team refund requested', 'Payer', 'Sent when a manual refund request is recorded.'],
                    'player_email_on_team_refund_completed' => ['Team refund completed', 'Payer', 'Sent when a team refund completes.'],
                    'player_email_on_wallet_refund' => ['Wallet refund completed', 'Player', 'Sent after an individual wallet refund.'],
                    'player_email_on_payfast_refund' => ['PayFast refund completed', 'Player', 'Sent after an individual PayFast refund.'],
                    'player_email_on_bank_details_request' => ['Bank details required', 'Player', 'Secure request for missing bank details.'],
                    'player_email_on_bank_refund_reminder' => ['Bank refund reminder', 'Player & super admins', 'Scheduled reminder while a bank refund remains pending.'],
                    'player_email_on_bank_refund_completed' => ['Bank refund completed', 'Player', 'Sent after an individual bank refund is marked complete.'],
                    'admin_email_on_daily_withdrawal_summary' => ['Daily withdrawal summary', 'Super & event admins', 'Previous-day withdrawal digest.'],
                  ];
                @endphp
                <div class="row g-3">
                  @foreach($automatedEmailToggles as $key => [$label, $recipient, $description])
                    <div class="col-lg-6">
                      <div class="d-flex align-items-center justify-content-between border rounded p-3 h-100">
                        <div class="pe-3">
                          <label class="form-label mb-0 fw-semibold" for="sa-{{ $key }}">{{ $label }}</label>
                          <div><span class="badge bg-label-secondary mt-1">To: {{ $recipient }}</span></div>
                          <small class="text-muted d-block mt-1">{{ $description }}</small>
                        </div>
                        <div class="form-check form-switch ms-2">
                          <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                                 id="sa-{{ $key }}" name="{{ $key }}" value="1"
                                 data-setting-key="{{ $key }}"
                                 {{ old($key, $emailSettings[$key] ?? '1') == '1' ? 'checked' : '' }}>
                        </div>
                      </div>
                    </div>
                  @endforeach
                </div>
                <div class="alert alert-light border mt-3 mb-0">
                  Password reset, email verification, and other account-security messages cannot be disabled here. Event announcements and bulk event emails are manually initiated and therefore have no automatic switch.
                </div>
              </div>
            </div>
          </div>{{-- /email --}}

          {{-- ════ B: REGISTRATION & WITHDRAWAL ════ --}}
          <div class="tab-pane fade" id="sa-spane-registration" role="tabpanel">
            <div class="card mb-3">
              <div class="card-header">
                <h5 class="mb-0"><i class="ti ti-ticket me-1 text-warning"></i> Registration &amp; Withdrawal</h5>
                <small class="text-muted">Global switches that override per-event settings when disabled.</small>
              </div>
              <div class="card-body">
                <div class="row g-3">

                  <div class="col-md-6">
                    <div class="d-flex align-items-center justify-content-between border rounded p-3">
                      <div>
                        <label class="form-label mb-0" for="sa-registration-open">Registrations Open</label>
                        <br><small class="text-muted">When off, all new event registrations are blocked site-wide.</small>
                      </div>
                      <div class="form-check form-switch ms-3">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                               id="sa-registration-open"
                               data-setting-key="registration_open"
                               @checked(($registrationSettings['registration_open'] ?? '1') === '1')>
                      </div>
                    </div>
                  </div>

                  <div class="col-md-6">
                    <div class="d-flex align-items-center justify-content-between border rounded p-3">
                      <div>
                        <label class="form-label mb-0" for="sa-withdrawal-allowed">Withdrawals Allowed</label>
                        <br><small class="text-muted">When off, all withdrawal requests are blocked site-wide.</small>
                      </div>
                      <div class="form-check form-switch ms-3">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                               id="sa-withdrawal-allowed"
                               data-setting-key="withdrawal_allowed"
                               @checked(($registrationSettings['withdrawal_allowed'] ?? '1') === '1')>
                      </div>
                    </div>
                  </div>

                  <div class="col-md-6">
                    <label class="form-label" for="sa-withdrawal-deadline-days">Withdrawal Deadline (days before event start)</label>
                    <div class="input-group">
                      <input type="number" min="0" max="365" class="form-control"
                             id="sa-withdrawal-deadline-days" name="withdrawal_deadline_days"
                             value="{{ old('withdrawal_deadline_days', $registrationSettings['withdrawal_deadline_days'] ?? '7') }}">
                      <span class="input-group-text">days</span>
                    </div>
                    <small class="text-muted">Players cannot withdraw after this many days before the event starts.</small>
                  </div>

                  <div class="col-md-6">
                    <div class="d-flex align-items-center justify-content-between border rounded p-3">
                      <div>
                        <label class="form-label mb-0" for="sa-profile-required">Require Complete Profile to Register</label>
                        <br><small class="text-muted">Players must have a complete profile before registering for any event.</small>
                      </div>
                      <div class="form-check form-switch ms-3">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                               id="sa-profile-required"
                               data-setting-key="profile_required_for_registration"
                               @checked(($registrationSettings['profile_required_for_registration'] ?? '1') === '1')>
                      </div>
                    </div>
                  </div>

                  <div class="col-md-6">
                    <div class="d-flex align-items-center justify-content-between border rounded p-3">
                      <div>
                        <label class="form-label mb-0" for="sa-disciplinary-system-enabled">Disciplinary Case System</label>
                        <br><small class="text-muted">Manage disciplinary cases. Turning off preserves all records and active sanctions.</small>
                      </div>
                      <div class="form-check form-switch ms-3">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                               id="sa-disciplinary-system-enabled" name="disciplinary_system_enabled" value="1"
                               data-setting-key="disciplinary_system_enabled"
                               {{ old('disciplinary_system_enabled', $generalSettings['disciplinary_system_enabled'] ?? '1') == '1' ? 'checked' : '' }}>
                      </div>
                    </div>
                  </div>

                  <div class="col-12">
                    <section class="border rounded p-3" aria-labelledby="sa-plus-settings-heading">
                      <h6 id="sa-plus-settings-heading">Player Plus purchases &amp; pricing</h6>
                      <label class="form-check form-switch">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch" name="player_rating_membership_enabled" value="1" data-setting-key="player_rating_membership_enabled" @checked(($generalSettings['player_rating_membership_enabled'] ?? '0') === '1')>
                        <span class="form-check-label">Player Plus · accept new purchases</span>
                      </label>
                      <small class="text-muted d-block">Off by default. Pausing sales keeps existing verified memberships accessible until expiry. Super Admin can always preview players.</small>
                      <label class="form-check form-switch mt-2">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch" data-setting-key="player_plus_coming_soon_enabled" @checked(($generalSettings['player_plus_coming_soon_enabled'] ?? '1') === '1')>
                        <span class="form-check-label">Show Coming Soon marketing while sales are paused</span>
                      </label>
                      <label class="form-label mt-3" for="sa-plus-price">Annual price per player (R)</label>
                      <div class="d-flex flex-wrap gap-2">
                        <input class="form-control" style="max-width:12rem;min-height:44px" id="sa-plus-price" name="player_plus_annual_price" type="number" min="{{ \App\Services\Performance\PlayerPlusService::amount(\App\Services\Performance\PlayerPlusService::MIN_PRICE_CENTS) }}" max="{{ \App\Services\Performance\PlayerPlusService::amount(\App\Services\Performance\PlayerPlusService::MAX_PRICE_CENTS) }}" step="0.01" value="{{ \App\Services\Performance\PlayerPlusService::amount(\App\Services\Performance\PlayerPlusService::priceCents()) }}" required>
                        <button class="btn btn-outline-primary" type="button" id="sa-plus-price-save" style="min-height:44px">Save annual price</button>
                      </div>
                      <small class="text-muted d-block mt-2">Applies to new checkouts only. Existing checkout prices and purchased terms remain unchanged.</small>
                      <p id="sa-plus-price-status" class="small mt-2" role="status"></p>
                      @include('backend.settings.partials.player-plus-monthly')
                      <a class="d-inline-block py-2" href="{{ route('superadmin.player-plus.index') }}">Review Plus payment issues</a>
                    </section>
                  </div>

                </div>
              </div>
            </div>
          </div>{{-- /registration --}}

          {{-- ════ C: PAYFAST FEE SETTINGS ════ --}}
          <div class="tab-pane fade" id="sa-spane-payfast" role="tabpanel">
            <div class="card mb-3">
              <div class="card-header">
                <h5 class="mb-0"><i class="ti ti-credit-card me-1"></i> PayFast Fee Settings</h5>
                <small class="text-muted">
                  These defaults apply when the payment method is unknown. The negotiated discount from PayFast benefits Cape Tennis – the convenor is charged at the rates set below.
                </small>
              </div>
              <div class="card-body">
                <div class="row g-3 mb-3">

                  <div class="col-md-4">
                    <label class="form-label" for="sa-payfast-fee-percentage">Default Fee Percentage (%)</label>
                    <div class="input-group">
                      <input type="number" step="0.01" min="0" max="100" class="form-control"
                             id="sa-payfast-fee-percentage" name="payfast_fee_percentage"
                             value="{{ old('payfast_fee_percentage', $payfastSettings['payfast_fee_percentage']->value ?? '3.2') }}">
                      <span class="input-group-text">%</span>
                    </div>
                    <small class="text-muted">Fallback percentage when payment method is not detected.</small>
                  </div>

                  <div class="col-md-4">
                    <label class="form-label" for="sa-payfast-fee-flat">Flat Fee per Transaction (R)</label>
                    <div class="input-group">
                      <span class="input-group-text">R</span>
                      <input type="number" step="0.01" min="0" class="form-control"
                             id="sa-payfast-fee-flat" name="payfast_fee_flat"
                             value="{{ old('payfast_fee_flat', $payfastSettings['payfast_fee_flat']->value ?? '2.00') }}">
                    </div>
                    <small class="text-muted">Applied to all payment methods.</small>
                  </div>

                  <div class="col-md-4">
                    <label class="form-label" for="sa-payfast-vat-rate">VAT Rate (%)</label>
                    <div class="input-group">
                      <input type="number" step="0.01" min="0" max="100" class="form-control"
                             id="sa-payfast-vat-rate" name="payfast_vat_rate"
                             value="{{ old('payfast_vat_rate', $payfastSettings['payfast_vat_rate']->value ?? '14') }}">
                      <span class="input-group-text">%</span>
                    </div>
                    <small class="text-muted">VAT applied on top of the fee.</small>
                  </div>

                </div>

                <h6 class="text-muted mt-3 mb-2"><i class="ti ti-list me-1"></i> Fee Percentage per Payment Method</h6>
                <div class="table-responsive">
                  <table class="table table-striped mb-0">
                    <thead class="table-light">
                      <tr>
                        <th style="width:200px;">Payment Method</th>
                        <th style="width:180px;">Fee Percentage</th>
                        <th>Example Fee on R200</th>
                      </tr>
                    </thead>
                    <tbody>
                      @foreach($paymentMethods as $methodKey => $methodLabel)
                        @php
                          $settingKey = "payfast_fee_pct_{$methodKey}";
                          $currentPct = old($settingKey, $payfastSettings[$settingKey]->value ?? '3.20');
                        @endphp
                        <tr>
                          <td class="align-middle fw-semibold">{{ $methodLabel }}</td>
                          <td>
                            <div class="input-group input-group-sm">
                              <input type="number" step="0.01" min="0" max="100"
                                     class="form-control sa-method-pct-input"
                                     name="{{ $settingKey }}"
                                     data-method="{{ $methodKey }}"
                                     value="{{ $currentPct }}">
                              <span class="input-group-text">%</span>
                            </div>
                          </td>
                          <td class="align-middle text-muted">
                            R <span class="sa-method-preview" data-method="{{ $methodKey }}">—</span>
                          </td>
                        </tr>
                      @endforeach
                    </tbody>
                  </table>
                </div>

                <div class="card bg-light mt-3 mb-0">
                  <div class="card-body py-2">
                    <strong>Fee Formula:</strong>
                    <code>((amount × percentage%) + R<span id="sa-previewFlat">{{ $payfastSettings['payfast_fee_flat']->value ?? '2.00' }}</span>) × (1 + <span id="sa-previewVat">{{ $payfastSettings['payfast_vat_rate']->value ?? '14' }}</span>%)</code>
                  </div>
                </div>
              </div>
            </div>
          </div>{{-- /payfast --}}

          {{-- ════ D: ACCESS & CONDUCT ════ --}}
          <div class="tab-pane fade" id="sa-spane-access" role="tabpanel">
            <div class="card mb-3">
              <div class="card-header">
                <h5 class="mb-0"><i class="ti ti-file-check me-1 text-success"></i> Code of Conduct &amp; Terms</h5>
                <small class="text-muted">
                  Enable or disable the Code of Conduct and Terms requirements site-wide. When enabled, players must accept these before registering.
                </small>
              </div>
              <div class="card-body">
                <div class="row g-3">

                  <div class="col-md-6">
                    <div class="d-flex align-items-center justify-content-between border rounded p-3">
                      <div>
                        <label class="form-label mb-0" for="sa-require-coc">Require Code of Conduct</label>
                        <br><small class="text-muted">Players must accept the Code of Conduct.</small>
                      </div>
                      <div class="form-check form-switch ms-3">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                               id="sa-require-coc" name="require_code_of_conduct" value="1"
                               data-setting-key="require_code_of_conduct"
                               {{ old('require_code_of_conduct', $generalSettings['require_code_of_conduct'] ?? '0') == '1' ? 'checked' : '' }}>
                      </div>
                    </div>
                  </div>

                  <div class="col-md-6">
                    <div class="d-flex align-items-center justify-content-between border rounded p-3">
                      <div>
                        <label class="form-label mb-0" for="sa-require-terms">Require Terms &amp; Conditions</label>
                        <br><small class="text-muted">Players must accept the Terms &amp; Conditions.</small>
                      </div>
                      <div class="form-check form-switch ms-3">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                               id="sa-require-terms" name="require_terms" value="1"
                               data-setting-key="require_terms"
                               {{ old('require_terms', $generalSettings['require_terms'] ?? '0') == '1' ? 'checked' : '' }}>
                      </div>
                    </div>
                  </div>

                  <div class="col-md-6">
                    <div class="d-flex align-items-center justify-content-between border rounded p-3">
                      <div>
                        <label class="form-label mb-0" for="sa-require-profile-update">Require Profile Update on Login</label>
                        <br><small class="text-muted">Players must update their profile details when logging in if incomplete or outdated.</small>
                      </div>
                      <div class="form-check form-switch ms-3">
                        <input class="form-check-input sa-toggle-setting" type="checkbox" role="switch"
                               id="sa-require-profile-update" name="require_profile_update" value="1"
                               data-setting-key="require_profile_update"
                               {{ old('require_profile_update', $generalSettings['require_profile_update'] ?? '1') == '1' ? 'checked' : '' }}>
                      </div>
                    </div>
                  </div>

                </div>
              </div>
            </div>

            {{-- ── Code of Conduct Content Editor ── --}}
            <div class="card mb-3">
              <div class="card-header d-flex align-items-center justify-content-between">
                <div>
                  <h6 class="mb-0"><i class="ti ti-file-text me-1 text-primary"></i> Code of Conduct Content</h6>
                  <small class="text-muted">Edit the text shown to players when accepting the Code of Conduct.</small>
                </div>
                <button type="button" class="btn btn-sm btn-primary sa-save-content-btn"
                        data-key="code_of_conduct_content"
                        data-editor="sa-coc-editor"
                        data-textarea="sa-coc-textarea">
                  <i class="ti ti-device-floppy me-1"></i> Save
                </button>
              </div>
              <div class="card-body">
                <div class="quill-wrapper border rounded" style="min-height:220px;">
                  <div id="sa-coc-editor" style="min-height:200px;"></div>
                </div>
                <textarea id="sa-coc-textarea" class="d-none">{{ $generalSettings['code_of_conduct_content'] ?? '' }}</textarea>
                <a href="{{ route('settings.index') }}#settings-content" class="d-inline-block mt-3">Edit Court Convenor Guide</a>
              </div>
            </div>

            {{-- ── Terms & Conditions Content Editor ── --}}
            <div class="card mb-3">
              <div class="card-header d-flex align-items-center justify-content-between">
                <div>
                  <h6 class="mb-0"><i class="ti ti-file-certificate me-1 text-primary"></i> Terms &amp; Conditions Content</h6>
                  <small class="text-muted">Edit the text shown to players when accepting the Terms &amp; Conditions.</small>
                </div>
                <button type="button" class="btn btn-sm btn-primary sa-save-content-btn"
                        data-key="terms_conditions_content"
                        data-editor="sa-terms-editor"
                        data-textarea="sa-terms-textarea">
                  <i class="ti ti-device-floppy me-1"></i> Save
                </button>
              </div>
              <div class="card-body">
                <div class="quill-wrapper border rounded" style="min-height:220px;">
                  <div id="sa-terms-editor" style="min-height:200px;"></div>
                </div>
                <textarea id="sa-terms-textarea" class="d-none">{{ $generalSettings['terms_conditions_content'] ?? '' }}</textarea>
              </div>
            </div>

          </div>{{-- /access --}}

        </div>{{-- /settings tab-content --}}

        <div class="mb-4 pt-2">
          <p class="small text-muted">Switches save immediately. Save All Settings saves the remaining form fields; monthly renewal settings use their own Save monthly settings button.</p>
          <button type="submit" class="btn btn-primary">
            <i class="ti ti-device-floppy me-1"></i> Save All Settings
          </button>
        </div>

      </form>

    </div>{{-- /settings --}}
    @endif

    {{-- ══ TAB: WALLETS ══ --}}
    @if($selectedTab === 'wallets')
    <div class="tab-pane show active p-3" id="sa-pane-wallets" role="region" aria-labelledby="sa-tab-wallets">

      @if(session('wallet_success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
          {{ session('wallet_success') }}
          <button type="button" class="btn-close" aria-label="Close" data-bs-dismiss="alert"></button>
        </div>
      @endif

      <div class="d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3 mb-3">
        <h5 class="mb-0"><i class="ti ti-wallet me-2 text-success"></i>User Wallets</h5>
        <form method="GET" action="{{ route('backend.superadmin.workspace') }}" class="d-flex flex-column flex-sm-row gap-2" role="search">
          <input type="hidden" name="tab" value="wallets">
          <label for="wallet-search" class="visually-hidden">Search user wallets</label>
          <div class="input-group">
            <span class="input-group-text" aria-hidden="true"><i class="ti ti-search"></i></span>
            <input type="search" id="wallet-search" name="wallet_search" class="form-control"
                   value="{{ $walletSearch }}" placeholder="Search name or email" maxlength="100">
          </div>
          <button type="submit" class="btn btn-primary">Search</button>
          @if($walletSearch !== '')
            <a href="{{ route('backend.superadmin.workspace', ['tab' => 'wallets']) }}" class="btn btn-outline-secondary">Clear</a>
          @endif
        </form>
      </div>

      <p class="small text-muted">Wallets are ordered by balance. Search by name or email to narrow the results.</p>
      @if($walletSearch !== '')
        <p class="text-muted small mb-3">
          {{ $wallets->total() }} {{ \Illuminate\Support\Str::plural('wallet', $wallets->total()) }} found for
          <strong>&ldquo;{{ $walletSearch }}&rdquo;</strong>
        </p>
      @endif

      <div class="table-responsive">
        <table class="table table-hover mb-0" id="dt-wallets">
          <thead class="table-light">
            <tr>
              <th>User</th>
              <th>Email</th>
              <th class="text-end">Balance</th>
              <th class="text-center">Transactions</th>
              <th class="text-center">Actions</th>
            </tr>
          </thead>
          <tbody>
            @forelse($wallets as $wallet)
              @php
                $walletOwner = $wallet->payable;
                $walletBalance = (float) $wallet->computed_balance;
              @endphp
              <tr>
                <td>
                  @if($walletOwner)
                    <a href="{{ route('user.show', $walletOwner->id) }}" class="fw-semibold text-primary">
                      {{ $walletOwner->name }}
                    </a>
                  @else
                    <span class="text-muted">Unknown</span>
                  @endif
                </td>
                <td><small class="text-muted">{{ $walletOwner->email ?? '—' }}</small></td>
                <td class="text-end fw-bold {{ $walletBalance > 0 ? 'text-success' : ($walletBalance < 0 ? 'text-danger' : 'text-muted') }}">
                  R {{ number_format($walletBalance, 2) }}
                </td>
                <td class="text-center">
                  <span class="badge bg-label-secondary">{{ $wallet->transactions_count }}</span>
                </td>
                <td class="text-center">
                  <div class="d-flex gap-1 justify-content-center">
                    <button type="button" class="btn btn-sm btn-outline-primary btn-wallet-add-tx"
                      data-user-id="{{ $wallet->payable_id }}"
                      data-user-name="{{ $walletOwner->name ?? '' }}"
                      data-wallet-balance="R {{ number_format($walletBalance, 2) }}"
                      title="Add Transaction">
                      <i class="ti ti-plus me-1"></i>Transact
                    </button>

                  </div>
                </td>
              </tr>
            @empty
              <tr>
                <td colspan="5" class="text-center text-muted py-4">
                  {{ $walletSearch !== '' ? 'No wallets match that name or email.' : 'No wallets found.' }}
                </td>
              </tr>
            @endforelse
          </tbody>
        </table>
      </div>

      <p class="small text-muted mt-3">{{ number_format($wallets->total()) }} matching wallets.</p>
      {{ $wallets->links() }}
    </div>{{-- /wallets --}}
    @endif

    {{-- ══ TAB: DISCIPLINARY ══ --}}
    @if($selectedTab === 'disciplinary')
    <div class="tab-pane show active p-3" id="sa-pane-disciplinary" role="region" aria-labelledby="sa-tab-disciplinary">

      <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0"><i class="ti ti-gavel me-2 text-danger"></i>Disciplinary Overview</h5>
        <div class="d-flex gap-2">
          <a href="{{ route('backend.disciplinary.cases.index') }}" class="btn btn-sm btn-primary">
            <i class="ti ti-scale me-1"></i>Case Centre
          </a>
          <a href="{{ route('backend.disciplinary.index') }}" class="btn btn-sm btn-outline-secondary">
            <i class="ti ti-history me-1"></i>Legacy Points
          </a>
          <a href="{{ route('backend.disciplinary.settings') }}" class="btn btn-sm btn-outline-secondary">
            <i class="ti ti-settings me-1"></i>Settings
          </a>
        </div>
      </div>

      {{-- Stat cards --}}
      <div class="row mb-4">
        <div class="col-sm-6 col-md-3 mb-3">
          <div class="card h-100" style="border:2px solid #ea5455;">
            <div class="card-body d-flex align-items-center gap-3 py-3">
              <span class="badge rounded-circle p-3" style="background-color:#ffe0e0;">
                <i class="ti ti-ban" style="font-size:1.3rem;color:#ea5455;"></i>
              </span>
              <div>
                <h4 class="mb-0">{{ number_format($activeSuspensionCount) }}</h4>
                <small class="text-muted">Active Suspensions</small>
              </div>
            </div>
          </div>
        </div>
        <div class="col-sm-6 col-md-3 mb-3">
          <div class="card h-100" style="border:2px solid #ff9f43;">
            <div class="card-body d-flex align-items-center gap-3 py-3">
              <span class="badge rounded-circle p-3" style="background-color:#fff4e0;">
                <i class="ti ti-alert-triangle" style="font-size:1.3rem;color:#ff9f43;"></i>
              </span>
              <div>
                <h4 class="mb-0">{{ number_format($disciplinaryStats['active_violations']) }}</h4>
                <small class="text-muted">Active Violations</small>
              </div>
            </div>
          </div>
        </div>
        <div class="col-sm-6 col-md-3 mb-3">
          <div class="card h-100" style="border:2px solid #7367f0;">
            <div class="card-body d-flex align-items-center gap-3 py-3">
              <span class="badge rounded-circle p-3" style="background-color:#ede9fb;">
                <i class="ti ti-users" style="font-size:1.3rem;color:#7367f0;"></i>
              </span>
              <div>
                <h4 class="mb-0">{{ number_format($disciplinaryStats['players_with_violations']) }}</h4>
                <small class="text-muted">Players with Active Pts</small>
              </div>
            </div>
          </div>
        </div>
        <div class="col-sm-6 col-md-3 mb-3">
          <div class="card h-100" style="border:2px solid #b0b8c1;">
            <div class="card-body d-flex align-items-center gap-3 py-3">
              <span class="badge rounded-circle p-3" style="background-color:#f0f0f0;">
                <i class="ti ti-history" style="font-size:1.3rem;color:#a0aab4;"></i>
              </span>
              <div>
                <h4 class="mb-0">{{ number_format($disciplinaryStats['total_suspensions']) }}</h4>
                <small class="text-muted">Total Suspensions (all time)</small>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="row">
        {{-- Active Suspensions --}}
        <div class="col-md-5 mb-4">
          <div class="card h-100">
            <div class="card-header">
              <h6 class="mb-0"><i class="ti ti-ban me-1 text-danger"></i>Active Suspensions</h6>
            </div>
            @if($activeSuspensions->isEmpty())
              <div class="card-body text-center text-muted py-4">
                <i class="ti ti-check-circle text-success me-1"></i>No active suspensions.
              </div>
            @else
              <div class="table-responsive">
                <table class="table table-hover mb-0">
                  <thead class="table-light">
                    <tr>
                      <th>Player</th>
                      <th>#</th>
                      <th>Ends</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody>
                    @foreach($activeSuspensions as $s)
                      <tr>
                        <td>
                          <a href="{{ route('backend.disciplinary.player', $s->player_id) }}" class="text-primary">
                            {{ $s->player->full_name ?? '—' }}
                          </a>
                        </td>
                        <td><span class="badge bg-label-danger">{{ $s->suspension_number }}</span></td>
                        <td>{{ $s->ends_at->format('d M Y') }}</td>
                        <td>
                          <form action="{{ route('backend.disciplinary.suspension.lift', $s->id) }}"
                                method="POST" onsubmit="return confirm('Lift this suspension?');">
                            @csrf
                            <button type="submit" class="btn btn-xs btn-outline-secondary" title="Lift" aria-label="Lift">
                              <i class="ti ti-lock-open"></i>
                            </button>
                          </form>
                        </td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
            @endif
            <div class="card-footer text-end">
              <a href="{{ route('backend.disciplinary.index') }}" class="btn btn-sm btn-outline-secondary">
                View All &rarr;
              </a>
            </div>
          </div>
        </div>

        {{-- Recent Violations --}}
        <div class="col-md-7 mb-4">
          <div class="card h-100">
            <div class="card-header">
              <h6 class="mb-0"><i class="ti ti-alert-triangle me-1 text-warning"></i>Recent Violations</h6>
            </div>
            @if($recentViolations->isEmpty())
              <div class="card-body text-center text-muted py-4">
                <i class="ti ti-check-circle text-success me-1"></i>No violations recorded.
              </div>
            @else
              <div class="table-responsive">
                <table class="table table-hover mb-0">
                  <thead class="table-light">
                    <tr>
                      <th>Date</th>
                      <th>Player</th>
                      <th>Type</th>
                      <th>Pts</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    @foreach($recentViolations as $v)
                      @php
                        $expiryDate = \Carbon\Carbon::now()->subDays($disciplinaryStats['threshold'])->toDateString();
                      @endphp
                      <tr>
                        <td>{{ $v->violation_date->format('d M Y') }}</td>
                        <td>
                          <a href="{{ route('backend.disciplinary.player', $v->player_id) }}" class="text-primary">
                            {{ $v->player->full_name ?? '—' }}
                          </a>
                        </td>
                        <td>
                          <span class="badge bg-label-{{ match($v->violationType->category ?? '') {
                            'on_court' => 'warning',
                            'withdrawal' => 'info',
                            'no_show' => 'danger',
                            'abuse' => 'danger',
                            default => 'secondary'
                          } }}">
                            {{ $v->violationType->name ?? '—' }}
                          </span>
                        </td>
                        <td><strong>{{ $v->points_assigned }}</strong></td>
                        <td>
                          @if($v->is_expired)
                            <span class="badge bg-secondary">Expired</span>
                          @else
                            <span class="badge bg-success">Active</span>
                          @endif
                        </td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
            @endif
            <div class="card-footer text-end">
              <a href="{{ route('backend.disciplinary.index') }}" class="btn btn-sm btn-outline-secondary">
                View All &rarr;
              </a>
            </div>
          </div>
        </div>
      </div>

      <div class="mt-3">{{ $activeSuspensions->links() }}</div>
    </div>{{-- /disciplinary --}}
    @endif

  </div>{{-- /tab-content --}}
</div>{{-- /main tabs card --}}
</div>{{-- /.sa-shell --}}

{{-- ── Withdrawal / Refund Detail Modal ───────────────────────────── --}}
@if($selectedTab === 'audit')
<div class="modal fade" id="modal-activity-detail" tabindex="-1" aria-labelledby="modal-activity-detail-label" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="modal-activity-detail-label">
          <i class="ti ti-file-description me-1 text-info"></i> Activity Detail
        </h5>
        <button type="button" class="btn-close" aria-label="Close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body" id="modal-activity-detail-body">
        {{-- populated via JS --}}
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>{{-- /#modal-activity-detail --}}
@endif

{{-- ── Wallet Add Transaction Modal ──────────────────────────────── --}}
@if($selectedTab === 'wallets')
<div class="modal fade" id="modal-wallet-add-tx" tabindex="-1" aria-labelledby="modal-wallet-add-tx-label" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="modal-wallet-add-tx-label">
          <i class="ti ti-wallet me-1 text-primary"></i> Add Wallet Transaction
        </h5>
        <button type="button" class="btn-close" aria-label="Close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form id="form-wallet-add-tx" method="POST">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
        <div class="modal-body">
          <p id="wallet-add-tx-user-label" class="mb-3 text-muted"></p>
          <div class="mb-3">
            <label class="form-label">Type</label>
            <div class="d-flex gap-3">
              <div class="form-check">
                <input class="form-check-input" type="radio" name="type" id="tx-type-credit" value="credit" checked>
                <label class="form-check-label text-success fw-semibold" for="tx-type-credit">Credit (add funds)</label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="radio" name="type" id="tx-type-debit" value="debit">
                <label class="form-check-label text-danger fw-semibold" for="tx-type-debit">Debit (deduct funds)</label>
              </div>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label" for="tx-amount">Amount (R)</label>
            <div class="input-group">
              <span class="input-group-text">R</span>
              <input type="number" step="0.01" min="0.01" class="form-control" id="tx-amount" name="amount" required placeholder="0.00">
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label" for="tx-reference">Reference</label>
            <input type="text" class="form-control" id="tx-reference" name="reference" maxlength="255" placeholder="Optional note">
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm">
            <i class="ti ti-device-floppy me-1"></i> Save Transaction
          </button>
        </div>
      </form>
    </div>
  </div>
</div>{{-- /#modal-wallet-add-tx --}}
@endif


</div>
@endsection

@section('page-script')
<script>
$(function () {

  // ── Login Audit DataTable (lazy init) ──────────────────────────
  var dtLogin = null;
  function initLoginAudit() {
    if (!dtLogin) {
      dtLogin = $('#dt-login-audit').DataTable({
        ordering: true, order: [[0,'desc']], pageLength: 25,
        columnDefs: [{ targets: 6, orderable: false }]
      });
    } else { dtLogin.columns.adjust().draw(false); }
  }

  // ── Activity Log DataTables ────────────────────────────────────
  var dtGrouped = null, dtRaw = null;
  function initGrouped() {
    if (!dtGrouped) {
      dtGrouped = $('#dt-activity').DataTable({
        ordering: true, order: [[0,'desc']], pageLength: 25,
        columnDefs: [
          { targets: 4, visible: false },
          { targets: 5, orderable: false, searchable: false }
        ]
      });
    } else { dtGrouped.columns.adjust().draw(false); }
  }
  function initRaw() {
    if (!dtRaw) {
      dtRaw = $('#dt-activity-raw').DataTable({
        ordering: true, order: [[0,'desc']], pageLength: 25,
        columnDefs: [{ targets: 4, orderable: false, searchable: false }]
      });
    } else { dtRaw.columns.adjust().draw(false); }
  }

  function initVisibleAudit() {
    if ($('#sa-pane-login').hasClass('active')) initLoginAudit();
    if ($('#sa-pane-activity').hasClass('active')) {
      if ($('#sa-activity-toggle').is(':checked')) {
        $('#sa-activity-raw-wrap').addClass('d-none');
        $('#sa-activity-grouped-wrap').removeClass('d-none');
        initGrouped();
      } else {
        $('#sa-activity-grouped-wrap').addClass('d-none');
        $('#sa-activity-raw-wrap').removeClass('d-none');
        initRaw();
      }
    }
  }

  // ── Activity Detail Modal ───────────────────────────────────────
  var detailElement = document.getElementById('modal-activity-detail');
  var $detailModal = detailElement ? new bootstrap.Modal(detailElement) : null;
  $(document).on('click', '.btn-activity-detail', function () {
    var log   = $(this).data('log');
    var desc  = $(this).data('desc');
    var user  = $(this).data('user');
    var date  = $(this).data('date');
    var props = $(this).data('props') || {};

    var labelMap = {
      player: 'Player',
      event: 'Event',
      category: 'Category',
      method: 'Refund Method',
      refund_allowed: 'Refund Allowed',
      gross: 'Gross',
      fee: 'Fee',
      net: 'Net',
      bank: 'Bank Name',
      pf_payment_id: 'PayFast Payment ID',
      registration_id: 'Registration #',
      order_id: 'Order #',
      amount: 'Amount',
      reference: 'Reference',
      type: 'Type',
    };

    var badgeClass = { withdrawal: 'bg-label-warning', refund: 'bg-label-success', wallet: 'bg-label-info' };
    var badge = '<span class="badge ' + (badgeClass[log] || 'bg-label-secondary') + ' me-1">' + log + '</span>';

    var html = '<p class="mb-2">' + badge + '<strong>' + $('<span>').text(desc).html() + '</strong></p>';
    html += '<table class="table table-sm table-bordered mb-0"><tbody>';
    html += '<tr><th class="text-muted" style="width:40%">User</th><td>' + $('<span>').text(user).html() + '</td></tr>';
    html += '<tr><th class="text-muted">Date</th><td>' + $('<span>').text(date).html() + '</td></tr>';

    $.each(props, function (key, val) {
      if (key === 'attributes' || key === 'old') return; // skip spatie internals
      var label = labelMap[key] || key.replace(/_/g,' ').replace(/\b\w/g, function(c){ return c.toUpperCase(); });
      var display = val;
      if (key === 'method') {
        var methodLabels = { wallet: 'Wallet', bank: 'Bank EFT', payfast: 'PayFast' };
        display = methodLabels[val] || val;
      }
      if (typeof val === 'boolean') display = val ? 'Yes' : 'No';
      if ((key === 'gross' || key === 'fee' || key === 'net' || key === 'amount') && val !== null && val !== undefined) {
        display = 'R' + parseFloat(val).toFixed(2);
      }
      html += '<tr><th class="text-muted">' + $('<span>').text(label).html() + '</th><td>' + $('<span>').text(display).html() + '</td></tr>';
    });

    html += '</tbody></table>';
    $('#modal-activity-detail-body').html(html);
    $detailModal.show();
  });

  $('#sa-tab-login, #sa-tab-activity').on('shown.bs.tab', initVisibleAudit);

  // ── Grouped / Raw toggle ────────────────────────────────────────
  $('#sa-activity-toggle').on('change', function () {
    if ($(this).is(':checked')) {
      $('#sa-activity-raw-wrap').addClass('d-none');
      $('#sa-activity-grouped-wrap').removeClass('d-none');
      initGrouped();
    } else {
      $('#sa-activity-grouped-wrap').addClass('d-none');
      $('#sa-activity-raw-wrap').removeClass('d-none');
      initRaw();
    }
  });

  // ── Filter by log name ──────────────────────────────────────────
  $('#sa-activity-filter').on('change', function () {
    var val = $(this).val();
    if (dtGrouped) { val ? dtGrouped.column(4).search(val).draw() : dtGrouped.column(4).search('').draw(); }
    if (dtRaw)     { val ? dtRaw.column(2).search('^'+val+'$',true,false).draw() : dtRaw.column(2).search('').draw(); }
  });

  // ── PayFast live fee preview (Settings tab) ──────────────────────
  function saCalcFee(pct, flat, vat, amount) {
    return ((amount * pct / 100) + flat) * (1 + vat / 100);
  }

  function saUpdatePreviews() {
    var flat = parseFloat($('#sa-payfast-fee-flat').val()) || 0;
    var vat  = parseFloat($('#sa-payfast-vat-rate').val()) || 0;

    $('#sa-previewFlat').text(flat.toFixed(2));
    $('#sa-previewVat').text(vat);

    $('.sa-method-pct-input').each(function () {
      var method = $(this).data('method');
      var pct    = parseFloat($(this).val()) || 0;
      var fee    = saCalcFee(pct, flat, vat, 200);
      $('.sa-method-preview[data-method="' + method + '"]').text(fee.toFixed(2));
    });
  }

  saUpdatePreviews();
  $(document).on('input', '.sa-method-pct-input, #sa-payfast-fee-flat, #sa-payfast-vat-rate', saUpdatePreviews);

  // ── Settings toggles — auto-save on change ───────────────────
  var saToggleUrl = '{{ route('settings.store.single') }}';
  var saToggleToken = $('meta[name="csrf-token"]').attr('content')
                   || $('input[name="_token"]').first().val();

  $('#sa-plus-price-save').on('click', function () {
    if (saSavingAll) return;
    var button = $(this);
    var input = document.getElementById('sa-plus-price');
    if (!input.reportValidity()) return;
    saPendingSettingsSaves++;
    button.prop('disabled', true);
    $.ajax({url: '{{ route('settings.player-plus-price') }}', method: 'POST',
      data: {_token: saToggleToken, player_plus_annual_price: input.value},
      success: function (response) { $('#sa-plus-price-status').text(response.message); },
      error: function (xhr) { $('#sa-plus-price-status').text(xhr.responseJSON?.errors?.player_plus_annual_price?.[0] || 'The annual price could not be saved.'); },
      complete: function () { saPendingSettingsSaves--; button.prop('disabled', false); }
    });
  });

  function saShowToast(message, isError) {
    var $toast = $('#sa-settings-toast');
    var $msg   = $('#sa-settings-toast-msg');
    $toast.removeClass('d-none alert-success alert-danger show');
    $toast.addClass(isError ? 'alert-danger' : 'alert-success').addClass('show').removeClass('d-none');
    $msg.text(message);
    clearTimeout($toast.data('hideTimer'));
    if (!isError) {
      $toast.data('hideTimer', setTimeout(function () {
        $toast.removeClass('show').addClass('d-none');
      }, 3000));
    }
  }

  $('#sa-settings-toast-close').on('click', function () {
    $('#sa-settings-toast').removeClass('show').addClass('d-none');
  });

  var saPendingSettingsSaves = 0;
  var saSavingAll = false;
  $(document).on('change', '.sa-toggle-setting', function () {
    var key   = $(this).data('setting-key');
    var value = $(this).is(':checked') ? '1' : '0';
    var $el   = $(this);

    if (saSavingAll) return;
    saPendingSettingsSaves++;
    $el.prop('disabled', true);

    $.ajax({
      url:     saToggleUrl,
      method:  'POST',
      data:    { _token: saToggleToken, key: key, value: value },
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      success: function (res) {
        saShowToast(res.message || 'Setting saved.', false);
      },
      error: function (xhr) {
        var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Save failed. Please try again.';
        saShowToast(msg, true);
        $el.prop('checked', value === '0');
      },
      complete: function () {
        saPendingSettingsSaves--;
        $el.prop('disabled', false);
      }
    });
  });

  // ── Email template save ───────────────────────────────────────
  var saTemplateUrl = '{{ route('settings.store.template') }}';

  $(document).on('click', '.sa-save-template', function () {
    if (saSavingAll) return;
    saPendingSettingsSaves++;
    var $btn       = $(this);
    var type       = $btn.data('type');
    var subjectId  = $btn.data('subject-id');
    var bodyId     = $btn.data('body-id');
    var subject    = $('#' + subjectId).val();
    var body       = $('#' + bodyId).val();

    $btn.prop('disabled', true).html('<i class="ti ti-loader ti-spin me-1"></i> Saving…');

    $.ajax({
      url:     saTemplateUrl,
      method:  'POST',
      data:    { _token: saToggleToken, type: type, subject: subject, body: body },
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      success: function (res) {
        saShowToast(res.message || 'Template saved.', false);
      },
      error: function (xhr) {
        var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Save failed. Please try again.';
        saShowToast(msg, true);
      },
      complete: function () {
        saPendingSettingsSaves--;
        $btn.prop('disabled', false).html('<i class="ti ti-device-floppy me-1"></i> Save Template');
      }
    });
  });

  // ── Placeholder badges — click to insert at cursor ───────────
  $(document).on('click', '.sa-placeholder-badge', function () {
    var ph       = $(this).text().trim();
    var $collapse = $(this).closest('.collapse');
    var $textarea = $collapse.find('textarea');

    if ($textarea.length) {
      var el    = $textarea[0];
      var start = el.selectionStart;
      var end   = el.selectionEnd;
      var val   = el.value;
      el.value = val.substring(0, start) + ph + val.substring(end);
      el.selectionStart = el.selectionEnd = start + ph.length;
      el.focus();
    } else {
      // Subject field
      var $input = $collapse.find('input[type="text"]:focus');
      if (!$input.length) $input = $collapse.find('input[type="text"]');
      if ($input.length) {
        var iEl    = $input[0];
        var iStart = iEl.selectionStart;
        var iEnd   = iEl.selectionEnd;
        var iVal   = iEl.value;
        iEl.value = iVal.substring(0, iStart) + ph + iVal.substring(iEnd);
        iEl.selectionStart = iEl.selectionEnd = iStart + ph.length;
        iEl.focus();
      }
    }
  });

  // ── Settings form — AJAX save ─────────────────────────────────
  $('#sa-settings-form').on('submit', function (e) {
    e.preventDefault();
    if (saSavingAll) return;
    if (saPendingSettingsSaves > 0) {
      saShowToast('Wait for the pending settings changes to finish saving, then save the form.', true);
      return;
    }
    var $form   = $(this);
    var $btn    = $form.find('button[type="submit"]');

    var payload = $form.serialize();
    var $controls = $form.find(':input:enabled');
    saSavingAll = true;
    $controls.prop('disabled', true);
    $btn.html('<i class="ti ti-loader ti-spin me-1"></i> Saving…');

    $.ajax({
      url:     $form.attr('action'),
      method:  'POST',
      data:    payload,
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      success: function (res) {
        saShowToast(res.message || 'Settings saved successfully.', false);
      },
      error: function (xhr) {
        var errs = '';
        if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
          errs = Object.values(xhr.responseJSON.errors).flat().join(' ');
        } else {
          errs = (xhr.responseJSON && xhr.responseJSON.message) || 'An error occurred. Please try again.';
        }
        saShowToast(errs, true);
      },
      complete: function () {
        saSavingAll = false;
        $controls.prop('disabled', false);
        $btn.prop('disabled', false).html('<i class="ti ti-device-floppy me-1"></i> Save All Settings');
      }
    });
  });

  // Preserve local subtab context without loading another workspace's records.
  function saLocalTabs(group, prefix, parameter, allowed) {
    if (!document.getElementById(group)) return;
    $('#' + group + ' [data-bs-toggle]').on('shown.bs.tab', function (event) {
      var name = event.target.id.slice(prefix.length);
      if (!allowed.includes(name)) return;
      var url = new URL(window.location.href);
      url.searchParams.set(parameter, name);
      window.history.replaceState(null, '', url);
    });
    var requested = new URLSearchParams(window.location.search).get(parameter);
    if (allowed.includes(requested)) {
      var button = document.getElementById(prefix + requested);
      if (button) bootstrap.Tab.getOrCreateInstance(button).show();
    }
  }
  saLocalTabs('sa-settings-tabs', 'sa-stab-', 'settings_tab', ['email', 'registration', 'payfast', 'access']);
  saLocalTabs('sa-audit-tabs', 'sa-tab-', 'audit_tab', ['login', 'activity']);

  // Server-selected lists use server pagination; do not search only one page in DataTables.
  initVisibleAudit();

  // ── Add Transaction Modal ──────────────────────────────────────
  var walletModalElement = document.getElementById('modal-wallet-add-tx');
  var addTxModal = walletModalElement ? new bootstrap.Modal(walletModalElement) : null;

  $(document).on('click', '.btn-wallet-add-tx', function () {
    var userId  = $(this).data('user-id');
    var name    = $(this).data('user-name');
    var balance = $(this).data('wallet-balance');
    var url     = '{{ url("backend/superadmin/wallets/users") }}/' + userId + '/transaction';

    $('#form-wallet-add-tx').attr('action', url);
    $('#wallet-add-tx-user-label').html(
      '<i class="ti ti-user me-1"></i><strong>' + $('<span>').text(name).html() + '</strong>' +
      ' &mdash; Current balance: <span class="text-success fw-bold">' + $('<span>').text(balance).html() + '</span>'
    );
    $('#tx-type-credit').prop('checked', true);
    $('#form-wallet-add-tx input[name="amount"]').val('');
    $('#form-wallet-add-tx input[name="reference"]').val('');
    addTxModal.show();
  });

  // ── Wallet delete confirmation ──────────────────────────────────


// ── Quill content editors (Code of Conduct & Terms) ──────────────
(function () {
  if (!document.getElementById('sa-coc-editor')) return;
  var quillToolbar = [
    [{ 'header': [1, 2, 3, false] }],
    ['bold', 'italic', 'underline'],
    [{ 'list': 'ordered' }, { 'list': 'bullet' }],
    ['link'],
    ['clean']
  ];

  function initContentEditor(editorId, textareaId) {
    var editor   = new Quill('#' + editorId, { theme: 'snow', modules: { toolbar: quillToolbar } });
    var textarea = document.getElementById(textareaId);
    if (textarea && textarea.value) { editor.root.innerHTML = textarea.value; }
    editor.on('text-change', function () { textarea.value = editor.root.innerHTML; });
    return editor;
  }

  initContentEditor('sa-coc-editor',   'sa-coc-textarea');
  initContentEditor('sa-terms-editor', 'sa-terms-textarea');

  var saContentUrl   = '{{ route('settings.store.content') }}';
  var saContentToken = $('meta[name="csrf-token"]').attr('content')
                     || $('input[name="_token"]').first().val();

  $(document).on('click', '.sa-save-content-btn', function () {
    if (saSavingAll) return;
    saPendingSettingsSaves++;
    var $btn     = $(this);
    var key      = $btn.data('key');
    var textarea = document.getElementById($btn.data('textarea'));

    $btn.prop('disabled', true).html('<i class="ti ti-loader me-1"></i> Saving...');

    $.ajax({
      url:         saContentUrl,
      method:      'POST',
      contentType: 'application/json',
      data:        JSON.stringify({ key: key, content: textarea.value }),
      headers:     { 'X-CSRF-TOKEN': saContentToken, 'X-Requested-With': 'XMLHttpRequest' },
      success: function (res) {
        saShowToast(res.message || 'Content saved.', false);
        $btn.html('<i class="ti ti-check me-1"></i> Saved');
        setTimeout(function () { $btn.html('<i class="ti ti-device-floppy me-1"></i> Save'); }, 2000);
      },
      error: function (xhr) {
        var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Save failed. Please try again.';
        saShowToast(msg, true);
        $btn.html('<i class="ti ti-device-floppy me-1"></i> Save');
      },
      complete: function () {
        saPendingSettingsSaves--;
        $btn.prop('disabled', false);
      }
    });
  });
}());
});
</script>
@endsection
