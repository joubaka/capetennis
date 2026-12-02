@php
  $positionChallenges = \App\Services\Draw\PositionChallengeService::metadata($draw);
  $challengeService = app(\App\Services\Draw\PositionChallengeService::class);
@endphp
<section class="card card-body mb-3" aria-labelledby="position-challenge-heading">
  <h3 class="h5" id="position-challenge-heading">Challenge matches</h3>
  <p>Add 2 v 3 and 4 v 5 after their base playoff matches. If those players have already met in the playoffs, no challenge is played and their base positions stand. Round-robin meetings do not exclude a challenge.</p>
  @can('appendPositionChallenges', $draw)
    <form method="POST" action="{{ route('draw.position-challenges.append', $draw) }}">
      @csrf
      <input type="hidden" name="revision" value="{{ $challengeService->revision($draw) }}">
      <div class="d-flex flex-wrap gap-3 mb-3">
        @foreach([2, 4] as $upper)
          <label class="d-flex align-items-center gap-2">
            @if(isset($positionChallenges[$upper]))<input type="hidden" name="challenge_pairs[]" value="{{ $upper }}">@endif
            <input class="form-check-input m-0" type="checkbox" name="challenge_pairs[]" value="{{ $upper }}" @checked(isset($positionChallenges[$upper])) @disabled(isset($positionChallenges[$upper]))>
            <span>{{ $upper }} v {{ $upper + 1 }}{{ isset($positionChallenges[$upper]) ? ' · selected' : '' }}</span>
          </label>
        @endforeach
      </div>
      <button class="btn btn-primary" type="submit">Add selected challenges</button>
    </form>
  @else
    <p>Selected: {{ collect(array_keys($positionChallenges))->map(fn ($upper) => $upper.' v '.($upper + 1))->join(', ') ?: 'None' }}.</p>
  @endcan
  <p class="small text-muted mt-3 mb-0">Existing matches, scores and publication are retained. New challenges have no booking; schedule and publish their times separately. Earlier results are protected once challenges are added.</p>
</section>
