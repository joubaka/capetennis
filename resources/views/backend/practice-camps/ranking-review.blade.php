@extends('layouts.backend')
@section('title','Review ranking invitations')
@section('content')
<div data-camp-workflow class="container-xxl container-p-y" style="max-width:1000px;overflow-wrap:anywhere"><h1 class="h3">Review ranking players</h1><p>{{ $plan->event->name }} · {{ $plan->event->start_date->format('j F Y') }}</p><p>Source: <strong>{{ $preview['title'] }}</strong> · {{ $preview['year'] }}. These players will be eligible to choose camp, capping or both. Approval sends nothing.</p>
@foreach(collect($preview['rows'])->groupBy('division') as $division=>$rows)
<div class="card mb-3"><div class="card-body"><h2 class="h5">{{ $division }} · {{ $rows->count() }} players</h2>@if($rows->count()<20)<p class="small">Only {{ $rows->count() }} verified players are available at positions 1–20. No lower-ranked player has been substituted.</p>@endif<ol class="mb-0">@foreach($rows as $row)<li value="{{ $row['position'] }}">{{ $row['name'] }} <small>· {{ $row['source_division'] }}</small></li>@endforeach</ol></div></div>
@endforeach
<form method="POST" action="{{ route('backend.camps.ranking-approve',$plan) }}">@csrf<input type="hidden" name="ranking_id" value="{{ $ranking->id }}"><input type="hidden" name="fingerprint" value="{{ $preview['fingerprint'] }}">@foreach($preview['mapping'] as $drawId=>$divisionId)<input type="hidden" name="mapping[{{ $drawId }}]" value="{{ $divisionId }}">@endforeach<label class="d-block mb-3"><input type="checkbox" name="confirmed" value="1" required> I reviewed these exact players and the age/gender division mapping.</label><button class="btn btn-primary" style="min-height:44px">Approve {{ count($preview['rows']) }} players — do not send yet</button><a class="btn btn-outline-secondary" href="{{ route('backend.camps.show',[$plan,'ranking_id'=>$ranking->id]) }}">Back to camp</a></form></div>
@endsection
@section('page-script')
@include('backend.practice-camps.feedback')
@endsection
