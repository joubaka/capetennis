@extends('layouts.backend')
@section('title', 'Qualification → Round robin → Playoffs')
@section('content')
<div class="operational-page">
@include('backend.draw.partials.workspace-header', ['workspaceContext' => 'settings', 'workspaceSurface' => 'standalone'])
<div class="mx-auto" style="max-width:900px">
  <h2>Qualification → Round robin → Playoffs</h2>
  <p>One qualifying match supplies the sixth main-draw player. Five players enter directly into two groups of three, then cross over into semifinals and placement playoffs.</p>
  <p class="text-muted">This setup supports seven different players: two qualifiers and five direct entrants. Qualification is a separate draw. Its winner is reviewed and confirmed into the main draw after the result is recorded.</p>
  @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
  <form method="POST" action="{{ route('draw.qualification.store', $draw) }}">
    @csrf
    <input type="hidden" name="revision" value="{{ $revision }}">
    <div class="row g-3 mb-4">
      <div class="col-12 col-md-6"><label class="form-label" for="qualification-name">Qualification draw name</label><input id="qualification-name" name="qualification_name" class="form-control" required maxlength="150" value="{{ old('qualification_name', $draw->categoryEvent?->category?->name.' Qualification') }}"></div>
      <div class="col-12 col-md-6"><label class="form-label" for="main-name">Main draw name</label><input id="main-name" name="main_name" class="form-control" required maxlength="150" value="{{ old('main_name', $draw->categoryEvent?->category?->name.' Main Draw') }}"></div>
    </div>
    @foreach(['qualifiers' => ['Qualification', 2], 'group_a' => ['Main draw · Group A', 3], 'group_b' => ['Main draw · Group B', 2]] as $key => [$label, $count])
      <fieldset class="card card-body mb-3"><legend class="h5 float-none w-auto">{{ $label }}</legend>
      @for($index = 0; $index < $count; $index++)
        <label for="{{ $key }}-{{ $index }}" class="form-label">Player {{ $index + 1 }}</label>
        <select id="{{ $key }}-{{ $index }}" class="form-select mb-3" name="{{ $key }}[]" required>
          <option value="">Choose a player</option>
          @foreach($entries as $entry)<option value="{{ $entry->registration_id }}" @selected((int) old($key.'.'.$index) === (int) $entry->registration_id)>{{ $entry->registration->display_name }}</option>@endforeach
        </select>
      @endfor
      @if($key === 'group_b')<p class="mb-0"><strong>Player 3: Qualifier 1</strong> · reserved for the confirmed qualification winner.</p>@endif
      </fieldset>
    @endforeach
    @foreach(['score_format' => 'Qualification scoring', 'main_score_format' => 'Main round-robin scoring', 'playoff_score_format' => 'Main playoff scoring'] as $field => $stageLabel)
      <label for="qualification-{{ $field }}" class="form-label">{{ $stageLabel }}</label>
      <select id="qualification-{{ $field }}" name="{{ $field }}" class="form-select mb-3" required>
        <option value="">Choose scoring</option>
        @foreach(\App\Domain\Draws\Services\TennisScoreFormat::catalog() as $key => $label)
          <option value="{{ $key }}" @selected(old($field, $draw->settings?->score_format) === $key)>{{ $label['label'] }}</option>
        @endforeach
      </select>
    @endforeach
    <p class="small text-muted">Choose each stage separately. Match times remain unscheduled until you save them in Schedule.</p>
    <label class="form-check border rounded p-3 mb-3"><input class="form-check-input ms-0 me-2" type="checkbox" name="confirm_reset" value="1" required><span class="form-check-label">Replace this draw’s unplayed fixtures, group placements and saved times with the qualifying match, and create a separate private main draw. Entry and payment history are retained.</span></label>
    <button type="submit" class="btn btn-primary">Create linked draws</button>
  </form>
</div>
</div>
@endsection
