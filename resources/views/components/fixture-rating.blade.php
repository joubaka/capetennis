@props(['fixtureId', 'side', 'drawId' => null])
@php($ratingDraw = $drawId ? app(\App\Services\Performance\PlusDrawRatingAccess::class)->draw((int) $drawId) : null)
@if(\App\Services\Performance\PlayerRatingBadgeService::visible($ratingDraw))
    <span data-rating-fixture="{{ (int) $fixtureId }}" data-rating-side="{{ (int) $side }}" data-rating-draw="{{ (int) $drawId }}"></span>
@endif
