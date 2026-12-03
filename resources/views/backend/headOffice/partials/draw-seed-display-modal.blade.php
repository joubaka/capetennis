<dialog id="draw-seed-display-dialog" class="draw-seed-display-dialog" aria-labelledby="draw-seed-display-title" aria-describedby="draw-seed-display-note">
  <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
    <h2 id="draw-seed-display-title" class="h5 mb-0">Show/hide seeds</h2>
    <button type="button" class="btn-close" data-close-seed-display aria-label="Close seed display"></button>
  </div>
  <p id="draw-seed-display-name" class="fw-semibold"></p>
  <p id="draw-seed-display-note" class="small text-muted">Choose seed labels for your view and browser printing. This browser remembers your choice for this draw. Player positions and the organiser’s public visibility setting stay unchanged. Only available seed labels can be shown.</p>
  <form id="draw-seed-display-form">
    <label class="form-label" for="draw-seed-display-mode">Seeds to show</label>
    <select class="form-select mb-3" id="draw-seed-display-mode">
      <option value="0">None</option><option value="4">Seeds 1–4</option><option value="8">Seeds 1–8</option><option value="all">All available seeds</option><option value="custom">Choose a limit…</option>
    </select>
    <div id="draw-seed-display-custom" class="mb-3" hidden>
      <label class="form-label" for="draw-seed-display-count">Show seeds 1 through</label>
      <input class="form-control" id="draw-seed-display-count" type="number" min="1" max="64" step="1" required value="4" disabled>
    </div>
    <p id="draw-seed-display-error" class="text-danger small" role="alert" hidden></p>
    <div class="d-flex justify-content-end flex-wrap gap-2 mt-4">
      <button type="button" class="btn btn-outline-secondary" data-close-seed-display>Cancel</button>
      <button type="submit" class="btn btn-primary">Save display choice</button>
    </div>
  </form>
</dialog>
