@php
  $workspaceSteps = ['setup' => 'Setup', 'players' => 'Players', 'matches' => 'Matches & results', 'schedule' => 'Schedule', 'review' => 'Publish'];
  $workspaceStepUrls = collect($workflow['steps'])->map(fn ($step) => $step['url'])->all();
  $workspaceStepUrls['review'] = $workflow['workspace'].'#publish';
  $workspaceNext = $workflow['next'];
@endphp
<section class="draw-journey draw-journey-compact mb-3" data-draw-journey data-workspace-compact data-workflow-context="{{ $workflowContext ?? '' }}" data-default-step="{{ $workflow['generated'] ? 'matches' : $workspaceNext }}" data-workflow-url="{{ route('draw.guide.show', [$draw->event_id, $draw, 'workflow_only' => 1, 'workspace_compact' => 1] + $workflow['context']) }}">
  <nav class="draw-workspace-sections" aria-label="Draw workspace">
    @foreach($workspaceSteps as $key => $label)
      <a href="{{ $workspaceStepUrls[$key] }}" data-journey-step="{{ $key }}">{{ $label }}</a>
    @endforeach
  </nav>
  @if($workspaceNext !== 'results')
    <div class="draw-workspace-readiness" role="status">
      <span>{{ $workspaceNext === 'schedule' ? $workflow['steps']['schedule']['detail'] : ($workspaceNext === 'review' ? $workflow['steps']['review']['detail'] : 'Before play: '.strtolower($workflow['steps'][$workspaceNext]['label']).' needs review.') }}</span>
      <a data-journey-next href="{{ $workspaceStepUrls[$workspaceNext] }}">{{ ['setup' => 'Review setup', 'players' => 'Review players', 'matches' => 'Review matches', 'schedule' => 'Schedule matches', 'review' => 'Review publication'][$workspaceNext] }}</a>
    </div>
  @endif
</section>
