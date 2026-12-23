// Rendered Laravel fixtures with synthetic records; all network requests intercepted.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '../..');
const fixtureRoot = path.join(root, 'storage/framework/testing/wilson-qa');

(async () => {
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  try {
    for (const width of [320, 390, 768, 1440]) {
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/wilson-assistance') return route.fulfill({ contentType: 'text/html', body: fs.readFileSync(path.join(fixtureRoot, 'registration-assistance.html'), 'utf8') });
        if (url.pathname === '/wilson-overview') return route.fulfill({ contentType: 'text/html', body: fs.readFileSync(path.join(fixtureRoot, 'event-overview.html'), 'utf8') });
        if (['series-coordinators', 'series-dashboard', 'series-events', 'series-leg-home'].includes(url.pathname.slice(1))) {
          return route.fulfill({ contentType: 'text/html', body: fs.readFileSync(path.join(root, 'storage/framework/testing/wilson-series-qa', url.pathname.slice(1) + '.html'), 'utf8') });
        }
        const file = path.resolve(root, 'public', '.' + decodeURIComponent(url.pathname));
        if (file.startsWith(path.join(root, 'public') + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({ path: file });
        return route.abort();
      });
      await page.goto('http://localhost/wilson-assistance');
      const form = page.locator('form').filter({ has: page.locator('#assistance-name') });
      await form.locator('#assistance-name').fill('Synthetic');
      await form.locator('#assistance-surname').fill('Assistance');
      assert.equal(await form.locator('#assistance-name').inputValue(), 'Synthetic');
      for (const selector of ['#assistance-name', '#assistance-surname', 'button[type="submit"]']) {
        const box = await form.locator(selector).boundingBox();
        assert(box && box.x >= 0 && box.x + box.width <= width + 1, `${width}px assistance control clipped`);
      }
      await page.goto('http://localhost/wilson-overview');
      await page.locator('[data-event-checklist] > summary').click();
      assert(await page.locator('[data-event-checklist]').evaluate(element => element.open));
      assert(await page.locator('[data-event-checklist]').getByText('No final positions saved.', { exact: true }).isVisible());
      const overflow = await page.locator('[data-event-checklist]').evaluate(element => element.scrollWidth > element.clientWidth + 1);
      assert.equal(overflow, false, `${width}px checklist overflow`);
      if (width === 390) await page.screenshot({ path: path.join(fixtureRoot, 'checklist-phone.png'), fullPage: true });
      await page.goto('http://localhost/series-events');
      const copyForm = page.locator('[data-next-leg-form]').first();
      await page.locator('.table-responsive').first().evaluate(element => { element.scrollLeft = element.scrollWidth; });
      assert(await copyForm.locator('button').isVisible());
      page.on('dialog', dialog => dialog.accept());
      await copyForm.evaluate(form => form.onsubmit());
      assert(await copyForm.locator('button').isDisabled());
      assert.equal(await copyForm.evaluate(form => form.onsubmit()), false, 'repeat submit should be blocked');
      await page.evaluate(() => dispatchEvent(new Event('pageshow')));
      assert(await copyForm.locator('button').isEnabled());
      await page.goto('http://localhost/series-coordinators');
      const select = page.locator('#series-coordinators');
      await select.evaluate(element => { element.closest('details').open = true; });
      const box = await select.boundingBox();
      assert(box && box.x >= 0 && box.x + box.width <= width + 1, `${width}px coordinator selector clipped`);
      await page.locator('#ownership-acknowledged').check();
      assert(await page.locator('#ownership-acknowledged').isChecked());
      await page.goto('http://localhost/series-leg-home');
      assert(await page.getByRole('heading', { name: 'Your events in this series' }).isVisible());
      console.log(`PASS ${width}px: assistance, checklist, series controls and coordinator review usable`);
      await page.close();
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
