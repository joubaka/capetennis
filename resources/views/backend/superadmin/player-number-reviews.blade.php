@extends('layouts.backend')
@section('content')
<div class="container-xxl container-p-y">
  <x-backend.page-header title="Cape Tennis player numbers" eyebrow="People" icon="ti-users">
    <x-slot:actions>
      <a class="btn btn-outline-primary" href="{{ route('player-access.index') }}">Review family access</a>
      <a class="btn btn-outline-primary" href="{{ route('superadmin.player-duplicates.index') }}">Player duplicates</a>
      <a class="btn btn-outline-secondary" href="{{ route('backend.superadmin.index') }}">Dashboard</a>
    </x-slot:actions>
  </x-backend.page-header>
  @if(session('status'))<p class="alert alert-info" role="status">{{ session('status') }}</p>@endif
  @foreach($errors->all() as $error)<p class="alert alert-danger">{{ $error }}</p>@endforeach
  <section class="card card-body mb-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
      <div>
        <h2 class="h5 mb-1">CT numbers for new entries
          <span class="badge {{ $requirement['enabled'] ? 'bg-success' : 'bg-secondary' }}">{{ $requirement['enabled'] ? 'Required' : 'Optional' }}</span>
        </h2>
        <p class="mb-0">When required, players need a number before entering. Existing entries stay in place.</p>
      </div>
      <form method="POST" action="{{ route('superadmin.player-numbers.requirement') }}">
        @csrf
        <input type="hidden" name="revision" value="{{ $requirement['revision'] }}">
        <input type="hidden" name="enabled" value="{{ (int) !$requirement['enabled'] }}">
        <button class="btn {{ $requirement['enabled'] ? 'btn-outline-secondary' : 'btn-primary' }}">
          {{ $requirement['enabled'] ? 'Make numbers optional' : 'Require CT numbers now' }}
        </button>
      </form>
    </div>
    <hr>
    <div class="d-flex flex-wrap align-items-center gap-3">
      <strong>{{ number_format($total - $missing) }} of {{ number_format($total) }} numbered</strong>
      <a href="{{ route('superadmin.player-numbers.index', ['list' => 'missing']) }}">{{ number_format($missing) }} without a number</a>
      <a href="{{ route('superadmin.player-numbers.index', ['list' => 'access']) }}">{{ number_format($needsAccess) }} of these lack verified family access</a>
      <p class="small">Existing linked accounts may still qualify for self-service number confirmation in My Tennis.</p>
      <span>{{ number_format($reviews->total()) }} awaiting review</span>
    </div>
    <div class="mt-3">
      @if($requirement['enabled'])
        <a class="btn btn-outline-primary" href="{{ route('superadmin.player-numbers.reminders') }}">Review reminder emails</a>
      @else
        <small>Turning this on is immediate. Reminder emails require a separate review and send.</small>
      @endif
    </div>
  </section>
  @if($profiles)
    <section class="mb-4">
      <h2 class="h5">{{ request('list') === 'access' ? 'Missing number and verified access' : 'Missing number' }}</h2>
      <div class="list-group mb-2">
        @forelse($profiles as $profile)
          <a class="list-group-item list-group-item-action" href="{{ route('superadmin.player-numbers.index', ['player' => $profile->id]) }}">{{ $profile->name }} {{ $profile->surname }} (#{{ $profile->id }})</a>
        @empty
          <div class="list-group-item">No profiles in this list.</div>
        @endforelse
      </div>
      {{ $profiles->links() }}
    </section>
  @endif
  <form method="GET" class="row g-2 align-items-end mb-3">
    <div class="col-auto">
      <label class="form-label" for="ct-number">Cape Tennis player number</label>
      <input class="form-control" id="ct-number" name="number" value="{{ $lookup }}" placeholder="CT-7911111">
    </div>
    <button class="btn btn-outline-primary col-auto">Find player</button>
  </form>
  @if($lookup && !$match)<p class="alert alert-warning">No player matched that CT number.</p>@endif
  @if($selected)
    <section class="card card-body mb-4">
      <h2 class="h5">{{ $selected->name }} {{ $selected->surname }} · Profile #{{ $selected->id }}</h2>
      <p>Date of birth: {{ $selected->dateOfBirth ?: 'Missing' }} @if($number) · {{ $number }} @endif</p>
      <p><a href="{{ route('player.edit', $selected->id) }}">Edit player profile</a></p>
      @if($pairs->isNotEmpty())
        <p>Review each possible duplicate before confirming.</p>
        <ul class="mb-0">
          @foreach($pairs as $pair)
            <li><a href="{{ route('superadmin.player-duplicates.review', [$pair->first_player_id, $pair->second_player_id]) }}">Review profiles #{{ $pair->first_player_id }} and #{{ $pair->second_player_id }}</a></li>
          @endforeach
        </ul>
      @else
        <form method="POST" action="{{ route('superadmin.player-numbers.confirm', $selected) }}">
          @csrf
          <input type="hidden" name="snapshot" value="{{ $snapshot }}">
          <label class="form-label" for="ct-review-reason">Basis for confirmation</label>
          <input class="form-control mb-2" id="ct-review-reason" name="reason" minlength="5" maxlength="500" required>
          <button class="btn btn-primary">Confirm player profile</button>
        </form>
        @if($replacementSnapshot)
          <form class="mt-4" method="POST" action="{{ route('superadmin.player-numbers.replace', $selected) }}">
            @csrf
            <input type="hidden" name="replacement_snapshot" value="{{ $replacementSnapshot }}">
            <p>The saved birth year differs from the year used for the current number. Replacing it will keep {{ $number }} as a lookup reference.</p>
            <label class="form-label" for="ct-replacement-reason">Reason for replacing the number</label>
            <input class="form-control mb-2" id="ct-replacement-reason" name="replacement_reason" minlength="5" maxlength="500" aria-describedby="ct-replacement-reason-help" required>
            <p class="form-text" id="ct-replacement-reason-help">Record the reason for the correction. Leave out government ID and identity document numbers.</p>
            <button class="btn btn-outline-primary">Replace CT number</button>
          </form>
        @endif
      @endif
    </section>
  @endif
  <h2 class="h5">Profiles awaiting review</h2>
  <ul class="list-group mb-3">
    @forelse($reviews as $review)
      <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
        <a href="{{ route('superadmin.player-numbers.index', ['player' => $review->player_id]) }}">{{ $review->name }} {{ $review->surname }} (#{{ $review->player_id }})</a>
        {{ match ($review->reason) {
            'duplicate' => 'Possible duplicate',
            'correction' => 'Correction requested',
            'exhausted' => 'Number range exhausted',
            default => 'Missing or invalid details',
        } }}
      </li>
    @empty
      <li class="list-group-item">No profiles are awaiting review.</li>
    @endforelse
  </ul>
  {{ $reviews->links() }}
</div>
@endsection
