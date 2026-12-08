@extends('layouts/contentNavbarLayout')
@section('title','Camp nomination')
@section('content')
<div data-camp-workflow class="container-xxl container-p-y" style="max-width:760px;overflow-wrap:anywhere">
  <a href="{{ route('events.show',$event) }}#camp-nominations">Back to nominations</a>
  <div class="card mt-3"><div class="card-body">
    <h1 class="h3">{{ $nominee->player->full_name }}</h1>
    <h2 class="h5">{{ $event->name }}</h2>
    <p>{{ $nominee->categoryEvent->category?->name }} · {{ $event->start_date?->format('j F Y') }}</p>
    @if(session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @php($choices = app(\App\Services\Camps\CampParticipation::class)->choices((int)$event->id))
    @if($choices)<ul>@foreach($choices as $choice)<li>{{ $choice['label'] }}: R{{ number_format($choice['fee'],2) }}</li>@endforeach</ul>@else<p>Entry fee: R{{ number_format($nominee->categoryEvent->effectiveEntryFee(),2) }}</p>@endif
    @include('frontend.camp.programme',['campEventId'=>$event->id])
    @if($config?->registration_closes_at)<p>Registration closes {{ $config->registration_closes_at->format('j F Y H:i') }}.</p>@endif

    @if(!$event->published)
      <p class="alert alert-info" role="status">Private organiser preview. Registration and nomination responses remain closed.</p>
    @elseif(!$registrationOpen)
      <p class="alert alert-info" role="status">Registration and nomination responses are currently closed.</p>
    @endif
    @if($participation==='paid')
      <p class="alert alert-success">This player already has a registration for this event.</p>
    @elseif($participation==='checkout_pending')
      <p class="alert alert-info">Registration is already in progress. Its payer must complete or cancel that checkout first.</p>
    @elseif($participation==='withdrawn')
      <p>This player’s registration has been withdrawn. Contact the organiser to review it.</p>
    @elseif($nominee->status==='declined')
      <p>This nomination has been declined.</p>
    @elseif($nominee->status!=='approved')
      <p>This nomination is no longer available for registration.</p>
    @endif

    @if($canRespond)
      @php($registrationUrl = route('register.register',[$event->id,'camp_nominee'=>$nominee->id]))
      <a class="btn btn-primary mb-3" style="min-height:44px" href="{{ auth()->check() ? $registrationUrl : route('login',['redirect'=>route('register.register',[$event->id,'camp_nominee'=>$nominee->id],false)]) }}">Register this player</a>
      <p>An eligible signed-in parent or sponsor may register this player without linking to the player’s account.</p>
      @if($canDecline)
        <details class="mt-3"><summary style="min-height:44px;cursor:pointer">Decline nomination</summary>
          <form method="POST" action="{{ route('camp.nominee.decline',[$event,$nominee]) }}" class="mt-3">@csrf
            <p>{{ $choices ? 'Declining confirms that this player will attend neither the camp nor the capping.' : 'Declining confirms that this player will not attend the camp.' }}</p>
            <label class="d-block mb-3"><input type="checkbox" name="confirmed" value="1" required> {{ $choices ? 'Confirm that this player will not attend either activity.' : 'Confirm that this player will not attend the camp.' }}</label>
            <button class="btn btn-outline-secondary" style="min-height:44px">Confirm decline</button>
          </form>
        </details>
      @else
        @guest
          <a class="btn btn-outline-secondary mb-3" style="min-height:44px" href="{{ route('login',['redirect'=>route('camp.nominee.show',[$event,$nominee],false)]) }}">Sign in to review or decline</a>
        @endguest
        <p class="small text-muted">A linked player or family account, or the camp organiser, can decline this nomination. The private invitation also allows its signed-in holder to respond.</p>
      @endif
    @endif
  </div></div>
</div>
@endsection
@section('page-script')
@include('backend.practice-camps.feedback')
@endsection
