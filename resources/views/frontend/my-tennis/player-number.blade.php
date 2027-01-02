@extends('layouts.contentNavbarLayout')
@section('title', 'Cape Tennis player number')
@section('content')
<div class="container-xxl container-p-y">
  <a href="{{ route('my.tennis', ['tab' => 'profile', 'player' => $player->id]) }}">← My Tennis</a>
  <h1 class="h3 mt-3">Cape Tennis player number</h1>
  <h2 class="h5">{{ $player->name }} {{ $player->surname }}</h2>
  @if($number)<p class="fs-4 fw-semibold">{{ $number }}</p>@endif
  @if($number && $registration)
    <p class="alert alert-success" role="status">Your CT number is ready. Return to your registration tab to continue.</p>
  @endif
  @if($pending)<p class="alert alert-info">Under review. Cape Tennis will check the profile.</p>@endif
  @foreach($errors->all() as $error)<p class="alert alert-danger">{{ $error }}</p>@endforeach
  @if($canConfirm)
    <p>Date of birth: {{ $player->dateOfBirth ?: 'Missing' }}</p>
    <form method="POST" action="{{ route('my.tennis.player-number.store', $player) }}" class="d-flex flex-wrap gap-2">
      @csrf
      @if($registration)<input type="hidden" name="registration" value="1">@endif
      <input type="hidden" name="snapshot" value="{{ $snapshot }}">
      @if(!$number && $player->dateOfBirth)
        <button class="btn btn-primary" name="action" value="confirm">Confirm details and date of birth</button>
      @endif
      <button class="btn btn-outline-secondary" name="action" value="correction">Request a correction</button>
    </form>
  @elseif(!$number && !$pending)
    @if($canDeclare)
      <form method="POST" action="{{ route('my.tennis.player-number.store', $player) }}" class="col-12 col-md-7 col-xl-5 mb-4 ps-5 ps-xl-0">
        @csrf
        <input type="hidden" name="action" value="verify">
        <input type="hidden" name="snapshot" value="{{ $snapshot }}">
        @if($registration)<input type="hidden" name="registration" value="1">@endif
        @if($reviewed && $player->dateOfBirth === null)
          <p>This profile has no date of birth. Enter it twice to add it to the player’s profile and get a CT number.</p>
        @endif
        <fieldset class="mb-3">
          <legend class="fs-6">Who are you?</legend>
          <label class="d-block py-2"><input type="radio" name="relationship" value="self" required> I am this player</label>
          @if($minor || $player->dateOfBirth === null)
            <label class="d-block py-2"><input type="radio" name="relationship" value="guardian" required> I am this player’s parent or legal guardian @if($reviewed)(player under 18)@endif</label>
          @endif
        </fieldset>
        <label class="form-label" for="birth_date">Player’s date of birth</label>
        @if($reviewed)
          @php($latestBirthDate = min(today()->subDay()->toDateString(), $player->created_at?->toDateString() ?? today()->toDateString()))
          <input class="form-control mb-3" type="date" id="birth_date" name="birth_date" min="1900-01-01" max="{{ $latestBirthDate }}" required>
          <label class="form-label" for="birth_date_confirmation">Re-enter the player’s date of birth</label>
          <input class="form-control mb-3" type="date" id="birth_date_confirmation" name="birth_date_confirmation" min="1900-01-01" max="{{ $latestBirthDate }}" required>
        @else
          <input class="form-control mb-3" type="date" id="birth_date" name="birth_date" max="{{ today()->toDateString() }}" required>
        @endif
        @if($reviewed || !auth()->user()->email_verified_at)
          <label class="form-label" for="password">Your current Cape Tennis password</label>
          <input class="form-control mb-3" type="password" autocomplete="current-password" name="password" id="password" required>
        @endif
        <label class="d-block mb-3"><input type="checkbox" name="declaration" value="1" required>
          I confirm my relationship and the player’s full name and date of birth.</label>
        <p class="small">Once issued, the birth date can only be corrected by Cape Tennis. Family sharing permissions stay the same.</p>
        <button class="btn btn-primary" type="submit">Confirm and get CT number</button>
      </form>
      <p>Need a correction? Contact Cape Tennis before confirming.</p>
    @else
      <p>Ask an authorized guardian to confirm this profile, or ask Cape Tennis to verify your relationship and profile details.</p>
    @endif
    <a class="btn btn-outline-primary" href="{{ route('player-access.index', ['player' => $player->id]) }}">Request verified player access</a>
  @elseif($number && !$pending)
    <p>Need a date correction? Contact Cape Tennis with your CT number or ask a verified player or guardian to request a correction here.</p>
    <a class="btn btn-outline-primary" href="{{ route('player-access.index', ['player' => $player->id]) }}">Request verified player access</a>
  @endif
</div>
@endsection
