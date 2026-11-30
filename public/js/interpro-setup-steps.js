(() => {
  'use strict';
  const form = document.getElementById('draw-format-form');
  if (!form) return;
  const format = form.querySelector('[data-format-stage="format"]');
  const challenges = form.querySelector('[data-format-stage="challenges"]');
  const rules = form.querySelector('[data-interpro-challenge-rules]');
  const back = form.querySelector('[data-format-back]');
  const submit = form.querySelector('button[type="submit"]');
  const fallbackSubmit = form.dataset.hasFormatState === '1' ? 'Change format and reset draw' : 'Continue to players →';
  const enabled = form.querySelector('#challenge-playoffs');
  const heading = document.querySelector('h3');
  const progress = heading?.previousElementSibling;
  const originalHeading = heading?.textContent;
  const originalProgress = progress?.textContent;
  let step = 'format';
  let editingFormat = false;
  const interpro = () => form.querySelector('[name="workflow"]:checked')?.value === 'interpro_rr_feed_in';
  function paint() {
    const selected = interpro();
    form.dataset.interproSetup = selected ? step : '';
    document.querySelectorAll('[data-format-intro], [data-format-help]').forEach(item => { item.hidden = selected && step === 'challenges'; });
    document.querySelectorAll('[data-format-full-reset-warning], [data-format-full-reset-note]').forEach(item => { item.hidden = selected; });
    document.querySelectorAll('[data-interpro-reset-warning]').forEach(item => { item.hidden = !selected; });
    form.querySelectorAll('[data-format-monrad-help]').forEach(item => { item.hidden = selected; });
    form.querySelector('[data-interpro-format-summary]').hidden = !selected || editingFormat;
    form.querySelector('[data-format-options]').hidden = selected && !editingFormat;
    format.hidden = selected && step === 'challenges';
    challenges.hidden = selected && step !== 'challenges';
    back.hidden = !selected || step !== 'challenges';
    form.querySelectorAll('[data-format-reset-review]').forEach(item => { item.hidden = selected && step !== 'challenges'; });
    rules.hidden = !selected || !enabled.checked;
    rules.querySelectorAll('input').forEach(input => { input.disabled = rules.hidden; });
    form.querySelectorAll('[data-interpro-challenge-heading]').forEach(item => item.classList.toggle('d-none', !selected));
    if (selected) submit.textContent = step === 'format' ? 'Continue to challenge matches →' : (form.dataset.hasFormatState === '1' ? 'Save choices and reset draw →' : 'Save setup & continue to scoring →');
    else submit.textContent = ['round_robin', 'round_robin_playoffs', 'round_robin_round_robin'].includes(form.querySelector('[name="workflow"]:checked')?.value) ? 'Continue to groups →' : fallbackSubmit;
    if (heading) heading.textContent = selected && step === 'challenges' ? 'Challenge matches' : originalHeading;
    if (progress) progress.textContent = selected ? `Setup · ${step === 'format' ? '1. Format' : '2. Challenge matches'}` : originalProgress;
  }
  form.addEventListener('submit', event => {
    if (!interpro() || step !== 'format') return;
    event.preventDefault();
    event.stopImmediatePropagation();
    step = 'challenges';
    paint();
    heading?.scrollIntoView({block:'start', behavior:'smooth'});
    enabled.focus({preventScroll:true});
  }, true);
  back.addEventListener('click', () => { step = 'format'; paint(); form.querySelector('[name="workflow"]:checked')?.focus(); });
  form.querySelector('[data-edit-format]').addEventListener('click', () => { editingFormat = true; paint(); });
  form.querySelectorAll('[name="workflow"]').forEach(input => input.addEventListener('change', () => { step = 'format'; paint(); }));
  enabled.addEventListener('change', paint);
  // Validation redirects return directly to the choices the organiser submitted.
  if (interpro() && document.querySelector('[role="alert"].alert-danger')) step = 'challenges';
  paint();
})();
