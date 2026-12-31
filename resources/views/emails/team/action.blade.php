@component('mail::message')
@include('emails._capez-header')
# {{ match($action) {
    'registration' => 'Team registration confirmed',
    'withdrawal' => 'Team player withdrawn',
    'refund_requested' => 'Team refund requested',
    'refund_completed' => 'Team refund completed',
    default => 'Team registration update',
} }}

**Event:** {{ $order->event?->name ?? 'Team event' }}
**Player:** {{ $order->effectivePlayer?->full_name ?? trim(($order->effectivePlayer?->name ?? '').' '.($order->effectivePlayer?->surname ?? '')) }}
**Team:** {{ $order->team?->name ?? ('Team #'.$order->team_id) }}

@if($action === 'withdrawal')
**Withdrawn on:** {{ \App\Services\WithdrawalNoticeFacts::time($order->withdrawn_at) }}

**Performed by:** {{ \App\Services\WithdrawalNoticeFacts::actor($order->withdrawn_by) }}
@endif

@if(isset($details['gross']))
**Original payment:** R{{ number_format($details['gross'], 2) }}
@endif
@if(isset($details['fee']))
**Withdrawal fee:** R{{ number_format($details['fee'], 2) }}
@endif
@if(isset($details['net']))
**Refund amount:** R{{ number_format($details['net'], 2) }}
@endif
@if(!empty($details['payfast_net']))
**Returned through PayFast:** R{{ number_format($details['payfast_net'], 2) }}
@endif
@if(!empty($details['wallet_net']))
**Returned to wallet:** R{{ number_format($details['wallet_net'], 2) }}
@endif

@if($action === 'refund_requested')
Your refund request has been recorded and is awaiting processing.
@elseif($action === 'refund_completed')
Your refund has been processed. PayFast refunds may take several business days to reflect.
@elseif($action === 'withdrawal')
The player has been removed from the team registration. Any eligible refund is handled separately.
@else
Payment was confirmed and the player is registered for the team event.
@endif

@if($action === 'registration' && !empty($details['instagram_cta']))
<x-mail::button :url="route('instagram-growth.follow', ['placement' => 'email'])">Follow Cape Tennis on Instagram</x-mail::button>

@endif
Thanks,
Cape Tennis
@endcomponent
