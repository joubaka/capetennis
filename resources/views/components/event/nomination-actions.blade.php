@props(['registerUrl' => null, 'declineUrl' => null, 'registered' => false, 'registeredClass' => 'bg-label-success', 'notice' => null])
@once
@push('page-styles')<style>[data-nomination-actions] a.btn{min-height:44px}</style>@endpush
@endonce
@if($registered)
  <span class="badge {{ $registeredClass }} ms-1">Registered</span>
@elseif($registerUrl || $declineUrl)
  <div {{ $attributes->class(['d-flex flex-wrap gap-2 mt-2']) }} data-nomination-actions>
    @if($registerUrl)<a class="btn btn-sm btn-outline-primary" href="{{ $registerUrl }}">Register</a>@endif
    @if($declineUrl)<a class="btn btn-sm btn-outline-danger" href="{{ $declineUrl }}">Decline</a>@endif
  </div>
@elseif($notice)
  <span class="small text-muted d-block mt-1">{{ $notice }}</span>
@endif
