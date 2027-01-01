@extends('layouts/contentNavbarLayout')
@section('title', 'Host an event')
@section('content')
<div class="container-p-y mx-auto px-2" style="max-width:760px">
  <a href="{{ route('home') }}" class="d-inline-block mb-3">← Back to events</a>
  <div class="card"><div class="card-body p-3 p-md-5">
    @if(session('hosting_enquiry_success'))
      <div role="status">
        <h1 class="h3">Enquiry received</h1>
        <p>{{ session('hosting_enquiry_success') }}</p>
        <a class="btn btn-primary" href="{{ route('home') }}">View events</a>
      </div>
    @else
      <h1 class="h3 mb-2">Host an event</h1>
      <p>Tell Cape Tennis about your idea for a CTR tournament or another tennis event in any region. You can enquire before you have dates or a venue.</p>
      @if($errors->any())
        <div class="alert alert-danger" role="alert">
          <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
      @endif
      <form method="post" action="{{ route('hosting-enquiries.store') }}">
        @csrf
        <input type="hidden" name="submission_token" value="{{ $submissionToken }}">
        <div hidden><label>Leave blank<input name="website" tabindex="-1" autocomplete="off"></label></div>
        <fieldset class="mb-3">
          <legend class="h6 mb-2">What would you like to host?</legend>
          <div class="d-flex flex-wrap gap-2">
            @foreach(['CTR' => 'CTR event', 'Other' => 'Other event', 'Unsure' => 'Help me decide'] as $value => $label)
              <input class="btn-check" type="radio" name="event_type" id="type-{{ $value }}" value="{{ $value }}" required @checked(old('event_type') === $value)>
              <label class="btn btn-outline-primary" for="type-{{ $value }}">{{ $label }}</label>
            @endforeach
          </div>
        </fieldset>
        <div class="row g-3">
          @foreach(['region' => 'Region', 'town' => 'Town or city'] as $key => $label)
            <div class="col-sm-6">
              <label class="form-label" for="{{ $key }}">{{ $label }}</label>
              <input class="form-control" id="{{ $key }}" name="{{ $key }}" value="{{ old($key) }}" maxlength="120" required @if($key === 'region') list="regions" placeholder="Select or type a region" @endif>
            </div>
          @endforeach
          <datalist id="regions">@foreach($regions as $region)<option value="{{ $region }}"></option>@endforeach</datalist>
          <div class="col-12">
            <label class="form-label" for="timing">Preferred dates or month (optional)</label>
            <input class="form-control" id="timing" name="timing" value="{{ old('timing') }}" maxlength="160">
          </div>
          <div class="col-12">
            <label class="form-label" for="details">Tell us about the event</label>
            <textarea class="form-control" id="details" name="details" rows="4" maxlength="3000" required placeholder="Club or school, format, age groups, expected numbers and any help you need">{{ old('details') }}</textarea>
          </div>
          @foreach(['contact_name' => ['Your name', 'text', 'name', 120], 'email' => ['Email', 'email', 'email', 254], 'phone' => ['Phone (optional)', 'tel', 'tel', 40]] as $key => [$label, $type, $autocomplete, $max])
            <div class="{{ $key === 'contact_name' ? 'col-12' : 'col-sm-6' }}">
              <label class="form-label" for="{{ $key }}">{{ $label }}</label>
              <input class="form-control" type="{{ $type }}" id="{{ $key }}" name="{{ $key }}" autocomplete="{{ $autocomplete }}" maxlength="{{ $max }}" value="{{ old($key, auth()->user()?->{$autocomplete} ?? '') }}" @required($key !== 'phone')>
            </div>
          @endforeach
        </div>
        <p class="small mt-3">Cape Tennis administrators will use these details to follow up. Sending an enquiry does not book a date or grant CTR approval.</p>
        <button class="btn btn-primary" type="submit">Send enquiry</button>
      </form>
      <hr>
      Already have a detailed CTR plan? <a href="{{ route('host-events.index') }}">View the proposal guidelines</a>
    @endif
  </div></div>
</div>
@endsection
