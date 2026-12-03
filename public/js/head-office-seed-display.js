/* Per-browser draw display preference, shared with the Flexible Monrad viewer. */
(() => {
  'use strict';
  const dialog = document.getElementById('draw-seed-display-dialog');
  if (!dialog) return;
  const mode = document.getElementById('draw-seed-display-mode');
  const count = document.getElementById('draw-seed-display-count');
  const custom = document.getElementById('draw-seed-display-custom');
  const error = document.getElementById('draw-seed-display-error');
  const feedback = document.getElementById('draw-seed-display-feedback');
  const label = document.getElementById('draw-seed-display-name');
  const form = document.getElementById('draw-seed-display-form');
  let opener = null;
  let key = null;
  const normalize = value => value === 'all' ? 'all'
    : /^\d+$/.test(String(value)) && Number(value) <= 64 ? String(Number(value)) : 'all';
  const toggleCustom = () => {
    custom.hidden = mode.value !== 'custom';
    count.disabled = custom.hidden;
  };
  document.querySelectorAll('[data-draw-seed-display]').forEach(button => button.addEventListener('click', () => {
    if (!/^[1-9]\d*$/.test(button.dataset.drawSeedDisplay)) return;
    opener = button.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]') || button;
    key = `ct-draw-seeds:${button.dataset.drawSeedDisplay}`;
    let current = 'all';
    try { current = normalize(localStorage.getItem(key) ?? 'all'); } catch (_) { /* Saving reports unavailable storage. */ }
    mode.value = ['all', '0', '4', '8'].includes(current) ? current : 'custom';
    count.value = current !== 'all' && Number(current) > 0 ? current : '4';
    toggleCustom();
    error.hidden = true;
    label.textContent = button.dataset.drawName;
    dialog.showModal();
  }));
  mode.addEventListener('change', toggleCustom);
  document.querySelectorAll('[data-close-seed-display]').forEach(button => button.addEventListener('click', () => dialog.close()));
  dialog.addEventListener('close', () => opener?.focus());
  form.addEventListener('submit', event => {
    event.preventDefault();
    if (!key || !form.reportValidity()) return;
    const value = mode.value === 'custom' ? count.value : mode.value;
    if (mode.value === 'custom' && (!/^\d+$/.test(value) || Number(value) < 1 || Number(value) > 64)) return;
    try { localStorage.setItem(key, normalize(value)); }
    catch (_) {
      error.textContent = 'This browser could not remember the display choice. Open the draw to change its display for this visit.';
      error.hidden = false;
      return;
    }
    feedback.textContent = `Seed display choice saved for ${label.textContent}. It applies when you open or browser-print this draw.`;
    dialog.close();
  });
})();
