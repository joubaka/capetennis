@php
  $reply = $enquiry->latestReply;
  $pending = in_array($reply?->status, ['queued', 'sending'], true);
  $token = $enquiry->replyToken(auth()->id());
  $restoreDraft = $errors->any() && old('reply_enquiry_id') === (string) $enquiry->id
      && old('reply_token') === $token;
@endphp
@if($pending)
  <p data-reply-pending class="alert alert-info mb-0">
    Reply {{ $reply->status === 'queued' ? 'queued' : 'sending' }} ·
    <a href="{{ route('hosting-enquiries.show', $enquiry) }}">Check status</a>
  </p>
@else
  @if($reply)
    <details class="mb-3">
      <summary class="fw-semibold">
        @if($reply->status === 'sent')
          Reply sent · {{ $reply->sent_at?->format('j M Y, H:i') }}
        @elseif($reply->status === 'skipped')
          Reply not sent · Review the enquiry before trying again
        @else
          Delivery unconfirmed · Check mail history before sending again
        @endif
      </summary>
      <p class="mt-2 mb-1">To {{ $reply->recipient }}</p>
      <p style="white-space:pre-wrap">{{ $reply->body }}</p>
    </details>
  @endif
  @if($enquiry->status !== 'closed')
    <details class="mb-3" @if($restoreDraft) open @endif>
      <summary class="btn btn-primary">
        <i class="ti ti-arrow-back-up me-2" aria-hidden="true"></i>Reply
      </summary>
      <form class="mt-3" method="post" action="{{ route('hosting-enquiries.reply', $enquiry) }}" data-enquiry-reply>
        @csrf
        <input type="hidden" name="reply_enquiry_id" value="{{ $enquiry->id }}">
        <input type="hidden" name="reply_token" value="{{ $token }}">
        <label class="form-label" for="reply-{{ $enquiry->id }}">Email to {{ $enquiry->email }}</label>
        <textarea id="reply-{{ $enquiry->id }}" class="form-control mb-2" name="reply_body" rows="5" required maxlength="5000" placeholder="Write your reply…">{{ $restoreDraft && is_string(old('reply_body')) ? old('reply_body') : '' }}</textarea>
        <div role="alert" class="text-danger mb-2"></div>
        <div class="d-flex flex-wrap gap-2 align-items-center">
          <button class="btn btn-primary" type="submit">Send reply</button>
          <small>Marks this enquiry as Contacted once sent.</small>
        </div>
      </form>
    </details>
  @endif
  <form class="d-flex flex-wrap gap-2 align-items-center" method="post" action="{{ route('hosting-enquiries.update', $enquiry) }}">
    @csrf
    @method('PATCH')
    <label for="status-{{ $enquiry->id }}">Status</label>
    <select class="form-select w-auto" id="status-{{ $enquiry->id }}" name="status">
      @foreach(['new', 'contacted', 'closed'] as $value)
        <option value="{{ $value }}" @selected($enquiry->status === $value)>{{ ucfirst($value) }}</option>
      @endforeach
    </select>
    <button class="btn btn-outline-secondary">Save status</button>
  </form>
@endif
