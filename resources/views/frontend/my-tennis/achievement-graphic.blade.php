<script>
(() => {
  const studio = document.getElementById('achievement-studio');
  const canvas = studio.querySelector('canvas');
  const ctx = canvas.getContext('2d');
  const download = studio.querySelector('#card-download');
  const share = studio.querySelector('#card-share');
  const status = studio.querySelector('[role=status]');
  const choice = studio.querySelector('#achievement-choice');
  const milestones = studio.querySelectorAll('[data-target-wins]');
  const logo = new Image();
  let generation = 0, file;

  function text(value, x, y, size, color, width = 920, weight = 700) {
    ctx.fillStyle = color;
    ctx.font = weight + ' ' + size + 'px Arial, sans-serif';
    ctx.fillText(value, x, y, width);
  }

  function draw() {
    const current = ++generation;
    file = null;
    share.disabled = true;
    status.textContent = '';
    if (download.href) URL.revokeObjectURL(download.href);
    download.removeAttribute('href');
    download.classList.add('disabled');
    const {title, detail, date, milestone} = choice.selectedOptions[0].dataset;
    for (const button of milestones) {
      button.setAttribute('aria-pressed', String(button.dataset.targetWins === milestone));
    }
    download.download = milestone ? 'cape-tennis-' + milestone + '-wins.png' : 'cape-tennis.png';
    const name = studio.querySelector('[name=card-name]:checked').value;
    const h = canvas.height = Number(studio.querySelector('[name=card-size]:checked').value);
    const inset = (h - 1350) / 2;
    canvas.setAttribute('aria-label', [name, title, detail, date].filter(Boolean).join(' · '));

    const navy = '#09234b', gold = '#ffac45', white = '#fff';
    const sky = ctx.createLinearGradient(0, 0, 1080, h);
    sky.addColorStop(0, navy);
    sky.addColorStop(1, '#085b93');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, 1080, h);
    ctx.translate(0, inset);
    // Perspective court with an orange baseline and a tennis ball in flight.
    ctx.save();
    ctx.translate(0, 995);
    ctx.transform(1, -0.16, 0.45, 1, 0, 0);
    ctx.fillStyle = '#ed701a';
    ctx.fillRect(-500, 0, 1800, 1100);
    ctx.strokeStyle = '#fff9e7';
    ctx.lineWidth = 13;
    ctx.strokeRect(-190, 10, 1080, 940);
    ctx.strokeRect(-80, 10, 855, 940);
    ctx.beginPath();
    ctx.moveTo(-80, 224); ctx.lineTo(775, 224);
    ctx.moveTo(345, 224); ctx.lineTo(345, 960); ctx.stroke();
    ctx.restore();
    ctx.save();
    ctx.translate(820, 929);
    ctx.rotate(-0.47);
    const ball = ctx.createRadialGradient(-65, -85, 10, 0, 0, 157);
    ball.addColorStop(0, '#f8ff98'); ball.addColorStop(0.76, '#cfed40'); ball.addColorStop(1, '#9abd12');
    ctx.fillStyle = ball;
    ctx.beginPath(); ctx.arc(0, 0, 155, 0, Math.PI * 2); ctx.fill(); ctx.clip();
    ctx.strokeStyle = white;
    ctx.lineWidth = 14;
    for (const side of [-1, 1]) {
      ctx.beginPath(); ctx.arc(203 * side, 0, 143, 0, Math.PI * 2); ctx.stroke();
    }
    ctx.restore();
    ctx.fillStyle = navy;
    ctx.fillRect(0, 1195, 1080, h);
    text('@capetennis1', 75, 1285, 38, white);
    ctx.textAlign = 'right';
    text('capetennis.co.za', 1005, 1285, 36, white, 485, 500);
    ctx.textAlign = 'left';
    if (logo.naturalWidth) {
      ctx.save();
      ctx.beginPath(); ctx.arc(137, 126, 68, 0, Math.PI * 2); ctx.clip();
      ctx.drawImage(logo, 54, 43, 166, 166);
      ctx.restore();
    }
    text('CAPE TENNIS', logo.naturalWidth ? 230 : 78, 140, 44, white);
    if (date) {
      ctx.textAlign = 'right';
      text(date.toUpperCase(), 1000, 138, 32, gold, 330);
      ctx.textAlign = 'left';
    }
    text(name || (milestone ? 'CAREER MILESTONE' : date ? 'MY ACHIEVEMENT' : 'MY TENNIS'), 78, 320, name ? 60 : 35, gold);
    if (milestone) {
      text(milestone, 60, 622, 363, gold, 920, 900);
      text('CAREER SINGLES WINS', 78, 728, 81, white, 920, 900);
      text(detail, 80, 815, 40, white, 550, 500);
    }
    const lines = milestone ? [] : title === 'Tournament champion' ? ['TOURNAMENT', 'CHAMPION']
      : title === 'Cape Tennis player' ? ['CAPE TENNIS', 'PLAYER'] : [title.toUpperCase()];
    lines.forEach((line, i) => text(line, 70, 455 + i * 115, 116, white, 935, 900));

    let rows, size = 50;
    do {
      ctx.font = '500 ' + size + 'px Arial, sans-serif';
      rows = [''];
      for (const word of detail.split(/\s+/)) {
        const last = rows.length - 1;
        const next = (rows[last] + ' ' + word).trim();
        if (rows[last] && ctx.measureText(next).width > 900) rows.push(word);
        else rows[last] = next;
      }
      if (rows.length * size * 1.16 <= 164 || size <= 26) break;
      size -= 2;
    } while (true);
    const y = 455 + (lines.length - 1) * 115 + 80;
    if (!milestone) rows.slice(0, 5).forEach((row, i) => text(i === 4 && rows.length > 5 ? rows.slice(i).join(' ') : row, 78, y + i * size * 1.16, size, white, 916, 500));

    canvas.toBlob(blob => {
      if (generation !== current) return;
      if (!blob) { status.textContent = 'Image unavailable. Please reload and try again.'; return; }
      download.href = URL.createObjectURL(blob);
      download.classList.remove('disabled');
      file = new File([blob], download.download, {type:'image/png'});
      share.hidden = !(navigator.share && navigator.canShare?.({files:[file]}));
      share.disabled = false;
      if (share.hidden) status.textContent = 'Download the image, then add it to WhatsApp, Instagram or Facebook.';
    }, 'image/png');
  }

  share.addEventListener('click', async () => {
    if (!file) return;
    try { await navigator.share({files:[file]}); }
    catch (error) {
      if (error.name !== 'AbortError') status.textContent = 'Sharing unavailable. Download the image and attach it in your app.';
    }
  });
  for (const button of milestones) {
    button.addEventListener('click', () => {
      const option = Array.from(choice.options).find(item => item.dataset.milestone === button.dataset.targetWins);
      if (!option) return;
      choice.selectedIndex = option.index;
      draw();
    });
  }
  studio.addEventListener('change', draw);
  logo.onload = draw;
  logo.src = '/assets/img/pwa/cape-tennis-app-192.png';
  draw();
})();
</script>
