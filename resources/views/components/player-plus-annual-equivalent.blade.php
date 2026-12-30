@props(['annualCents'])
<span class="small w-100">
  <span class="d-block fw-bold"><span aria-hidden="true">☕</span> One cappuccino a month. A whole year of tennis insights.</span>
  Equivalent to R{{ \App\Services\Performance\PlayerPlusService::amount((int) round($annualCents / 12)) }} per month, paid annually.
</span>
