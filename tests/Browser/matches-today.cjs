// Export the actual authenticated shared-header page with CT_MATCHES_TODAY_QA_HTML=1 first.
// Fictional matches only; all requests are intercepted and no application server is contacted.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const pub = path.join(root, 'public');
const out = path.join(root, 'storage/framework/testing/matches-today');
const pageFile = path.join(out, 'page.html');
assert(fs.existsSync(pageFile), 'Export the real MatchesTodayTest page.html fixture first.');
const html = fs.readFileSync(pageFile, 'utf8');
const account = Number(html.match(/data-matches-today-endpoint="[^"]+"\s+data-account-id="(\d+)"/)[1]);
const endpoint = new URL(html.match(/data-matches-today-endpoint="([^"]+)"/)[1], 'http://localhost').pathname;
const clone = value => JSON.parse(JSON.stringify(value));
const contrast = (foreground, background) => {
  const luminance = value => value.match(/[\d.]+/g).slice(0, 3).map(Number).map(channel => {
    channel /= 255;
    return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
  }).reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
  const left = luminance(foreground), right = luminance(background);
  return (Math.max(left, right) + 0.05) / (Math.min(left, right) + 0.05);
};
const match = (id, status, ahead, venue) => ({key: `individual:${id}`, fixture_id: id,
  event: 'Fictional Primary Trials', draw: 'Under 11 Boys', participants: ['Alexandria Fictional-Double-Surname', 'Opponent Example'],
  time: '09:00', scheduled_at: '2026-12-05 09:00:00', venue, url: `/fixtures/99001#fixture-${id}`,
  status, ahead, status_label: ahead == null ? 'Scheduled' : `${ahead} matches until you’re on`, alert_token: null});
const initial = {day: '2026-12-05', account_id: account, limited: false, players: [
  {id: 11, name: 'Daniel Fictional', matches: [match(101, 'waiting', 3, 'Bloemhof')]},
  {id: 12, name: 'Emma Fictional', matches: [match(102, 'waiting', 5, 'Paul Roos Gimnasium')]},
  {id: 13, name: 'Luke Fictional', matches: [match(103, 'scheduled', null, 'Van der Stel Tennis Club')]},
]};
fs.mkdirSync(out, {recursive: true});
const report = [];

(async () => {
  const browser = await chromium.launch(process.env.CT_CHROMIUM_PATH ? {executablePath: process.env.CT_CHROMIUM_PATH} : {channel: 'msedge'});
  try {
    const onlyScores = process.env.CT_MATCHES_TODAY_SCORES_ONLY === '1';
    const onlyOutcomes = process.env.CT_MATCHES_TODAY_OUTCOMES_ONLY === '1';
    const cases = onlyOutcomes || onlyScores || process.env.CT_MATCHES_TODAY_ESTIMATE_ONLY === '1' || process.env.CT_MATCHES_TODAY_PRESENTATION_ONLY === '1' || process.env.CT_MATCHES_TODAY_REMINDER_ONLY === '1' || process.env.CT_MATCHES_TODAY_IFRAME_ONLY === '1' ? [] : [
      ...(process.env.CT_MATCHES_TODAY_EXTRA_ONLY === '1' ? [] : [320, 390, 768, 1440].map(width => ({width, standalone: false}))),
      {width: 320, standalone: true}, {width: 390, standalone: true},
    ];
    for (const {width, standalone} of cases) {
      const suffix = `${width}${standalone ? '-standalone' : ''}`;
      const context = await browser.newContext({viewport: {width, height: 860}});
      const page = await context.newPage();
      let payload = clone(initial), statusCode = 200, requests = 0, fail = false;
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.addInitScript(standaloneLayout => {
        if (standaloneLayout) Object.defineProperty(navigator, 'standalone', {get: () => true, configurable: true});
        const original = window.setTimeout.bind(window);
        window.setTimeout = (callback, delay, ...args) => original(callback, [10000, 60000].includes(delay) ? 300 : delay, ...args);
      }, standalone);
      await page.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        if (url.pathname === endpoint) {
          requests++;
          assert.equal(request.headers().accept, 'application/json');
          if (fail) return route.fulfill({status: 503, body: ''});
          return route.fulfill({status: statusCode, json: payload});
        }
        if (request.isNavigationRequest()) return route.fulfill({contentType: 'text/html', body: html});
        if (url.pathname.endsWith('/match-reminder') || url.pathname.endsWith('/announcement-inbox')) return route.fulfill({json: {players: [], announcements: []}});
        const asset = path.resolve(pub, '.' + decodeURIComponent(url.pathname));
        if (asset.startsWith(pub + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) return route.fulfill({path: asset});
        return route.fulfill({status: 204, body: ''});
      });
      await page.goto('http://localhost/matches-today-qa', {waitUntil: 'load'});
      const button = page.locator('[data-matches-today-open]').first();
      const modal = page.locator('#matches-today');
      const call = modal.locator('[data-matches-today-call]');
      await button.waitFor({state: 'visible'});
      const bounds = await button.boundingBox();
      const profile = await page.locator('#account-menu-toggle').boundingBox();
      if (standalone) {
        assert(await page.locator('html').evaluate(node => node.classList.contains('ct-app-standalone')), 'Real standalone navigation class is active');
        await page.getByRole('button', {name: 'Go back', exact: true}).waitFor({state: 'visible'});
        await page.getByRole('button', {name: 'Refresh page', exact: true}).waitFor({state: 'visible'});
      }
      assert(bounds && bounds.x >= 0 && bounds.x + bounds.width <= width && bounds.height >= 44, JSON.stringify({width, bounds}));
      assert(profile && bounds.x >= profile.x + profile.width - 2, 'Matches today is immediately to the right of the profile');
      assert(await button.evaluate(node => node.classList.contains('btn-primary')), 'Matches today uses the blue primary button');
      await page.screenshot({path: path.join(out, `header-${suffix}.png`)});
      if (width === 390 && !standalone) await page.locator('#layout-navbar').screenshot({path: path.join(out, 'header-right-390.png')});
      const layout = await page.evaluate(() => ({viewport: innerWidth, scrollWidth: document.documentElement.scrollWidth,
        controls: [...document.querySelectorAll('#layout-navbar button, #layout-navbar .mobile-horizontal-menu-toggle')].filter(node => node.getClientRects().length).map(node => {
          const bounds = node.getBoundingClientRect(); return {name: node.getAttribute('aria-label') || node.textContent.trim(), x: bounds.x, width: bounds.width, right: bounds.right};
        })}));
      fs.writeFileSync(path.join(out, `header-${suffix}.json`), JSON.stringify(layout, null, 2));
      assert(layout.scrollWidth <= width + 1, `No page horizontal overflow at ${suffix}: ${JSON.stringify(layout)}`);
      await button.click();
      await modal.waitFor({state: 'visible'});
      await page.waitForFunction(() => getComputedStyle(document.getElementById('matches-today')).opacity === '1');
      assert.equal(await modal.locator('.matches-today-player').count(), 3);
      assert.match(await modal.innerText(), /3 matches until you’re on/);
      assert.match(await modal.innerText(), /5 matches until you’re on/);
      assert.match(await modal.innerText(), /Scheduled/);
      assert.equal(await modal.getByRole('link', {name: 'View draw'}).count(), 3);
      assert(!await call.isVisible(), 'Waiting matches do not automatically call players onto court');
      const dialogBounds = await modal.locator('.modal-dialog').boundingBox();
      assert(dialogBounds && dialogBounds.x >= 0 && dialogBounds.x + dialogBounds.width <= width, JSON.stringify({width, dialogBounds}));
      await page.screenshot({path: path.join(out, `players-${suffix}.png`)});
      payload.players[0].matches[0].ahead = 2;
      payload.players[0].matches[0].status_label = '2 matches until you’re on';
      await modal.getByText('2 matches until you’re on', {exact: true}).waitFor();
      const cleanClose = async () => {
        await page.waitForFunction(() => document.getElementById('matches-today').classList.contains('show') && getComputedStyle(document.getElementById('matches-today')).opacity === '1');
        await modal.getByRole('button', {name: 'Close matches today', exact: true}).click();
        await modal.waitFor({state: 'hidden'});
        await page.waitForFunction(() => !document.body.classList.contains('modal-open') && !document.querySelector('.modal-backdrop') && document.body.style.overflow !== 'hidden');
        assert.equal(await page.locator('.modal-backdrop').count(), 0);
      };
      await cleanClose();
      await page.waitForTimeout(450);
      assert(!await modal.isVisible(), 'Polling does not reopen a dismissed waiting popup');
      payload.players[0].matches[0].ahead = 0;
      payload.players[0].matches[0].status = 'next';
      payload.players[0].matches[0].status_label = 'Ready to play';
      await button.click();
      await modal.getByText('Ready to play', {exact: true}).waitFor();
      if (width === 390 && !standalone) {
        await page.waitForFunction(() => getComputedStyle(document.getElementById('matches-today')).opacity === '1');
        await page.screenshot({path: path.join(out, 'ready-to-play-390.png')});
      }
      await cleanClose();

      // The first real on-court action calls this player once, independent of manual dismissal.
      Object.assign(payload.players[0].matches[0], {status: 'on_court', ahead: null, status_label: 'On court', alert_token: '2026-12-05.individual-101.start-1'});
      await call.waitFor({state: 'visible'});
      assert.match(await call.innerText(), /Daniel Fictional, it’s your turn to go on court!/);
      await page.screenshot({path: path.join(out, `called-${suffix}.png`)});
      await cleanClose();
      await page.waitForTimeout(650);
      assert(!await modal.isVisible(), 'An acknowledged call is not repeated by polling');
      await page.reload({waitUntil: 'load'});
      await button.waitFor({state: 'visible'});
      await page.waitForTimeout(400);
      assert(!await modal.isVisible(), 'A call remains acknowledged after navigating/reloading');

      // Revalidate after another app modal closes, rather than stacking backdrops.
      await page.evaluate(() => {
        const other = document.createElement('div');
        other.id = 'other-qa-modal'; other.className = 'modal fade'; other.tabIndex = -1;
        other.innerHTML = '<div class="modal-dialog"><div class="modal-content"><button data-bs-dismiss="modal">Close other</button></div></div>';
        document.body.append(other); new bootstrap.Modal(other).show();
      });
      await page.waitForFunction(() => getComputedStyle(document.getElementById('other-qa-modal')).opacity === '1');
      Object.assign(payload.players[1].matches[0], {status: 'on_court', ahead: null, status_label: 'On court', alert_token: '2026-12-05.individual-102.start-1'});
      await page.waitForTimeout(600);
      assert(!await modal.isVisible(), 'Existing app modals block the incoming call popup');
      assert.equal(await page.locator('.modal-backdrop').count(), 1);
      await page.getByRole('button', {name: 'Close other', exact: true}).click();
      await call.waitFor({state: 'visible'});
      await page.waitForFunction(() => getComputedStyle(document.getElementById('matches-today')).opacity === '1');
      assert.match(await call.innerText(), /Emma Fictional/);
      assert.equal(await page.locator('.modal-backdrop').count(), 1);
      Object.assign(payload.players[1].matches[0], {status: 'completed', status_label: 'Completed', alert_token: null});
      await page.waitForTimeout(500);
      assert(!await call.isVisible(), 'A completed called match is removed even when another linked player remains on court');
      await cleanClose();

      await button.click();
      fail = true;
      await modal.getByText('Updates paused. Reconnecting…', {exact: true}).waitFor();
      assert(!/\d+ matches until/.test(await modal.innerText()), 'Failed polling does not leave a plausible stale queue count');
      fail = false;
      await modal.getByText('Completed', {exact: true}).waitFor();
      // A call arriving during this modal's closing animation must not be lost.
      Object.assign(payload.players[2].matches[0], {status: 'on_court', status_label: 'On court', alert_token: '2026-12-05.individual-103.start-1'});
      await page.evaluate(() => {
        document.querySelector('#matches-today [aria-label="Close matches today"]').click();
        window.dispatchEvent(new Event('online'));
      });
      await call.waitFor({state: 'visible'});
      await page.waitForFunction(() => document.getElementById('matches-today').classList.contains('show') && getComputedStyle(document.getElementById('matches-today')).opacity === '1');
      assert.match(await call.innerText(), /Luke Fictional/);
      await cleanClose();
      statusCode = 401;
      await button.waitFor({state: 'hidden'});
      await modal.waitFor({state: 'hidden'});
      assert.equal(await modal.locator('.matches-today-player').count(), 0, 'Authentication loss clears personal data');
      await page.waitForFunction(() => !document.body.classList.contains('modal-open') && !document.querySelector('.modal-backdrop'));
      // In particular, auth loss while Bootstrap is opening must not strand a modal/backdrop.
      statusCode = 200;
      await page.reload({waitUntil: 'load'});
      await button.waitFor({state: 'visible'});
      statusCode = 401;
      await button.click();
      await button.waitFor({state: 'hidden'});
      await modal.waitFor({state: 'hidden'});
      await page.waitForFunction(() => !document.body.classList.contains('modal-open') && !document.querySelector('.modal-backdrop'));
      assert.deepEqual(errors, []);
      report.push({viewport: width, standaloneLayout: standalone, players: 3, header: bounds, requests, checks: ['queue update', 'manual close', 'once per device', 'modal stacking', 'completed call removal', 'offline/error fallback', 'auth loss', 'close/call race', 'open/auth-loss race']});
      await context.close();
    }
    // Real legacy weekly-reminder asset: its delayed login read must not stack over the new call.
    if (!onlyOutcomes && !onlyScores && process.env.CT_MATCHES_TODAY_ESTIMATE_ONLY !== '1' && process.env.CT_MATCHES_TODAY_IFRAME_ONLY !== '1' && process.env.CT_MATCHES_TODAY_PRESENTATION_ONLY !== '1') {
      const context = await browser.newContext({viewport: {width: 390, height: 860}});
      const page = await context.newPage();
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      const payload = clone(initial);
      Object.assign(payload.players[0].matches[0], {status: 'on_court', ahead: null, status_label: 'On court', alert_token: '2026-12-05.individual-101.start-1'});
      const reminder = {day: '2026-12-05', players: [{name: 'Daniel Fictional', matches: [{
        label: 'Your match', date: 'Sat 5 Dec', time: '09:00', scheduled_at: '2026-12-05 09:00:00',
        participants: ['Daniel Fictional', 'Opponent Example'], event: 'Fictional Trials', draw: 'Under 11', venue: 'Bloemhof', url: '/fixtures/99001',
      }]}]};
      const reminderHtml = html.replace(/data-auto-open="0"/, 'data-auto-open="1"');
      assert.notEqual(reminderHtml, html, 'Actual weekly login reminder is enabled for this collision test');
      let releaseReminder;
      const delayedReminder = new Promise(resolve => { releaseReminder = resolve; });
      let reminderReads = 0;
      await page.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        if (url.pathname === endpoint) return route.fulfill({json: payload});
        if (url.pathname.endsWith('/match-reminder')) {
          reminderReads++;
          if (reminderReads === 1) await delayedReminder;
          return route.fulfill({json: reminder});
        }
        if (request.isNavigationRequest()) return route.fulfill({contentType: 'text/html', body: reminderHtml});
        const asset = path.resolve(pub, '.' + decodeURIComponent(url.pathname));
        if (asset.startsWith(pub + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) return route.fulfill({path: asset});
        return route.fulfill({status: 204, body: ''});
      });
      await page.goto('http://localhost/matches-today-reminder-qa', {waitUntil: 'load'});
      const modal = page.locator('#matches-today'), weekly = page.locator('#match-reminder');
      await modal.locator('[data-matches-today-call]').waitFor({state: 'visible'});
      await page.waitForFunction(() => getComputedStyle(document.getElementById('matches-today')).opacity === '1');
      releaseReminder();
      await weekly.locator('[data-reminder-players]').getByText('Daniel Fictional', {exact: true}).waitFor({state: 'attached'});
      await page.waitForTimeout(400);
      assert(!await weekly.isVisible(), 'Late automatic weekly reminder does not stack over the on-court call');
      assert.equal(await page.locator('.modal.show').count(), 1);
      assert.equal(await page.locator('.modal-backdrop').count(), 1);
      await modal.getByRole('button', {name: 'Close matches today', exact: true}).click();
      await modal.waitFor({state: 'hidden'});
      // The deferred weekly reminder performs a fresh read and then opens normally.
      await weekly.waitFor({state: 'visible'});
      await page.waitForFunction(() => getComputedStyle(document.getElementById('match-reminder')).opacity === '1');
      assert(reminderReads >= 2, 'Deferred reminder revalidates instead of presenting its stale response');
      assert.equal(await page.locator('.modal-backdrop').count(), 1);
      await weekly.getByRole('button', {name: 'Close reminder', exact: true}).click();
      await weekly.waitFor({state: 'hidden'});
      await page.waitForFunction(() => !document.body.classList.contains('modal-open') && !document.querySelector('.modal-backdrop'));
      assert.deepEqual(errors, []);
      report.push({viewport: 390, checks: ['actual weekly reminder delayed read', 'fresh deferred reminder', 'single backdrop', 'clean final close']});
      await context.close();
    }
    if (!onlyOutcomes && !onlyScores && process.env.CT_MATCHES_TODAY_ESTIMATE_ONLY !== '1' && process.env.CT_MATCHES_TODAY_REMINDER_ONLY !== '1' && process.env.CT_MATCHES_TODAY_PRESENTATION_ONLY !== '1') {
      const context = await browser.newContext({viewport: {width: 390, height: 860}});
      const page = await context.newPage();
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      let personalRequests = 0;
      const payload = clone(initial);
      Object.assign(payload.players[0].matches[0], {status: 'on_court', status_label: 'On court', alert_token: '2026-12-05.individual-101.start-1'});
      await page.route('**/*', route => {
        const request = route.request(), url = new URL(request.url());
        if (url.pathname === '/iframe-owner') return route.fulfill({contentType: 'text/html', body: '<!doctype html><iframe id="draw-frame" src="/draw-embed?scoring_embed=1" width="370" height="800"></iframe>'});
        if (url.pathname === endpoint) { personalRequests++; return route.fulfill({json: payload}); }
        if (request.isNavigationRequest()) return route.fulfill({contentType: 'text/html', body: html.replace('</head>', '<link rel="stylesheet" href="/css/scoring-draw-embed.css"></head>')});
        const asset = path.resolve(pub, '.' + decodeURIComponent(url.pathname));
        if (asset.startsWith(pub + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) return route.fulfill({path: asset});
        return route.fulfill({status: 204, body: ''});
      });
      await page.goto('http://localhost/iframe-owner', {waitUntil: 'load'});
      const frame = page.frameLocator('#draw-frame');
      await frame.locator('#matches-today').waitFor({state: 'attached'});
      await page.waitForTimeout(400);
      assert.equal(personalRequests, 0, 'Embedded scorer draw does not poll or duplicate the parent account notification');
      assert(!await frame.locator('#matches-today').isVisible());
      assert.equal(await frame.locator('.modal-backdrop').count(), 0);
      assert.deepEqual(errors, []);
      report.push({viewport: 390, checks: ['embedded draw suppresses personal poll', 'no iframe on-court duplicate', 'no iframe backdrop']});
      await context.close();
    }
    if (!onlyOutcomes && !onlyScores && process.env.CT_MATCHES_TODAY_ESTIMATE_ONLY !== '1' && process.env.CT_MATCHES_TODAY_REMINDER_ONLY !== '1' && process.env.CT_MATCHES_TODAY_IFRAME_ONLY !== '1') {
      for (const width of [320, 390, 1440]) {
        const context = await browser.newContext({viewport: {width, height: 860}});
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const payload = clone(initial);
        const addMatch = (id, status, ahead, time, player, venue = 'Bloemhof') => ({...match(id, status, ahead, venue),
          participants: [player, 'Opponent Example'], time, scheduled_at: `2026-12-05 ${time}:00`,
          status_label: status === 'on_court' ? 'On court' : status === 'next' ? 'Ready to play'
            : status === 'completed' ? 'Completed' : status === 'scheduled' ? 'Scheduled · live queue unavailable' : `${ahead} matches until you’re on`,
          alert_token: status === 'on_court' ? '2026-12-05.individual-201.11' : null});
        payload.players[0].matches = [addMatch(200, 'completed', null, '08:00', 'Daniel Fictional'),
          addMatch(201, 'on_court', null, '10:00', 'Daniel Fictional'), addMatch(202, 'waiting', 2, '12:00', 'Daniel Fictional')];
        payload.players[1].matches = [addMatch(203, 'scheduled', null, '08:30', 'Emma Fictional', 'Paul Roos Gimnasium'),
          addMatch(204, 'next', 0, '11:00', 'Emma Fictional')];
        let fail = false;
        await page.addInitScript(({account, token}) => {
          localStorage.setItem(`ct.matches-today.called.${account}.${token}`, '1');
          const original = window.setTimeout.bind(window);
          window.setTimeout = (callback, delay, ...args) => original(callback, [10000, 60000].includes(delay) ? 300 : delay, ...args);
        }, {account, token: '2026-12-05.individual-201.11'});
        await page.route('**/*', route => {
          const request = route.request(), url = new URL(request.url());
          if (url.pathname === endpoint) return route.fulfill(fail ? {status: 503, body: ''} : {json: payload});
          if (request.isNavigationRequest()) return route.fulfill({contentType: 'text/html', body: html});
          const asset = path.resolve(pub, '.' + decodeURIComponent(url.pathname));
          if (asset.startsWith(pub + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) return route.fulfill({path: asset});
          return route.fulfill({status: 204, body: ''});
        });
        await page.goto('http://localhost/matches-today-status-qa', {waitUntil: 'load'});
        const button = page.locator('[data-matches-today-open]'), modal = page.locator('#matches-today');
        await button.waitFor({state: 'visible'});
        await button.click();
        await page.waitForFunction(() => getComputedStyle(document.getElementById('matches-today')).opacity === '1');
        const sections = modal.locator('.matches-today-player');
        assert.equal(await sections.count(), 3);
        assert.deepEqual(await sections.nth(0).locator('article').evaluateAll(nodes => nodes.map(node => node.dataset.matchStatus)), ['on_court', 'waiting', 'completed']);
        assert.deepEqual(await sections.nth(1).locator('article').evaluateAll(nodes => nodes.map(node => node.dataset.matchStatus)), ['next', 'scheduled']);
        const styleEvidence = await modal.locator('.matches-today-match').evaluateAll(cards => cards.map(card => {
          const badge = card.querySelector('.matches-today-state'), status = card.querySelector('.matches-today-status');
          const badgeStyle = getComputedStyle(badge), cardStyle = getComputedStyle(card);
          return {status: card.dataset.matchStatus, text: status.textContent, foreground: getComputedStyle(status).color,
            background: badgeStyle.backgroundColor, accent: cardStyle.borderLeftColor,
            iconHidden: card.querySelector('.matches-today-state-icon').getAttribute('aria-hidden')};
        }));
        assert.deepEqual([...new Set(styleEvidence.map(row => row.status))].sort(), ['completed', 'next', 'on_court', 'scheduled', 'waiting']);
        for (const row of styleEvidence) {
          assert(row.text.trim(), 'Every colour has an explicit text status');
          assert.equal(row.iconHidden, 'true', 'Decorative status icons do not duplicate spoken status');
          row.contrast = contrast(row.foreground, row.background);
          assert(row.contrast >= 4.5, JSON.stringify({width, ...row}));
        }
        const onCourtStyle = styleEvidence.find(row => row.status === 'on_court');
        const waitingStyle = styleEvidence.find(row => row.status === 'waiting');
        const completedStyle = styleEvidence.find(row => row.status === 'completed');
        assert.notEqual(onCourtStyle.accent, waitingStyle.accent, 'On court and coming up have distinct colour accents');
        assert.notEqual(onCourtStyle.background, completedStyle.background, 'Completed matches do not look currently on court');
        await sections.nth(0).locator('[data-match-status="waiting"]').getByText('Coming up', {exact: true}).waitFor({state: 'attached'});
        assert(await modal.locator('.modal-body').evaluate(node => node.scrollWidth <= node.clientWidth + 1), `No popup horizontal clipping at ${width}`);
        await page.screenshot({path: path.join(out, `status-colours-${width}.png`)});
        await sections.nth(0).locator('[data-match-status="completed"]').scrollIntoViewIfNeeded();
        await page.screenshot({path: path.join(out, `status-completed-${width}.png`)});
        await sections.nth(1).locator('[data-match-status="next"]').scrollIntoViewIfNeeded();
        await page.screenshot({path: path.join(out, `status-ready-${width}.png`)});
        fail = true;
        await modal.getByText('Updates paused. Reconnecting…', {exact: true}).waitFor();
        assert.deepEqual(await modal.locator('article').evaluateAll(nodes => [...new Set(nodes.map(node => node.dataset.matchStatus))]), ['paused']);
        const pausedColours = await modal.locator('.matches-today-state').evaluateAll(nodes => [...new Set(nodes.map(node => {
          const style = getComputedStyle(node); return `${style.color}/${style.backgroundColor}`;
        }))]);
        assert.equal(pausedColours.length, 1, 'Failed polling neutralizes every previously coloured status');
        assert(!await modal.locator('.matches-today-eyebrow').first().isVisible(), 'Paused rows no longer say coming up');
        assert(!/\d+ matches until|Ready to play|On court/.test(await modal.locator('[data-matches-today-list]').innerText()), 'No stale coloured status claims remain after failure');
        fail = false;
        await modal.locator('[data-match-status="on_court"]').waitFor({state: 'attached'});
        await modal.getByRole('button', {name: 'Close matches today', exact: true}).click();
        await modal.waitFor({state: 'hidden'});
        await page.waitForFunction(() => !document.body.classList.contains('modal-open') && !document.querySelector('.modal-backdrop'));
        assert.deepEqual(errors, []);
        report.push({viewport: width, checks: ['same-player current/coming/completed order', 'all five status colours', 'text and decorative icons', 'WCAG AA badge contrast', 'paused neutralization', 'clean close'], styles: styleEvidence});
        await context.close();
      }
    }
    if (!onlyOutcomes && !onlyScores && process.env.CT_MATCHES_TODAY_PRESENTATION_ONLY !== '1' && process.env.CT_MATCHES_TODAY_REMINDER_ONLY !== '1' && process.env.CT_MATCHES_TODAY_IFRAME_ONLY !== '1') {
      for (const width of [320, 390, 1440]) {
        const context = await browser.newContext({viewport: {width, height: 860}});
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const payload = clone(initial);
        Object.assign(payload.players[0].matches[0], {status: 'estimated', ahead: null,
          estimate: {scheduled_courts: 6, within_matches: 6}, status_label: 'Estimated: among the next 6 matches to go on',
          status_detail: 'Based on today’s 6 scheduled courts.', alert_token: null});
        Object.assign(payload.players[1].matches[0], {status: 'estimated', ahead: null,
          estimate: {scheduled_courts: 6, within_matches: 12}, status_label: 'Estimated: within the next 12 matches to go on',
          status_detail: 'Based on today’s 6 scheduled courts.', alert_token: null});
        Object.assign(payload.players[2].matches[0], {estimate: null, status_detail: null, status_label: 'Scheduled · live queue unavailable'});
        let fail = false;
        await page.addInitScript(() => {
          const original = window.setTimeout.bind(window);
          window.setTimeout = (callback, delay, ...args) => original(callback, [10000, 60000].includes(delay) ? 300 : delay, ...args);
        });
        await page.route('**/*', route => {
          const request = route.request(), url = new URL(request.url());
          if (url.pathname === endpoint) return route.fulfill(fail ? {status: 503, body: ''} : {json: payload});
          if (request.isNavigationRequest()) return route.fulfill({contentType: 'text/html', body: html});
          const asset = path.resolve(pub, '.' + decodeURIComponent(url.pathname));
          if (asset.startsWith(pub + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) return route.fulfill({path: asset});
          return route.fulfill({status: 204, body: ''});
        });
        await page.goto('http://localhost/matches-today-estimate-qa', {waitUntil: 'load'});
        const button = page.locator('[data-matches-today-open]'), modal = page.locator('#matches-today');
        const call = modal.locator('[data-matches-today-call]');
        await button.waitFor({state: 'visible'});
        await page.waitForTimeout(400);
        assert(!await modal.isVisible(), 'An estimated queue band never automatically calls a player onto court');
        await button.click();
        await page.waitForFunction(() => getComputedStyle(document.getElementById('matches-today')).opacity === '1');
        assert.equal(await modal.locator('[data-match-status="estimated"]').count(), 2);
        assert.equal(await modal.locator('[data-match-status="scheduled"]').count(), 1);
        assert.match(await modal.innerText(), /Estimated: among the next 6 matches to go on/);
        assert.match(await modal.innerText(), /Estimated: within the next 12 matches to go on/);
        assert(!/Ready to play|On court/.test(await modal.locator('[data-matches-today-list]').innerText()), 'Estimated bands are not live readiness or on-court claims');
        assert(!await call.isVisible());
        assert(await modal.locator('.modal-body').evaluate(node => node.scrollWidth <= node.clientWidth + 1), `Estimated labels do not clip at ${width}`);
        const estimatedStyles = await modal.locator('[data-match-status="estimated"]').evaluateAll(cards => cards.map(card => ({
          foreground: getComputedStyle(card.querySelector('.matches-today-status')).color,
          background: getComputedStyle(card.querySelector('.matches-today-state')).backgroundColor,
          detail: card.querySelector('.matches-today-detail').textContent,
        })));
        for (const row of estimatedStyles) {
          row.contrast = contrast(row.foreground, row.background);
          assert(row.contrast >= 4.5, JSON.stringify(row));
          assert.equal(row.detail, 'Based on today’s 6 scheduled courts.');
        }
        await page.screenshot({path: path.join(out, `estimated-fallback-${width}.png`)});
        fail = true;
        await modal.getByText('Updates paused. Reconnecting…', {exact: true}).waitFor();
        assert.equal(await modal.locator('[data-match-status="estimated"]').count(), 0, 'Failed polling clears estimated colours');
        assert(!/Estimated:|Based on today/.test(await modal.locator('[data-matches-today-list]').innerText()), 'Failed polling clears estimate labels and details');
        fail = false;
        await modal.locator('[data-match-status="estimated"]').first().waitFor({state: 'attached'});
        Object.assign(payload.players[0].matches[0], {status: 'waiting', ahead: 2, estimate: null, status_detail: null, status_label: '2 matches until you’re on'});
        const firstCard = modal.locator('[data-match-key="individual:101"]');
        await firstCard.getByText('2 matches until you’re on', {exact: true}).waitFor();
        assert.equal(await firstCard.getAttribute('data-match-status'), 'waiting');
        assert.equal(await firstCard.locator('.matches-today-detail').count(), 0, 'Live tracking replaces the fallback explanation');
        assert(!await call.isVisible(), 'Live waiting counts are not an on-court call either');
        Object.assign(payload.players[0].matches[0], {status: 'next', ahead: 0, status_label: 'Ready to play'});
        await firstCard.getByText('Ready to play', {exact: true}).waitFor();
        assert(!await call.isVisible(), 'Only the actual on-court state triggers a call');
        Object.assign(payload.players[0].matches[0], {status: 'on_court', ahead: null, status_label: 'On court', alert_token: '2026-12-05.individual-101.estimate-transition'});
        await call.waitFor({state: 'visible'});
        assert.match(await call.innerText(), /Daniel Fictional, it’s your turn to go on court!/);
        await modal.getByRole('button', {name: 'Close matches today', exact: true}).click();
        await modal.waitFor({state: 'hidden'});
        await page.waitForFunction(() => !document.body.classList.contains('modal-open') && !document.querySelector('.modal-backdrop'));
        assert.deepEqual(errors, []);
        report.push({viewport: width, checks: ['estimated first-six and later-band labels', 'unknown court fallback', 'no estimated readiness or call', 'estimated AA contrast', 'paused neutralization', 'live status override', 'actual on-court call only', 'clean close'], styles: estimatedStyles});
        await context.close();
      }
    }
    if (!onlyOutcomes && (onlyScores || (!process.env.CT_MATCHES_TODAY_ESTIMATE_ONLY && !process.env.CT_MATCHES_TODAY_PRESENTATION_ONLY
      && !process.env.CT_MATCHES_TODAY_REMINDER_ONLY && !process.env.CT_MATCHES_TODAY_IFRAME_ONLY && !process.env.CT_MATCHES_TODAY_EXTRA_ONLY))) {
      for (const width of [320, 390, 1440]) {
        const context = await browser.newContext({viewport: {width, height: 860}});
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const payload = clone(initial);
        const completed = (id, score, time = '08:00') => ({...match(id, 'completed', null, 'Bloemhof'),
          status_label: 'Completed', participants: ['Daniel Fictional', 'Opponent Example'], time,
          scheduled_at: `2026-12-05 ${time}:00`, score});
        payload.players[0].matches = [completed(201, '6-4 4-6 10-8'), completed(202, 'W/O', '08:30'),
          completed(203, '6-4 1-2 RET', '09:00'), completed(204, null, '09:30'),
          {...match(205, 'on_court', null, 'Bloemhof'), status_label: 'On court', score: '3-2', alert_token: null}];
        payload.players[1].matches = [{...completed(301, '4-6 6-2 10-8'), key: 'team:301',
          participants: ['Home Player / Home Partner', 'Emma Fictional / Away Partner'], venue: 'Paul Roos Gimnasium'}];
        Object.assign(payload.players[2].matches[0], {status: 'estimated', ahead: null,
          status_label: 'Estimated: among the next 6 matches to go on', score: '6-0', estimate: {scheduled_courts: 6, within_matches: 6}});
        let statusCode = 200, fail = false;
        await page.addInitScript(() => {
          const original = window.setTimeout.bind(window);
          window.setTimeout = (callback, delay, ...args) => original(callback, [10000, 60000].includes(delay) ? 300 : delay, ...args);
        });
        await page.route('**/*', route => {
          const request = route.request(), url = new URL(request.url());
          if (url.pathname === endpoint) return route.fulfill(fail ? {status: 503, body: ''} : {status: statusCode, json: payload});
          if (request.isNavigationRequest()) return route.fulfill({contentType: 'text/html', body: html});
          const asset = path.resolve(pub, '.' + decodeURIComponent(url.pathname));
          if (asset.startsWith(pub + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) return route.fulfill({path: asset});
          return route.fulfill({status: 204, body: ''});
        });
        await page.goto('http://localhost/matches-today-scores-qa', {waitUntil: 'load'});
        const button = page.locator('[data-matches-today-open]'), modal = page.locator('#matches-today');
        await button.waitFor({state: 'visible'});
        await button.click();
        await page.waitForFunction(() => getComputedStyle(document.getElementById('matches-today')).opacity === '1');
        const card = key => modal.locator(`[data-match-key="${key}"]`);
        assert.equal(await modal.locator('.matches-today-score').count(), 4);
        assert.equal(await card('individual:201').locator('.matches-today-score').innerText(), 'Result: 6-4 4-6 10-8');
        assert.equal(await card('individual:202').locator('.matches-today-score').innerText(), 'Result: W/O');
        assert.equal(await card('individual:203').locator('.matches-today-score').innerText(), 'Result: 6-4 1-2 RET');
        assert.equal(await card('team:301').locator('.matches-today-score').innerText(), 'Result: 4-6 6-2 10-8');
        assert.equal(await card('team:301').locator('.matches-today-participants').innerText(), 'Home Player / Home Partner vs Emma Fictional / Away Partner');
        const scoreStyles = await modal.locator('.matches-today-score').evaluateAll(nodes => nodes.map(node => ({
          foreground: getComputedStyle(node).color, background: getComputedStyle(node).backgroundColor,
          fontSize: getComputedStyle(node).fontSize, text: node.textContent,
        })));
        for (const row of scoreStyles) {
          row.contrast = contrast(row.foreground, row.background);
          assert(row.contrast >= 4.5, JSON.stringify(row));
          assert(parseFloat(row.fontSize) >= 14, 'Completed result text remains readable at phone widths');
        }
        for (const key of ['individual:204', 'individual:205', 'individual:103']) {
          assert.equal(await card(key).locator('.matches-today-score').count(), 0, `${key}: no invented or in-progress result`);
        }
        assert(!/0-0/.test(await modal.locator('[data-matches-today-list]').innerText()), 'A scoreless outcome does not manufacture set scores');
        assert(await modal.locator('.modal-body').evaluate(node => node.scrollWidth <= node.clientWidth + 1), `No completed-score clipping at ${width}`);
        await card('individual:201').scrollIntoViewIfNeeded();
        await page.screenshot({path: path.join(out, `completed-scores-${width}.png`)});
        await card('individual:203').scrollIntoViewIfNeeded();
        await page.screenshot({path: path.join(out, `completed-retirement-${width}.png`)});
        fail = true;
        await modal.getByText('Updates paused. Reconnecting…', {exact: true}).waitFor();
        assert.equal(await card('individual:205').locator('.matches-today-score').count(), 0, 'Paused live match still has no completed result');
        fail = false;
        payload.players[0].matches[0].score = '6-4 4-6 11-9';
        await card('individual:201').getByText('Result: 6-4 4-6 11-9', {exact: true}).waitFor({state: 'attached'});
        assert(!/10-8/.test(await card('individual:201').innerText()), 'A saved correction replaces the earlier completed score');
        statusCode = 401;
        await button.waitFor({state: 'hidden'});
        await modal.waitFor({state: 'hidden'});
        assert.equal(await modal.locator('.matches-today-score').count(), 0, 'Authentication loss clears all personal scores');
        await page.waitForFunction(() => !document.body.classList.contains('modal-open') && !document.querySelector('.modal-backdrop'));
        assert.deepEqual(errors, []);
        report.push({viewport: width, checks: ['completed multi-set score', 'scoreless walkover', 'retirement keeps actual sets', 'team score follows displayed home-away names', 'no partial or estimated result', 'no invented missing score', 'completed result AA contrast', 'correction polling', 'auth loss clears results', 'clean close'], styles: scoreStyles});
        await context.close();
      }
    }
    if (onlyOutcomes || (!onlyScores && !process.env.CT_MATCHES_TODAY_ESTIMATE_ONLY && !process.env.CT_MATCHES_TODAY_PRESENTATION_ONLY
      && !process.env.CT_MATCHES_TODAY_REMINDER_ONLY && !process.env.CT_MATCHES_TODAY_IFRAME_ONLY && !process.env.CT_MATCHES_TODAY_EXTRA_ONLY)) {
      for (const width of [320, 390, 1440]) {
        const context = await browser.newContext({viewport: {width, height: 860}});
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const payload = clone(initial);
        const terminal = (id, score, outcome, time) => ({...match(id, 'completed', null, 'Bloemhof'), status_label: 'Completed',
          participants: ['Daniel Fictional', 'Emma Fictional'], time, scheduled_at: `2026-12-05 ${time}:00`, score, outcome});
        payload.players[0].matches = [terminal(401, '6-4 4-6 10-8', 'won', '08:00'), terminal(402, '3-2 RET', 'lost', '08:30'),
          terminal(403, 'W/O', 'won', '09:00'), {...match(404, 'on_court', null, 'Bloemhof'), status_label: 'On court', score: '3-2', outcome: 'won', alert_token: null}];
        payload.players[1].matches = [terminal(401, '6-4 4-6 10-8', 'lost', '08:00'), terminal(405, 'Void · withdrawn from group', 'void', '09:30'),
          {...terminal(406, '4-6 6-2 8-10', 'won', '10:00'), key: 'team:406', participants: ['Home Player / Home Partner', 'Emma Fictional / Away Partner']}];
        payload.players[2].matches = [terminal(407, '5-5', 'draw', '11:00'),
          {...match(408, 'estimated', null, 'Van der Stel'), status_label: 'Estimated: among the next 6 matches to go on', score: '6-0', outcome: 'won'}];
        let fail = false, statusCode = 200;
        await page.addInitScript(() => {
          const original = window.setTimeout.bind(window);
          window.setTimeout = (callback, delay, ...args) => original(callback, [10000, 60000].includes(delay) ? 300 : delay, ...args);
        });
        await page.route('**/*', route => {
          const request = route.request(), url = new URL(request.url());
          if (url.pathname === endpoint) return route.fulfill(fail ? {status: 503, body: ''} : {status: statusCode, json: payload});
          if (request.isNavigationRequest()) return route.fulfill({contentType: 'text/html', body: html});
          const asset = path.resolve(pub, '.' + decodeURIComponent(url.pathname));
          if (asset.startsWith(pub + path.sep) && fs.existsSync(asset) && fs.statSync(asset).isFile()) return route.fulfill({path: asset});
          return route.fulfill({status: 204, body: ''});
        });
        await page.goto('http://localhost/matches-today-outcomes-qa', {waitUntil: 'load'});
        const button = page.locator('[data-matches-today-open]'), modal = page.locator('#matches-today');
        await button.waitFor({state: 'visible'}); await button.click();
        await page.waitForFunction(() => getComputedStyle(document.getElementById('matches-today')).opacity === '1');
        const sections = modal.locator('.matches-today-player');
        const own = sections.nth(0).locator('[data-match-key="individual:401"]');
        const opponent = sections.nth(1).locator('[data-match-key="individual:401"]');
        assert.equal((await own.locator('.matches-today-outcome').textContent()).trim(), 'Won');
        assert.equal((await opponent.locator('.matches-today-outcome').textContent()).trim(), 'Lost');
        assert.equal(await own.locator('.matches-today-score-value').innerText(), await opponent.locator('.matches-today-score-value').innerText(), 'Opposing linked players retain the same displayed participant/score order');
        assert.equal(await sections.nth(0).locator('[data-match-key="individual:402"] .matches-today-score').getAttribute('data-match-outcome'), 'lost', 'Retirement outcome is not inferred from a leading partial score');
        assert.equal(await sections.nth(0).locator('[data-match-key="individual:403"] .matches-today-score-value').innerText(), 'W/O');
        assert.equal(await sections.nth(1).locator('[data-match-key="team:406"] .matches-today-score-value').innerText(), '4-6 6-2 8-10');
        for (const key of ['individual:404', 'individual:408']) assert.equal(await modal.locator(`[data-match-key="${key}"] .matches-today-score`).count(), 0, 'No outcome result for live or estimated cards');
        const styles = await modal.locator('.matches-today-score').evaluateAll(nodes => nodes.map(node => ({
          outcome: node.dataset.matchOutcome, label: node.querySelector('.matches-today-outcome').textContent.trim(),
          foreground: getComputedStyle(node).color, background: getComputedStyle(node).backgroundColor,
          score: node.querySelector('.matches-today-score-value').textContent,
        })));
        for (const row of styles) { row.contrast = contrast(row.foreground, row.background); assert(row.contrast >= 4.5, JSON.stringify(row)); }
        const styleFor = outcome => styles.find(row => row.outcome === outcome);
        assert.notEqual(styleFor('won').background, styleFor('lost').background);
        assert.equal(styleFor('draw').label, 'Draw');
        assert.equal(styleFor('void').label, 'Result:', 'The canonical void label is not duplicated');
        assert.equal(styleFor('draw').background, styleFor('void').background, 'Draw and void remain neutral');
        assert.notEqual(styleFor('draw').background, styleFor('won').background);
        assert.notEqual(styleFor('draw').background, styleFor('lost').background);
        assert(await modal.locator('.modal-body').evaluate(node => node.scrollWidth <= node.clientWidth + 1), `Outcome and multi-set scores do not clip at ${width}`);
        await own.scrollIntoViewIfNeeded();
        await page.screenshot({path: path.join(out, `won-lost-${width}.png`)});
        fail = true;
        await modal.getByText('Updates paused. Reconnecting…', {exact: true}).waitFor();
        assert(await modal.locator('.matches-today-score').evaluateAll(nodes => nodes.every(node => !node.getClientRects().length)), 'Failed polling hides stale outcome colours and scores');
        assert(!/Won|Lost|Voided|Draw/.test(await modal.locator('[data-matches-today-list]').innerText()), 'No stale business outcome remains visible while paused');
        payload.players[0].matches[0].score = payload.players[1].matches[0].score = '4-6 6-4 8-10';
        payload.players[0].matches[0].outcome = 'lost'; payload.players[1].matches[0].outcome = 'won';
        fail = false;
        await own.locator('[data-match-outcome="lost"]').waitFor({state: 'attached'});
        assert.equal(await own.locator('.matches-today-score-value').innerText(), '4-6 6-4 8-10');
        assert.equal(await opponent.locator('.matches-today-score-value').innerText(), '4-6 6-4 8-10');
        assert.equal((await opponent.locator('.matches-today-outcome').textContent()).trim(), 'Won');
        const corrected = await own.locator('.matches-today-score').evaluate(node => getComputedStyle(node).backgroundColor);
        assert.equal(corrected, styleFor('lost').background, 'A corrected loss changes the earlier green result to red');
        await modal.getByRole('button', {name: 'Close matches today', exact: true}).click();
        await modal.waitFor({state: 'hidden'});
        await page.waitForFunction(() => !document.body.classList.contains('modal-open') && !document.querySelector('.modal-backdrop'));
        statusCode = 401;
        await button.waitFor({state: 'hidden'});
        assert.equal(await modal.locator('.matches-today-score').count(), 0);
        assert.deepEqual(errors, []);
        report.push({viewport: width, checks: ['linked winner/loser explicit labels', 'green/red AA contrast', 'neutral draw/void', 'score and participant orientation unchanged', 'retirement and walkover labels', 'no live or estimated result', 'paused outcome hiding', 'correction changes score and outcome', 'auth loss clears data', 'clean close'], styles});
        await context.close();
      }
    }
    const reportName = onlyOutcomes ? 'report-outcomes.json' : onlyScores ? 'report-scores.json'
      : process.env.CT_MATCHES_TODAY_ESTIMATE_ONLY === '1' ? 'report-estimate.json'
      : process.env.CT_MATCHES_TODAY_PRESENTATION_ONLY === '1' ? 'report-presentation.json'
      : process.env.CT_MATCHES_TODAY_IFRAME_ONLY === '1' ? 'report-iframe.json'
      : process.env.CT_MATCHES_TODAY_REMINDER_ONLY === '1' ? 'report-reminder.json'
      : process.env.CT_MATCHES_TODAY_EXTRA_ONLY === '1' ? 'report-extra.json' : 'report.json';
    fs.writeFileSync(path.join(out, reportName), JSON.stringify(report, null, 2));
    console.log(JSON.stringify(report, null, 2));
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
