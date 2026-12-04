@extends('layouts/contentNavbarLayout')
@section('title', 'Player Plus')
@section('vendor-style')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/select2/select2.css') }}">
@endsection
@section('vendor-script')
<script src="{{ asset('assets/vendor/libs/select2/select2.js') }}"></script>
@endsection
@section('page-script')
<script src="{{ asset('js/player-plus-search.js') }}?v={{ filemtime(public_path('js/player-plus-search.js')) }}"></script>
@endsection
@section('content')
<div id="player-plus-page" class="container-xxl container-p-y pp-journey ct-player-workspace">
  <style>
    #player-plus-page { max-width: 1120px; }
    #player-plus-page .plus-page-heading { display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:1rem;margin-bottom:1.25rem; }
    #player-plus-page .plus-page-heading h1 { font-size:1rem;margin:0;color:#004177; }
    #player-plus-page .plus-page-intro { padding:clamp(1.25rem,4vw,2.5rem);background:linear-gradient(120deg,#f5f8fc,#eaf1f8);border-radius:18px;margin-bottom:1.25rem; }
    #player-plus-page .plus-page-intro h2 { font-size:clamp(1.8rem,4vw,2.8rem);letter-spacing:-.035em;color:#172e45;max-width:24ch; }
    #player-plus-page .plus-page-intro p { color:#536873;max-width:60ch;line-height:1.6; }
    #player-plus-page .plus-player-choice { background:#fff;border:1px solid #dce5ef;border-radius:16px;padding:clamp(1rem,3vw,1.5rem);margin-top:1.5rem; }
    #player-plus-page .plus-player-choice .list-group-item { border-color:#dce5ef;overflow-wrap:anywhere; }
    #player-plus-page .plus-player-picker { position:relative;max-width:36rem;margin-bottom:1rem;min-width:0; }
    #player-plus-page .plus-player-picker>.select2-container { width:100%!important;max-width:100%;min-width:0; }
    #player-plus-page .plus-player-picker .select2-dropdown { max-width:100%;box-sizing:border-box; }
    #player-plus-page .plus-player-picker .select2-selection--single { min-height:44px;display:flex;align-items:center; }
    #player-plus-page .plus-player-picker .select2-selection__rendered { white-space:normal;overflow-wrap:anywhere;line-height:1.4;padding-top:7px;padding-bottom:7px; }
    #player-plus-page .plus-player-picker .select2-selection__arrow { top:9px; }
    #player-plus-page [hidden] { display:none!important; }
    .plus-player-picker-dropdown .select2-results__option { white-space:normal;overflow-wrap:anywhere;min-height:40px; }
    #player-plus-page .plus-player-choice .btn-primary, #player-plus-page .plus-page-intro .btn { background:#004177;border-color:#004177;color:#fff;min-height:44px; }
    #player-plus-page .plus-page-intro .btn:hover, #player-plus-page .plus-player-choice .btn-primary:hover { background:#00345f;border-color:#00345f; }
    @media(max-width:575.98px) { #player-plus-page .plus-player-choice form .form-control { max-width:none !important; } }
  </style>
  @include('frontend.player-plus.styles')
  <x-player-workspace-header :workspace="$workspace ?? null" title="Choose your player" eyebrow="Player Plus · Step 2 of 4" subtitle="Select one player to check membership and available plans.">
    <x-slot:navigation><nav class="d-flex flex-wrap gap-2" aria-label="Player Plus navigation"><a class="btn btn-outline-primary" href="{{ route('my.tennis', ['player' => $workspace['player']->id ?? null]) }}">My Tennis</a><a class="btn btn-outline-primary" href="{{ route('player-plus.orders.index', ['player' => $workspace['player']->id ?? null]) }}">My Plus orders</a></nav></x-slot:navigation>
  </x-player-workspace-header>
  <x-player-plus-stepper :current="2" />
  @unless($enabled)<p class="alert alert-info">New purchases are currently paused. Existing verified memberships keep their benefits until expiry.</p>@endunless
  <section class="plus-player-choice" aria-labelledby="choose-plus-player">
  <h2 id="choose-plus-player" class="h4" style="scroll-margin-top:6rem">Choose a player</h2>
  <p>Your linked players appear below. You can also sponsor another player without gaining access to their private information.</p>
  <div class="plus-player-picker" data-plus-player-picker-wrap hidden>
    <label class="form-label" for="plus-player-picker">Search and select a player</label>
    <select id="plus-player-picker" data-plus-player-picker data-player-url="{{ route('player-plus.player', ['player' => '__PLAYER__']) }}" aria-describedby="plus-search-status"><option value=""></option></select>
    <p class="small mt-2 mb-0">Type at least 3 characters, then choose a player to continue.</p>
    <a class="d-inline-block mt-2" href="{{ route('player-plus.index', ['player' => $workspace['player']->id ?? null]) }}">My linked players</a>
  </div>
  <form method="get" action="{{ route('player-plus.index') }}" data-plus-player-search class="d-flex flex-wrap gap-2 mb-3">
    @if($workspace['player'] ?? null)<input type="hidden" name="player" value="{{ $workspace['player']->id }}">@endif
    <label class="visually-hidden" for="plus-search">Search by player name</label>
    <input id="plus-search" class="form-control" style="max-width:24rem;min-height:44px" name="search" value="{{ $search }}" placeholder="Search by name (at least 3 characters)" minlength="3" maxlength="100">
    <button class="btn btn-primary" style="min-height:44px">Search players</button>
    <a class="btn btn-outline-secondary" style="min-height:44px" data-plus-linked-players href="{{ route('player-plus.index', ['player' => $workspace['player']->id ?? null]) }}">My linked players</a>
  </form>
  @foreach($errors->all() as $error)<p class="alert alert-danger">{{ $error }}</p>@endforeach
  <p id="plus-search-status" data-plus-search-status role="status" aria-live="polite" class="small text-muted"></p>
  <div data-plus-search-results>@include('frontend.player-plus.player-search-results')</div>
  </section>
</div>
@endsection
