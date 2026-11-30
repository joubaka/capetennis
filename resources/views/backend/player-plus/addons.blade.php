@extends('layouts.backend')
@section('title', 'Player Plus add-ons')
@section('content')
<div class="container-xxl py-4">
  <h1 class="h3">Player Plus add-ons</h1>
  <p>Manage optional Plus features in one place. Each feature is implemented; enabling delivery also requires server permission, its database tables, a working scheduler and mail queue.</p>
  <p class="d-flex flex-wrap gap-2"><a class="btn btn-outline-primary" style="min-height:44px" href="{{ route('settings.index') }}#settings-plus">Membership availability &amp; pricing</a> <a class="btn btn-outline-primary" style="min-height:44px" href="{{ route('superadmin.player-plus.manage.index') }}">Player access</a></p>
  <section class="card mb-3"><div class="card-body"><h2 class="h5">Core Plus benefits</h2><p class="mb-0">CTR and supporting results · monthly reports, form and rating history · comparable opponent ratings and recorded meetings · ball-level progress and tournament guidance. These are membership features, subject to eligible saved evidence and existing access rules.</p></div></section>
  @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
  @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
  <div class="alert alert-info text-dark">Saving a preference does not send a test email, run a campaign or verify inbox delivery. Enabling a channel allows normal scheduled processing, including eligible pending notices. Personal opt-outs, snoozes and Plus eligibility still apply.</div>
  <div class="row g-3">
    @foreach($addons as $key => $addon)
    <div class="col-12 col-lg-6"><section class="card h-100"><div class="card-body">
      <h2 class="h5">{{ $addon['name'] }}</h2>
      <p>{{ $addon['description'] }}</p>
      <dl class="row small">
        <dt class="col-6">Implementation</dt><dd class="col-6">Available in code</dd>
        <dt class="col-6">Saved preference</dt><dd class="col-6">{{ $addon['configured'] === null ? 'Use server default' : ($addon['configured'] === '1' ? 'Enabled' : 'Disabled') }}</dd>
        <dt class="col-6">Server permission</dt><dd class="col-6">{{ $addon['permitted'] ? 'Allowed' : 'Blocked' }}</dd>
        <dt class="col-6">Database prerequisites</dt><dd class="col-6">{{ $addon['schema_ready'] ? 'Present' : 'Incomplete' }}</dd>
        <dt class="col-6">Delivery switch</dt><dd class="col-6"><strong>{{ $addon['enabled'] ? 'Enabled' : 'Disabled' }}</strong></dd>
        <dt class="col-6">Channel status</dt><dd class="col-6">{{ $addon['superseded'] ? 'Superseded — delivery suppressed' : ($addon['enabled'] && $addon['schema_ready'] ? 'Eligible for scheduled checks' : 'Not active') }}</dd>
      </dl>
      @unless($addon['permitted'])<p class="small text-muted">Server permission is off. An authorised server configuration change to {{ $addon['environment'] }} is required before delivery can run.</p>@endunless
      <form method="POST" action="{{ route('superadmin.player-plus.addons.update') }}">
        @csrf @method('PATCH')
        <input type="hidden" name="addon" value="{{ $key }}">
        <label class="form-label" for="addon-{{ $key }}">Delivery preference</label>
        <select class="form-select mb-3" style="min-height:44px" id="addon-{{ $key }}" name="enabled"><option value="0" @selected($addon['configured'] === '0' || ($addon['configured'] === null && !$addon['permitted']))>Disabled</option><option value="1" @selected($addon['configured'] === '1' || ($addon['configured'] === null && $addon['permitted']))>Enabled when server permits</option></select>
        <button class="btn btn-primary" type="submit" style="min-height:44px" @disabled(!$addon['settings_ready'])>Save preference</button>
      </form>
    </div></section></div>
    @endforeach
  </div>
  <p class="small text-muted mt-3">Scheduler execution, queue health and mail transport acceptance are not verified by these settings. The public offer should only include benefits after launch verification.</p>
</div>
@endsection
