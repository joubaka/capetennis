@php
  $mode = $status->mode($event);
  $counts = $status->approvedForPublic($event);
@endphp
<form method="POST" data-ctr-approval action="{{ route('backend.events.ctr-public-approval', $event) }}" aria-label="CTR approval for {{ $event->name }}">
  @csrf
  @method('PUT')
  <input type="hidden" name="expected" value="{{ $mode }}">
  <div class="ctr-choices gap-1">
    @foreach(\App\Services\Draw\CtrPublicApproval::OPTIONS as $value => $label)
      <button type="submit" name="mode" value="{{ $value }}" @if($shared) data-super-admin-only @endif
        class="btn btn-sm {{ $mode === $value ? 'btn-primary' : 'btn-outline-secondary' }}"
        aria-pressed="{{ $mode === $value ? 'true' : 'false' }}">{{ $label }}</button>
    @endforeach
  </div>
  <div class="small mt-1" role="status">
    <strong data-ctr-outcome data-counts="{{ (int) $counts }}">{{ !$event->published ? 'Unpublished · excluded' : ($counts ? 'Counts for CTR' : 'Excluded from CTR') }}</strong>
    <span data-ctr-message></span>
  </div>
</form>
@once
<style>
  [data-ctr-outcome] { color:#475569; }
  [data-ctr-outcome][data-counts="1"] { color:#086649; }
  .ctr-choices { display:flex; flex-wrap:wrap; }
  @media (max-width:575px) {
    [data-ctr-approval] { width:100%; }
    .ctr-choices { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); }
    .ctr-choices .btn { white-space:normal; padding-inline:2px; }
  }
</style>
<script>
document.addEventListener('submit', async function (event) {
    const form = event.target;
    if (!form.matches('form[data-ctr-approval]')) return;
    event.preventDefault();
    const button = event.submitter;
    if (!button || button.disabled || button.value === form.elements.expected.value) return;
    const data = new FormData(form);
    data.set('mode', button.value);
    const buttons = form.querySelectorAll('button');
    const message = form.querySelector('[data-ctr-message]');
    const outcome = form.querySelector('[data-ctr-outcome]');
    buttons.forEach(item => item.disabled = true);
    message.textContent = 'Saving…';
    try {
        const response = await fetch(form.action, { method: 'POST', headers: { Accept: 'application/json' }, body: data });
        if (!response.ok) throw new Error();
        const { mode, approved, published } = await response.json();
        if (mode !== button.value || typeof approved !== 'boolean' || typeof published !== 'boolean') throw new Error();
        form.elements.expected.value = mode;
        buttons.forEach(item => {
            const active = item.value === mode;
            item.classList.toggle('btn-primary', active);
            item.classList.toggle('btn-outline-secondary', !active);
            item.setAttribute('aria-pressed', String(active));
        });
        outcome.textContent = !published ? 'Unpublished · excluded' : approved ? 'Counts for CTR' : 'Excluded from CTR';
        outcome.dataset.counts = approved ? '1' : '0';
        message.textContent = ' · Saved';
        buttons.forEach(item => item.disabled = false);
    } catch {
        outcome.textContent = '';
        message.textContent = 'Could not confirm approval. Refresh to check.';
    }
});
</script>
@endonce
