@props(['placement'])
@once
<style>
.ct-ig {display:flex;flex-wrap:wrap;justify-content:center;align-items:center;gap:.7rem 1rem;margin:1rem auto;padding:.95rem 1rem;border:1px solid #eedfea;border-radius:16px;background:linear-gradient(110deg,#fff8ef,#fff5fa 53%,#f7f5ff);color:#10385a;max-width:68rem;box-sizing:border-box}
.ct-ig-copy {flex:1 1 14rem;font-size:.95rem;line-height:1.4;text-align:left;overflow-wrap:anywhere}
.ct-ig-copy strong {display:block;color:#123857;font-size:1rem;line-height:1.35}
.ct-ig-copy small {display:block;color:#51516a;font-size:.875rem;line-height:1.45;margin-top:.2rem}
a.ct-ig-link {display:inline-flex;align-items:center;justify-content:center;gap:.5rem;min-height:46px;padding:.65rem 1rem;box-sizing:border-box;border-radius:12px;color:white!important;background:linear-gradient(115deg,#6634b9,#b61567 62%,#c83b28);font-size:.93rem;font-weight:700;line-height:1.25;text-decoration:none;text-align:center;flex:1 1 13rem;max-width:19rem;box-shadow:0 3px 8px #75154f22}
a.ct-ig-link:hover {filter:brightness(.9)}
a.ct-ig-link:focus-visible {outline:3px solid #004177;outline-offset:3px}
a.ct-ig-footer {background:none;color:#91235c!important;box-shadow:none;font-size:.86rem}
.ct-ig-popup {position:fixed;inset:auto 0 max(1rem,env(safe-area-inset-bottom));margin:auto;width:min(24rem,92vw);border:none;padding:0;border-radius:18px;box-shadow:0 8px 48px #12244044;z-index:1035}
.ct-ig-popup .ct-ig {margin:0;padding:1.25rem}
.ct-ig-popup button {background:transparent;color:#344964;border:0;min-height:44px;font:inherit;width:100%;cursor:pointer}
@media print {.ct-ig,.ct-ig-link,.ct-ig-popup {display:none!important}}
</style>
@endonce
@php
  $copy = match ($placement) {
      'home' => ['Join the Cape Tennis community', 'Weekly highlights, rankings and rising stars.'],
      'registration', 'popup' => ['You’re entered!', 'Follow Cape Tennis for tournament highlights.'],
      'results' => ['Beyond the scores', 'Catch tournament highlights on Instagram.'],
      'rankings' => ['Who’s moving up?', 'Follow our rankings and player spotlights.'],
      'dashboard' => ['Celebrate your progress', 'See player achievements from across Cape Tennis.'],
      'achievement' => ['Share your milestone', 'Tag @capetennis1 when you share your graphic on Instagram.'],
      'draws', 'schedules' => ['Follow the action', 'See highlights from the courts.'],
      'footer' => null,
  };
@endphp
@if($copy)
<div class="ct-ig">
  <div class="ct-ig-copy"><strong>{{ $copy[0] }}</strong><small>{{ $copy[1] }}</small></div>
@endif
  <a class="ct-ig-link {{ $copy ? '' : 'ct-ig-footer' }}" data-ig-placement="{{ $placement }}"
     href="{{ route('instagram-growth.follow', ['placement' => $placement]) }}" target="_blank" rel="noopener noreferrer" aria-label="Follow Cape Tennis on Instagram (opens in a new tab)">
    <svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="currentColor" stroke="none"/></svg>
    Follow on Instagram
  </a>
@if($copy)
</div>
@endif
