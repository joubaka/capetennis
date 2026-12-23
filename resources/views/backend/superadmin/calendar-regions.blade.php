@extends('layouts.backend')

@section('title', 'Calendar regions')

@section('content')
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
      <h1 class="h3 mb-1">Calendar regions</h1>
      <p class="text-muted mb-0">Active regions appear in the Events filter. Deactivating a region keeps its existing event assignments.</p>
    </div>
    <a href="{{ route('backend.superadmin.index') }}" class="btn btn-outline-secondary">Super Admin dashboard</a>
  </div>

  @if (session('calendar_status'))
    <div class="alert alert-success" role="status">{{ session('calendar_status') }}</div>
  @endif

  <section class="card mb-4" aria-labelledby="add-region-heading">
    <div class="card-body">
      <h2 id="add-region-heading" class="h5">Add a region</h2>
      <form method="POST" action="{{ route('superadmin.calendar-regions.store') }}" class="row g-3 align-items-start">
        @csrf
        <div class="col-12 col-md-6">
          <label class="form-label" for="new-region-name">Region name</label>
          <input class="form-control @if ($errors->createRegion->any()) is-invalid @endif" id="new-region-name" name="name" value="{{ $errors->createRegion->any() ? old('name') : '' }}" maxlength="100" required>
          @foreach ($errors->createRegion->all() as $error)
            <div class="invalid-feedback">{{ $error }}</div>
          @endforeach
        </div>
        <div class="col-12 col-md-auto align-self-md-start">
          <button class="btn btn-primary mt-md-4" type="submit">Add region</button>
        </div>
      </form>
    </div>
  </section>

  <section class="card" aria-labelledby="regions-heading">
    <div class="card-body">
      <h2 id="regions-heading" class="h5">Existing regions</h2>
      @forelse ($regions as $region)
        @php($regionErrors = $errors->getBag('region'.$region->id))
        <form method="POST" action="{{ route('superadmin.calendar-regions.update', $region) }}" class="row g-3 align-items-start border-top py-3">
          @csrf
          @method('PATCH')
          <div class="col-12 col-md-6">
            <label class="form-label" for="region-name-{{ $region->id }}">Name</label>
            <input class="form-control @if ($regionErrors->has('name')) is-invalid @endif" id="region-name-{{ $region->id }}" name="name" value="{{ $regionErrors->any() ? old('name') : $region->name }}" maxlength="100" required>
            @if ($regionErrors->has('name'))
              <div class="invalid-feedback">{{ $regionErrors->first('name') }}</div>
            @endif
            @if ($region->is_active)
              <a class="form-text" href="{{ route('home', ['region' => $region->slug]) }}">Calendar link</a>
            @endif
          </div>
          <div class="col-7 col-md-3">
            <label class="form-label" for="region-status-{{ $region->id }}">Status</label>
            <select class="form-select @if ($regionErrors->has('is_active')) is-invalid @endif" id="region-status-{{ $region->id }}" name="is_active">
              @php($active = $regionErrors->any() ? old('is_active') === '1' : $region->is_active)
              <option value="1" @selected($active)>Active</option>
              <option value="0" @selected(!$active)>Inactive</option>
            </select>
            @if ($regionErrors->has('is_active'))
              <div class="invalid-feedback">{{ $regionErrors->first('is_active') }}</div>
            @endif
          </div>
          <div class="col-5 col-md-auto">
            <button class="btn btn-outline-primary mt-4" type="submit" aria-label="Save {{ $region->name }}">Save</button>
          </div>
        </form>
      @empty
        <p class="text-muted mb-0">No calendar regions yet.</p>
      @endforelse
      {{ $regions->links() }}
    </div>
  </section>
@endsection
