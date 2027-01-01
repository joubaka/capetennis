@extends('layouts.backend')
@section('content')
<div class="container-xxl container-p-y">
  <x-backend.page-header title="Review reminder emails" eyebrow="Cape Tennis player numbers" icon="ti-mail">
    <x-slot:actions>
      <a class="btn btn-outline-secondary" href="{{ route('superadmin.player-numbers.index') }}">Player numbers</a>
    </x-slot:actions>
  </x-backend.page-header>
  @if(session('reminder_status'))<p class="alert alert-success">{{ session('reminder_status') }}</p>@endif
  @foreach($errors->all() as $error)<p class="alert alert-danger">{{ $error }}</p>@endforeach
  <p>Verified players and guardians only. Profiles under review, those with numbers and recipients reminded for this player in the past seven days are excluded.</p>
  @if($rows)
    <section class="card mb-3">
      <div class="card-body">
        <h2 class="h5">{{ $subject }}</h2>
        {!! $body !!}
        <small>The sample link is for the first player. Each email links to its own player and requires sign-in. This review expires in 15 minutes.</small>
      </div>
    </section>
    <form method="POST" action="{{ route('superadmin.player-numbers.reminders.send') }}" class="card mb-3">
      @csrf
      <input type="hidden" name="page" value="{{ $links->currentPage() }}">
      <input type="hidden" name="snapshot" value="{{ $snapshot }}">
      <ul class="list-group list-group-flush">
        @foreach($rows as $row)
          <li class="list-group-item text-break">
            <strong>{{ $row['player']->full_name }}</strong> · {{ ucfirst($row['kind']) }}
            <div>{{ $row['email'] }}</div>
          </li>
        @endforeach
      </ul>
      <div class="card-body">
        <label class="form-check mb-3">
          <input class="form-check-input" type="checkbox" name="confirm" value="1" required>
          I reviewed the email and all recipients on this page.
        </label>
        <button type="submit" class="btn btn-primary">Queue {{ count($rows) }} {{ Str::plural('reminder', count($rows)) }}</button>
      </div>
    </form>
  @else
    <p class="alert alert-info">No eligible reminders on this page.</p>
  @endif
  {{ $links->links() }}
</div>
@endsection
