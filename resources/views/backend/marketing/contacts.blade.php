@extends('layouts.backend')
@section('title', 'CTR marketing contacts')
@push('page-styles')
<style>
  .marketing-toolbar form { flex: 1; min-width: 0; max-width: 48rem; }
  .marketing-toolbar input { flex: 1; min-width: 0; }
  .marketing-contacts td { white-space: normal; overflow-wrap: anywhere; }
  @media (max-width: 767.98px) {
    .marketing-toolbar form { flex-wrap: wrap; }
    .marketing-toolbar input { flex-basis: 100%; font-size: 16px; }
    .marketing-toolbar .btn { flex: 1 0 auto; min-height: 44px !important; }
    .marketing-contacts thead { display: none; }
    .marketing-contacts tbody, .marketing-contacts tr, .marketing-contacts td { display: block; }
    .marketing-contacts tr { padding: .75rem 0; border-top: 1px solid #dce5ed; }
    .ct-backend .table-responsive .table.marketing-contacts > tbody > tr > td { border: 0; padding: .25rem 0; }
    .marketing-contacts td[data-label]::before { content: attr(data-label) " "; font-weight: 600; }
    .marketing-contacts .btn { width: 100%; min-height: 44px !important; }
  }
</style>
@endpush
@section('content')
@include('backend.marketing.header')
<div class="card"><div class="card-body">
  <div class="marketing-toolbar d-flex flex-column flex-md-row justify-content-between gap-2 mb-3">
    <form method="get" class="d-flex gap-2" role="search">
      <label class="visually-hidden" for="search">Search coach contacts</label>
      <input type="search" class="form-control" id="search" name="search" maxlength="100" value="{{ $search }}" placeholder="Academy, coach, town or email">
      <button class="btn btn-outline-primary">Search</button>
      @if($search !== '')
        <a class="btn btn-outline-secondary" href="{{ route('superadmin.marketing.contacts.index') }}">Clear</a>
      @endif
    </form>
    <a class="btn btn-primary" href="{{ route('superadmin.marketing.contacts.create') }}">Add coach contact</a>
  </div>
  <p class="small text-muted"><strong>{{ $contacts->total() }} {{ Illuminate\Support\Str::plural('contact', $contacts->total()) }}</strong> · Preferences are planning records, not proof of consent. No contacts are imported automatically.</p>
  @if($contacts->isEmpty())
    <p class="text-center border-top pt-3 mb-0">{{ $search === '' ? 'Add a coach contact to start planning outreach.' : 'No coach contacts match your search.' }}</p>
  @else
    <div class="table-responsive">
      <table class="table marketing-contacts mb-0">
        <thead><tr><th>Academy / coach</th><th>Contact details</th><th>Venue</th><th>Interest</th><th>Preference</th><th>Action</th></tr></thead>
        <tbody>
          @foreach($contacts as $contact)
            <tr>
              <td><strong>{{ $contact->academy }}</strong><br>{{ $contact->name }}</td>
              <td>{{ $contact->email ?: 'No email' }}<br>{{ $contact->phone ?: 'No phone' }}</td>
              <td data-label="Venue">{{ $contact->town ?: 'Not recorded' }}<br>{{ $contact->courts ?? 'Unknown' }} courts</td>
              <td data-label="Interest">{{ ucfirst($contact->status) }}</td>
              <td data-label="Preference">{{ ucfirst(str_replace('_', ' ', $contact->preference)) }}</td>
              <td><a class="btn btn-sm btn-outline-primary" href="{{ route('superadmin.marketing.contacts.edit', $contact) }}">Edit</a></td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
  @if($contacts->hasPages())<div class="mt-3">{{ $contacts->links() }}</div>@endif
</div></div>
@endsection
