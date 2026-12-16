@extends('layouts/contentNavbarLayout')

@section('title', 'Link Cape Tennis to JTA')

@section('content')
  <div class="card mx-auto" style="max-width: 32rem">
    <div class="card-body">
      <h1 class="h4">Link Cape Tennis to JTA</h1>
      <p>Signed in as {{ auth()->user()->name }} ({{ auth()->user()->email }}).</p>
      <p>Allow JTA to show Cape Tennis Ratings for your linked Player Plus players and their actual opponents in eligible matches.</p>
      <form action="{{ route('integrations.jta.plus.confirm') }}" method="post">
        @csrf
        @foreach($link as $key => $value)
          <input type="hidden" name="{{ $key }}" value="{{ $value }}">
        @endforeach
        <button type="submit" class="btn btn-primary">Link account</button>
      </form>
    </div>
  </div>
@endsection
