<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Secure payment | Cape Tennis</title>
<style>body{margin:0;background:#f4f7fa;color:#18304b;font:1rem/1.5 system-ui,sans-serif}main{box-sizing:border-box;max-width:42rem;margin:2rem auto;padding:1.5rem;background:white;border:1px solid #d6e0ea;border-radius:.75rem}button{min-height:44px;padding:.5rem 1rem;background:#003d70;color:white;border:0;border-radius:.375rem;font:inherit}a{color:#003d70}</style>
</head><body><main data-payfast-onsite data-uuid="{{ $uuid }}" data-return-url="{{ $return_url }}">
<h1>Secure payment</h1><p data-onsite-message role="status" aria-live="polite">Opening PayFast… Payment is confirmed only after Cape Tennis verifies it.</p>
<button type="button" data-onsite-open>Open PayFast</button>
<p><a href="{{ $cancel_url }}">Return to checkout</a></p>
<noscript>JavaScript is required to open secure payment. Return to your checkout for assistance.</noscript>
</main><script src="{{ $engine }}"></script><script src="{{ asset('assets/js/payfast-onsite.js') }}"></script></body></html>
