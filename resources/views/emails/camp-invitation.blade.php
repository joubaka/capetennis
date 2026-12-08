<h1>{{ $event->name }}</h1>
<p>{{ $notification ? 'Camp invitation notification for' : 'You are invited to enter the camp:' }} {{ $name }} · {{ $division }}</p>
<p>{!! nl2br(e($message)) !!}</p>
<p>{{ $event->start_date?->format('j F Y') }} – {{ $event->end_date?->format('j F Y') }}<br>{{ $event->venue_notes }}</p>
@php($campChoices = app(\App\Services\Camps\CampParticipation::class)->choices((int)$event->id))
@if($campChoices)<ul>@foreach($campChoices as $choice)<li>{{ $choice['label'] }}: R{{ number_format($choice['fee'],2) }}</li>@endforeach</ul>@endif
@include('frontend.camp.programme',['campEventId'=>$event->id])
<p><a href="{{ $url }}">{{ $notification ? 'View camp information' : 'View invitation and enter the camp' }}</a></p>
<p>{{ $notification ? 'This is a notification copy. Entry and invitation decisions use the primary invitation.' : 'Your place is confirmed through the camp’s normal registration and payment process.' }}</p>
