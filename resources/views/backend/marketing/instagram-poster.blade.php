<details class="ig-panel mb-3">
  <summary>Print a tournament Instagram poster</summary>
  <div id="ig-poster" style="text-align:center;background:white;color:#073d66;padding:5%;font-family:Arial,sans-serif">
    <strong style="font-size:1.5em;letter-spacing:.1em">CAPE TENNIS</strong>
    <h2 style="font-size:2.4em;color:#9c1653;margin:1em 0">Follow the action on Instagram</h2>
    <p style="font-size:1.35em">Tournament highlights · Rankings · Rising stars</p>
    <x-instagram-qr placement="poster" size="360" />
    <p style="font-size:1.6em">{{ extension_loaded('gd') ? 'Scan and tap' : 'Find us and tap' }} <b>Follow</b><br><strong>{{ '@capetennis1' }}</strong></p>
  </div>
  <button type="button" class="btn btn-primary" id="print-ig-poster">Print or save PDF</button>
</details>
<style>
@media print {
  body:has(#ig-print-copy) > :not(#ig-print-copy) { display:none!important }
  #ig-print-copy { display:block!important }
}
</style>
<script>
document.getElementById('print-ig-poster').addEventListener('click', () => {
  const copy = document.getElementById('ig-poster').cloneNode(true);
  copy.id = 'ig-print-copy';
  copy.style.display = 'none';
  document.body.append(copy);
  window.print();
});
window.addEventListener('afterprint', () => document.getElementById('ig-print-copy')?.remove());
</script>
