@extends('layouts.backend')
@section('title', 'Hosting enquiry #'.$enquiry->id)
@section('content')
@include('backend.marketing.header')
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
  <h2 class="h5 mb-0">Hosting enquiry #{{ $enquiry->id }}</h2>
  <a href="{{ route('hosting-enquiries.index') }}">All hosting enquiries</a>
</div>
@include('backend.marketing.enquiry-card')
@endsection
