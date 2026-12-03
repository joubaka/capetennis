/* Fictional server-rendered fixtures from MyTennisFourTabsTest; no live accounts. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const fixtureRoot = path.join(root, 'storage/framework/testing/four-tabs-qa');
const fixture = name => fs.readFileSync(path.join(fixtureRoot, `${name}.html`), 'utf8');

function view(url) {
  if (/\/record\/opponents$/.test(url.pathname)) return 'opponents';
  if (/\/record$/.test(url.pathname)) return 'results';
  if (/\/pathway$/.test(url.pathname)) return 'tournaments';
  if (/\/rating$/.test(url.pathname)) return 'rating';
  const tab = url.searchParams.get('tab');
  return tab === 'activity' ? 'matches' : (tab || 'overview');
}

(async () => {
  const browser = await chromium.launch(process.env.CT_CHROMIUM_PATH
    ? { executablePath: process.env.CT_CHROMIUM_PATH, headless: true }
    : { channel: 'msedge', headless: true });
  const screenshots = path.join(fixtureRoot, 'screenshots');
  fs.mkdirSync(screenshots, { recursive: true });
  try {
    for (const width of [320, 390, 768, 1440]) {
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      await page.addInitScript(() => { navigator.sendBeacon = () => true; }); // Keep audit telemetry local.
      let audience = 'member';
      const errors = [];
      page.on('pageerror', error => errors.push(error.stack || error.message));
      await page.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        assert.equal(request.method(), 'GET', 'Navigation must not mutate data');
        if (!['localhost', 'ct.test'].includes(url.hostname)) return route.abort();
        if (url.pathname.endsWith('/match-reminder')) return route.fulfill({ json: { players: [] } });
        if (url.pathname.endsWith('/live-results')) return route.fulfill({ contentType: 'text/html', body: '<section data-my-tennis-live-results><h2>Recent results</h2></section>' });
        if (url.pathname.startsWith('/my-tennis')) {
          return route.fulfill({ contentType: 'text/html', body: fixture(`${audience}-${view(url)}`) });
        }
        const asset = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
        if (!asset.startsWith(publicRoot + path.sep) || !fs.existsSync(asset) || !fs.statSync(asset).isFile()) return route.abort();
        return route.fulfill({ path: asset });
      });
      const checkNavigation = async (active) => {
        const nav = page.getByRole('navigation', { name: 'My Tennis views', exact: true });
        await nav.waitFor();
        assert.deepEqual(await nav.getByRole('link').allTextContents().then(items => items.map(item => item.replace(/\s+/g, ' ').trim())), ['Overview', 'Matches', 'Rating', 'Tournaments']);
        if (active) await nav.getByRole('link', { name: active, exact: true }).and(nav.locator('[aria-current="page"]')).waitFor();
        const bounds = await nav.getByRole('link').evaluateAll(items => items.map(item => {
          const rect = item.getBoundingClientRect();
          return { x: rect.x, right: rect.right, y: rect.y, height: rect.height };
        }));
        assert.ok(bounds.every(item => item.x >= 0 && item.right <= width + 1 && item.height >= 44), JSON.stringify({ width, bounds }));
        assert.equal(new Set(bounds.map(item => item.y)).size, width < 768 ? 2 : 1);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `Overflow at ${width}`);
        return nav;
      };
      for (const section of ['overview', 'matches', 'results', 'opponents', 'rating', 'tournaments', 'profile']) {
        const routePath = { results: '/my-tennis/players/1/record', opponents: '/my-tennis/players/1/record/opponents', tournaments: '/my-tennis/players/1/pathway' }[section] || `/my-tennis?player=1&tab=${section}`;
        await page.goto(`http://localhost${routePath}`);
        await page.evaluate(() => document.fonts.ready);
        await checkNavigation(['results', 'opponents'].includes(section) ? 'Matches' : section === 'profile' ? null : section[0].toUpperCase() + section.slice(1));
        if (width === 390 || width === 1440) await page.screenshot({ path: path.join(screenshots, `${section}-${width}.png`), fullPage: true });
      }
      // Exercise the actual shared workspace navigation and history, rather than only screenshots.
      await page.goto('http://localhost/my-tennis?player=1&tab=matches');
      for (const label of ['Results', 'Opponents', 'Upcoming & entries']) {
        const sections = page.getByRole('navigation', { name: 'Match views', exact: true });
        await sections.getByRole('link', { name: label, exact: true }).click();
        await sections.getByRole('link', { name: label, exact: true }).and(sections.locator('[aria-current="page"]')).waitFor();
        await checkNavigation('Matches');
      }
      await page.goto('http://localhost/my-tennis?player=1&tab=overview');
      for (const label of ['Matches', 'Rating', 'Tournaments', 'Overview']) {
        const nav = page.getByRole('navigation', { name: 'My Tennis views', exact: true });
        await nav.getByRole('link', { name: label, exact: true }).click();
        await checkNavigation(label);
      }
      await page.goBack();
      await checkNavigation('Tournaments');
      audience = 'non-plus';
      for (const section of ['overview', 'matches']) {
        await page.goto(`http://localhost/my-tennis?player=1&tab=${section}`);
        const nav = page.getByRole('navigation', { name: 'My Tennis views', exact: true });
        assert.equal(await nav.getByRole('link').count(), 4);
        assert.equal(await nav.getByRole('link', { name: /^Matches/ }).getAttribute('data-plus-preview-tab'), null, 'Schedules stay available without Plus');
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
      }
      assert.deepEqual(errors, [], `Browser JavaScript errors at ${width}px: ${JSON.stringify(errors)}`);
      console.log(`PASS four tabs, all views, history and non-Plus schedules at ${width}px`);
      await page.close();
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
