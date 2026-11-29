@extends('layouts.backend')
@section('title', 'Review qualification')
@section('content')
<div class="operational-page">
@include('backend.draw.partials.workspace-header', ['workspaceContext' => 'results', 'workspaceSurface' => 'standalone'])
<div class="card card-body mx-auto" style="max-width:800px">
  <h2>Review qualification</h2>
  @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
  <p><strong>{{ $source->drawName }}</strong> feeds one player into <strong>{{ $main->drawName }}</strong>, Group B, place 3.</p>
  @if($link['state'] === 'confirmed')
    <div class="alert alert-success">Qualification confirmed. {{ \App\Models\Registration::find($link['winner_registration_id'])?->display_name }} occupies the reserved main-draw place.</div>
  @elseif($ready)
    <p>Qualification winner: <strong>{{ \App\Models\Registration::find($winner)?->display_name }}</strong>.</p>
    <p>Confirm to fill the two waiting group matches. Existing match times and courts are retained. The qualification result is then fixed to protect the main draw.</p>
    <form method="POST" action="{{ route('draw.qualification.confirm', $draw) }}">@csrf
      <input type="hidden" name="revision" value="{{ $revision }}">
      <label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirm_qualification" value="1" required><span class="form-check-label">I have reviewed the qualification result and winner.</span></label>
      <button class="btn btn-primary" type="submit">Confirm winner into main draw</button>
    </form>
  @else
    <div class="alert alert-info">Waiting for a completed, decisive qualification result and an eligible winner. Record the match result in the qualification draw, then return here.</div>
  @endif
</div>
</div>
@endsection
