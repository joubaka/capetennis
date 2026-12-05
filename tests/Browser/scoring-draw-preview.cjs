// Uses fictional Laravel captures; intercepts every request and never touches live data.
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..'), publicRoot = path.join(root, 'public');
const capture = process.env.CT_DRAW_PREVIEW_QA_DIR || path.join(root, 'storage/framework/testing/scoring-draw-preview');
(async () => {
  const browser = await chromium.launch({channel: 'msedge', headless: true});
  try {
    for (const width of [320, 390, 768, 1440]) {
      const page = await browser.newPage({viewport: {width, height: 850}});
      const loads = [];
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/__draw_qa') return route.fulfill({contentType: 'text/html', body: fs.readFileSync(path.join(capture, 'workspace.html'), 'utf8')});
        if (url.pathname.startsWith('/flexible-monrad/')) {
          loads.push(url.toString());
          return route.fulfill({contentType: 'text/html', body: fs.readFileSync(path.join(capture, 'draw.html'), 'utf8')});
        }
        const file = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
        if (file.startsWith(publicRoot + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({path: file});
        return route.fulfill({status: 204, body: ''});
      });
      await page.goto('http://localhost/__draw_qa', {waitUntil: 'networkidle'});
      const button = page.locator('[data-scoring-draw-open]');
      const box = await button.boundingBox();
      assert(box && box.x >= 0 && box.x + box.width <= width && box.width >= 44);
      assert.equal(await button.evaluate(el => el.closest('.scoring-hero') === null), true, 'Floating button is outside blue header');
      await button.click();
      const modal = page.locator('#scoring-draw-modal');
      await modal.waitFor({state: 'visible'});
      await page.waitForFunction(() => getComputedStyle(document.getElementById('scoring-draw-modal')).opacity === '1');
      const dialogBox = await modal.locator('.modal-dialog').boundingBox();
      assert(dialogBox && Math.abs(dialogBox.x) < 1 && Math.abs(dialogBox.y) < 1 && Math.abs(dialogBox.width - width) < 1, 'Full-screen modal fits viewport without clipping');
      const frame = page.frameLocator('.scoring-draw-frame');
      await frame.locator('.fm-match').first().waitFor();
      await page.locator('.scoring-draw-frame').waitFor({state: 'visible'});
      await frame.locator('#fm-board').getByText('Fictional preview venue', {exact: false}).first().waitFor();
      assert.match(await frame.locator('#fm-board').innerText(), /09:30/);
      const scroll = await frame.locator('#fm-scroll').evaluate(el => {
        el.scrollLeft = 300; el.scrollTop = 300;
        return {x: el.scrollLeft, y: el.scrollTop, w: el.scrollWidth, cw: el.clientWidth, h: el.scrollHeight, ch: el.clientHeight};
      });
      assert(scroll.x > 0 && scroll.y > 0, `Full bracket scrolls both axes at ${width}: ${JSON.stringify(scroll)}`);
      await page.screenshot({path: path.join(capture, `modal-${width}.png`)});
      await modal.getByRole('button', {name: 'Close draw', exact: true}).click();
      await modal.waitFor({state: 'hidden'});
      await page.waitForFunction(() => !document.querySelector('.scoring-draw-frame').getAttribute('src'));
      assert.equal(await page.locator('.scoring-draw-frame').getAttribute('src'), null);
      await page.waitForFunction(() => !document.querySelector('.modal-backdrop') && !document.body.classList.contains('modal-open'));
      assert.equal(await page.locator('.modal-backdrop').count(), 0, 'Closing removes the background overlay');
      assert.equal(await page.evaluate(() => getComputedStyle(document.body).overflow === 'hidden'), false, 'Closing restores page scrolling');
      assert.equal(await page.locator('.scoring-draw-frame').evaluate(el => el.hidden && el.onload === null && el.onerror === null && el.contentWindow.location.href === 'about:blank'), true, 'Closing unloads the draw and clears load handlers');
      await button.click();
      await page.locator('.scoring-draw-frame').waitFor({state: 'visible'});
      assert.equal(loads.length, 2);
      assert.notEqual(loads[0], loads[1], 'Every opening requests a fresh draw');
      await page.waitForFunction(() => getComputedStyle(document.getElementById('scoring-draw-modal')).opacity === '1');
      await page.keyboard.press('Escape');
      await modal.waitFor({state: 'hidden'});
      await page.waitForFunction(() => !document.querySelector('.modal-backdrop') && !document.body.classList.contains('modal-open') && !document.querySelector('.scoring-draw-frame').getAttribute('src'));
      console.log(`PASS ${width}px: floating button, full modal, published time/venue, two-axis scroll, fresh reopen`);
      await page.close();
    }
  } finally { await browser.close(); }
})().catch(error => {console.error(error); process.exit(1);});
