@extends('layouts/contentNavbarLayout')
@section('title','Camp invitation')
@section('content')
@php
 $campDeadline = app(\App\Services\Camps\CampAdmission::class)->configuration((int)$nominee->event_id)?->registration_closes_at;
 $campChoices = app(\App\Services\Camps\CampParticipation::class)->choices((int)$nominee->event_id);
 $canRespond = $nominee->status==='approved' && !in_array($participation,['paid','checkout_pending','withdrawn'])
     && $nominee->event->registrationIsOpen() && (!$campDeadline || now()->lte($campDeadline));
@endphp
<div data-camp-workflow class="container-xxl container-p-y" style="max-width:760px;overflow-wrap:anywhere"><div class="card"><div class="card-body">
<h1 class="h3">{{ $nominee->event->name }}</h1><h2 class="h5">Invitation for {{ $nominee->player?->full_name }}</h2>
<p>{{ $nominee->categoryEvent?->category?->name }} · {{ $nominee->event->start_date?->format('j F Y') }} – {{ $nominee->event->end_date?->format('j F Y') }}</p><p>{{ $nominee->event->venue_notes }}</p>
@if($campChoices)<ul>@foreach($campChoices as $choice)<li>{{ $choice['label'] }}: R{{ number_format($choice['fee'],2) }}</li>@endforeach</ul>@else<p>Entry fee: R{{ number_format($nominee->categoryEvent->effectiveEntryFee(),2) }}</p>@endif
@include('frontend.camp.programme',['campEventId'=>$nominee->event_id])
@if(session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
@if($campDeadline)<p>Entry deadline: {{ $campDeadline->copy()->timezone('Africa/Johannesburg')->format('j F Y H:i') }} SAST</p>@endif
<x-event.nomination-actions :registered="$participation==='paid'"
 :register-url="$canRespond ? route('register.register',['id'=>$nominee->event_id,'camp_nominee'=>$nominee->id]) : null"
 :decline-url="$canRespond ? route('camp.invitation.decline.preview',$token) : null"
 :notice="match($participation){'checkout_pending'=>'Registration in progress','withdrawn'=>'Withdrawn','declined'=>'Nomination declined',default=>$canRespond?null:'Registration and nomination responses are currently closed.'}" />
@if($canRespond)<p class="small mt-3">Sign in to respond. An eligible parent or sponsor may register this player. This private invitation allows its signed-in holder to decline.</p>@endif
<a class="d-block mt-3" href="{{ route('events.show',$nominee->event_id) }}">View event</a>
</div></div></div>
@endsection
@section('page-script')
@include('backend.practice-camps.feedback')
@endsection
