(() => {
  'use strict';
  const form = document.querySelector('[data-interpro-challenge-form]');
  if (!form) return;
  const button = form.querySelector('button[type="submit"]');
  const selected = () => form.querySelectorAll('[name="challenge_pairs[]"]:checked, input[type="hidden"][name="challenge_pairs[]"]').length > 0;
  const paint = () => { button.textContent = selected() ? 'Add selected challenges' : 'Continue without challenges →'; };
  form.addEventListener('change', paint);
  form.addEventListener('submit', event => {
    if (selected() || Number(form.dataset.existingPairs) > 0) return;
    event.preventDefault();
    location.assign(form.dataset.nextUrl);
  });
  paint();
})();
