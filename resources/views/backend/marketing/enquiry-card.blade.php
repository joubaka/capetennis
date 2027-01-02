  <article data-enquiry-url="{{ route('hosting-enquiries.show', $enquiry) }}" data-status="{{ $enquiry->status }}" class="card mb-3" style="overflow-wrap:anywhere">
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
      <div id="enquiry-actions-{{ $enquiry->id }}" aria-live="polite">
        @include('backend.marketing.enquiry-actions')
      </div>
    </div>
  </article>
  @unless(request()->expectsJson())
  @once
    <script>
      document.addEventListener('DOMContentLoaded', () => {
        function render(card, html) {
          const page = new DOMParser().parseFromString(html, 'text/html');
          const next = page.querySelector('article[data-enquiry-url]');
          if (!next || next.dataset.enquiryUrl !== card.dataset.enquiryUrl) throw new Error();
          if (card.querySelector('[data-reply-pending]') && next.querySelector('[data-reply-pending]')) return;
          const filter = new URL(location.href).searchParams.get('status');
          if (filter === card.dataset.status && filter !== next.dataset.status) {
            const link = document.createElement('a');
            link.className = 'd-block mb-3';
            link.href = card.dataset.enquiryUrl;
            link.textContent = 'View updated enquiry · ' + next.dataset.status;
            card.replaceWith(link);
            const count = document.querySelector('[data-enquiry-count]');
            if (count) count.textContent = Math.max(0, Number(count.textContent) - 1);
            return;
          }
          card.replaceWith(next);
          if (next.querySelector('[data-reply-pending]')) watch(next);
        }

        // Poll the individual enquiry even when it moves out of the New filter.
        async function watch(card) {
          for (const delay of [3000, 7000, 15000, 30000, 60000, 120000, 120000]) {
            await new Promise(resolve => setTimeout(resolve, delay));
            if (!card.isConnected) return;
            try {
              const response = await fetch(card.dataset.enquiryUrl, {
                cache: 'no-store', redirect: 'error', headers: {Accept: 'application/json'}
              });
              if (!response.ok) return;
              render(card, (await response.json()).html);
            } catch {
              // Check status remains available if the connection drops.
            }
          }
        }
        document.querySelectorAll('[data-reply-pending]').forEach(item => watch(item.closest('article')));

        document.addEventListener('submit', async event => {
          const form = event.target;
          if (!form.matches('[data-enquiry-reply]') || event.defaultPrevented) return;
          event.preventDefault();
          const button = form.querySelector('button[type="submit"]');
          if (button.disabled) return;
          const feedback = form.querySelector('[role="alert"]');
          const card = form.closest('article');
          button.disabled = true;
          button.textContent = 'Submitting…';
          try {
            const response = await fetch(form.action, {
              method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'}
            });
            if (response.status === 422) {
              const data = await response.json();
              feedback.textContent = data.message;
              button.disabled = false;
              button.textContent = 'Send reply';
              return;
            }
            if (!response.ok) throw new Error();
            render(card, (await response.json()).html);
          } catch {
            feedback.textContent = 'Unable to confirm submission. Open the enquiry to check before trying again.';
            const link = document.createElement('a');
            link.href = card.dataset.enquiryUrl;
            link.textContent = 'Check status';
            button.replaceWith(link);
          }
        });
      });
    </script>
  @endonce
  @endunless
