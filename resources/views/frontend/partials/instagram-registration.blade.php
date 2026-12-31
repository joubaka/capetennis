<div id="ig-registration"><x-instagram-follow placement="registration" /></div>
<dialog class="ct-ig-popup" aria-label="Cape Tennis on Instagram">
  <x-instagram-follow placement="popup" />
  <button type="button" autofocus>Dismiss</button>
</dialog>
<script>
(() => {
  const popup = document.currentScript.previousElementSibling;
  const inline = document.getElementById('ig-registration');
  const key = 'ct.instagram.prompt.until';
  try {
    if (!popup.show || Number(localStorage.getItem(key)) > Date.now()) return;
    localStorage.setItem(key, String(Date.now() + 30 * 86400000));
    popup.addEventListener('close', () => { inline.hidden = false; });
    popup.addEventListener('click', e => { if (e.target.closest('button,a')) popup.close(); });
    popup.addEventListener('keydown', e => { if (e.key === 'Escape') popup.close(); });
    popup.show();
    inline.hidden = true;
  } catch { /* Keep the inline link when storage or dialogs are unavailable. */ }
})();
</script>
