@component('mail::message')
# Registration confirmed

An administrator has registered you for the following event:

**Event:** {{ $entry->categoryEvent?->event?->name ?? 'Event' }}

**Category:** {{ $entry->categoryEvent?->category?->name ?? 'Category' }}

**Player:** {{ trim(($entry->players->first()?->name ?? '').' '.($entry->players->first()?->surname ?? '')) }}

No payment is required for this administrator-created entry.

<x-mail::button :url="route('instagram-growth.follow', ['placement' => 'email'])">Follow Cape Tennis on Instagram</x-mail::button>

Thanks,
Cape Tennis
@endcomponent
