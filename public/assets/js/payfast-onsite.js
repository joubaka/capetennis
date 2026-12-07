(function (root) {
  'use strict';
  function initialize() {
    const panel = root.document.querySelector('[data-payfast-onsite]');
    if (!panel) return;
    const button = panel.querySelector('[data-onsite-open]');
    const message = panel.querySelector('[data-onsite-message]');
    let opening = false;
    function open() {
      if (opening) return;
      if (typeof root.payfast_do_onsite_payment !== 'function') {
        message.textContent = 'PayFast could not load. Return to checkout and check your payment status before trying again.';
        return;
      }
      opening = true;
      button.disabled = true;
      try {
        root.payfast_do_onsite_payment({ uuid: panel.dataset.uuid }, function (result) {
          if (result === true) {
            message.textContent = 'Checking your payment with Cape Tennis…';
            // Browser completion is navigation only. Only the verified ITN settles payment.
            root.location.replace(panel.dataset.returnUrl);
          } else {
            opening = false;
            button.disabled = false;
            message.textContent = 'The payment window closed. Your payment has not been confirmed here. Check your order if you already paid.';
          }
        });
      } catch (_) {
        opening = false;
        button.disabled = false;
        message.textContent = 'PayFast could not open. Check your order before trying another payment.';
      }
    }
    button.addEventListener('click', open);
    open();
  }
  if (typeof module !== 'undefined' && module.exports) module.exports = { initialize };
  else initialize();
})(typeof window !== 'undefined' ? window : globalThis);
