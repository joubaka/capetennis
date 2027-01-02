@extends('layouts.backend')
@section('title', 'Hosting enquiries')
@section('content')
@include('backend.marketing.header')
<h2 class="h5">Hosting enquiries (<span data-enquiry-count>{{ $enquiries->total() }}</span>)</h2>
<nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Filter enquiries">
  @foreach(['' => 'All', 'new' => 'New', 'contacted' => 'Contacted', 'closed' => 'Closed'] as $key => $label)
    <a class="btn btn-sm {{ ($status ?? '') === $key ? 'btn-primary' : 'btn-outline-primary' }}"
       href="{{ route('hosting-enquiries.index', $key ? ['status' => $key] : []) }}" @if(($status ?? '') === $key) aria-current="page" @endif>{{ $label }}</a>
  @endforeach
</nav>
@forelse($enquiries as $enquiry)
  @include('backend.marketing.enquiry-card')
@empty
  <p>No enquiries to show.</p>
@endforelse
{{ $enquiries->links() }}
@endsection
