@extends('layouts.backend')
@section('title', 'Registration assistance')
@section('content')
<div class="container-xl">
  @include('backend.event.partials.header', ['event' => $event, 'eventWorkspaceActive' => 'entries'])
  <section class="card">
    <div class="card-body">
      <h2 class="h4">Help with a registration</h2>
      <p>Enter the player's full first name and surname supplied by the parent. This checks this event only.</p>
      <form method="GET" action="{{ route('admin.events.registration-assistance', $event) }}" class="row g-3 mb-4">
        <div class="col-12 col-md-5"><label class="form-label" for="assistance-name">First name</label><input class="form-control" id="assistance-name" name="name" value="{{ request('name') }}" required minlength="2" maxlength="100"></div>
        <div class="col-12 col-md-5"><label class="form-label" for="assistance-surname">Surname</label><input class="form-control" id="assistance-surname" name="surname" value="{{ request('surname') }}" required minlength="2" maxlength="100"></div>
        <div class="col-12 col-md-2 d-flex align-items-end"><button class="btn btn-primary" type="submit">Check registration</button></div>
      </form>
      @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
      @if($searched)
        <h3 class="h5">{{ request('name') }} {{ request('surname') }}</h3>
        @forelse($rows as $row)
          <div class="border rounded p-3 mb-2"><strong>{{ $row['category'] }}</strong><span class="d-block">{{ $row['status'] }}</span></div>
        @empty
          <p>No registration found under that exact name in this event. Check the spelling and ask the payer to review My entries.</p>
        @endforelse
        <p class="mt-3">For an unconfirmed registration, ask the payer to check My entries and their payment status. If they report a completed payment, refer it to Cape Tennis support for verification before adding another entry. This screen cannot confirm a payment or change a checkout.</p>
        <small class="text-muted">Up to 20 matching division records are shown. Namesakes may share a name; confirm the division with the parent.</small>
      @endif
    </div>
  </section>
</div>
@endsection
