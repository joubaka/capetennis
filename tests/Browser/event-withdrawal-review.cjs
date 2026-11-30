const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const fixtureRoot = process.env.CT_WITHDRAWAL_QA_DIR || path.join(root, 'storage/framework/testing/withdrawal-review-qa');

async function run() {
  const browser = await chromium.launch(process.env.CT_BROWSER_EXECUTABLE
    ? { executablePath: process.env.CT_BROWSER_EXECUTABLE } : { channel: 'msedge' });
  try {
    for (const width of [320, 390, 768, 1440]) {
      for (const state of ['new', 'history', 'empty']) {
        const html = fs.readFileSync(path.join(fixtureRoot, `${state}.html`), 'utf8');
        const page = await browser.newPage({ viewport: { width, height: 950 }, hasTouch: width < 600 });
        const submissions = [];
        await page.route('**/*', async route => {
          const request = route.request();
          const url = new URL(request.url());
          if (!['localhost', 'ct.test'].includes(url.hostname)) return route.abort();
          if (request.method() === 'POST') {
            submissions.push(new URLSearchParams(request.postData()));
            return route.fulfill({ contentType: 'text/html', body: '<p>Review submitted</p>' });
          }
          if (request.isNavigationRequest()) return route.fulfill({ contentType: 'text/html', body: html });
          const asset = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
          if (asset.startsWith(publicRoot + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) return route.fulfill({ path: asset });
          return route.abort();
        });
        await page.goto('http://localhost/backend/event/1/withdrawal-review');
        await page.evaluate(() => document.fonts.ready);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${state}: horizontal overflow at ${width}px`);
        await page.getByRole('heading', { level: 1 }).waitFor();
        const all = page.getByRole('link', { name: 'All withdrawals', exact: true });
        assert.equal(new URL(await all.getAttribute('href')).searchParams.get('history'), '1');
        await all.focus();
        assert.ok(await all.evaluate(node => document.activeElement === node));
        const submit = page.getByRole('button', { name: /Mark .*seen/ });
        if (state === 'empty') {
          assert.equal(await submit.count(), 0);
          assert.ok(await page.getByText('You have seen all current withdrawals.', { exact: true }).isVisible());
        } else {
          await submit.scrollIntoViewIfNeeded();
          const box = await submit.boundingBox();
          assert.ok(box && box.width > 100 && box.height >= 35, 'Acknowledgement has a usable touch target');
          assert.ok(box.x >= 0 && box.x + box.width <= width + 1, 'Acknowledgement remains within viewport');
          const snapshot = await page.locator('input[name="snapshot"]').inputValue();
          assert.ok(snapshot.length > 30);
          await page.screenshot({ path: path.join(fixtureRoot, `${state}-${width}.png`), fullPage: true });
          await submit.click();
          await page.getByText('Review submitted', { exact: true }).waitFor();
          assert.equal(submissions.length, 1);
          assert.equal(submissions[0].get('snapshot'), snapshot);
          assert.ok(submissions[0].get('_token'));
        }
        console.log(`PASS withdrawal review ${state} at ${width}px`);
        await page.close();
      }
    }
  } finally { await browser.close(); }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
