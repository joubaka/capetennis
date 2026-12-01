@if(\App\Services\Draw\InterproRoundRobinFormat::selected($draw))
@can('appendInterproChallenges',$draw)
@php
  $existingChallengePairs=\App\Services\Draw\InterproRoundRobinFormat::challengePairs($draw);
@endphp
<div class="card mb-3" id="interpro-challenge-settings">
  <div class="card-header"><h5 class="mb-0">Interpro challenge matches</h5></div>
  <div class="card-body">
    <p>Add challenges before or during the tournament. They are played after their feeder matches. Existing matches, scores, scheduled times and publication are retained. Existing challenge choices cannot be removed here.</p>
    <form method="POST" action="{{ route('draw.interpro-challenges.append',$draw) }}" data-interpro-challenge-form data-existing-pairs="{{ count($existingChallengePairs) }}" data-next-url="{{ route('backend.draw.roundrobin.show', $draw) }}#groups">
      @csrf
      <input type="hidden" name="revision" value="{{ app(\App\Services\Draw\InterproChallengeSelectionService::class)->revision($draw) }}">
      <div class="d-flex flex-wrap gap-3 mb-3">
      @foreach([2,4,6,8,10] as $upper)
        <label class="form-check mb-0">
          @if(in_array($upper,$existingChallengePairs,true))<input type="hidden" name="challenge_pairs[]" value="{{ $upper }}">@endif
          <input class="form-check-input" type="checkbox" name="challenge_pairs[]" value="{{ $upper }}"
            @checked(in_array($upper,$existingChallengePairs,true)) @disabled(in_array($upper,$existingChallengePairs,true))>
          <span class="form-check-label">{{ $upper }} v {{ $upper+1 }}</span>
        </label>
      @endforeach
      </div>
      <input type="hidden" name="challenge_continuation" value="single">
      <label class="form-check border rounded p-3 mb-3">
        <input class="form-check-input ms-0 me-2" type="checkbox" name="challenge_continuation" value="winners" @checked(old('challenge_continuation', $draw->settings?->playoff_config['challenge_continuation'] ?? 'single') === 'winners')>
        <span class="form-check-label"><strong>Continue challenges: winners play winners</strong><br>Winners of neighbouring challenge matches meet in the next round, continuing until one winner remains.</span>
      </label>
      <input type="hidden" name="challenge_first_result_stands" value="0">
      <label class="form-check border rounded p-3 mb-3">
        <input class="form-check-input ms-0 me-2" type="checkbox" name="challenge_first_result_stands" value="1" @checked(old('challenge_first_result_stands', $draw->settings?->playoff_config['challenge_first_result_stands'] ?? true))>
        <span class="form-check-label"><strong>First result stands for challenges</strong><br>Use the first playoff or challenge result if these players meet again. Group meetings count only with the option below. Clear to allow a rematch.</span>
      </label>
      <input type="hidden" name="challenge_include_round_robin" value="0">
      <label class="form-check border rounded p-3 mb-3">
        <input class="form-check-input ms-0 me-2" type="checkbox" name="challenge_include_round_robin" value="1" @checked(old('challenge_include_round_robin', $draw->settings?->playoff_config['challenge_include_round_robin'] ?? false))>
        <span class="form-check-label"><strong>Also exclude rematches from the group draw</strong><br>With first result stands enabled, new challenges use the first decisive group, playoff or challenge result when these players have already met. No new played match or scores are recorded.</span>
      </label>
      <p class="small text-muted">These rules apply to newly added matches only. Existing challenges keep their saved rules. Enable winners play winners to add further rounds after the current challenges.</p>
      @error('challenge_pairs')<p class="text-danger">{{ $message }}</p>@enderror
      <button class="btn btn-primary" type="submit">Add selected challenges</button>
      <p class="small text-muted mt-2 mb-0">New matches have no booking. Schedule each challenge after its own feeder matches and required player rest, then review and publish its schedule separately.</p>
    </form>
  </div>
</div>
<script src="{{ asset('js/interpro-challenge-form.js') }}?v={{ filemtime(public_path('js/interpro-challenge-form.js')) }}"></script>
@endcan
@endif
