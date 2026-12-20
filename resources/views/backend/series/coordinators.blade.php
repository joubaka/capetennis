@can('manageCoordinators', $series)
<details class="card mt-4" @if($errors->any()) open @endif>
  <summary class="card-header" style="cursor:pointer;min-height:44px">Series coordinators</summary>
  <div class="card-body">
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <p>Coordinators manage the series rules, event membership and ranking publication. Event administrators retain access to their own events.</p>
    @unless($series->ownership_configured_at)
      <div class="alert alert-info">Existing ranking access is retained until you explicitly save coordinators. Saving replaces that series-wide access with the selected coordinators.</div>
    @endunless
    <form method="POST" action="{{ route('series.coordinators', $series) }}">
      @csrf
      <input type="hidden" name="coordinator_token" value="{{ $coordinatorToken }}">
      <label class="form-label" for="series-coordinators">Select at least one existing administrator</label>
      <select class="form-select mb-3" id="series-coordinators" name="coordinators[]" multiple required size="6">
        @foreach($coordinatorCandidates as $candidate)
          <option value="{{ $candidate->id }}" @selected(in_array($candidate->id, old('coordinators', $series->coordinators->modelKeys())))>{{ $candidate->name }}</option>
        @endforeach
      </select>
      <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" name="ownership_acknowledged" value="1" id="ownership-acknowledged" required>
        <label class="form-check-label" for="ownership-acknowledged">I reviewed the selection. Only these coordinators and Super Admin will manage the whole series after saving.</label>
      </div>
      <button class="btn btn-primary" type="submit">Save reviewed coordinators</button>
    </form>
  </div>
</details>
@endcan
