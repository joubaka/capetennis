@extends('layouts/layoutMaster')
@section('title', 'Review fourth-place play-out')
@section('content')
<div class="container-xxl py-3">
  <a class="btn btn-outline-secondary mb-3" href="{{ route('backend.draw.roundrobin.show', $draw) }}">Back to draw</a>
  <div class="card"><div class="card-body">
    <h1 class="h4">Fourth-place play-out</h1>
    <p>{{ $draw->drawName }} · {{ $draw->event->name }}</p>
    @error('playout')<div class="alert alert-warning">{{ $message }}</div>@enderror
    <p>{{ $review['players']->count() }} active fourth-place finishers. {{ $review['format'] === 'round_robin' ? 'One round robin: everyone plays each other once.' : 'Two semifinals, a final and a third-place playoff.' }}</p>
    <ul>@foreach($review['players'] as $player)<li>Group {{ $player['group'] }}: {{ $player['name'] }}</li>@endforeach</ul>
    <p>Positions 13–{{ 12 + $review['players']->count() }} · {{ $review['match_count'] }} new matches.</p>
    @if($review['score_format'] === null)
      <p>Scoring: same rules as the qualifying draw, up to {{ $review['scoring']['num_sets'] }} {{ $review['scoring']['num_sets'] === 1 ? 'set' : 'sets' }} per match.</p>
    @else
      <p>Scoring: {{ \App\Domain\Draws\Services\TennisScoreFormat::get($review['score_format'])['label'] ?? $review['score_format'] }}.</p>
    @endif
    <p>The existing draw, results and bookings are retained. The play-out starts private and unscheduled; publishing remains a separate action.</p>
    @if($review['child'])
      <a class="btn btn-primary" href="{{ route('backend.draw.roundrobin.show', $review['child']) }}">Open saved play-out</a>
    @else
      <form method="POST" action="{{ route('draw.fourth-place-playout.store', $draw) }}">@csrf
        <input type="hidden" name="revision" value="{{ $review['revision'] }}">
        <label class="d-flex gap-2 mb-3"><input type="checkbox" name="confirm_playout" value="1" required> I have reviewed the fourth-place finishers and play-out format.</label>
        <button class="btn btn-primary" type="submit">Create private play-out</button>
      </form>
    @endif
  </div></div>
</div>
@endsection
