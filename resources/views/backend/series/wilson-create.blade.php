@php
  $source = $wilson['sources']->first();
  $retry = old('kind') !== null;
@endphp
<details class="card mb-3" id="wilson-create" @if($retry || !$seriesEvents->total()) open @endif>
  <summary class="card-header text-primary fw-semibold">+ Add tournament</summary>
  <form id="wilson-form" method="post" class="card-body" action="{{ route('series.events.wilson', $series) }}">
    @csrf
    <div class="row g-3">
      <label class="col-sm-6 col-lg-4">Tournament
        <select class="form-select" name="kind">
          <option value="leg">Regular leg · Individual</option>
          <option value="masters" @selected(old('kind') === 'masters')>Masters · Invitations</option>
        </select>
      </label>
      <label class="col-sm-6 col-lg-4" data-regular>Town
        <input class="form-control" name="town" required maxlength="100" placeholder="Paarl" value="{{ old('town') }}">
      </label>
      <label class="col-sm-6 col-lg-4">Tournament date
        <input class="form-control" type="date" name="start_date" required value="{{ $retry ? old('start_date') : '' }}"
          @if($series->year) min="{{ $series->year }}-01-01" max="{{ $series->year }}-12-31" @endif>
      </label>
      <label class="col-sm-6 col-lg-4">Venue
        <input class="form-control" name="venue_notes" required maxlength="255" value="{{ $retry ? old('venue_notes') : '' }}">
      </label>
      <label class="col-sm-6 col-lg-4">Entry fee (R)
        <input class="form-control" name="entryFee" required type="number" min="0" max="99999"
          value="{{ $retry ? old('entryFee') : ($source?->entryFee ?? 285) }}">
      </label>
      <label class="col-sm-6 col-lg-4">Close entries (days before)
        <input class="form-control" name="deadline" required type="number" min="0" max="365"
          value="{{ $retry ? old('deadline') : ($source?->deadline ?? 10) }}">
      </label>
      <label class="col-12" data-regular>Division template
        <select class="form-select" name="source_event_id">
          <option value="" data-fee="285" data-days="10">Standard 28 · U9–14 and U18 · Boys and girls · A and B</option>
          @foreach($wilson['sources'] as $leg)
            <option value="{{ $leg->id }}" data-fee="{{ $leg->entryFee ?? 285 }}" data-days="{{ $leg->deadline ?? 10 }}"
              @selected((string) old('source_event_id', $source?->id) === (string) $leg->id)>
              {{ $leg->name }} · {{ $leg->categoryEvents->count() }} active divisions
            </option>
          @endforeach
        </select>
        <small class="text-muted">Choosing a leg fills in its fee and closing days and reuses its contact, logo, division limits and pathways.</small>
      </label>
      <label class="col-12" id="wilson-exceptions" hidden>
        <span id="wilson-fees"></span>
        <select name="fee_policy" class="form-select" disabled>
          <option value="">Choose how to apply these fees</option>
          <option value="uniform">Use the base fee for every division</option>
          <option value="preserve">Keep the listed exceptions</option>
        </select>
      </label>
    </div>
    <p id="wilson-masters" class="mt-3 mb-0" hidden>Set up qualification and invitations separately after creating Masters.</p>
    <div class="d-flex flex-wrap gap-3 align-items-center mt-3">
      <button type="submit" class="btn btn-primary">Create private draft</button>
      <div><strong id="wilson-preview"></strong><div class="small text-muted">One day · Registration closed</div></div>
    </div>
  </form>
</details>
<script>
(() => {
  const form = document.getElementById('wilson-form');
  const fields = form.elements;
  const source = fields.source_event_id;
  const overrides = {{ Illuminate\Support\Js::from($wilson['overrides']) }};
  const year = {{ Illuminate\Support\Js::from($series->year) }};
  function preview() {
    const season = fields.start_date.value.slice(0, 4) || year || '';
    document.getElementById('wilson-preview').textContent = fields.kind.value === 'masters'
      ? 'Wilson Masters ' + season
      : 'Wilson Series ' + season + ' – ' + (fields.town.value.trim() || 'Town');
  }
  function update() {
    const masters = fields.kind.value === 'masters';
    form.querySelectorAll('[data-regular]').forEach(label => {
      label.hidden = masters;
      label.querySelector('input,select').disabled = masters;
    });
    document.getElementById('wilson-masters').hidden = !masters;
    const fees = masters ? [] : (overrides[source.value] || []);
    document.getElementById('wilson-exceptions').hidden = !fees.length;
    document.getElementById('wilson-fees').textContent = fees.join(' / ');
    fields.fee_policy.disabled = !fees.length;
    fields.fee_policy.required = !!fees.length;
    fields.fee_policy.value = '';
    preview();
  }
  source.addEventListener('change', () => {
    const defaults = source.selectedOptions[0].dataset;
    fields.entryFee.value = defaults.fee;
    fields.deadline.value = defaults.days;
    update();
  });
  fields.kind.addEventListener('change', update);
  form.addEventListener('input', preview);
  form.addEventListener('submit', () => form.querySelector('button').disabled = true);
  window.addEventListener('pageshow', () => { form.querySelector('button').disabled = false; update(); });
  update();
})();
</script>
