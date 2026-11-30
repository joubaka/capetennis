<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
  <div><p class="small text-muted mb-1">Interpro · Round robin → playoffs → optional challenges</p><h2 class="h5 mb-1" data-guided-heading>{{ $workflow['steps'][$workflow['next']]['label'] }}</h2><p class="small mb-0" data-guided-detail>{{ $workflow['steps'][$workflow['next']]['detail'] ?? 'Review this step, save your changes, then continue.' }}</p></div>
  <details class="interpro-guided-edit"><summary class="btn btn-outline-secondary">Edit</summary><div class="border rounded p-3 mt-2 bg-white">
    <nav class="d-flex flex-column gap-2" aria-label="Edit draw steps">
      @foreach($workflow['steps'] as $key => $step)
        <a href="{{ $step['url'] }}" data-journey-step="{{ $key }}" data-guided-label="{{ $step['label'] }}" data-guided-detail="{{ $step['detail'] ?? 'Review this step, save your changes, then continue.' }}">{{ $step['label'] }} · {{ $step['complete'] ? 'Saved' : 'To do' }}</a>
      @endforeach
      <a href="{{ $workflow['workspace'] }}#challenges" data-journey-step="challenges" data-guided-label="Challenge matches" data-guided-detail="Choose first-round pairs, further winner rounds and the first-result rule before or during the tournament.">Challenge matches</a>
      <a href="{{ route('draw.setup.show', [$draw] + $workflow['context']) }}">Change format</a>
      <a href="{{ $workflow['workspace'] }}#notes">Rules &amp; notes</a>
    </nav>
    @foreach($workflow['blockers'] as $blocker)<p class="small mt-2 mb-0">{{ $blocker }}</p>@endforeach
  </div></details>
</div>
<div class="d-flex flex-wrap gap-2 mt-3" data-guided-navigation>
  <a class="btn btn-outline-secondary" data-guided-back href="{{ route('headOffice.show', $draw->event_id) }}">Back</a>
  <a class="btn btn-primary" data-journey-next href="{{ $workflow['steps'][$workflow['next']]['url'] }}" data-guided-required="{{ $workflow['next'] }}">{{ $workflow['resultsComplete'] && $workflow['next'] === 'results' ? 'Review final positions' : 'Continue to '.strtolower($workflow['steps'][$workflow['next']]['label']).' →' }}</a>
</div>
