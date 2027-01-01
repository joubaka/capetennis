@if($forAdmin)
  <p>A new hosting enquiry is ready for review.</p>
  <p><a href="{{ rtrim(config('app.url'), '/').route('hosting-enquiries.show', $enquiryId, false) }}">Review hosting enquiry #{{ $enquiryId }}</a></p>
  <p>Sign in with your Super User account to view the organiser’s details and update the follow-up status.</p>
@else
  <p>Thank you for your interest in hosting a tennis event with Cape Tennis.</p>
  <p>We received your enquiry #{{ $enquiryId }}. Our team will review it and contact you about the next steps.</p>
  <p>Your enquiry does not reserve a date or grant CTR approval.</p>
  <p>If you did not submit this enquiry, you can ignore this email.</p>
@endif
