@extends('layouts.backend')
@section('title', 'Choose draw format — '.$draw->drawName)
@section('content')
<div class="operational-page">
@include('backend.partials.operational-controls')

@include('backend.draw.partials.workspace-header', ['workspaceContext' => 'settings', 'workspaceSurface' => 'standalone'])
@include('backend.draw.partials.workspace-links', ['workspaceTab' => 'settings'])
<div class="mx-auto" style="max-width:900px">
  <p class="text-primary mb-1">Step 1 of 6 · Setup · Choose the format</p>
  <h3 class="mb-2">How should this draw start?</h3>
  <p class="text-muted mb-4" data-format-intro>{{ $draw->drawName }} · Choose the format first. Player placement and format-specific settings come next.</p>
  @if($draw->settings?->workflow === 'feed_in_monrad' && !empty($draw->flexibleMonrad?->graph))
    @can('enableRollingChallenges', $draw)
      <div class="alert alert-info" role="note">
        <strong>Choose individual playoff matches in the draw's Settings tab.</strong>
        <p class="mb-2">You can change challenge match choices there without resetting the draw format or recorded results.</p>
        <a class="btn btn-outline-primary" href="{{ route('backend.draw.roundrobin.show', $draw) }}#settings">Choose playoff matches</a>
      </div>
    @endcan
  @endif
  <details class="alert alert-info mb-4" data-format-help>
    <summary class="fw-semibold" style="cursor:pointer">Help me choose a format</summary>
    <div class="small mt-3">
      <p class="mb-2"><strong>Most tournaments:</strong> choose Round robin → playoffs so everyone plays a group stage before the knockout rounds.</p>
      <p class="mb-2"><strong>Small field or league:</strong> choose Round robin only when final standings should decide the result.</p>
      <p class="mb-2"><strong>Fast knockout:</strong> choose Playoffs only; a player may have only one match.</p>
      <p class="mb-0"><strong>Placement matches:</strong> choose Monrad. Feed-in Monrad lets earlier-round losers meet later-round losers. Custom Monrad is an advanced option for placing players into different starting rounds.</p>
    </div>
  </details>
  @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
  @if($draw->locked || $draw->published || $draw->oop_published)
    <div class="alert alert-warning" role="alert">
      @if($draw->locked)<p class="mb-1">This draw is locked. Open the draw workspace and choose More tools → Unlock draw.</p>@endif
      @if($draw->published)<p class="mb-1">The draw is published. Use Publish → Unpublish draw before changing format.</p>@endif
      @if($draw->oop_published)<p class="mb-1">Match times are published. Review and hide the published times before changing format.</p>@endif
      <a href="{{ route('backend.draw.roundrobin.show', $draw) }}#settings">Return to draw setup controls</a>
    </div>
  @elseif($resetSummary['results'] > 0)
    <div class="alert alert-danger" role="alert">
      This draw has {{ $resetSummary['results'] }} recorded result{{ $resetSummary['results'] === 1 ? '' : 's' }} and cannot be reset from this page.
    </div>
  @elseif($draw->event->hasRecordedResults())
    <div class="alert alert-danger" role="alert">Results have been recorded elsewhere in this event. Competition format and group rules cannot be changed.</div>
  @elseif($resetSummary['has_format_state'])
    <div class="alert alert-warning" role="alert" data-format-reset-warning>
      <p class="mb-0" data-interpro-reset-warning hidden>Changing the format or challenge rules resets group placements, {{ $resetSummary['fixtures'] }} matches and {{ $resetSummary['scheduled_times'] }} saved times. Recorded results are protected.</p>
      <div data-format-full-reset-warning>
      <strong>Changing format resets this draw.</strong>
      It will permanently remove {{ $resetSummary['fixtures'] }} generated match{{ $resetSummary['fixtures'] === 1 ? '' : 'es' }},
      {{ $resetSummary['scheduled_times'] }} scheduled time{{ $resetSummary['scheduled_times'] === 1 ? '' : 's' }} and current group placements.
      Starting positions and byes are kept when switching between Monrad and Feed-in Monrad; other format changes reset them.
      The draw, venue allocation and {{ $resetSummary['roster_entries'] }} roster entr{{ $resetSummary['roster_entries'] === 1 ? 'y' : 'ies' }} remain available for rebuilding.
      </div>
    </div>
  @endif
  <form method="POST" action="{{ route('draw.setup.store', $draw) }}" id="draw-format-form"
    data-current-continuation="{{ $draw->settings?->playoff_config['challenge_continuation'] ?? 'single' }}" data-current-first-result="{{ array_key_exists('challenge_first_result_stands', $draw->settings?->playoff_config ?? []) ? (($draw->settings->playoff_config['challenge_first_result_stands'] ?? false) ? '1' : '0') : 'legacy' }}"
    data-current-workflow="{{ \App\Services\Draw\InterproRoundRobinFormat::selected($draw) ? 'interpro_rr_feed_in' : $draw->settings?->workflow }}" data-current-groups="{{ $draw->groups()->when($draw->isTwoStageRoundRobin(), fn ($query) => $query->where('round_robin_phase', 1))->count() }}" data-current-challenges="{{ ($draw->settings?->playoff_config['challenge_playoffs'] ?? false) ? '1' : '0' }}" data-current-pairs='@json($selectedChallengePairs)' data-has-format-state="{{ $resetSummary['has_format_state'] ? '1' : '0' }}">
    @csrf
    <fieldset @disabled($draw->locked || $draw->published || $draw->oop_published || $resetSummary['results'] > 0 || $draw->event->hasRecordedResults())>
      <legend class="visually-hidden">Draw format</legend>
      <section data-format-stage="format">
      <div class="card card-body mb-3" data-interpro-format-summary hidden><strong>Interpro — round robin → feed-in</strong><p class="mb-2">Four groups of three or four players. Playoffs decide positions 1–12.</p><button type="button" class="btn btn-link p-0 align-self-start" data-edit-format>Choose another format</button></div>
      <div class="row g-3 mb-4" data-format-options>
        @foreach($options as $value => [$label, $description])
          <div class="col-12 col-md-6">
            <label class="card h-100 p-4 d-flex flex-row gap-3" style="cursor:pointer">
              <input type="radio" name="workflow" value="{{ $value }}" class="form-check-input flex-shrink-0" required
                @checked(old('workflow', \App\Services\Draw\InterproRoundRobinFormat::selected($draw) ? 'interpro_rr_feed_in' : $draw->settings?->workflow) === $value)>
              <span>
                <strong class="d-flex align-items-center gap-2 mb-2">
                  {{ $label }}
                  @if($value === 'round_robin_playoffs')<span class="badge bg-label-primary">Recommended</span>@endif
                  @if($value === 'custom_monrad')<span class="badge bg-label-secondary">Advanced</span>@endif
                </strong>
                <span class="text-muted d-block">{{ $description }}</span>
                <small class="d-block mt-2">
                  @if($value === 'round_robin') Best when every player should meet everyone in their group.
                  @elseif($value === 'round_robin_playoffs') Best for a full tournament with group play and a championship finish.
                  @elseif($value === 'round_robin_round_robin') Best for a second group stage, or top-four playoffs with a lower round robin.
                  @elseif($value === 'playoffs') Fastest format, but eliminated players do not continue.
                  @elseif($value === 'monrad') Best when finishing positions and additional matches matter.
                  @elseif($value === 'feed_in_monrad') Use crossed feed-in paths and placement matches, as in the Interpro trials draws.
                  @elseif($value === 'custom_monrad') Use when seeded players must enter in different rounds.
                  @endif
                </small>
              </span>
            </label>
          </div>
        @endforeach
      </div>
      </section>
      <section id="format-group-question" class="card card-body mb-4" hidden>
        <h4>How many groups do you want?</h4>
        <p>Choose the groups first. Next, review scoring and the suggested playoffs, then place your players.</p>
        <label for="format-group-count" class="form-label">Number of groups</label>
        <select id="format-group-count" name="groups" class="form-select mb-2" disabled>
          @foreach(range(1, 26) as $count)
            <option value="{{ $count }}" @selected((int) old('groups', request('groups', $draw->groups()->when($draw->isTwoStageRoundRobin(), fn ($query) => $query->where('round_robin_phase', 1))->count() ?: 1)) === $count)>{{ $count }}</option>
          @endforeach
        </select>
        <p id="format-playoff-suggestion" class="small text-muted mb-0" role="status"></p>
        <div id="second-stage-format-question" class="mt-3" hidden>
          <label for="second-stage-format" class="form-label">How should the second stage work?</label>
          <select id="second-stage-format" name="second_stage_format" class="form-select" disabled>
            <option value="equal_positions" @selected(!$draw->hasHybridRoundRobin() && !$draw->hasTopBottomRoundRobin())>Equal finishing positions → new round-robin groups</option>
            <option value="top_two_bottom_two_rr" @selected($draw->hasTopBottomRoundRobin())>Top two → championship round robin; bottom two → consolation round robin</option>
            <option value="top_two_playoffs_remainder_rr" @selected($draw->hasHybridRoundRobin())>Top two from each group → semifinals; remaining players → one round robin</option>
          </select>
          <p class="form-text">Championship and consolation round robins use exactly two starting groups of four. A1, A2, B1 and B2 play for positions 1–4; A3, A4, B3 and B4 play for positions 5–8. Their mutual first-stage result carries forward once; each player plays only the two new opponents from the other starting group. Each second-stage table includes two carried results and four new matches. The separate top-four playoff option uses semifinals and carried lower-group results.</p>
        </div>
      </section>
      @if($resetSummary['has_format_state'])
      <section data-format-reset-review>
        <p class="text-muted" data-format-monrad-help>Switching between Monrad and Feed-in Monrad preserves the bracket size, player starting positions and explicit byes. Fixtures and scheduled times still reset.</p>
        <label class="form-check border rounded p-3 mb-3" for="confirm-format-reset">
          <input class="form-check-input ms-0 me-2" type="checkbox" name="reset_existing" value="1" id="confirm-format-reset">
          <span class="form-check-label"><strong>I understand this removes the current fixtures and scheduled times.</strong></span>
        </label>
      </section>
      @endif
      <section data-format-stage="challenges">
      <p class="d-none" data-interpro-challenge-heading>After the round robin and base playoffs, which extra matches should be played?</p>
      <label class="form-check border rounded p-3 mb-3">
        <input type="hidden" name="challenge_playoffs" value="0">
        <input type="checkbox" class="form-check-input ms-0 me-2" name="challenge_playoffs" value="1" id="challenge-playoffs"
          @checked(old('challenge_playoffs', $draw->settings?->playoff_config['challenge_playoffs'] ?? false))>
        <span class="form-check-label"><strong>Play challenge matches after the base playoffs</strong><br>Choose the first-round pairs below. The winner takes the higher position.</span>
      </label>
      <div id="challenge-pair-options" class="border rounded p-3 mb-3" hidden>
        <input type="hidden" name="challenge_pairs_submitted" value="1">
        <p class="fw-semibold mb-2">Choose the base-position pairs that may challenge</p>
        <div class="d-flex flex-wrap gap-3">
          @for($upper = 2; $upper < $challengePairLimit; $upper += 2)
            <label class="form-check mb-1 border rounded px-3 py-2 d-flex align-items-center" style="min-height:44px;cursor:pointer"><input type="checkbox" class="form-check-input ms-0 me-2" name="challenge_pairs[]" value="{{ $upper }}"
              @checked(in_array($upper, array_map('intval', (array) old('challenge_pairs', old('challenge_pairs_submitted') ? [] : $selectedChallengePairs)), true))>
              <span class="form-check-label">{{ $upper }} v {{ $upper + 1 }}</span></label>
          @endfor
        </div>
        <p class="form-text mb-0">Select at least one pair. These first-round pairs use the completed base positions. Only pairs present in the final field can play.</p>
      </div>
      <div data-interpro-challenge-rules hidden>
        <input type="hidden" name="challenge_continuation" value="single" disabled>
        <label class="form-check border rounded p-3 mb-3">
          <input class="form-check-input ms-0 me-2" type="checkbox" name="challenge_continuation" value="winners" disabled
            @checked(old('challenge_continuation', $draw->settings?->playoff_config['challenge_continuation'] ?? 'single') === 'winners')>
          <span class="form-check-label"><strong>Continue challenges: winners play winners</strong><br>Winners of neighbouring challenge matches can meet in the next round. Continue until one winner remains; the winner takes the higher of their two positions.</span>
        </label>
        <input type="hidden" name="challenge_first_result_stands" value="0" disabled>
        <label class="form-check border rounded p-3 mb-3">
          <input class="form-check-input ms-0 me-2" type="checkbox" name="challenge_first_result_stands" value="1" disabled
            @checked(old('challenge_first_result_stands', $draw->settings?->playoff_config['challenge_first_result_stands'] ?? true))>
          <span class="form-check-label"><strong>First result stands for challenges</strong><br>If these players already met in a playoff or challenge, use that first result. Round-robin meetings do not count. Clear this option to allow a rematch.</span>
        </label>
      </div>
      </section>
      <div class="d-flex gap-2 align-items-center" data-format-navigation>
        <button type="button" class="btn btn-outline-secondary" data-format-back hidden>Back</button>
        <button class="btn btn-primary" type="submit">{{ $resetSummary['has_format_state'] ? 'Change format and reset draw' : 'Continue to players →' }}</button>
      </div>
    </fieldset>
  </form>
  <p class="text-muted small mt-3" data-format-full-reset-note>Recorded results are always protected. A confirmed reset keeps the draw and eligible roster, but removes generated fixtures and timetable entries.</p>
</div>
<script>
(() => {
  const form = document.getElementById('draw-format-form');
  const option = document.getElementById('challenge-playoffs');
  const pairs = document.getElementById('challenge-pair-options');
  const groups = document.getElementById('format-group-question');
  const count = document.getElementById('format-group-count');
  const submit = form.querySelector('button[type="submit"]');
  const secondStage = document.getElementById('second-stage-format-question');
  const secondFormat = document.getElementById('second-stage-format');
  const describeGroups = () => {
    const workflow = form.querySelector('[name="workflow"]:checked')?.value;
    const staged = workflow === 'round_robin_round_robin';
    secondStage.hidden = !staged;
    secondFormat.disabled = !staged || groups.hidden;
    [...count.options].forEach(option => { option.disabled = staged && Number(option.value) < 2; });
    if (staged && Number(count.value) < 2) count.value = '2';
    if (staged && ['top_two_playoffs_remainder_rr', 'top_two_bottom_two_rr'].includes(secondFormat.value)) count.value = '2';
    const n = Number(count.value);
    document.getElementById('format-playoff-suggestion').textContent = workflow === 'round_robin_playoffs'
      ? (n === 1 ? 'Suggested: the top two players play a championship final.' : `Suggested: each group winner qualifies for a ${2 ** Math.ceil(Math.log2(n))}-place championship bracket. Unused places are byes.`) + ' You can change qualifiers and add placement playoffs in the next step.'
      : staged ? (secondFormat.value === 'top_two_playoffs_remainder_rr' ? 'Two groups qualify into top-four playoffs and one lower round robin with carried results.' : secondFormat.value === 'top_two_bottom_two_rr' ? 'Two groups of four qualify into championship and consolation round robins. Mutual results carry forward once: five played matches per player across both stages.' : 'Equal finishing positions will enter second-stage groups after the first round robin.') : 'Final standings decide each group; no playoffs are created.';
  };
  const refresh = () => {
    const workflow = form.querySelector('[name="workflow"]:checked')?.value;
    option.disabled = !['feed_in_monrad', 'interpro_rr_feed_in'].includes(workflow);
    pairs.querySelectorAll('[name="challenge_pairs[]"]').forEach(input => {
      input.closest('label').hidden = workflow === 'interpro_rr_feed_in' && Number(input.value) > 10;
      if (input.closest('label').hidden) input.checked = false;
    });
    pairs.hidden = option.disabled || !option.checked;
    pairs.querySelectorAll('input').forEach(input => { input.disabled = pairs.hidden; });
    groups.hidden = true;
    count.disabled = true;
    submit.textContent = ['round_robin', 'round_robin_playoffs', 'round_robin_round_robin'].includes(form.querySelector('[name="workflow"]:checked')?.value)
      ? 'Continue to groups →' : '{{ $resetSummary['has_format_state'] ? 'Change format and reset draw' : 'Continue to players →' }}';
  };
  count.addEventListener('change', describeGroups);
  secondFormat.addEventListener('change', describeGroups);
  form.addEventListener('submit', event => {
    const workflow = form.querySelector('[name="workflow"]:checked')?.value;
    if (['round_robin', 'round_robin_playoffs', 'round_robin_round_robin'].includes(workflow) && groups.hidden) {
      event.preventDefault();
      groups.hidden = false;
      count.disabled = false;
      describeGroups();
      submit.textContent = 'Save groups & review scoring' + (workflow === 'round_robin_playoffs' ? ' & playoffs →' : ' →');
      groups.scrollIntoView({ block: 'center', behavior: 'smooth' });
      count.focus();
    }
  });
  form.querySelectorAll('[name="workflow"]').forEach(input => input.addEventListener('change', refresh));
  option.addEventListener('change', refresh);
  refresh();
})();
</script>
<script src="{{ asset('js/interpro-setup-steps.js') }}?v={{ filemtime(public_path('js/interpro-setup-steps.js')) }}"></script>
@if($resetSummary['has_format_state'])
<script>
document.getElementById('draw-format-form')?.addEventListener('submit', event => {
  const form = event.currentTarget;
  if (event.defaultPrevented) return;
  const selected = form.querySelector('input[name="workflow"]:checked')?.value;
  const challenges = ['feed_in_monrad', 'interpro_rr_feed_in'].includes(selected) && form.querySelector('#challenge-playoffs').checked;
  const pairs = challenges ? [...form.querySelectorAll('[name="challenge_pairs[]"]:checked')].map(input => Number(input.value)).sort((a, b) => a - b) : [];
  const previousPairs = JSON.parse(form.dataset.currentPairs || '[]').map(Number).sort((a, b) => a - b);
  const groupCount = form.querySelector('[name="groups"]');
  const sameGroups = groupCount.disabled || Number(groupCount.value) === Number(form.dataset.currentGroups);
  const continuation = form.querySelector('input[type="checkbox"][name="challenge_continuation"]')?.checked ? 'winners' : 'single';
  const firstResult = form.querySelector('input[type="checkbox"][name="challenge_first_result_stands"]')?.checked ? '1' : '0';
  const sameChallengeRules = selected !== 'interpro_rr_feed_in' || !challenges || (continuation === form.dataset.currentContinuation && firstResult === form.dataset.currentFirstResult);
  if (!selected || (sameGroups && sameChallengeRules && selected === form.dataset.currentWorkflow && challenges === (form.dataset.currentChallenges === '1') && JSON.stringify(pairs) === JSON.stringify(previousPairs))) return;
  const confirmation = document.getElementById('confirm-format-reset');
  if (!confirmation?.checked) {
    event.preventDefault();
    confirmation?.focus();
    confirmation?.setCustomValidity('Confirm the draw reset before changing format.');
    confirmation?.reportValidity();
    return;
  }
  confirmation.setCustomValidity('');
  const preservesStarts = ['monrad', 'feed_in_monrad'].includes(form.dataset.currentWorkflow) && ['monrad', 'feed_in_monrad'].includes(selected);
  const placementWarning = preservesStarts ? ' Starting positions and byes are kept.' : ' Group and starting-position placements are removed.';
  if (!window.confirm('Change draw format or challenge option? This permanently removes the current fixtures and scheduled times.' + placementWarning + ' Recorded results are protected.')) {
    event.preventDefault();
  }
});
document.getElementById('confirm-format-reset')?.addEventListener('change', event => event.currentTarget.setCustomValidity(''));
</script>
@endif
<dialog id="draw-progress-modal" aria-labelledby="draw-progress-title" aria-describedby="draw-progress-description" style="border:0;border-radius:1rem;padding:2rem;max-width:min(420px,calc(100vw - 2rem));text-align:center;color:inherit">
  <div class="spinner-border text-primary mb-3" aria-hidden="true"></div>
  <h2 id="draw-progress-title" class="h5">Updating draw…</h2>
  <p id="draw-progress-description" class="mb-0" role="status" aria-live="polite">Please wait while we save the draw setup. This can take a moment.</p>
</dialog>
<style>#draw-progress-modal::backdrop{background:rgba(15,23,42,.55)}#format-group-question[hidden]{display:none!important}</style>
<script>
(() => {
  const form = document.getElementById('draw-format-form');
  const modal = document.getElementById('draw-progress-modal');
  const button = form.querySelector('button[type="submit"]');
  let submitting = false;
  let slowTimer;
  modal.addEventListener('cancel', event => event.preventDefault());
  form.addEventListener('submit', event => {
    if (event.defaultPrevented) return;
    if (submitting) {
      event.preventDefault();
      return;
    }
    submitting = true;
    button.disabled = true;
    form.setAttribute('aria-busy', 'true');
    modal.showModal();
    slowTimer = window.setTimeout(() => {
      document.getElementById('draw-progress-description').textContent = 'This is taking longer than usual. Please keep this page open and avoid submitting again while the request is processing.';
    }, 20000);
  });
  window.addEventListener('pageshow', () => {
    window.clearTimeout(slowTimer);
    submitting = false;
    button.disabled = false;
    form.removeAttribute('aria-busy');
    if (modal.open) modal.close();
    document.getElementById('draw-progress-description').textContent = 'Please wait while we save the draw setup. This can take a moment.';
  });
})();
</script>
</div>
@endsection
