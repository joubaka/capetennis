@extends('layouts/layoutMaster')

@section('title', 'Mail history')

@section('content')
<x-backend.page-header title="Mail history" eyebrow="Communications" icon="ti-mail" subtitle="Check recipients, sending progress and acceptance evidence.">
  <x-slot:actions>
    <a href="{{ route('backend.email-issues') }}" class="btn btn-outline-primary">My email issues</a>
    <a href="{{ route('backend.superadmin.index') }}" class="btn btn-outline-secondary">Dashboard</a>
  </x-slot:actions>
</x-backend.page-header>
  @include('backend.superadmin.partials.mail-history')
@endsection
