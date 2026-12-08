<div class="mb-4" data-format-options>
  <div class="row g-3 mb-4" data-format-family-controls role="group" aria-label="Competition format" hidden>
    @foreach($formatFamilies as $familyKey => $family)
      <div class="col-12 col-md-4">
        <button type="button" class="btn btn-outline-primary text-start w-100 h-100 d-flex flex-column align-items-start p-3" data-format-family="{{ $familyKey }}" data-default-workflow="{{ $family['default'] }}" aria-controls="format-family-{{ $familyKey }}" aria-pressed="false">
          <strong class="mb-2">{{ $family['label'] }}</strong>
          <span class="small">{{ $family['description'] }}</span>
        </button>
      </div>
    @endforeach
  </div>
  @foreach($formatFamilies as $familyKey => $family)
    <section id="format-family-{{ $familyKey }}" data-format-family-panel="{{ $familyKey }}" aria-labelledby="format-family-heading-{{ $familyKey }}">
      <h4 id="format-family-heading-{{ $familyKey }}" class="h5">{{ $family['label'] }} options</h4>
      <div class="row g-3 mb-3">
        @foreach($family['basic'] as $value)
          @include('backend.draw.partials.format-choice')
        @endforeach
      </div>
      @if($family['advanced'])
        <details class="mb-3" @if(in_array($selectedWorkflow, $family['advanced'], true)) open @endif>
          <summary class="fw-semibold mb-3" style="cursor:pointer">Advanced {{ $family['label'] }} presets</summary>
          <div class="row g-3">
            @foreach($family['advanced'] as $value)
              @include('backend.draw.partials.format-choice')
            @endforeach
          </div>
        </details>
      @endif
    </section>
  @endforeach
</div>
