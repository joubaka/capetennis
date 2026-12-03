/* Fictional Laravel-rendered public draw; no live data, signup, payment or mail. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const fixtureRoot = path.join(root, 'storage/framework/testing/plus-draw-ratings');
const html = fs.readFileSync(path.join(fixtureRoot, 'guest-demo.html'), 'utf8');
(async () => {
  const browser = await chromium.launch({channel:'msedge', headless:true});
  try {
    for (const width of [320, 390, 768, 1440]) {
      const context = await browser.newContext({viewport:{width, height:900}});
      const page = await context.newPage();
      const privateRequests = [], errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (/player-overview|name-ratings/.test(url.pathname)) privateRequests.push(url.pathname);
        if (url.pathname === '/__demo') return route.fulfill({contentType:'text/html', body:html});
        const file = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
        if (url.hostname === 'localhost' && file.startsWith(publicRoot + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({path:file});
        return route.fulfill({status:204, body:''});
      });
      await page.goto('http://localhost/__demo', {waitUntil:'networkidle'});
      const button = page.locator('[data-plus-demo-open]');
      await button.waitFor({state:'visible'});
      assert.equal(await button.innerText(), 'Try one free matchup demo');
      assert.equal(await page.locator('[data-plus-demo-name] a,a[data-plus-demo-name]').count(), 0, 'Profile links retain their navigation');
      const links = await page.locator('.fm-player-link').evaluateAll(es => es.map(e => ({href:e.getAttribute('href'), role:e.getAttribute('role')})));
      assert.ok(links.every(link => link.href && link.role !== 'button'));
      await button.focus(); await button.press('Enter');
      const dialog = page.locator('dialog.plus-demo-dialog');
      await dialog.waitFor({state:'visible'});
      assert.equal(await page.locator('[data-plus-demo-sample]').isVisible(), true);
      assert.match(await dialog.innerText(), /not your child or the player you tapped/);
      assert.match(await dialog.innerText(), /57\.2[\s\S]*63\.4/);
      assert.equal(await dialog.evaluate(e => e.scrollWidth <= e.clientWidth + 1), true, 'Mobile dialog fits');
      await dialog.press('Escape');
      assert.equal(await button.evaluate(e => document.activeElement === e), true, 'Focus returns to opener');
      await button.click();
      assert.equal(await page.locator('[data-plus-demo-gate]').isVisible(), true);
      assert.equal(await page.locator('[data-plus-demo-sample]').isVisible(), false);
      assert.equal(await dialog.getByRole('link', {name:'Create free account'}).isVisible(), true);
      await dialog.press('Escape'); await page.reload({waitUntil:'networkidle'}); await button.click();
      assert.equal(await page.locator('[data-plus-demo-gate]').isVisible(), true, 'Reload does not reset the browser demo');
      await page.screenshot({path:path.join(fixtureRoot, `demo-gate-${width}.png`)});
      assert.deepEqual(privateRequests, [], 'Guest demo requests no actual rating/card endpoints');
      assert.deepEqual(errors, []);
      await context.close();
    }
    for (const storageMode of ['local-blocked', 'all-blocked', 'signed-in']) {
      const context = await browser.newContext({viewport:{width:390,height:900}});
      if (storageMode !== 'signed-in') await context.addInitScript(mode => {
        Object.defineProperty(window, 'localStorage', {get(){throw new Error('blocked storage');}});
        if (mode === 'all-blocked') Object.defineProperty(Document.prototype, 'cookie', {get(){throw new Error('blocked cookie');},set(){throw new Error('blocked cookie');}});
      }, storageMode);
      const page = await context.newPage();
      await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/__demo') return route.fulfill({contentType:'text/html',body:storageMode === 'signed-in' ? html.replace('data-signed-in="0"','data-signed-in="1"') : html});
        const file = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
        return url.hostname === 'localhost' && file.startsWith(publicRoot + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile() ? route.fulfill({path:file}) : route.fulfill({status:204,body:''});
      });
      await page.goto('http://localhost/__demo', {waitUntil:'networkidle'});
      const button = page.locator('[data-plus-demo-open]'); await button.click();
      await page.screenshot({path:path.join(fixtureRoot, `demo-first-${storageMode}.png`)});
      await page.locator('[data-plus-demo-close]').click();
      await button.click(); assert.equal(await page.locator('[data-plus-demo-gate]').isVisible(), true, 'Blocked storage retains current-page once rule');
      if (storageMode === 'signed-in') assert.equal(await button.innerText(), 'Explore Player Plus');
      if (storageMode === 'local-blocked') {
        await page.locator('[data-plus-demo-close]').click(); await page.reload({waitUntil:'networkidle'}); await button.click();
        assert.equal(await page.locator('[data-plus-demo-gate]').isVisible(), true, 'Cookie fallback survives reload');
      }
      await context.close();
    }
    console.log('Plus demo browser checks passed: 320/390/768/1440, first/second/reload, storage fallbacks, focus, profile links and no private requests.');
  } finally { await browser.close(); }
})();
