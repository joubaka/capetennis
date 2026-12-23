<style>
.dropdown-user .dropdown-menu {
  width: min(20rem, calc(100vw - 1rem));
  max-height: calc(100dvh - 5rem);
  overflow-y: auto;
}
.dropdown-user .dropdown-item { min-height: 44px; white-space: normal; display: flex; align-items: center; gap: .75rem; }
.dropdown-user .dropdown-item > i { flex: 0 0 1.25rem; width: 1.25rem; margin: 0 !important; text-align: center; }
.dropdown-user .dropdown-item > .badge { margin-left: auto !important; flex-shrink: 0; }
.dropdown-user .account-menu-label { min-width: 0; }
.dropdown-user > .dropdown-toggle { border: 0; background: transparent; min-width: 44px; min-height: 44px; }
.desktop-announcement-badge {
  position: absolute;
  top: 0;
  right: 0;
}

@media (max-width: 575.98px) {
  .desktop-announcement-badge { display: none !important; }

  .mobile-announcement-trigger {
    position: relative;
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    padding: 0;
  }

  .mobile-announcement-trigger .ti { font-size: 1.2rem; }

  .mobile-announcement-trigger [data-announcement-menu-badge] {
    position: absolute;
    top: 0;
    right: 0;
    font-size: .65rem;
    padding: .2em .4em;
  }
}

@media (max-width: 1199.98px) {
  .mobile-horizontal-menu-toggle {
    align-items: center;
    background: #fff;
    border: 1px solid rgba(75, 70, 92, .18);
    border-radius: .5rem;
    color: #5d596c;
    display: inline-flex !important;
    flex: 0 0 2.5rem;
    font-size: 1.35rem;
    height: 2.5rem;
    justify-content: center;
    margin-right: .75rem;
    order: -1;
    padding: .35rem;
    position: relative;
    width: 2.5rem;
    z-index: 1101;
  }

  .mobile-horizontal-menu-toggle svg {
    display: block;
    height: 1.35rem;
    stroke: currentColor;
    stroke-linecap: round;
    stroke-width: 2;
    width: 1.35rem;
  }

  .mobile-menu-refund-badge {
    align-items: center;
    background: #28c76f;
    border: 2px solid #fff;
    border-radius: 999px;
    color: #fff;
    display: flex;
    font-size: .65rem;
    font-weight: 700;
    height: 1.25rem;
    justify-content: center;
    min-width: 1.25rem;
    padding: 0 .2rem;
    position: absolute;
    right: -.45rem;
    top: -.45rem;
  }

  .mobile-navbar-action {
    display: none !important;
  }

  .layout-horizontal .layout-menu-toggle {
    display: none !important;
  }

  .layout-horizontal #layout-menu {
    background: var(--bs-body-bg, #fff);
    box-shadow: 0 .5rem 1rem rgba(75, 70, 92, .14);
    display: none;
    left: 0;
    position: fixed;
    bottom: 0;
    max-width: calc(100vw - 3rem);
    right: auto;
    top: 0;
    transform: translate3d(-100%, 0, 0) !important;
    transition: transform .25s ease;
    visibility: hidden;
    width: 17rem;
    z-index: 1095;
  }

  .layout-horizontal.mobile-menu-open #layout-menu {
    display: block;
    transform: translate3d(0, 0, 0) !important;
    visibility: visible;
  }

  .layout-horizontal.mobile-menu-open::before {
    background: rgba(47, 43, 61, .38);
    content: '';
    inset: 0;
    position: fixed;
    z-index: 1090;
  }

  .layout-horizontal #layout-menu .menu-inner {
    display: flex;
    flex-direction: column;
    max-height: 100vh;
    overflow-y: auto;
    padding: .5rem 0;
  }

  .layout-horizontal #layout-menu .menu-item,
  .layout-horizontal #layout-menu .menu-link {
    width: 100%;
  }

  .layout-horizontal #layout-menu .menu-link {
    align-items: center;
    display: flex;
    min-height: 2.75rem;
    padding: .65rem 1rem;
  }
}

@media (max-width: 1199px) {

  /* 🔴 REAL CLICK BLOCKER FIX */
  .navbar-nav-right {
    position: static !important;
  }

  .navbar-nav-right > ul.navbar-nav {
    pointer-events: none;
  }

  .navbar-nav-right > ul.navbar-nav > li,
  .navbar-nav-right > ul.navbar-nav > li * {
    pointer-events: auto;
  }

  /* Ensure menu toggle always wins */
  .layout-menu-toggle {
    position: relative;
    z-index: 1100;
  }
}
</style>

@php
$containerNav = $containerNav ?? 'container-fluid';
$navbarDetached = ($navbarDetached ?? '');
$accountUrl = route('backend.dashboard', ['manage_players' => 1]).'#dashboard-account';
$walletUrl = route('backend.dashboard', ['wallet_page' => 1]).'#wallet-history';
$emailIssueCount = 0;
@endphp

<!-- Navbar -->
@if(isset($navbarDetached) && $navbarDetached == 'navbar-detached')
<nav class="layout-navbar {{$containerNav}} navbar navbar-expand-xl {{$navbarDetached}} align-items-center bg-navbar-theme" id="layout-navbar">
@endif
@if(isset($navbarDetached) && $navbarDetached == '')
<nav class="layout-navbar navbar navbar-expand-xl align-items-center bg-navbar-theme" id="layout-navbar">
  <div class="{{$containerNav}}">

    <button type="button" class="mobile-horizontal-menu-toggle d-xl-none" aria-controls="layout-menu" aria-expanded="false" aria-label="Open navigation menu">
      <svg viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
        <path d="M4 6h16M4 12h16M4 18h16"></path>
      </svg>
      @if(auth()->check()
          && auth()->user()->hasRole('super-user')
          && ($pendingBankRefundCount ?? 0) > 0)
        <span class="mobile-menu-refund-badge" aria-label="{{ $pendingBankRefundCount }} pending bank refunds">
          {{ $pendingBankRefundCount }}
        </span>
      @endif
    </button>
@endif

  <!-- Brand -->
  @if(isset($navbarFull))
  <div class="navbar-brand app-brand demo d-none d-xl-flex py-0 me-4">
    <a href="{{ url('/') }}" class="app-brand-link gap-2">
      <span class="app-brand-logo demo">
        @include('_partials.macros',["height"=>20])
      </span>
      <span class="app-brand-text demo menu-text fw-bold">
        {{ config('variables.templateName') }}
      </span>
    </a>
  </div>
  @endif

  <!-- Menu toggle -->
  @if(!isset($navbarHideToggle))
  <div class="layout-menu-toggle navbar-nav align-items-xl-center me-3 me-xl-0
      {{ isset($menuHorizontal) ? ' d-xl-none ' : '' }}
      {{ isset($contentNavbar) ? ' d-xl-none ' : '' }}"
      style="z-index:1051;">
    <a class="nav-item nav-link px-0 me-xl-4" href="javascript:void(0)">
      <i class="ti ti-menu-2 ti-sm"></i>
    </a>
  </div>
  @endif

  <div class="navbar-nav-right d-flex align-items-center" id="navbar-collapse">
    <style>
      .ct-app-navigation { display: none; flex-shrink: 0; gap: .375rem; margin-right: .5rem; }
      .ct-app-navigation .btn { min-width: 44px; min-height: 44px; padding: .5rem; }
      .ct-app-standalone .ct-app-navigation { display: flex; }
      @media (display-mode: standalone), (display-mode: minimal-ui), (display-mode: window-controls-overlay) {
        .ct-app-navigation { display: flex; }
      }
      @media (max-width: 575.98px) {
        .ct-app-navigation-label { display: none; }
      }
    </style>
    <div class="ct-app-navigation" role="group" aria-label="App navigation">
      <button type="button" class="btn btn-outline-primary" id="ct-app-back" aria-label="Go back" title="Go back">
        <i class="ti ti-arrow-left" aria-hidden="true"></i>
        <span class="ct-app-navigation-label">Back</span>
      </button>
      <button type="button" class="btn btn-outline-primary" id="ct-app-refresh" aria-label="Refresh page" title="Refresh page">
        <i class="ti ti-refresh" aria-hidden="true"></i>
        <span class="ct-app-navigation-label">Refresh</span>
      </button>
    </div>
    @if(auth()->check() && \Illuminate\Support\Facades\Schema::hasTable('event_mail_issues'))
      @php($emailIssueCount=\App\Models\EventMailIssue::where('user_id',Auth::id())->whereNull('read_at')->count())
      @if($emailIssueCount && !($drawWorkspaceShell ?? false))<a class="btn btn-sm btn-outline-danger me-2 d-none d-sm-inline-flex align-items-center gap-1" href="{{ route('backend.email-issues') }}" aria-label="{{ $emailIssueCount }} email issues need attention">Email issues <span class="badge bg-danger">{{ $emailIssueCount }}</span></a>@endif
    @endif

    <ul class="navbar-nav flex-row align-items-center ms-auto">

      @if($drawWorkspaceShell ?? false)
        @php($drawRefundCount = auth()->user()?->hasRole('super-user') ? ($pendingBankRefundCount ?? 0) : 0)
        @if($emailIssueCount + $drawRefundCount > 0)
        <li class="nav-item dropdown me-2" data-draw-attention>
          <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" id="draw-attention-toggle">Attention <span class="badge bg-danger">{{ $emailIssueCount + $drawRefundCount }}</span></button>
          <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="draw-attention-toggle">
            @if($emailIssueCount > 0)
            <li><a class="dropdown-item" href="{{ route('backend.email-issues') }}">Email issues <span class="badge bg-danger ms-2">{{ $emailIssueCount }}</span></a></li>
            @endif
            @if($drawRefundCount > 0)
            <li><a class="dropdown-item" href="{{ route('admin.refunds.bank.index') }}" data-super-admin-only>Bank refunds <span class="badge bg-success ms-2">{{ $drawRefundCount }}</span></a></li>
            @endif
          </ul>
        </li>
        @endif
      @endif

      {{-- 🔔 ADMIN: Pending bank refunds --}}
      @if(!($drawWorkspaceShell ?? false) && auth()->check()
          && auth()->user()->hasRole('super-user')
          && ($pendingBankRefundCount ?? 0) > 0)
        <li class="nav-item me-2 mobile-navbar-action">
          <a href="{{ route('admin.refunds.bank.index') }}" class="btn btn-outline-primary btn-sm position-relative" data-super-admin-only>
            <i class="ti ti-clock"></i>
            Bank refunds
            <span class="ml-2 badge rounded-pill bg-success text-dark">
              {{ $pendingBankRefundCount }}
            </span>
          </a>
        </li>
      @endif

      {{-- Create an event through the existing authorised setup. --}}
      @if(!($drawWorkspaceShell ?? false) && auth()->check() && auth()->user()->can('event.create'))
        <li class="nav-item me-2 mobile-navbar-action">
          <a href="{{ route('backend.events.create') }}" class="btn btn-success btn-sm">
            <i class="ti ti-plus me-1"></i> New Event
          </a>
        </li>
      @endif

      {{-- Profile shortcut --}}
      @if (Auth::check())
        @unless($drawWorkspaceShell ?? false)
        <li class="nav-item me-2 mobile-navbar-action">
          <a href="{{ route('my.tennis') }}" class="btn btn-outline-primary btn-sm">
            <i class="ti ti-ball-tennis me-1"></i> My Tennis
          </a>
        </li>
        <li class="nav-item me-2 mobile-navbar-action">
          <a href="{{ $accountUrl }}" class="btn btn-outline-secondary btn-sm">
            My Account
          </a>
        </li>
        @endunless
      @else
        <li class="nav-item">
          <a class="dropdown-item" href="{{ route('login') }}">
            <i class="ti ti-login me-2"></i>
            Login
          </a>
        </li>
      @endif

      @auth
        <li class="nav-item d-sm-none me-1">
          <button type="button" class="btn btn-outline-primary mobile-announcement-trigger"
                  data-bs-toggle="modal" data-bs-target="#announcement-inbox" aria-haspopup="dialog">
            <i class="ti ti-speakerphone" aria-hidden="true"></i>
            <span class="visually-hidden">Event announcements</span>
            <span class="badge rounded-pill d-none" role="img" data-announcement-menu-badge></span>
          </button>
        </li>
      @endauth

      <!-- User dropdown -->
      <li class="nav-item navbar-dropdown dropdown-user dropdown">
        <button type="button" class="nav-link dropdown-toggle hide-arrow" id="account-menu-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Open account menu">
          <div class="avatar avatar-online">
            @auth
              <img src="{{ Auth::user()->profile_photo_url }}"
                   class="w-px-40 h-auto rounded-circle" alt="Profile menu">
            @else
              <span class="badge bg-label-primary">Guest</span>
            @endauth
          </div>
        </button>
        @auth
          <button type="button" class="badge rounded-pill border-0 d-none desktop-announcement-badge"
                  data-announcement-menu-badge data-bs-toggle="modal" data-bs-target="#announcement-inbox"></button>
        @endauth

        <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="account-menu-toggle">

          <li>
            <a class="dropdown-item" href="{{ auth()->check() ? $accountUrl : route('login') }}">
              <div class="d-flex">
                <div class="flex-shrink-0 me-3">
                  <div class="avatar avatar-online">
                    <img src="{{ Auth::user() ? Auth::user()->profile_photo_url : asset('assets/img/avatars/default.svg') }}"
                         class="w-px-40 h-auto rounded-circle" alt="">
                  </div>
                </div>
                <div class="flex-grow-1">
                  <span class="fw-semibold d-block">
                    {{ Auth::user()->name ?? 'Guest' }}
                  </span>
                </div>
              </div>
            </a>
          </li>

          <li><div class="dropdown-divider"></div></li>

          @if($scoringGuideAssignments->isNotEmpty())
          <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#scoring-guide">How to score</button></li>
          @endif

          @auth
          <li>
            <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#announcement-inbox">
              <i class="ti ti-speakerphone me-2" aria-hidden="true"></i>
              Announcements
              <span class="badge rounded-pill ms-1 d-none" role="img" data-announcement-menu-badge></span>
            </button>
          </li>
          @if((!($drawWorkspaceShell ?? false) || $emailIssueCount === 0) && \Illuminate\Support\Facades\Schema::hasTable('event_mail_issues'))
          <li><a class="dropdown-item" href="{{ route('backend.email-issues') }}"><i class="ti ti-mail" aria-hidden="true"></i><span class="account-menu-label">Email issues</span><span class="badge bg-danger">{{ \App\Models\EventMailIssue::where('user_id',Auth::id())->whereNull('read_at')->count() }}</span></a></li>
          @endif
          <li>
            <a class="dropdown-item" href="{{ route('my.tennis') }}">
              <i class="ti ti-ball-tennis me-2"></i>
              <span class="account-menu-label">My Tennis
                <small class="d-block text-muted">Player profiles, activity and Plus</small>
              </span>
            </a>
          </li>
          @endauth

          @auth
          <li>
            <a class="dropdown-item" href="{{ $accountUrl }}">
              <i class="ti ti-user-check me-2"></i>
              My Account
            </a>
          </li>
          @endauth

          @auth
          <li>
            <a class="dropdown-item" href="{{ route('player.profile.create') }}">
              <i class="ti ti-user-plus me-2"></i>
              Add Player Profile
            </a>
          </li>
          @endauth

          {{-- Wallet --}}
          @auth
          <li>
            <a class="dropdown-item" href="{{ $walletUrl }}">
              <i class="fa-solid fa-wallet me-2"></i>
              My Wallet
            </a>
          </li>
          <li>
            <a class="dropdown-item {{ request()->routeIs('account.statement') ? 'active' : '' }}" href="{{ route('account.statement') }}" @if(request()->routeIs('account.statement')) aria-current="page" @endif>
              <i class="ti ti-file-invoice me-2"></i>
              Account statement
            </a>
          </li>
          @endauth

          @if (Auth::check() && Laravel\Jetstream\Jetstream::hasApiFeatures())
          <li>
            <a class="dropdown-item" href="{{ route('api-tokens.index') }}">
              <i class="ti ti-key me-2"></i>
              API Tokens
            </a>
          </li>
          @endif

          <li><div class="dropdown-divider"></div></li>

          @if (Auth::check())
          <li>
            <a class="dropdown-item"
               href="{{ route('logout') }}"
               onclick="event.preventDefault(); document.getElementById('logout-form').submit();">
              <i class="ti ti-logout me-2"></i>
              Logout
            </a>
          </li>

          <form method="POST" id="logout-form" action="{{ route('logout') }}">
            @csrf
          </form>
          @else
          <li>
            <a class="dropdown-item" href="{{ route('login') }}">
              <i class="ti ti-login me-2"></i>
              Login
            </a>
          </li>
          @endif

        </ul>
      </li>
      <!--/ User -->
      @auth
        <li class="nav-item ms-1" hidden data-matches-today-trigger>
          <button type="button" class="btn btn-primary btn-sm matches-today-trigger" data-matches-today-open
                  aria-haspopup="dialog" aria-controls="matches-today">
            <i class="ti ti-ball-tennis" aria-hidden="true"></i><span>Matches today</span>
          </button>
        </li>
      @endauth
    </ul>
  </div>

@if(!isset($navbarDetached))
  </div>
@endif

</nav>
<!-- / Navbar -->
@auth
  @include('layouts.sections.announcement-inbox')
@endauth
@if($scoringGuideAssignments->isNotEmpty())
  @include('frontend.scoring.guide')
@endif
