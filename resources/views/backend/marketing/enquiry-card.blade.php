  <article class="card mb-3" style="overflow-wrap:anywhere">
    <div class="card-body">
      <div class="d-flex flex-wrap gap-2 align-items-start justify-content-between">
        <h3 class="h5 mb-1">{{ $enquiry->event_type === 'Unsure' ? 'Advice requested' : $enquiry->event_type.' event' }} · {{ $enquiry->town }}, {{ $enquiry->region }}</h3>
        <small>Received {{ $enquiry->created_at->format('j M Y, H:i') }}</small>
      </div>
      @if($enquiry->timing)<p class="mb-1">Preferred timing · {{ $enquiry->timing }}</p>@endif
      <p style="white-space:pre-wrap">{{ $enquiry->details }}</p>
      <div class="mb-3">
        <strong>{{ $enquiry->contact_name }}</strong><br>
        <a href="mailto:{{ str_replace('%40', '@', rawurlencode($enquiry->email)) }}">{{ $enquiry->email }}</a>
        @if($enquiry->phone) · <a href="tel:{{ preg_replace('/[^+0-9]/', '', $enquiry->phone) }}">{{ $enquiry->phone }}</a>@endif
      </div>
      <form class="d-flex flex-wrap gap-2 align-items-center" method="post" action="{{ route('hosting-enquiries.update', $enquiry) }}">
        @csrf
        @method('PATCH')
        <label for="status-{{ $enquiry->id }}">Status</label>
        <select class="form-select w-auto" id="status-{{ $enquiry->id }}" name="status">
          @foreach(['new', 'contacted', 'closed'] as $value)
            <option value="{{ $value }}" @selected($enquiry->status === $value)>{{ ucfirst($value) }}</option>
          @endforeach
        </select>
        <button class="btn btn-primary">Save status</button>
      </form>
    </div>
  </article>
