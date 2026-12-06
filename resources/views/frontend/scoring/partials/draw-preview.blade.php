@php
  $drawPreviewVisibility = app(\App\Services\PublicTournamentVisibility::class);
  $previewDraws = $draws->filter(fn ($previewDraw) => $drawPreviewVisibility->drawIsVisible($previewDraw, auth()->user())
      && (!$previewDraw->usesFlexibleMonrad() || $previewDraw->flexibleMonrad?->graph));
@endphp
<button type="button" class="scoring-draw-fab" data-scoring-draw-open aria-haspopup="dialog" aria-controls="scoring-draw-modal">
  <i class="ti ti-tournament" aria-hidden="true"></i><span>View draw</span>
</button>
<div class="modal fade" id="scoring-draw-modal" tabindex="-1" aria-labelledby="scoring-draw-title">
  <div class="modal-dialog modal-fullscreen">
    <div class="modal-content">
      <div class="modal-header gap-2">
        <div class="flex-grow-1" style="min-width:0">
          <h2 class="modal-title h5" id="scoring-draw-title">Full draw</h2>
          <p class="small text-muted mb-0">Slide left, right, up or down. Match times follow the draw’s available schedule.</p>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close draw"></button>
      </div>
      <div class="px-3 py-2 border-bottom d-flex flex-column flex-sm-row gap-2">
        <label for="scoring-draw-select" class="visually-hidden">Choose draw</label>
        <select id="scoring-draw-select" class="form-select" style="min-width:0">
          @foreach($draws as $previewDraw)
            <option value="{{ $previewDraw->id }}"
                    data-url="{{ $previewDraws->contains('id', $previewDraw->id) ? route($previewDraw->usesFlexibleMonrad() ? 'public.flexible-monrad.show' : 'public.roundrobin.show', $previewDraw) : '' }}"
                    @selected($selectedDraw?->id === $previewDraw->id)>
              {{ $previewDraw->drawName }}{{ $previewDraws->contains('id', $previewDraw->id) ? '' : ' — preview unavailable' }}
            </option>
          @endforeach
        </select>
        <button type="button" class="btn btn-outline-primary flex-shrink-0 d-none" data-scoring-draw-challenges hidden disabled>Jump to challenges</button>
      </div>
      <div class="scoring-draw-body">
        <p class="scoring-draw-status p-3" role="status" data-scoring-draw-status></p>
        <iframe class="scoring-draw-frame" title="Full tournament draw" hidden sandbox="allow-scripts allow-same-origin allow-modals"></iframe>
      </div>
    </div>
  </div>
</div>
