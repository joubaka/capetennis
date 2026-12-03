const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');
const {buildFixture} = require('./cavaliers-roster-transfer-fixture.cjs');

for (const width of [390, 1440]) {
  test(`nomination drops save privately and guard failed saves at ${width}px`, async () => {
    const directory = process.env.CT_ROSTER_TRANSFER_QA_OUTPUT || 'storage/app/testing/cavaliers-transfer-qa';
    const html = buildFixture(fs.readFileSync(path.join(directory, 'roster.html'), 'utf8'));
    const browser = await chromium.launch({headless: true, executablePath: process.env.CT_BROWSER_EXECUTABLE});
    try {
      const page = await browser.newPage({viewport: {width, height: 1000}});
      page.setDefaultTimeout(10000);
      page.on('dialog', dialog => dialog.accept());
      const errors = []; page.on('pageerror', error => errors.push(error.message));
      await page.route('https://roster.test/**', route => {
        const file = new URL(route.request().url()).pathname;
        return file.startsWith('/public/') ? route.fulfill({path: path.resolve('.' + file)}) : route.fulfill({contentType: 'text/html', body: html});
      });
      await page.goto('https://roster.test/');
      const names = () => page.locator('[data-list="selected"] > li .fw-semibold').allTextContents();
      const drop = async (key = 'selected', reorder = true) => page.evaluate(({key, reorder}) => {
        const list = document.querySelector(`[data-list="${key}"]`);
        const sortable = Sortable.get(list);
        if (reorder) list.insertBefore(list.lastElementChild, list.firstElementChild);
        sortable.option('onEnd')();
      }, {key, reorder});
      await page.locator('[data-roster-drag]').first().waitFor();
      await drop('selected', false);
      assert.equal(await page.evaluate(() => window.rosterTransferFixture.puts.length), 0);
      // A prior keyboard edit is retained in the same atomic save.
      await page.locator('[data-list="selected"] > li').nth(1).getByRole('button', {name: /^Up —/}).click();
      await page.fill('[data-fixture-delay]', '120');
      await drop();
      assert.equal(await page.locator('[data-division-choice]').first().isDisabled(), true);
      assert.deepEqual(await names(), ['Fictional Player 01', 'Fictional Player 02']);
      await page.waitForFunction(() => document.querySelector('[data-status]').textContent === 'Nomination order saved.');
      assert.deepEqual(await names(), ['Fictional Player 01', 'Fictional Player 02']);
      assert.deepEqual(await page.evaluate(() => window.rosterTransferFixture.puts[0].selected), [1, 2]);
      assert.equal(await page.locator('[data-save]').isDisabled(), true);
      assert.equal(await page.evaluate(() => window.rosterTransferFixture.publicationCalls), 0);
      await page.locator('[data-player-id="5"][data-transfer-target="reserves"]').click();
      await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('Draft saved.'));
      await drop('reserves');
      await page.waitForFunction(() => document.querySelector('[data-status]').textContent === 'Nomination order saved.');
      assert.deepEqual(await page.evaluate(() => window.rosterTransferFixture.draft.reserves.map(p => p.id)), [5, 3]);
      await page.locator('[data-list="selected"] > li').nth(1).getByRole('button', {name: /^Up —/}).click();
      await page.selectOption('[data-fixture-mode]', 'reject422');
      await drop();
      await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('Order rejected.'));
      assert.deepEqual(await names(), ['Fictional Player 02', 'Fictional Player 01']);
      assert.equal(await page.locator('[data-save]').isEnabled(), true);
      for (const mode of ['conflict409', 'network', 'commit503', 'invalid200']) {
        await page.selectOption('[data-fixture-mode]', mode);
        await drop();
        await page.waitForFunction(() => !document.querySelector('[data-reload]').classList.contains('d-none'));
        assert.equal(await page.locator('[data-save]').isDisabled(), true);
        assert.equal(await page.evaluate(() => Sortable.get(document.querySelector('[data-list="selected"]')).option('disabled')), true);
        await page.locator('[data-reload]').click();
        await page.waitForFunction(() => document.querySelector('[data-status]').textContent === 'Saved draft loaded.');
      }
      assert.equal(await page.evaluate(() => window.rosterTransferFixture.publicationCalls), 0);
      // Exercise the real grip and Sortable mouse path, beyond simulated drop callbacks.
      const before = await page.evaluate(() => window.rosterTransferFixture.puts.length);
      await page.locator('[data-list="selected"]').scrollIntoViewIfNeeded();
      const grip = await page.locator('[data-list="selected"] > li').nth(1).locator('[data-roster-drag]').boundingBox();
      const target = await page.locator('[data-list="selected"] > li').first().boundingBox();
      await page.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2);
      await page.mouse.down();
      await page.mouse.move(grip.x + grip.width / 2, grip.y - 6, {steps: 3});
      await page.waitForTimeout(100);
      await page.mouse.move(target.x + 25, target.y + 3, {steps: 15});
      await page.waitForTimeout(180);
      await page.mouse.up();
      await page.waitForFunction(before => window.rosterTransferFixture.puts.length === before + 1 && document.querySelector('[data-status]').textContent === 'Nomination order saved.', before);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
      assert.deepEqual(errors, []);
    } finally { await browser.close(); }
  });
}
