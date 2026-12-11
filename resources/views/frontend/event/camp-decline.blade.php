@extends('layouts/layoutMaster')
@section('title','Confirm nomination decline')
@section('content')
<x-event.nomination-decline-card :name="$nominee->player?->full_name" :division="$nominee->categoryEvent?->category?->name" :event-name="$nominee->event->name"
  :action-url="$actionUrl" :back-url="route('events.show',$nominee->event).'#camp-nominations'" :already-declined="$nominee->status==='declined'"
  :description="app(\App\Services\Camps\CampParticipation::class)->choices((int)$nominee->event_id) ? 'Confirming records that this player will attend neither the camp nor the capping. This does not cancel a checkout, withdraw a paid entry or request a refund.' : 'Confirming records that this player will not attend this camp. This does not cancel a checkout, withdraw a paid entry or request a refund.'" />
@endsection
