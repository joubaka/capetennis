/* Actual generated public Monrad HTML + both shipped rating/dialog scripts; fictional server responses only. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const fixtures = path.join(root, 'storage/framework/testing/plus-draw-ratings');
const read = name => fs.readFileSync(path.join(fixtures, name), 'utf8');
const json = name => JSON.parse(read(name));

(async () => {
  const browser = await chromium.launch({headless: true, ...(process.env.CT_CHROMIUM_PATH ? {executablePath: process.env.CT_CHROMIUM_PATH} : {channel: 'msedge'})});
  try {
    for (const audience of ['plus', 'admin', 'guest', 'multi']) for (const width of [360, 390, 768, 1440]) {
      const html = read(audience === 'admin' ? 'admin-monrad.html' : audience === 'guest' ? 'guest-monrad.html' : 'monrad.html');
      const config = JSON.parse(html.match(/<script id="fm-config"[^>]*>([\s\S]*?)<\/script>/)[1]);
      const context = audience === 'guest' ? null : json(audience === 'admin' ? 'admin-context.json' : audience === 'multi' ? 'multi-context.json' : 'overview-context.json');
      const badges = audience === 'guest' ? {ratings: {}} : json(audience === 'admin' ? 'admin-badges.json' : audience === 'multi' ? 'multi-badges.json' : 'allowed.json');
      const cards = [];
      const errors = [];
      const page = await browser.newPage({viewport: {width, height: 1000}});
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/__rating_scope') return route.fulfill({contentType: 'text/html', body: html});
        if (url.pathname.endsWith('/player-overview/context')) return route.fulfill({status: context ? 200 : 403, json: context || {message: 'Forbidden'}});
        if (/\/player-overview\/\d+$/.test(url.pathname)) {
          cards.push({target: Number(url.pathname.split('/').pop()), selected: Number(url.searchParams.get('selected_player'))});
          return route.fulfill({json: json(audience === 'admin' ? 'admin-card.json' : audience === 'multi' ? 'multi-card.json' : 'overview-card.json')});
        }
        if (url.pathname.endsWith('/name-ratings')) {
          const wanted = new Set([...url.searchParams.getAll('players[]').map(id => 'p:' + id), ...url.searchParams.getAll('registrations[]').map(id => 'r:' + id),
            ...url.searchParams.getAll('fixtures[]').flatMap(id => ['f:' + id + ':1', 'f:' + id + ':2'])]);
          return route.fulfill({json: {ratings: Object.fromEntries(Object.entries(badges.ratings).filter(([key]) => wanted.has(key)))}});
        }
        const target = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
        if (['localhost', '127.0.0.1'].includes(url.hostname) && target.startsWith(publicRoot + path.sep) && fs.existsSync(target) && fs.statSync(target).isFile()) return route.fulfill({path: target});
        return route.fulfill({status: 204, body: ''});
      });
      await page.goto('http://localhost/__rating_scope', {waitUntil: 'networkidle'});
      await page.locator('#fm-board .fm-player-identity').first().waitFor();
      const expected = config.state.players.map(player => ({name: player.name, count: audience === 'guest' ? 0 : (badges.ratings['r:' + player.id] || []).length}));
      const counts = async () => page.locator('#fm-board .fm-player-identity').evaluateAll(nodes => nodes.map(node => ({name: node.querySelector('.fm-player-name-text')?.textContent.trim(), count: node.querySelectorAll('[data-ctr-badge]').length})));
      const verify = async () => {
        await page.waitForFunction(expectedRows => [...document.querySelectorAll('#fm-board .fm-player-identity')].every(node => {
          const expected = expectedRows.find(row => row.name === node.querySelector('.fm-player-name-text')?.textContent.trim());
          return expected && node.querySelectorAll('[data-ctr-badge]').length === expected.count;
        }), expected);
        const rows = await counts();
        assert.equal(rows.length, 4, 'Four actual opening identities');
        for (const row of rows) assert.equal(row.count, expected.find(entry => entry.name === row.name).count, audience + ' single numeric owner');
        assert.equal(await page.locator('#fm-board .plus-player-name-hint').count(), 0, 'Overview never appends an independent numeric cue');
      };
      await verify();
      assert.equal(cards.length, 0, 'No history request before interaction');
      await page.evaluate(() => { for (let index = 0; index < 8; index++) window.CTPlayerRatings?.refresh(); });
      await page.waitForTimeout(120); await verify();
      await page.evaluate(() => {
        document.getElementById('fm-seed-display-mode').value = '4';
        document.getElementById('fm-seed-display-form').dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
      });
      await page.waitForTimeout(160); await verify();
      if (audience !== 'guest') {
        const chosen = audience === 'multi' ? context.participants.find(player => player.name.startsWith('Possible future')) : context.participants.find(player => player.name.startsWith('Actual opponent'));
        const identity = page.locator('#fm-board .fm-player-identity').filter({hasText: chosen.name}).first();
        await identity.locator('[data-ctr-badge]').first().waitFor();
        const title = await identity.locator('[data-ctr-badge]').first().getAttribute('title');
        assert.ok(title.includes(String(chosen.rating.score)), 'Full precision tooltip survives compact stamp');
        const trigger = identity.locator('[data-plus-overview-ready]').first();
        await trigger.focus(); await trigger.press('Enter');
        await page.locator('[data-plus-card-heading]').waitFor();
        assert.equal(cards.length, 1, 'One user gesture opens one card');
        if (audience === 'multi') {
          const own = context.players.find(player => (context.opponents[player.id] || []).includes(chosen.id));
          assert.equal(cards[0].selected, own.id, 'Second child opponent selects its compatible linked anchor');
          const another = context.players.find(player => player.id !== own.id);
          await page.locator('[data-plus-selected]').selectOption(String(another.id));
          await page.waitForTimeout(150);
          assert.equal(cards.at(-1).target, another.id, 'Changing anchor replaces an incompatible target with self');
          assert.equal(cards.at(-1).selected, another.id);
        }
        await page.locator('[data-plus-close]').click();
        await verify();
      }
      assert.deepEqual(errors, [], 'No browser runtime errors');
      await page.close();
    }
    console.log('Plus/admin/guest/multi draw rating scopes: 16 responsive states passed.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
