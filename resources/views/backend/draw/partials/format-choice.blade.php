@php([$label, $description] = $options[$value])
<div class="col-12 col-md-6">
  <label class="card h-100 p-4 d-flex flex-row gap-3" style="cursor:pointer">
    <input type="radio" name="workflow" value="{{ $value }}" class="form-check-input flex-shrink-0" required @checked($selectedWorkflow === $value)>
    <span>
      <strong class="d-flex flex-wrap align-items-center gap-2 mb-2">{{ $label }}
        @if($value === 'round_robin_playoffs')<span class="badge bg-label-primary">Recommended</span>@endif
        @if(in_array($value, ['qualification_round_robin_playoffs', 'interpro_rr_feed_in', 'custom_monrad'], true))<span class="badge bg-label-secondary">Advanced</span>@endif
      </strong>
      <span class="text-muted d-block">{{ $description }}</span>
    </span>
  </label>
</div>
