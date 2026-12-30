@extends('layouts/layoutMaster')
@section('title', 'Email delivery issues')

@section('page-style')
<style>
  .delivery-issues { overflow-wrap: anywhere; }
  .delivery-issues[aria-busy="true"] { opacity:.6; cursor:progress; }
  .delivery-issues .btn { min-height: 44px; white-space: normal; }
  .delivery-issues .pagination { flex-wrap: wrap; }
  @media (max-width: 575.98px) {
    .delivery-issues .issue-actions > *, .delivery-issues form .btn { width: 100%; }
  }
</style>
@endsection

@section('content')
@include('backend.event.mail-log.feedback')
<div class="delivery-issues" tabindex="-1">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
    <div>
      <h1 class="h3 mb-1">Email delivery issues</h1>
      <p class="text-muted mb-0">Review the email record for retry options. Marking an alert as reviewed keeps the record and does not resend the email.</p>
    </div>
    <a data-issue-filter class="btn btn-outline-secondary" href="{{ route('backend.email-issues', $showAcknowledged ? [] : ['show' => 'all']) }}">
      {{ $showAcknowledged ? 'Show outstanding only' : 'Show all alerts' }}
    </a>
  </div>

  <section class="card mb-3" aria-label="{{ $showAcknowledged ? 'All alerts' : 'Outstanding alerts' }}">
    @forelse($visible as $item)
      <article class="card-body border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div class="flex-grow-1">
          <h2 class="h6 mb-1">{{ $item['event'] ? $item['event']->name : 'Your email attempt' }}</h2>
          <div class="fw-semibold">{{ \Illuminate\Support\Str::headline($item['issue']->kind) }}</div>
          @if($item['log'])
            <div>{{ $item['log']->recipient_email }}</div>
          @else
            <p class="mb-0">Private event details require current event-management access.</p>
          @endif
          <div class="text-muted small">Attempt {{ $item['issue']->attempt_number }} · {{ $item['issue']->created_at->format('d M Y H:i') }}</div>
        </div>
        <div class="issue-actions d-flex flex-wrap gap-2 align-items-center">
          @if($item['log'])
            <a class="btn btn-primary" href="{{ route('backend.event-mail-log.show', [$item['event'], $item['log']]) }}">Review email record</a>
          @endif
          @if(!$item['issue']->read_at)
            <form method="post" action="{{ route('backend.event-mail-log.acknowledge', [$item['issue']->event_id, $item['issue']]) }}">
              @csrf
              <button class="btn btn-outline-secondary">Mark as reviewed</button>
            </form>
          @else
            <span class="text-muted">Acknowledged</span>
          @endif
        </div>
      </article>
    @empty
      <p class="card-body mb-0">{{ $showAcknowledged ? 'No email issues.' : 'No email issues need attention.' }}</p>
    @endforelse
  </section>
  {{ $issues->links('pagination::bootstrap-5') }}
  @if($clearToken)
    <form class="d-flex flex-wrap gap-2 align-items-center mt-3" method="POST" action="{{ route('backend.email-issues.clear') }}">
      @csrf
      <input type="hidden" name="snapshot" value="{{ $clearToken }}">
      <button class="btn btn-outline-secondary">Mark all pages as reviewed</button>
      <span class="small text-muted">Includes all your outstanding alerts. New alerts remain visible.</span>
    </form>
  @endif
</div>
@endsection

@section('page-script')
<script>
(() => {
  const panel = document.querySelector('.delivery-issues');
  if (!panel) return;
  let pending;
  async function showAlerts(url, push) {
    pending?.abort();
    const request = pending = new AbortController();
    const timeout = setTimeout(() => request.abort(), 15000);
    panel.setAttribute('aria-busy', 'true');
    panel.inert = true;
    try {
      const response = await fetch(url, {signal: request.signal, cache: 'no-store', credentials: 'same-origin'});
      if (!response.ok || response.redirected) throw new Error();
      const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('.delivery-issues');
      if (!next) throw new Error();
      if (pending !== request) return;
      if (push) history.pushState(null, '', url);
      panel.replaceChildren(...next.childNodes);
      panel.inert = false;
      panel.focus({preventScroll:true});
      window.scrollTo(0, 0);
    } catch {
      if (pending === request) location.assign(url);
    } finally {
      clearTimeout(timeout);
      if (pending === request) {
        panel.inert = false;
        panel.removeAttribute('aria-busy');
      }
    }
  }
  panel.addEventListener('click', event => {
    const link = event.target.closest('a[data-issue-filter], .pagination a[href]');
    if (!link || link.origin !== location.origin || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
    event.preventDefault();
    showAlerts(link.href, true);
  });
  window.addEventListener('popstate', () => showAlerts(location.href, false));
})();
</script>
@endsection
