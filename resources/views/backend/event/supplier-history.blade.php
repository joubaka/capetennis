@extends('layouts.backend')
@section('title', 'Clothing supplier history')
@section('content')
<div class="container-xl"><h4>{{ $event->name }} — {{ $region->region?->region_name }} supplier history</h4>
<p>Immutable supplier evidence paid from regional remitted clothing funds. Accounting reversals do not return money.</p>
<a href="{{ route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']) }}#clothing-supplier-costs">Back to clothing finances</a>
@include('backend.event.partials.clothing-supplier-history', ['supplierHistoryReadOnly' => true])
{{ $invoices->links() }}</div>
@endsection
