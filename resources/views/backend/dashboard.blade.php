@extends('layouts.backend')

@section('title', 'Dashboard')

{{-- ================= VENDOR CSS ================= --}}
@section('vendor-style')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-bs5/datatables.bootstrap5.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-responsive-bs5/responsive.bootstrap5.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/datatables-buttons-bs5/buttons.bootstrap5.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/animate-css/animate.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/select2/select2.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/toastr/toastr.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/quill/typography.css') }}" />
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/quill/katex.css') }}" />
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/quill/editor.css') }}" />
@endsection

{{-- ================= PAGE CSS ================= --}}
@section('page-style')
<link rel="stylesheet" href="{{ asset('assets/vendor/css/pages/page-user-view.css') }}">
<style>
  .card-header h3 { font-size: 1.25rem; font-weight: 600; }
  #dashboard-account .card-header { flex-wrap: wrap; gap: .75rem; }
  #dashboard-account .btn { min-height: 44px; }
  .dashboard-profile-heading { display: flex; align-items: center; gap: 1rem; }
  .dashboard-profile-heading > div { min-width: 0; overflow-wrap: anywhere; }
  .dashboard-profile-heading img { flex-shrink: 0; object-fit: cover; }
  .dashboard-profile-details { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem 1.5rem; }
  .dashboard-profile-details li { min-width: 0; overflow-wrap: anywhere; }
  .dashboard-profile-details li span.fw-semibold { display: block; font-size: .8rem; color: #6f6b7d; margin-bottom: .25rem; }
  .dashboard-linked-player-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; }
  .dashboard-linked-player-heading > div:first-child { min-width: 0; overflow-wrap: anywhere; }
  .dashboard-player-actions { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .75rem; }
  #dashboard-account .linked-player-row:last-child { border-bottom: 0 !important; margin-bottom: 0 !important; padding-bottom: 0 !important; }
  #wallet-history { scroll-margin-top: 100px; }
  .dashboard-wallet-table th:nth-child(3), .dashboard-wallet-table td:nth-child(3) { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
  .dashboard-wallet-table td:first-child:not([colspan]) { white-space: nowrap; }
  .dashboard-wallet-table td:nth-child(4) { overflow-wrap: anywhere; min-width: 140px; }
  .dashboard-wallet-table:has(td[colspan]) thead { display: none; }
  .dashboard-tabs { border-bottom: 1px solid #e7e7ef; }
  .dashboard-tabs .nav-link { border-radius: .6rem .6rem 0 0; padding: .7rem 1rem; font-weight: 600; color: #6f6b7d; }
  .dashboard-tabs .nav-link.active { color: #7367f0; background: #f4f3ff; }
  .dashboard-events-card { border: 1px solid #ebeaf0; box-shadow: 0 .25rem 1rem rgba(47, 43, 61, .06); }
  .dashboard-section-header { padding: 1.25rem 1.5rem; border-bottom: 1px solid #ebeaf0; }
  .dashboard-events-card .datatable-events thead th { background: #f8f8fb; color: #6f6b7d; font-size: .72rem; letter-spacing: .06em; text-transform: uppercase; white-space: nowrap; }
  .dashboard-events-card .datatable-events tbody tr { border-bottom: 1px solid #f0eff3; }
  .dashboard-events-card .datatable-events tbody td { padding: 1rem .75rem; color: #6f6b7d; }
  .dashboard-event-name { display: inline-block; max-width: 250px; color: #4b4658; font-weight: 600; line-height: 1.3; }
  .dashboard-event-date { display: block; color: #4b4658; font-weight: 600; white-space: nowrap; }
  .dashboard-event-time { display: block; color: #a5a3ae; font-size: .75rem; margin-top: .15rem; }
  .dashboard-event-actions { display: flex; flex-wrap: wrap; gap: .4rem; min-width: 150px; }
  .dashboard-event-actions .btn { margin: 0 !important; }
  .dashboard-event-card { border: 1px solid #ebeaf0; border-radius: .75rem; padding: 1rem; height: 100%; }
  .dashboard-event-card__meta { color: #6f6b7d; font-size: .875rem; }
  .dashboard-event-card__actions { display: flex; flex-wrap: wrap; gap: .4rem; }
  .upcoming-event-card { border: 1px solid #ebeaf0; border-radius: .75rem; padding: 1rem; height: 100%; background: #fff; }
  .dashboard-event-card__actions .btn, .dashboard-tabs .nav-link { min-height: 44px; }
  .dashboard-event-card__actions .btn { display: inline-flex; align-items: center; justify-content: center; }
  .dashboard-account > summary { cursor: pointer; min-height: 44px; }
  .dashboard-account > summary::marker { color: #7367f0; }
  .dashboard-account > summary .text-muted { margin-left: .75rem; }
  .dashboard-account[open] > summary { border-color: #7367f0; }
  @media (max-width: 767.98px) {
    .dashboard-profile-details { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .dashboard-linked-player-heading { flex-wrap: wrap; }
    .dashboard-player-actions .btn { flex: 1 1 140px; }
    .dashboard-profile-actions .btn { flex: 1 1 140px; }
    .dashboard-event-card__actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); width: 100%; }
    .dashboard-event-card__actions .dropdown > .btn { width: 100%; }
    .dashboard-event-card__actions .dropdown-item { min-height: 44px; display: flex; align-items: center; }
    .dashboard-account > summary .text-muted { display: block; margin-left: 0; }
    .dashboard-section-header { flex-wrap: wrap; }
    .dashboard-section-header { align-items: flex-start !important; gap: 1rem; }
    .dashboard-event-name { max-width: 180px; }
    .dashboard-events-card .datatable-events tbody td { padding: .8rem .6rem; }
  }
</style>
@endsection

{{-- ================= VENDOR JS ================= --}}
@section('vendor-script')
<script src="{{ asset('assets/vendor/libs/moment/moment.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/cleavejs/cleave.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/cleavejs/cleave-phone.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/select2/select2.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/toastr/toastr.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/quill/katex.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/quill/quill.js') }}"></script>
@endsection

@section('content')
@php
  $showDashboardTabs = collect($tabs)->contains(true);
@endphp
<x-backend.page-header :title="$showDashboardTabs ? 'Admin home' : 'My dashboard'" eyebrow="Cape Tennis" :subtitle="$showDashboardTabs ? 'Choose an event or an administration task.' : 'Your profile, players and events.'" icon="ti-layout-dashboard" />

<input type="hidden" value="{{ $user->id }}" id="user">

<x-player-plus-renewal-help />

<div class="row">

  @if($showDashboardTabs)
  <div class="col-12" id="dashboard-work">
    @include('templates.adminDashboardTemplate')
  </div>
  @endif

  {{-- ================= PERSONAL ACCOUNT ================= --}}
  <div class="col-12" id="dashboard-account">
    @if($showDashboardTabs)
    <details class="dashboard-account mb-4" id="my-account" @if(request()->has('wallet_page') || request()->boolean('manage_players')) open @endif>
      <summary class="card p-3 mb-3"><span class="fw-semibold">My Account</span><span class="text-muted small">Profile, linked players and wallet history</span></summary>
    @endif
    <div class="card mb-4">
      <div class="card-body">
        <div class="dashboard-profile-heading">
        <img src="{{ $user->profile_photo_url ?? asset('assets/img/avatars/default.svg') }}"
             class="rounded-circle" alt=""
             width="64" height="64">
        <div>
        <h2 class="h4 mb-1">{{ $user->userName ?: $user->name }} {{ $user->userSurname }}</h2>
        <div class="text-muted">{{ $user->email }}</div>

        @if($user->hasRole('super-user'))
        <div class="text-muted small mt-2"><i class="ti ti-shield me-1" aria-hidden="true"></i>Platform administrator · {{ $managedEventCount }} events available</div>
        @elseif($managedEventCount > 0)
        <div class="text-muted small mt-2"><i class="ti ti-calendar me-1" aria-hidden="true"></i>Event administrator · {{ $managedEventCount }} {{ \Illuminate\Support\Str::plural('event', $managedEventCount) }}</div>
        @endif
        </div>
        </div>
        <hr class="my-4">

        <ul class="list-unstyled dashboard-profile-details">
          <li class="mb-2"><span class="fw-semibold">Username:</span> {{ $user->name }}</li>
          <li class="mb-2"><span class="fw-semibold">Name:</span> {{ $user->userName ?? '-' }}</li>
          <li class="mb-2"><span class="fw-semibold">Surname:</span> {{ $user->userSurname ?? '-' }}</li>
          <li class="mb-2"><span class="fw-semibold">Contact:</span> {{ $user->cell_nr ?? '-' }}</li>

          <li class="mb-2">
            <span class="fw-semibold">Wallet Balance:</span>
            <span class="badge bg-label-success">
              R {{ number_format($user->wallet?->balance ?? 0, 2) }}
            </span>
          </li>
        </ul>

        <div class="d-flex flex-wrap gap-2 mt-3 dashboard-profile-actions">
          <a href="{{ route('account.statement') }}" class="btn btn-outline-primary btn-sm">
            <i class="ti ti-file-invoice me-1"></i> Account statement
          </a>
          <a href="{{ route('backend.dashboard', ['wallet_page' => 1]) }}#wallet-history" class="btn btn-outline-info btn-sm">
            <i class="ti ti-wallet me-1"></i> Wallet history
          </a>
          <button class="btn btn-primary btn-sm"
                  data-bs-toggle="modal"
                  data-bs-target="#editUser">
            <i class="ti ti-user-edit me-1"></i> Edit Profile
          </button>
          @can('super-user')
          <a href="{{ route('settings.index') }}" class="btn btn-outline-secondary btn-sm" data-super-admin-only>
            <i class="ti ti-settings me-1"></i> Settings
          </a>
          @endcan
        </div>
      </div>
    </div>

    {{-- ================= PLAYERS ================= --}}
    <div class="card">
      <div class="card-header d-flex justify-content-between">
        <div><h3 class="m-0"><i class="ti ti-users me-1"></i> Players Linked</h3><p class="text-muted small mt-1 mb-0">Manage profiles, agreements and My Tennis access.</p></div>
        <button class="btn btn-sm btn-secondary addPlayerToProfile"
                data-bs-toggle="modal"
                data-bs-target="#addProfileModal">
          <i class="ti ti-link me-1"></i> Link Player
        </button>
      </div>

      <div class="card-body">
        @forelse($user->players as $player)
          @php
            $profileStatus = $player->getProfileStatus();
            $agreementStatus = $player->hasAcceptedLatestAgreement();
          @endphp
          <div class="linked-player-row mb-3 pb-3 border-bottom">
            <div class="dashboard-linked-player-heading">
              <div>
                <a href="{{ route('player.profile.edit', $player) }}"
                   class="fw-semibold"
                   title="Update player profile">
                  {{ $player->name }} {{ $player->surname }}
                </a>
                @if($player->isMinor())
                  <span class="badge bg-info ms-1">Minor</span>
                @endif
                <div class="text-muted small mt-1">{{ $player->email }}</div>
                <div class="dashboard-player-actions">
                  <a href="{{ route('my.tennis', ['player' => $player->id, 'tab' => 'profile']) }}" class="btn btn-sm btn-primary">My Tennis &amp; Plus</a>
                  <a href="{{ route('player.profile.edit', $player) }}" class="btn btn-sm btn-outline-secondary">Edit profile</a>
                </div>
              </div>

              <div class="btn-group btn-group-sm">
                <button
                  type="button" class="btn btn-outline-danger btn-sm unlink-player"
                  aria-label="Unlink {{ $player->name }} {{ $player->surname }}"
                  data-user="{{ $user->id }}"
                  data-player="{{ $player->id }}">
                  <i class="ti ti-unlink me-1" aria-hidden="true"></i> Unlink
                </button>
              </div>
            </div>

            {{-- Status Badges --}}
            <div class="mt-2 d-flex flex-wrap gap-2">
              {{-- Profile Status --}}
              <a href="{{ route('player.profile.edit', $player) }}" 
                 class="badge bg-{{ $profileStatus['badge'] }} text-decoration-none"
                 title="Click to update profile">
                <i class="ti {{ $profileStatus['icon'] }} me-1"></i>
                Profile: {{ ucfirst($profileStatus['status']) }}
              </a>

              {{-- Agreement Status --}}
              @if($agreementStatus)
                <span class="badge bg-success">
                  <i class="ti ti-file-check me-1"></i> Code of conduct accepted
                </span>
              @else
                <a href="{{ route('agreements.show') }}" class="badge bg-warning text-decoration-none">
                  <i class="ti ti-file-alert me-1"></i> Code of conduct pending
                </a>
              @endif

              {{-- Last Updated --}}
              @if($player->profile_updated_at)
                <span class="badge bg-label-secondary" title="Last profile update">
                  <i class="ti ti-clock me-1"></i>
                  {{ $player->profile_updated_at->diffForHumans() }}
                </span>
              @else
                <span class="badge bg-label-danger">
                  <i class="ti ti-alert-circle me-1"></i> Never updated
                </span>
              @endif
            </div>
          </div>
        @empty
          <div class="alert alert-info mb-0">
            <i class="ti ti-info-circle me-1"></i> No players linked yet.
          </div>
        @endforelse
      </div>
    </div>

    {{-- ================= WALLET TRANSACTIONS ================= --}}
    <div class="card mt-4">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h3 class="m-0" id="wallet-history"><i class="ti ti-wallet me-1"></i> Wallet Transactions</h3>
        @can('super-user')
        <button class="btn btn-sm btn-primary" data-super-admin-only
                data-bs-toggle="modal"
                data-bs-target="#walletTransactionModal">
          <i class="ti ti-plus me-1"></i> Credit / Debit
        </button>
        @endcan
      </div>

      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-hover table-striped mb-0 dashboard-wallet-table">
            <thead class="table-light">
              <tr>
                <th scope="col">Date</th>
                <th scope="col">Type</th>
                <th scope="col">Amount</th>
                <th scope="col">Reference</th>
              </tr>
            </thead>
            <tbody id="walletTransactionsBody">
              @forelse($transactions as $tx)
                <tr>
                  <td>{{ $tx->created_at->format('d M Y H:i') }}</td>
                  <td>
                    <span class="badge {{ $tx->type === 'credit' ? 'bg-success' : 'bg-danger' }}">
                      {{ ucfirst($tx->type) }}
                    </span>
                  </td>
                  <td class="fw-bold {{ $tx->type === 'credit' ? 'text-success' : 'text-danger' }}">
                    R {{ number_format($tx->amount, 2) }}
                  </td>
                  <td>{{ $tx->meta['reference'] ?? '-' }}</td>
                </tr>
              @empty
                <tr>
                  <td colspan="4" class="text-center py-4"><p class="fw-semibold mb-1">No wallet transactions to display</p><p class="text-muted small mb-0">Wallet credits and spending appear here. For payments and receipts, view your <a href="{{ route('account.statement') }}">account statement</a>.</p></td>
                </tr>
              @endforelse
            </tbody>
          </table>
        </div>
        @if($transactions?->hasPages())
          <div class="px-3 py-3 border-top">
            {{ $transactions->links('pagination::bootstrap-5') }}
          </div>
        @endif
      </div>
    </div>
    @if($showDashboardTabs)
    </details>
    @endif
  </div>

</div>


  <div class="row mt-4">
    <div class="col-12">
      @include('backend.partials.upcoming-events')
    </div>
  </div>

<div class="modal fade" id="addProfileModal" tabindex="-1" aria-labelledby="addProfileModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">

      <div class="modal-header">
        <h5 class="modal-title" id="addProfileModalTitle">Link Player</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body">
        <label for="player-select" class="form-label">Find a player</label>
        <select id="player-select" class="form-select">
          <option></option>
        </select>
        @if(auth()->user()->hasAnyRole(['super-user', 'admin']))
        <label for="dashboard-link-reason" class="form-label mt-3">Verified relationship and reason</label>
        <textarea id="dashboard-link-reason" class="form-control" minlength="5" maxlength="500" rows="3" placeholder="Describe the relationship verified before granting private player access."></textarea>
        @else
        <p class="small text-muted mt-3">Existing relationships are retained. Ask Cape Tennis support to review a new player relationship.</p>
        @endif
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" id="linkPlayerBtn">
          Link Player
        </button>
      </div>

    </div>
  </div>
</div>

{{-- ================= WALLET CREDIT/DEBIT MODAL ================= --}}
@can('super-user')
<div class="modal fade" id="walletTransactionModal" tabindex="-1" aria-hidden="true" data-super-admin-only>
  <div class="modal-dialog">
    <div class="modal-content">

      <div class="modal-header">
        <h5 class="modal-title"><i class="ti ti-wallet me-1"></i> Credit / Debit Wallet</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body">
        <input type="hidden" id="txn-idempotency-key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
        <div class="mb-3">
          <label for="txn-type" class="form-label">Transaction Type</label>
          <select id="txn-type" class="form-select">
            <option value="credit">Credit (Add funds)</option>
            <option value="debit">Debit (Deduct funds)</option>
          </select>
        </div>
        <div class="mb-3">
          <label for="txn-amount" class="form-label">Amount (R)</label>
          <input type="number" id="txn-amount" class="form-control" step="0.01" min="0.01" placeholder="0.00" required>
        </div>
        <div class="mb-3">
          <label for="txn-reference" class="form-label">Reference (optional)</label>
          <input type="text" id="txn-reference" class="form-control" placeholder="e.g. Manual top-up">
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" id="submitWalletTxnBtn">
          <i class="ti ti-check me-1"></i> Submit
        </button>
      </div>

    </div>
  </div>
</div>
@endcan

@include('_partials/_modals/modal-upgrade-plan')
@include('_partials/_modals/modal-edit-user')
@can('superUser')
  @include('_partials/_modals/modal-add-event')
@endcan
@endsection

  


@section('page-script')
<script>
'use strict';

$(function () {

  console.log('✅ Dashboard script loaded');

  const CSRF   = $('meta[name="csrf-token"]').attr('content');
  const userId = $('#user').val();
  const PLAYER_URL = APP_URL + '/backend/player';

  // ==========================================================
  // 🟦 TAB NAVIGATION FROM URL HASH OR LOCALSTORAGE
  // ==========================================================
  function activateTabFromHash() {
    var hash = window.location.hash;
    var storedTab = localStorage.getItem('dashboardTab');

    // Clear stored tab after use
    if (storedTab) {
      localStorage.removeItem('dashboardTab');
      hash = '#' + storedTab;
    }

    if (hash) {
      const target = document.getElementById(hash.slice(1));
      const account = document.getElementById('my-account');
      if (account && target && (target === account || account.contains(target) || target.classList.contains('modal'))) {
        account.open = true;
      }
      var tabId = hash.replace('#', '');
      var tabButton = $('[data-bs-target="#' + tabId + '"]');
      if (tabButton.length) {
        // Deactivate all tabs
        $('.nav-pills .nav-link').removeClass('active');
        $('.tab-pane').removeClass('show active');

        // Activate the target tab
        tabButton.addClass('active').attr('aria-selected', 'true');
        $(hash).addClass('show active');

        console.log('✅ Activated tab: ' + tabId);
      }
    }
  }

  // Run on page load
  activateTabFromHash();

  // Also handle hash changes
  $(window).on('hashchange', activateTabFromHash);

  $.ajaxSetup({
    headers: { 'X-CSRF-TOKEN': CSRF }
  });

  // ==========================================================
  // 🟦 WALLET CREDIT / DEBIT
  // ==========================================================
  $('#submitWalletTxnBtn').on('click', function () {

    const type      = $('#txn-type').val();
    const amount    = $('#txn-amount').val();
    const reference = $('#txn-reference').val();
    const idempotencyKey = $('#txn-idempotency-key').val();

    if (!amount || parseFloat(amount) <= 0) {
      toastr.warning('Please enter a valid amount');
      return;
    }

    Swal.fire({
      title: type === 'credit' ? 'Crediting wallet...' : 'Debiting wallet...',
      allowOutsideClick: false,
      didOpen: () => Swal.showLoading()
    });

    $.ajax({
      url: APP_URL + '/backend/wallet/' + userId + '/transaction',
      type: 'POST',
      data: {
        type: type,
        amount: amount,
        reference: reference,
        idempotency_key: idempotencyKey
      },
      headers: { 'Accept': 'application/json' },
      success: res => {
        Swal.close();
        toastr.success(res.message);
        $('#walletTransactionModal').modal('hide');
        $('#txn-amount').val('');
        $('#txn-reference').val('');
        location.reload();
      },
      error: xhr => {
        Swal.close();
        toastr.error(xhr.responseJSON?.message || 'Transaction failed');
      }
    });
  });

  // ==========================================================
  // 🟦 SERIES DATATABLE
  // ==========================================================
  var dtSeries = $('.datatable-series');
  if (dtSeries.length) {
    const settingsUrl = @json(route('series.settings', ['series' => '__SERIES__']));
    const seriesUrl = @json(route('series.show', ['series' => '__SERIES__']));
    dtSeries.DataTable({
      ordering: false,
      paging: false,
      ajax: APP_URL + '/events/ajax/series',
      columns: [
        { data: 'id' },
        { data: 'name', render: $.fn.dataTable.render.text() },
        { data: null },
        { data: null },
        { data: null },
      ],
      columnDefs: [
        {
          targets: 2,
          render: function (data, type, full) {
            return '<a href="' + settingsUrl.replace('__SERIES__', encodeURIComponent(full.id)) + '" class="btn btn-sm btn-warning">Settings</a>';
          }
        },
        {
          targets: 3,
          render: function (data, type, full) {
            var text = full.leaderboard_published ? 'Published' : 'Not Published';
            return '<span class="badge ' + (full.leaderboard_published ? 'bg-label-success' : 'bg-label-secondary') + '">' + text + '</span> ' +
              '<a href="' + seriesUrl.replace('__SERIES__', encodeURIComponent(full.id)) + '" class="btn btn-sm btn-outline-primary">Review publication</a>';
          }
        },
        {
          targets: 4,
          render: function (data, type, full) {
            return '<a href="' + APP_URL + '/backend/ranking/' + full.id + '" class="btn btn-sm btn-secondary">Show</a>';
          }
        },
      ],
    });
  }

  // ==========================================================
  // 🟦 USERS DATATABLE
  // ==========================================================
  var dtUsers = $('.datatable-users');
  if (dtUsers.length) {
    dtUsers.DataTable({
      processing: true,
      serverSide: true,
      searchDelay: 350,
      ordering: true,
      order: [[0, 'desc']],
      pageLength: 25,
      lengthMenu: [10, 25, 50, 100],
      ajax: APP_URL + '/backend/user/data',
      columns: [
        { data: 'id' },
        { data: 'name', render: $.fn.dataTable.render.text() },
        { data: 'email', render: $.fn.dataTable.render.text() },
        { data: null },
        { data: null },
      ],
      columnDefs: [
        {
          targets: 3,
          orderable: false,
          searchable: false,
          render: function (data, type, full) {
            if (full.roles && full.roles.length) {
              return full.roles.map(function (r) {
                return '<span class="badge bg-label-primary me-1">' + $('<div>').text(String(r.name ?? '')).html() + '</span>';
              }).join('');
            }
            return '<span class="text-muted">—</span>';
          }
        },
        {
          targets: 4,
          orderable: false,
          searchable: false,
          render: function (data, type, full) {
            return '<a href="' + APP_URL + '/backend/user/' + full.id + '" class="btn btn-sm btn-secondary">View</a>';
          }
        },
      ],
    });
  }

  // ==========================================================
  // 🟦 PLAYERS DATATABLE
  // ==========================================================
  var dtPlayers = $('.datatable-players');
  if (dtPlayers.length) {
    dtPlayers.DataTable({
      processing: true,
      serverSide: true,
      searchDelay: 350,
      ordering: true,
      order: [[0, 'desc']],
      pageLength: 25,
      lengthMenu: [10, 25, 50, 100],
      ajax: APP_URL + '/backend/player',
      columns: [
        { data: 'id' },
        { data: null },
        { data: null },
        { data: null },
        { data: null },
      ],
      columnDefs: [
        { targets: [2, 3, 4], orderable: false, searchable: false },
        {
          targets: 1,
          render: function (data, type, full) {
            return $('<div>').text((full.name || '') + ' ' + (full.surname || '')).html();
          }
        },
        {
          targets: 2,
          render: function (data, type, full) {
            return '<a href="' + APP_URL + '/backend/player/profile/' + full.id + '" class="btn btn-primary btn-sm">Profile</a>';
          }
        },
        {
          targets: 3,
          render: function (data, type, full) {
            return '<a href="' + APP_URL + '/backend/player/results/' + full.id + '" class="btn btn-secondary btn-sm">Results</a>';
          }
        },
        {
          targets: 4,
          render: function (data, type, full) {
            return '<a href="' + APP_URL + '/backend/player/details/' + full.id + '" class="btn btn-info btn-sm">Details</a>';
          }
        },
      ],
    });
  }

  // ==========================================================
  // 🟦 ACTIVITY LOG DATATABLE
  // ==========================================================
  var dtActivity = $('#datatable-activity');
  if (dtActivity.length) {
    dtActivity.DataTable({
      ordering: true,
      order: [[0, 'asc']],
      pageLength: 50,
      columnDefs: [
        { targets: 4, orderable: false, searchable: false },
        { targets: 5, visible: false }
      ],
      drawCallback: function () {
        var body = this.api().table().body();
        $(body).find('[data-bs-toggle="popover"]').each(function () {
          if (typeof bootstrap !== 'undefined' && bootstrap.Popover) {
            new bootstrap.Popover(this);
          }
        });
      }
    });
  }

  // Raw activity table
  var dtActivityRawEl = $('#datatable-activity-raw');
  var dtActivityRaw = null;
  if (dtActivityRawEl.length) {
    dtActivityRaw = dtActivityRawEl.DataTable({
      ordering: true,
      order: [[0, 'desc']],
      pageLength: 50,
      columnDefs: [
        { targets: 4, orderable: false, searchable: false }
      ],
      drawCallback: function () {
        var body = this.api().table().body();
        $(body).find('[data-bs-toggle="popover"]').each(function () {
          if (typeof bootstrap !== 'undefined' && bootstrap.Popover) {
            new bootstrap.Popover(this);
          }
        });
      }
    });
  }

  // Activity filter by log name
  $('#activity-filter-log').on('change', function () {
    var val = $(this).val();
    // Filter grouped table by hidden log-names column (index 5)
    try {
      var table = $('#datatable-activity').DataTable();
      if (val) table.column(5).search(val).draw(); else table.column(5).search('').draw();
    } catch (e) {}

    // Filter raw table by log column (index 2)
    if (dtActivityRaw) {
      if (val) dtActivityRaw.column(2).search('^' + val + '$', true, false).draw(); else dtActivityRaw.column(2).search('').draw();
    }
  });

  // Toggle grouped / raw view
  $('#activity-toggle-view').on('change', function () {
    var checked = $(this).is(':checked');
    if (checked) {
      $('#datatable-activity').removeClass('d-none');
      $('#datatable-activity-raw').addClass('d-none');
    } else {
      $('#datatable-activity').addClass('d-none');
      $('#datatable-activity-raw').removeClass('d-none');
    }
  });

  // Adjust DataTable columns when Activity tab is first shown (hidden tabs issue)
  $('button[data-bs-target="#tab-activity"]').on('shown.bs.tab', function () {
    $('#datatable-activity').DataTable().columns.adjust().draw(false);
    if (dtActivityRaw) dtActivityRaw.columns.adjust().draw(false);
  });

  // ==========================================================
  // 🟦 SELECT2 (modal-safe)
  // ==========================================================
 $('#addProfileModal').on('shown.bs.modal', function () {
  if ($('#player-select').hasClass('select2-hidden-accessible')) return;

  $('#player-select').select2({
    dropdownParent: $('#addProfileModal'),
    placeholder: 'Search for a player',
    width: '100%',
    allowClear: true,
    minimumInputLength: 2,
    ajax: {
      url: @json(route('player.search')),
      dataType: 'json',
      delay: 250,
      data: params => ({
        q: params.term || '',
        page: params.page || 1,
        format: 'select2'
      }),
      processResults: data => data,
      cache: true
    }
  });
});

$('#linkPlayerBtn').on('click', function () {

  const playerId = $('#player-select').val();

  if (!playerId) {
    toastr.warning('Select a player');
    return;
  }

  Swal.fire({
    title: 'Linking player...',
    allowOutsideClick: false,
    didOpen: () => Swal.showLoading()
  });

  $.post(
    APP_URL + '/backend/user/' + $('#user').val() + '/players',
    { player_id: playerId, reason: $('#dashboard-link-reason').val() }
  )
  .done(res => {
    Swal.close();
    toastr.success(res.message);

    // 🔁 update UI dynamically (or reload if you prefer)
    location.reload();
  })
  .fail(xhr => {
    Swal.close();
    toastr.error(xhr.responseJSON?.message || 'Failed');
  });
});


  $('#addProfileModal').on('hidden.bs.modal', function () {
    $('#add-player-select').val(null).trigger('change');
  });

  // ==========================================================
  // 🟦 ADD PLAYER TO PROFILE
  // ==========================================================
  $('#addPlayerToProfileButton').on('click', function () {

    const playerId = $('#add-player-select').val();

    if (!playerId) {
      toastr.warning('Please select a player');
      return;
    }

    Swal.fire({
      title: 'Linking player...',
      allowOutsideClick: false,
      didOpen: () => Swal.showLoading()
    });

    $.post(
      APP_URL + '/backend/user/' + userId + '/players',
      { player_id: playerId, reason: $('#dashboard-link-reason').val() }
    )
    .done(res => {
      Swal.close();
      toastr.success(res.message);
      $('#addProfileModal').modal('hide');
      location.reload();
    })
    .fail(xhr => {
      Swal.close();
      toastr.error(xhr.responseJSON?.message || 'Failed to link player');
    });
  });



  // ==========================================================
  // 🟦 EDIT USER PROFILE
  // ==========================================================
  $(document).on('submit', '#editUserForm', function (e) {
    e.preventDefault();

    Swal.fire({
      title: 'Saving...',
      allowOutsideClick: false,
      didOpen: () => Swal.showLoading()
    });

    $.ajax({
      url: APP_URL + '/backend/user/' + userId,
      type: 'PUT',
      data: $(this).serialize(),
      success: res => {
        Swal.close();
        toastr.success(res.message);
        $('#editUser').modal('hide');
        location.reload();
      },
      error: xhr => {
        Swal.close();
        toastr.error(xhr.responseJSON?.message || 'Update failed');
      }
    });
  });
  $(document).on('click', '.unlink-player', function () {

  const btn     = $(this);
  const userId  = btn.data('user');
  const playerId = btn.data('player');
  const row     = btn.closest('.linked-player-row');

  Swal.fire({
    title: 'Unlink player?',
    text: 'This will remove the player from this profile.',
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Yes, unlink'
  }).then(result => {

    if (!result.isConfirmed) return;

    $.ajax({
      url: APP_URL + `/backend/user/${userId}/players/${playerId}`,
      type: 'DELETE',
      success: res => {
        toastr.success(res.message);
        row.slideUp(200, () => row.remove());
      },
      error: xhr => {
        toastr.error(xhr.responseJSON?.message || 'Failed to unlink');
      }
    });

  });
});

  // ==========================================================
  // 🟦 CREATE EVENT (super-admin)
  // ==========================================================
  if ($('#addEvent').length) {

    // Select2 for admin picker inside modal
    $('#addEvent').on('shown.bs.modal', function () {
      if ($('.select2user').hasClass('select2-hidden-accessible')) return;

      $('.select2user').select2({
        dropdownParent: $('#addEvent'),
        placeholder: 'Search for an admin',
        width: '100%',
        allowClear: true,
        minimumInputLength: 2,
        ajax: {
          url: @json(route('backend.user.search')),
          dataType: 'json',
          delay: 250,
          data: params => ({
            q: params.term || '',
            page: params.page || 1
          }),
          processResults: data => data,
          cache: true
        }
      });
    });

    // Quill editor for information field
    if ($('#full-editor').length) {
      var quillEditor = new Quill('#full-editor', {
        bounds: '#full-editor',
        placeholder: 'Type Something...',
        modules: {
          formula: true,
          toolbar: [
            [{ font: [] }, { size: [] }],
            ['bold', 'italic', 'underline', 'strike'],
            [{ color: [] }, { background: [] }],
            [{ header: '1' }, { header: '2' }, 'blockquote'],
            [{ list: 'ordered' }, { list: 'bullet' }],
            ['link', 'image'],
            ['clean']
          ]
        },
        theme: 'snow'
      });

      // AJAX submit
      $('#createEventButton').on('click', function () {
        var information = quillEditor.root.innerHTML;
        var data = $('#addEvent form').serialize() + '&info=' + encodeURIComponent(information);

        Swal.fire({
          title: 'Creating event...',
          allowOutsideClick: false,
          didOpen: () => Swal.showLoading()
        });

        $.ajax({
          url: APP_URL + '/events',
          method: 'POST',
          data: data,
          success: function (res) {
            Swal.close();
            toastr.success('Event created successfully');
            $('#addEvent').modal('hide');
            location.reload();
          },
          error: function (xhr) {
            Swal.close();
            toastr.error(xhr.responseJSON?.message || 'Failed to create event');
          }
        });
      });
    }
  }

});
</script>
@endsection


