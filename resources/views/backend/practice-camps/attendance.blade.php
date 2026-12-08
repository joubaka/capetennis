@extends('layouts.backend')
@section('title',ucfirst($activity).' attendance')
@section('content')
<div class="container-xxl container-p-y" style="max-width:1000px;overflow-wrap:anywhere"><a href="{{ route('backend.camps.show',$plan) }}">Back to camp</a><h1 class="h3 mt-3">{{ ucfirst($activity) }} attendance</h1><p>{{ $plan->event->name }} · {{ $items->total() }} active paid registrations. Pending checkouts and withdrawn entries are excluded.</p><div class="card"><div class="card-body">@forelse($items as $item)<div class="border-bottom py-3"><strong>{{ $item->player?->full_name }}</strong><br>{{ $item->category_event?->category?->name }} · {{ data_get($item->camp_participation,'label') }}</div>@empty<p>No active paid registrations for this activity.</p>@endforelse{{ $items->links('pagination::bootstrap-5') }}</div></div></div>
@endsection
