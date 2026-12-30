@extends('layouts.backend')
@section('title', 'Player Plus management')
@section('content')
<div class="container-xxl container-p-y pp-directory" data-plus-management>
  @include('backend.player-plus.manage-index-style')
  <header class="pp-banner">
    <div>
      <a href="{{ route('backend.superadmin.index') }}">← Super Admin</a>
      <h1>Player Plus management</h1>
      <nav aria-label="Player Plus tools">
        <a href="{{ route('superadmin.player-plus.index') }}">Payment reviews</a>
        <a href="{{ route('settings.index') }}#settings-plus">Plans &amp; pricing</a>
      </nav>
    </div>
    <div class="pp-count" title="Verified paid access and current admin grants, excluding suspended access">
      <strong data-plus-count>{{ number_format($activeCount) }}</strong> Active players
    </div>
  </header>
  <form method="get" role="search" class="pp-search">
    <div>
      <label for="plus-search">Find a player</label>
      <input type="search" id="plus-search" class="form-control" name="q" value="{{ $search }}" maxlength="100" placeholder="Name, profile number, order or payer email">
    </div>
    <div>
      <label for="plus-status">Show</label>
      <select id="plus-status" class="form-select" name="status">
        @foreach([
          'members' => 'All registrations and grants',
          'active' => 'Active access',
          'suspended' => 'Deactivated access',
          'scheduled' => 'Scheduled admin access',
          'expired' => 'Expired terms',
          'pending' => 'Pending checkouts',
          'problems' => 'Payment reviews · includes resolved',
          'all' => 'All players · add access',
        ] as $key => $label)
          <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <button type="submit">Search</button>
  </form>
  <div id="plus-feedback" role="status"></div>
  <section id="plus-results" aria-labelledby="plus-heading" tabindex="-1" aria-live="polite">
    @include('backend.player-plus.manage-results')
  </section>
  @include('backend.player-plus.manage-search')
</div>
@endsection
