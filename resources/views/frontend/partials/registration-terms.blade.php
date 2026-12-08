@php
  $registrationTermsContent = \App\Models\SiteSetting::get('terms_conditions_content', '');
@endphp
<section class="registration-terms mb-3" aria-label="Registration terms and refunds">
  <details>
    <summary class="text-primary fw-semibold">View terms and conditions</summary>
    <div class="mt-3">
      @if(trim(strip_tags($registrationTermsContent)) !== '')
        <h6>Cape Tennis Terms &amp; Conditions</h6>
        <div class="mt-2">{!! $registrationTermsContent !!}</div>
      @endif
      @include('frontend.partials.registration-refund-terms')
    </div>
  </details>
</section>
