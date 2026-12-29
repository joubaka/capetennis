/* Run after exporting MyTennisDashboardIntegrationTest fixtures with CT_DASHBOARD_QA_HTML=1. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const fixtures = path.join(root, 'storage/framework/testing/dashboard-integration-qa');
const fixture = name => fs.readFileSync(path.join(fixtures, name + '.html'), 'utf8');

async function run() {
  const browser = await chromium.launch(process.env.CT_CHROMIUM_PATH
    ? { executablePath: process.env.CT_CHROMIUM_PATH } : { channel: 'msedge' });
  try {
    for (const width of [320, 1440]) {
      const page = await browser.newPage({ viewport: { width, height: 860 } });
      const requests = [];
      const warmRequests = [];
      const errors = [];
      let failActivity = true;
      let delayRating = true;
      await page.addInitScript(() => {
        const original = window.setTimeout.bind(window);
        window.setTimeout = (callback, delay, ...args) => original(callback, delay === 30000 ? 400 : delay, ...args);
      });
      let finishFailedActivity;
      const failedActivity = new Promise(resolve => { finishFailedActivity = resolve; });
      let finishActivityRetry;
      const activityRetry = new Promise(resolve => { finishActivityRetry = resolve; });
      let documentLoads = 0;
      let ratingFragmentLoads = 0;
      let liveScore = '6–2';
      let liveResultLoads = 0;
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.hostname !== 'localhost') return route.abort();
        if (request.isNavigationRequest()) {
          documentLoads++;
          return route.fulfill({ contentType: 'text/html', body: fixture('ajax-entry') });
        }
        if (request.headers()['x-my-tennis-navigation'] === '1') {
          const tab = url.searchParams.get('tab') || ({
            record: 'record', opponents: 'opponents', pathway: 'pathway', 'event-ratings': 'events',
          })[url.pathname.split('/').pop()];
          assert.ok(tab, url.href);
          if (request.headers().purpose === 'prefetch') warmRequests.push(tab);
          requests.push(tab);
          if (tab === 'rating' && delayRating) {
            delayRating = false;
            await new Promise(resolve => setTimeout(resolve, 650));
          }
          if (tab === 'matches' && failActivity) {
            failActivity = false;
            await failedActivity;
            return route.fulfill({ status: 503 });
          }
          if (tab === 'matches') await activityRetry;
          return route.fulfill({ contentType: 'text/html', body: tab === 'record' ? fixture('ajax-record').replace('No completed scores have been posted for this player in the past seven days.', liveScore) : fixture('ajax-' + (tab === 'matches' ? 'activity' : tab)) });
        }
        if (url.pathname.endsWith('/rating') && request.headers()['x-requested-with'] === 'XMLHttpRequest') {
          ratingFragmentLoads++;
          return route.fulfill({ contentType: 'text/html', body: fixture('rating-fragment') });
        }
        if (url.pathname.endsWith('/live-results')) {
          liveResultLoads++;
          return route.fulfill({contentType: 'text/html', body:
            `<section data-my-tennis-live-results="${url.pathname}"><h2>Recent results</h2><p>${liveScore}</p></section>`});
        }
        if (url.pathname.endsWith('/match-reminder')) return route.fulfill({ json: { players: [] } });
        const asset = path.resolve(publicRoot, '.' + url.pathname);
        if (!asset.startsWith(publicRoot + path.sep) || !fs.existsSync(asset) || !fs.statSync(asset).isFile()) return route.abort();
        return route.fulfill({ path: asset });
      });
      await page.goto('http://localhost/my-tennis?player=1&tab=profile');
      const workspace = page.locator('[data-my-tennis-workspace]');
      const nav = workspace.getByRole('navigation', { name: 'My Tennis views' });
      let navigationBounds;
      const assertAligned = async (tabs, count, rows) => {
        const bounds = await tabs.evaluateAll(elements => elements.map(element => {
          const { x, y, width, height } = element.getBoundingClientRect();
          return { x, y, width, height };
        }));
        assert.equal(bounds.length, count);
        assert.equal(new Set(bounds.map(tab => tab.y)).size, rows);
        assert.ok(bounds.every(tab => Math.abs(tab.width - bounds[0].width) < 1
          && Math.abs(tab.height - bounds[0].height) < 1 && tab.height >= 44
          && tab.x >= 0 && tab.x + tab.width <= width), JSON.stringify({ width, bounds }));
      };
      const matchNav = workspace.getByRole('navigation', {name: 'Match views'});
      const active = async name => {
        if (['Results', 'Opponents'].includes(name)) {
          await matchNav.getByRole('link', { name, exact: true }).and(matchNav.locator('[aria-current=page]')).waitFor();
          name = 'Matches';
        }
        await nav.getByRole('link', { name, exact: true }).and(nav.locator('[aria-current=page]')).waitFor();
        await assertAligned(nav.getByRole('link'), 4, width < 768 ? 2 : 1);
        const bounds = await nav.evaluate(element => {
          const { x, y, width, height } = element.getBoundingClientRect();
          return { x: x + window.scrollX, y: y + window.scrollY, width, height };
        });
        if (navigationBounds && !['x', 'y', 'width', 'height'].every(key => Math.abs(bounds[key] - navigationBounds[key]) < 1)) {
          const tabs = await nav.getByRole('link').evaluateAll(links => links.map(link => {
            const style = getComputedStyle(link);
            return [link.textContent.trim(), style.fontSize, style.lineHeight, style.padding, style.whiteSpace];
          }));
          assert.fail(JSON.stringify({ width, name, bounds, navigationBounds, tabs }));
        }
        navigationBounds = bounds;
      };
      await active('Overview');
      assert.deepEqual(warmRequests, []);
      await nav.getByRole('link', { name: 'Rating', exact: true }).click();
      await workspace.getByText('The request took too long.', { exact: false }).waitFor();
      assert.equal(await workspace.getAttribute('aria-busy'), null);
      assert.equal(await workspace.locator('[data-my-tennis-tab-spinner]').count(), 0);
      await workspace.getByRole('link', { name: 'Open full page' }).waitFor();
      await active('Overview');
      await workspace.getByRole('button', { name: 'Try again' }).click();
      await active('Rating');
      await workspace.getByRole('link', { name: 'Edit profile', exact: true }).click();
      await active('Overview');
      const activityTab = nav.getByRole('link', { name: 'Matches', exact: true });
      const activitySpinner = activityTab.locator('[data-my-tennis-tab-spinner]');
      await activityTab.click();
      assert.equal(await activityTab.getAttribute('data-my-tennis-tab-pending'), '');
      await activitySpinner.waitFor();
      assert.equal(await workspace.getAttribute('aria-busy'), 'true');
      assert.equal(await activityTab.getAttribute('aria-current'), null);
      finishFailedActivity();
      await activitySpinner.waitFor({ state: 'detached' });
      await workspace.getByRole('button', { name: 'Try again' }).click();
      await activitySpinner.waitFor();
      finishActivityRetry();
      await active('Matches');
      await activitySpinner.waitFor({ state: 'detached' });
      assert.equal(await workspace.getAttribute('aria-busy'), null);
      await workspace.getByRole('button', { name: 'Match reminders', exact: true }).click();
      const reminder = page.locator('#match-reminder');
      await reminder.getByText('No published, unfinished matches', { exact: false }).waitFor();
      await reminder.getByRole('button', { name: 'Close', exact: true }).last().click();
      await reminder.waitFor({ state: 'hidden' });
      for (const name of ['Rating', 'Matches', 'Results', 'Opponents', 'Tournaments']) {
        await (['Results', 'Opponents'].includes(name) ? matchNav : nav).getByRole('link', { name, exact: true }).click();
        await active(name);
        if (name === 'Results') {
          const live = workspace.locator('[data-my-tennis-live-results]');
          await live.getByRole('heading', {name: 'Latest results', exact: true}).waitFor();
          await page.waitForTimeout(100);
          assert.equal(liveResultLoads, 0, 'Fresh Results already contain live data; do not immediately request it again');
          liveScore = '7–5';
          await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
          await live.getByText('7–5', {exact: true}).waitFor();
          const chart = workspace.getByRole('region', { name: 'Match activity', exact: true });
          await chart.getByText('Monthly counts and match links').click();
          const october = chart.getByRole('link', { name: 'Oct 2026', exact: true });
          assert.match(await october.getAttribute('href'), /record_month=2026-10#match-results$/);
          assert.equal(await chart.evaluate(node => node.scrollWidth <= node.clientWidth + 1), true);
        }
        if (name === 'Opponents') {
          const before = liveResultLoads;
          await matchNav.getByRole('link', {name: 'Results', exact: true}).click();
          await active('Results');
          await workspace.locator('[data-my-tennis-live-results]').getByText('7–5', {exact: true}).waitFor();
          assert.equal(liveResultLoads, before, 'Fresh match subviews already include server scores');
          await matchNav.getByRole('link', {name: 'Opponents', exact: true}).click();
          await active('Opponents');
        }
        if (name === 'Rating') {
          await workspace.getByRole('heading', { name: 'Player rating', exact: true }).waitFor();
          await workspace.locator('.ctr-section-tabs .nav-link').first().waitFor();
          await assertAligned(workspace.locator('.ctr-section-tabs .nav-link'), 3, 1);
          await workspace.getByRole('link', { name: 'Past-event ratings', exact: true }).last().click();
          await workspace.getByRole('heading', { name: 'Past-event ratings', exact: false }).waitFor();
        }
      }
      await page.goBack();
      await active('Opponents');
      await page.goForward();
      await active('Tournaments');
      const levels = workspace.getByRole('region', { name: 'Explore the tennis pathway' });
      await levels.locator('[data-pathway-snapshot]').waitFor({ state: 'visible' });
      assert.equal(await levels.locator('[data-pathway-snapshot] summary').count(), 5);
      await workspace.getByRole('link', { name: 'Edit profile' }).click();
      await active('Overview');
      await nav.getByRole('link', { name: 'Matches', exact: true }).click();
      await active('Matches');
      await workspace.getByRole('link', { name: 'Edit profile' }).click();
      await active('Overview');
      await workspace.getByRole('link', { name: 'Manage players', exact: true }).click();
      await workspace.getByRole('heading', { name: 'Manage player profiles' }).waitFor();
      await workspace.getByRole('button', { name: 'Link a player' }).click();
      await workspace.locator('#link-player-panel.show').waitFor();
      assert.equal(documentLoads, 1);
      assert.equal(ratingFragmentLoads, 0);
      assert.deepEqual(warmRequests, []);
      assert.deepEqual(requests, ['rating', 'rating', 'profile', 'matches', 'matches', 'events', 'record', 'opponents', 'record', 'opponents', 'pathway', 'opponents', 'profile', 'profile', 'manage']);
      await workspace.evaluate(element => element.dispatchEvent(new CustomEvent('my-tennis:invalidate', {bubbles: true})));
      await nav.getByRole('link', { name: 'Rating', exact: true }).click();
      await active('Rating');
      assert.deepEqual(requests, ['rating', 'rating', 'profile', 'matches', 'matches', 'events', 'record', 'opponents', 'record', 'opponents', 'pathway', 'opponents', 'profile', 'profile', 'manage', 'rating']);
      assert.deepEqual(errors, []);
      await page.close();
    }
  } finally {
    await browser.close();
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
