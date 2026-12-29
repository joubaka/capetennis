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
  @include('frontend.player-plus.styles')
  <x-player-workspace-header :workspace="$workspace ?? null" title="Choose your player" eyebrow="Player Plus · Step 2 of 4" subtitle="Select one player to check membership and available plans.">
    <x-slot:navigation><x-player-plus-navigation :player-id="$workspace['player']->id ?? null" /></x-slot:navigation>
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
