/* HTTP-rendered synthetic payer history with actual local styles; no live payments. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '../..');
const fixtureRoot = path.join(root, 'storage/framework/testing');
const publicRoot = path.join(root, 'public');

(async () => {
  const fixtures = (process.argv.includes('--orders-only') ? ['orders'] : ['orders', 'monthly-orders']).map(name => {
    const file = path.join(fixtureRoot, `player-plus-${name}.html`);
    assert.ok(fs.existsSync(file), `Generate fresh CT_PLUS_QA_HTML=1 fixture: ${file}`);
    return { name, html: fs.readFileSync(file, 'utf8').replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, '') };
  });
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  try {
    const page = await browser.newPage();
    const styles = new Set();
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      const target = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
      if (!['localhost', '127.0.0.1'].includes(url.hostname) || !target.startsWith(publicRoot + path.sep)
        || !fs.existsSync(target) || !fs.statSync(target).isFile()) return route.abort();
      if (target.endsWith('.css')) styles.add(target);
      return route.fulfill({ path: target });
    });
    for (const width of [320, 390, 768, 1440]) {
      await page.setViewportSize({ width, height: 1000 });
      for (const { name, html } of fixtures) {
        await page.setContent(html, { waitUntil: 'networkidle' });
        const content = page.locator('.pp-journey').first();
        assert.equal(await content.isVisible(), true);
        if (name === 'monthly-orders') assert.match(await content.innerText(), /Payment completed/);
        assert.ok(await content.locator('.pp-order-row').count());
        const issues = await content.evaluate(el => [...el.querySelectorAll('h1,h2,p,.pp-order-row,select,button')]
          .filter(node => { const b = node.getBoundingClientRect(); return b.width && b.height && (b.left < -1 || b.right > innerWidth + 1); })
          .map(node => node.tagName + ': ' + node.textContent.trim().slice(0, 60)));
        assert.deepEqual(issues, [], `${name} ${width}px containment`);
        const button = content.locator('.ct-workspace-player-selector button');
        if (name === 'orders') {
        assert.equal(await button.count(), 1, 'linked player selector rendered');
        const metrics = await button.evaluate(el => ({ height: el.getBoundingClientRect().height,
          width: el.getBoundingClientRect().width, whiteSpace: getComputedStyle(el).whiteSpace,
          overflowWrap: getComputedStyle(el).overflowWrap, client: el.clientWidth, scroll: el.scrollWidth }));
        assert.equal(metrics.whiteSpace, 'nowrap', `${width}px View stays on one line`);
        assert.equal(metrics.overflowWrap, 'normal');
        assert.ok(metrics.height >= 44 && metrics.width >= 44, 'touch target');
        assert.ok(metrics.scroll <= metrics.client, 'button text fits');
        }
        for (const link of await content.locator('.pp-order-row').all()) assert.ok(await link.getAttribute('href'));
        if (name === 'monthly-orders') assert.match(await content.innerText(), /cancel renewal|stopping automatic renewal/);
        if (width === 320 || width === 1440) await content.screenshot({ path: path.join(fixtureRoot, `player-plus-${name}-review-${width}.png`) });
      }
      console.log(`PASS ${width}px: payer history, renewal labels, selector text and containment`);
    }
    assert.ok([...styles].some(file => file.endsWith('player-workspace.css')), 'actual workspace stylesheet loaded');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
