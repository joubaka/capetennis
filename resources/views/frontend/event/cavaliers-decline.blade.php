@extends('layouts/layoutMaster')
@section('title', 'Confirm nomination decline')
@section('content')
<x-event.nomination-decline-card :name="$review['name']" :division="$categoryEvent->category->name" :event-name="$event->name"
  :action-url="route('cavaliers.nominations.decline.confirm', [$event, $categoryEvent, $review['nomination_id']])" :back-url="route('events.show',$event)"
  description="Confirming removes this player from the public nomination list and records their decline for the event manager. This does not cancel a checkout, withdraw a paid entry or request a refund.">
  <input type="hidden" name="token" value="{{ $token }}">
</x-event.nomination-decline-card>
@endsection
