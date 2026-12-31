<div class="mt-1">
  <a class="btn btn-sm btn-outline-primary text-nowrap"
     href="{{ route('superadmin.finances.event', ['event' => $event, 'tab' => 'payouts']) }}#registration-payment"
     aria-label="Record payment for {{ $event->name }}">
    <i class="ti ti-plus me-1" aria-hidden="true"></i>Record payment
  </a>
</div>
