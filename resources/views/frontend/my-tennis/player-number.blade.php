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
  @else
    <p>Ask an authorized guardian to confirm this profile, or ask Cape Tennis to verify your relationship.</p>
    <a class="btn btn-outline-primary" href="{{ route('player-access.index', ['player' => $player->id]) }}">Request verified player access</a>
  @endif
</div>
@endsection
