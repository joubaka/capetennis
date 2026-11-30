@extends('layouts.backend')
@section('title', 'Review withdrawals — '.$event->name)
@section('content')
<div class="container-xl py-3">
  <a href="{{ route('admin.events.overview', $event) }}" class="btn btn-outline-secondary mb-3">Back to event</a>
  <div class="card"><div class="card-body">
    <h1 class="h4">Withdrawals — {{ $event->name }}</h1>
    <p>{{ $counts['new'] }} new · {{ $counts['total'] }} total · {{ $counts['total'] - $counts['new'] }} seen by you</p>
    <p class="text-muted">Marking withdrawals as seen clears your attention list. Other administrators have their own review list. Refunds are handled separately.</p>
    <div class="d-flex flex-wrap gap-2 mb-3">
      <a class="btn btn-outline-primary" href="{{ route('admin.events.withdrawal-review', $event) }}">New withdrawals</a>
      <a class="btn btn-outline-secondary" href="{{ route('admin.events.withdrawal-review', ['event' => $event, 'history' => 1]) }}">All withdrawals</a>
    </div>
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <h2 class="h5">{{ $history ? 'All withdrawals' : 'New withdrawals' }}</h2>
    @forelse($withdrawals as $withdrawal)
      <article class="border rounded p-3 mb-2">
        <strong>{{ $withdrawal->players ?: 'Player name unavailable' }}</strong>
        <span class="badge {{ $withdrawal->is_new ? 'bg-label-warning' : 'bg-label-success' }}">{{ $withdrawal->is_new ? 'New' : 'Seen by you' }}</span>
        <div>{{ $withdrawal->division }} @if(!empty($withdrawal->team)) · {{ $withdrawal->team }} @endif</div>
        <small class="text-muted">Withdrawn: {{ $withdrawal->withdrawn_at ? \Illuminate\Support\Carbon::parse($withdrawal->withdrawn_at)->timezone(config('app.timezone'))->format('j M Y, H:i') : 'Date not recorded' }} · {{ $withdrawal->refund_label }}</small>
      </article>
    @empty
      <p>{{ $history ? 'No withdrawals recorded.' : 'You have seen all current withdrawals.' }}</p>
    @endforelse
    {{ $withdrawals->links() }}
    @if($withdrawals->isNotEmpty())
      <form method="POST" action="{{ route('admin.events.withdrawal-review.acknowledge', $event) }}">
        @csrf
        <input type="hidden" name="snapshot" value="{{ $snapshot }}">
        <button class="btn btn-primary" type="submit">Mark {{ $withdrawals->count() }} {{ $withdrawals->count() === 1 ? 'withdrawal' : 'withdrawals' }} as seen</button>
        <small class="d-block text-muted mt-2">Only the withdrawals on this page will be marked as seen.</small>
      </form>
    @endif
  </div></div>
</div>
@endsection
