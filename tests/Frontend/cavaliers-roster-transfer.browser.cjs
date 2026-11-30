// First export the actual Blade fragment with CT_ROSTER_TRANSFER_QA_OUTPUT in CavaliersTrialRosterDraftTest.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');
const {buildFixture} = require('./cavaliers-roster-transfer-fixture.cjs');

for (const width of [390, 768, 1440]) {
  test(`full wallet refund review, guarded failures and decline at ${width}px`, async () => {
    const directory = process.env.CT_ROSTER_REFUND_QA_OUTPUT || 'storage/app/testing/cavaliers-refund-qa';
    const html = buildFixture(fs.readFileSync(path.join(directory, 'roster.html'), 'utf8'));
    const browser = await chromium.launch({headless: true, executablePath: process.env.CT_BROWSER_EXECUTABLE});
    try {
      const page = await browser.newPage({viewport: {width, height: 1000}});
      const errors = []; page.on('pageerror', error => errors.push(error.message));
      await page.route('https://roster.test/**', route => {
        const file = new URL(route.request().url()).pathname;
        if (file.startsWith('/public/')) return route.fulfill({path: path.resolve('.' + file)});
        return route.fulfill({contentType: 'text/html', body: html});
      });
      await page.goto('https://roster.test/');
      const row = () => page.locator('[data-list="selected"] > li').filter({hasText: 'Fictional Player 01'});
      const open = async () => {
        await row().getByRole('button', {name: 'Actions — Fictional Player 01', exact: true}).click();
        await row().getByRole('button', {name: 'Full wallet refund — Fictional Player 01', exact: true}).click();
      };
      await row().waitFor();
      await page.locator('[data-list="selected"] > li').nth(1).getByRole('button', {name: /^Up —/}).click();
      await row().getByRole('button', {name: 'Actions — Fictional Player 01', exact: true}).click();
      assert.equal(await row().getByRole('button', {name: 'Full wallet refund — Fictional Player 01', exact: true}).isDisabled(), true);
      await page.locator('[data-save]').click();
      await page.waitForFunction(() => document.querySelector('[data-status]').textContent === 'Draft saved.');
      await open();
      assert.equal(await page.locator('[data-refund-confirm]').isDisabled(), true);
      await page.locator('[data-refund-preview]').click();
      await page.locator('[data-refund-status]').getByText('Enter a reason before previewing.').waitFor();
      await page.locator('[data-refund-reason]').fill('No longer participating');
      await page.evaluate(() => { window.rosterTransferFixture.delay = 120; });
      await page.locator('[data-refund-preview]').click();
      assert.equal(await page.locator('[data-refund-cancel]').isDisabled(), true);
      await page.locator('[data-refund-review]:not([hidden])').waitFor();
      assert.match(await page.locator('[data-refund-recipients]').innerText(), /R450\.00.*payer@example\.test/);
      await page.locator('[data-refund-checked]').check();
      assert.equal(await page.locator('[data-refund-confirm]').isEnabled(), true);
      await page.locator('[data-refund-reason]').fill('Updated reason');
      assert.equal(await page.locator('[data-refund-confirm]').isDisabled(), true);
      assert.equal(await page.locator('[data-refund-review]').isHidden(), true);
      await page.locator('[data-refund-preview]').click();
      await page.locator('[data-refund-review]:not([hidden])').waitFor();
      await page.locator('[data-refund-checked]').check();
      await page.evaluate(() => { window.rosterTransferFixture.refundFailure = true; });
      await page.locator('[data-refund-confirm]').click();
      await page.waitForFunction(() => document.querySelector('[data-refund-status]').textContent.includes('Fictional refund rejected'));
      assert.equal(await page.locator('[data-refund-confirm]').isDisabled(), true);
      assert.equal(await row().count(), 1);
      await page.locator('[data-refund-preview]').click();
      await page.locator('[data-refund-review]:not([hidden])').waitFor();
      await page.locator('[data-refund-checked]').check();
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
      const bounds = await page.locator('[data-wallet-refund]').boundingBox();
      assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width + 1);
      await page.screenshot({path: path.join(directory, `wallet-refund-${width}.png`)});
      await page.evaluate(() => { window.rosterTransferFixture.refundFailure = false; });
      await page.locator('[data-refund-confirm]').click();
      await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('R450.00 credited'));
      assert.equal(await page.locator('[data-wallet-refund]').isVisible(), false);
      assert.equal(await row().count(), 0);
      assert.match(await page.locator('[data-declined-list]').innerText(), /Fictional Player 01/);
      assert.equal(await page.evaluate(() => window.rosterTransferFixture.refundConfirms.length), 2);
      assert.deepEqual(errors, []);
    } finally { await browser.close(); }
  });
}

test('roster transfers stay private while declines save and publish automatically with guarded failures', async () => {
  const directory = process.env.CT_ROSTER_TRANSFER_QA_OUTPUT || 'storage/app/testing/cavaliers-transfer-qa';
  const html = buildFixture(fs.readFileSync(path.join(directory, 'roster.html'), 'utf8'));
  const browser = await chromium.launch({headless: true, executablePath: process.env.CT_BROWSER_EXECUTABLE});
  try {
    const page = await browser.newPage({viewport: {width: 480, height: 900}});
    page.on('dialog', dialog => dialog.accept());
    const errors = []; page.on('pageerror', error => errors.push(error.message));
    await page.route('https://roster.test/**', route => {
      const file = new URL(route.request().url()).pathname;
      if (file.startsWith('/public/')) return route.fulfill({path: path.resolve('.' + file)});
      return route.fulfill({contentType: 'text/html', body: html});
    });
    await page.goto('https://roster.test/');
    const list = key => page.locator(`[data-list="${key}"] > li .fw-semibold`);
    const names = key => list(key).allTextContents();
    const merit = () => page.locator('[data-merit-list] > li .fw-semibold').allTextContents();
    const saved = async count => { await page.waitForFunction(count => window.rosterTransferFixture.puts.length === count && document.querySelector('[data-status]').textContent.includes('Draft saved.'), count); };
    const add = (id, key) => page.locator(`[data-player-id="${id}"][data-transfer-target="${key}"]`).click();
    const action = async (key, index, label) => {
      const row = page.locator(`[data-list="${key}"] > li`).nth(index);
      await row.getByRole('button', {name: /^Actions —/}).click();
      await row.getByRole('button', {name: `${label} — Fictional Player ${String((await row.locator('.fw-semibold').innerText()).match(/\d+/)[0]).padStart(2,'0')}`, exact: true}).click();
    };
    await page.locator('[data-player-id="5"][data-transfer-target="selected"]').waitFor();
    assert.deepEqual(await names('selected'), ['Fictional Player 01', 'Fictional Player 02']);
    assert.equal(await page.locator('[data-list="selected"] [data-registration-status="registered"]').innerText(), 'Registered');
    assert.equal(await page.locator('[data-list="selected"] > li.bg-label-warning [data-registration-status]').innerText(), 'Not registered');
    assert.equal(await page.locator('[data-list="reserves"] [data-registration-status="pending"]').innerText(), 'Registration pending');
    await add(5, 'selected'); await saved(1);
    assert.deepEqual(await names('selected'), ['Fictional Player 01','Fictional Player 02','Fictional Player 05']);
    assert.equal((await merit())[0], 'Fictional Player 06'); assert.equal((await merit()).length, 10);
    await add(6, 'reserves'); await saved(2);
    await action('selected', 1, 'Move to reserves'); await saved(3);
    assert.deepEqual(await names('reserves'), ['Fictional Player 03','Fictional Player 06','Fictional Player 02']);
    await action('reserves', 0, 'Move to nominations'); await saved(4);
    assert.deepEqual(await names('selected'), ['Fictional Player 01','Fictional Player 05','Fictional Player 03']);
    await action('selected', 1, 'Return to merit list'); await saved(5);
    assert.equal((await merit())[0], 'Fictional Player 05');
    // Pending manual reordering is included atomically by the next direct transfer.
    await page.locator('[data-list="selected"] > li').nth(1).getByRole('button', {name: /^Up —/}).click();
    await add(7, 'selected'); await saved(6);
    assert.deepEqual(await page.evaluate(() => window.rosterTransferFixture.draft.selected.map(p => p.id)), [3,1,7]);
    assert.equal(await page.locator('[data-save]').isDisabled(), true);
    await page.selectOption('[data-fixture-mode]', 'reject422');
    await add(8, 'selected'); await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('Transfer rejected.'));
    assert.deepEqual(await names('selected'), ['Fictional Player 03','Fictional Player 01','Fictional Player 07']);
    assert.equal(await page.locator('[data-player-id="8"][data-transfer-target="selected"]').isEnabled(), true);
    await page.selectOption('[data-fixture-mode]', 'commit503'); await add(8, 'selected');
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('outcome is unconfirmed'));
    assert.equal((await names('selected')).length, 3); assert.equal(await page.locator('[data-player-id="8"][data-transfer-target="selected"]').isDisabled(), true);
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.draft.selected.at(-1).id), 8);
    await page.locator('[data-reload]').click(); await list('selected').nth(3).waitFor();
    await page.selectOption('[data-fixture-mode]', 'conflict409'); await add(9, 'selected');
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('Reload it before continuing'));
    assert.equal(await page.locator('[data-player-id="9"][data-transfer-target="selected"]').isDisabled(), true);
    await page.locator('[data-reload]').click(); await page.locator('[data-player-id="9"][data-transfer-target="selected"]:enabled').waitFor();
    await page.fill('[data-fixture-delay]', '400');
    const before = await page.evaluate(() => window.rosterTransferFixture.puts.length);
    await add(9, 'selected'); assert.equal(await page.locator('[data-division-choice]').first().isDisabled(), true);
    await page.evaluate(() => document.querySelector('[data-player-id="10"][data-transfer-target="selected"]').click());
    await saved(before + 1); assert.equal(await page.evaluate(() => window.rosterTransferFixture.puts.length), before + 1);
    await page.locator('[data-fixture-full]').click(); await page.waitForFunction(() => document.querySelector('[data-count="selected"]').textContent === '32 / 32');
    assert.equal(await page.locator('[data-merit-list] [data-transfer-target="selected"]').first().isDisabled(), true);
    assert.equal(await page.locator('[data-merit-list] [data-transfer-target="reserves"]').first().isDisabled(), true);
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.publicationCalls), 0);
    // Declines save first, then publish automatically; ordinary transfers above never publish.
    await page.fill('[data-fixture-delay]', '0');
    await page.selectOption('[data-fixture-mode]', 'reject422');
    await action('selected', 0, 'Mark declined');
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('Transfer rejected.'));
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.publicationCalls), 0);
    await action('selected', 0, 'Mark declined');
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('Publication was not confirmed.'));
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.draft.declined.some(p => p.id === 1)), true);
    assert.equal(await page.locator('[data-save]').isDisabled(), true);
    await page.evaluate(() => { window.rosterTransferFixture.allowPublication = true; });
    await action('selected', 0, 'Mark declined');
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('selected players published'));
    assert.deepEqual(await page.evaluate(() => ({revision: window.rosterTransferFixture.lastPublication.revision, publish: window.rosterTransferFixture.lastPublication.publish})),
      await page.evaluate(() => ({revision: window.rosterTransferFixture.draft.revision, publish: true})));
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.draft.publication.players.some(p => [1,2].includes(p.id))), false);
    // The last selected decline hides the public list rather than attempting an empty publication.
    await page.evaluate(() => { window.rosterTransferFixture.draft.selected = window.rosterTransferFixture.draft.selected.slice(0, 1); });
    await page.locator('[data-fixture-reload]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-list="selected"] > li').length === 1);
    await action('selected', 0, 'Mark declined');
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('now private.'));
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.lastPublication.publish), false);
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.draft.publication.published), false);
    // No response has its own saved, reversible exclusion and never becomes a decline.
    await page.evaluate(() => { window.rosterTransferFixture.full(); window.rosterTransferFixture.allowPublication = false; });
    await page.locator('[data-fixture-reload]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-list="selected"] > li').length === 32);
    await action('selected', 0, 'Mark no response');
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('Publication was not confirmed.'));
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.draft.no_response.some(p => p.id === 1)), true);
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.draft.declined.some(p => p.id === 1)), false);
    await page.locator('[data-fixture-reload]').click();
    await page.locator('[data-no_response-list]').getByRole('button', {name: 'Undo no response for Fictional Player 01'}).click();
    await page.locator('[data-save]').click();
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent === 'Draft saved.');
    assert.deepEqual(await page.evaluate(() => window.rosterTransferFixture.draft.no_response), []);
    await page.evaluate(() => { window.rosterTransferFixture.allowPublication = true; });
    await action('selected', 0, 'Mark no response');
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent.includes('selected players published'));
    assert.equal(await page.evaluate(() => window.rosterTransferFixture.draft.publication.players.some(p => p.id === 2)), false);
    // Ordinary Save must use the response's fresh status map, just like a direct transfer.
    await page.evaluate(() => {
      window.rosterTransferFixture.draft.registration_statuses[33] = 'registered';
    });
    await page.locator('[data-list="reserves"] > li').nth(1).getByRole('button', {name: /^Up —/}).click();
    await page.locator('[data-save]').click();
    await page.waitForFunction(() => document.querySelector('[data-status]').textContent === 'Draft saved.');
    assert.equal(await page.locator('[data-list="reserves"] > li').filter({hasText: 'Fictional Player 33'}).locator('[data-registration-status]').innerText(), 'Registered');
    assert.deepEqual(errors, []);
    for (const width of [480,768,1280]) { await page.setViewportSize({width,height:900}); assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false); }
  } finally { await browser.close(); }
});
