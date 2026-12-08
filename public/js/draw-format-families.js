(() => {
  'use strict';
  const form = document.getElementById('draw-format-form');
  const controls = form?.querySelector('[data-format-family-controls]');
  if (!controls) return;
  const buttons = [...controls.querySelectorAll('[data-format-family]')];
  const panels = [...form.querySelectorAll('[data-format-family-panel]')];
  const paint = family => {
    buttons.forEach(button => {
      const active = button.dataset.formatFamily === family;
      button.setAttribute('aria-pressed', String(active));
      button.classList.toggle('active', active);
    });
    panels.forEach(panel => { panel.hidden = panel.dataset.formatFamilyPanel !== family; });
    const advanced = form.querySelector('[name="workflow"]:checked')?.closest('details');
    if (advanced) advanced.open = true;
  };
  const selectedFamily = () => panels.find(panel => panel.querySelector('[name="workflow"]:checked'))?.dataset.formatFamilyPanel;
  controls.hidden = false;
  paint(selectedFamily() || buttons[0]?.dataset.formatFamily);
  buttons.forEach(button => button.addEventListener('click', () => {
    const panel = panels.find(item => item.dataset.formatFamilyPanel === button.dataset.formatFamily);
    if (!panel) return;
    // A family switch must never submit the previously selected hidden workflow.
    const selected = panel.querySelector('[name="workflow"]:checked');
    const target = selected || [...panel.querySelectorAll('[name="workflow"]')].find(input => input.value === button.dataset.defaultWorkflow);
    if (!target) return;
    form.querySelectorAll('[name="workflow"]').forEach(input => { input.checked = input === target; });
    paint(button.dataset.formatFamily);
    target.dispatchEvent(new Event('change', {bubbles: true}));
  }));
  form.querySelectorAll('[name="workflow"]').forEach(input => input.addEventListener('change', () => {
    paint(selectedFamily() || buttons[0]?.dataset.formatFamily);
  }));
})();
