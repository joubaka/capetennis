@extends('layouts/layoutMaster')

@section('title', 'Add Player Profile')

@section('vendor-style')
<link rel="stylesheet" href="{{ asset('assets/vendor/libs/flatpickr/flatpickr.css') }}">
@endsection

@section('vendor-script')
<script src="{{ asset('assets/vendor/libs/flatpickr/flatpickr.js') }}"></script>
@endsection

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">

  <div class="row justify-content-center">
    <div class="col-xl-7 col-lg-9">

      @if($errors->any())
        <div class="alert alert-danger alert-dismissible mb-4" role="alert">
          <ul class="mb-0">
            @foreach($errors->all() as $error)
              <li>{{ $error }}</li>
            @endforeach
          </ul>
          <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
      @endif

      {{-- Info box --}}
      @unless($trialNomination ?? null)
      <details class="card mb-4" @if($errors->getBag('playerNumberLookup')->any()) open @endif>
        <summary class="card-body">Already have a Cape Tennis number?</summary>
        <div class="card-body pt-0">
          <p>Use the existing profile and request access if it isn’t linked to your account.</p>
          <form method="POST" action="{{ route('player-access.by-ct-number') }}" class="row g-3">
            @csrf
            @foreach($errors->getBag('playerNumberLookup')->all() as $error)
              <p class="text-danger mb-0" role="alert">{{ $error }}</p>
            @endforeach
            <div class="col-sm-6">
              <label class="form-label" for="ct-lookup-number">Cape Tennis number</label>
              <input class="form-control" id="ct-lookup-number" name="ct_number" value="{{ old('ct_number') }}" placeholder="CT-7911111" maxlength="10" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" for="ct-lookup-date">Date of birth</label>
              <input type="date" class="form-control" id="ct-lookup-date" name="ct_birth_date" value="{{ old('ct_birth_date') }}" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" for="ct-lookup-name">First name</label>
              <input class="form-control" id="ct-lookup-name" name="ct_first_name" value="{{ old('ct_first_name') }}" maxlength="255" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" for="ct-lookup-surname">Surname</label>
              <input class="form-control" id="ct-lookup-surname" name="ct_surname" value="{{ old('ct_surname') }}" maxlength="255" required>
            </div>
            <div class="col-12"><button class="btn btn-outline-primary">Use existing player profile</button></div>
          </form>
        </div>
      </details>
      <div class="alert alert-info mb-4" role="alert">
        <h6 class="alert-heading mb-1"><i class="ti ti-info-circle me-1"></i> What is a Player Profile?</h6>
        <p class="mb-2">A <strong>Player Profile</strong> stores the personal details of a tennis player — such as their name, date of birth, gender, and contact information. You need a profile for each player before they can enter any events.</p>
        <ul class="mb-2">
          <li>If you are entering <strong>yourself</strong>, create a profile with your own details.</li>
          <li>If you are a <strong>parent or guardian</strong>, create a separate profile for each child you manage.</li>
          <li>You can have <strong>multiple profiles</strong> linked to your account (e.g. two children).</li>
        </ul>
        <p class="mb-0">Once saved, the profile will appear on your dashboard and can be used when entering events.</p>
      </div>
      @endunless

      <div class="card">
        <div class="card-header">
          <h5 class="mb-0"><i class="ti ti-user-plus me-2"></i>Add Player Profile</h5>
          <small class="text-muted">{{ ($trialNomination ?? null) ? 'You can complete this nominee profile and sponsor registration.' : 'The profile will automatically be linked to your account.' }}</small>
        </div>

        <div class="card-body">
          <form method="POST" action="{{ route('player.profile.store') }}" id="createPlayerProfileForm">
            @csrf
            @if($trialNomination ?? null)
              <input type="hidden" name="trial_nomination" value="{{ $trialNomination->id }}">
              <div class="alert alert-info">Complete the profile for {{ $trialNomination->display_name }} to continue with the trial nomination.</div>
            @endif

            <div class="row g-3">

              <div class="col-md-6">
                <label class="form-label">First Name <span class="text-danger">*</span></label>
                <input type="text" name="name" class="form-control @error('name') is-invalid @enderror"
                       value="{{ $trialNomination?->nominee_name ?? old('name') }}" @if($trialNomination ?? null) readonly @endif required>
                @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
              </div>

              <div class="col-md-6">
                <label class="form-label">Surname <span class="text-danger">*</span></label>
                <input type="text" name="surname" class="form-control @error('surname') is-invalid @enderror"
                       value="{{ $trialNomination?->nominee_surname ?? old('surname') }}" @if($trialNomination ?? null) readonly @endif required>
                @error('surname')<div class="invalid-feedback">{{ $message }}</div>@enderror
              </div>

              <div class="col-md-6">
                <label class="form-label">Date of Birth <span class="text-danger">*</span></label>
                <input type="text" id="dateOfBirth" name="dateOfBirth"
                       class="form-control @error('dateOfBirth') is-invalid @enderror"
                       value="{{ old('dateOfBirth') }}" placeholder="YYYY-MM-DD" required>
                @error('dateOfBirth')<div class="invalid-feedback">{{ $message }}</div>@enderror
              </div>

              <div class="col-md-6">
                <label class="form-label">Gender <span class="text-danger">*</span></label>
                <select name="gender" class="form-select @error('gender') is-invalid @enderror" required>
                  <option value="">Select Gender</option>
                  <option value="1" {{ old('gender') == '1' ? 'selected' : '' }}>Male</option>
                  <option value="2" {{ old('gender') == '2' ? 'selected' : '' }}>Female</option>
                </select>
                @error('gender')<div class="invalid-feedback">{{ $message }}</div>@enderror
              </div>

              <div class="col-md-6">
                <label class="form-label">Cell Number @if($trialNomination ?? null)<span class="text-danger">*</span>@endif</label>
                <input type="text" name="cellNr" class="form-control @error('cellNr') is-invalid @enderror"
                       value="{{ old('cellNr') }}" @if($trialNomination ?? null) required @endif>
                @error('cellNr')<div class="invalid-feedback">{{ $message }}</div>@enderror
              </div>

              <div class="col-md-6">
                <label class="form-label">Email</label>
                <input type="email" name="email" class="form-control @error('email') is-invalid @enderror"
                       value="{{ old('email') }}">
                @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
              </div>
@include('frontend.player.partials.additional-emails', ['contactPlayer' => null])

            </div>

            <div class="mt-4 d-flex gap-2">
              <button type="submit" class="btn btn-primary" id="savePlayerProfileBtn">
                <i class="ti ti-device-floppy me-1"></i> Save Profile
              </button>
              <a href="{{ route('backend.dashboard') }}" class="btn btn-outline-secondary">Cancel</a>
            </div>

          </form>
        </div>
      </div>

    </div>
  </div>

</div>
@endsection

@section('page-script')
<script>
  flatpickr('#dateOfBirth', {
    dateFormat: 'Y-m-d',
    maxDate: 'today',
    allowInput: true,
  });

  const createPlayerProfileForm = document.getElementById('createPlayerProfileForm');
  const savePlayerProfileBtn = document.getElementById('savePlayerProfileBtn');

  if (createPlayerProfileForm && savePlayerProfileBtn) {
    createPlayerProfileForm.addEventListener('submit', function () {
      savePlayerProfileBtn.disabled = true;
      savePlayerProfileBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
    });
  }
</script>
@endsection
