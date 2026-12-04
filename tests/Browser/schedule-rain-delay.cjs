// Actual fictional Blade exports; requests never reach an application or external host.
// Export RainDelayTest with CT_RAIN_DELAY_QA_HTML=1 before running this harness.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const directory = path.join(root, 'storage/app/testing/rain-delay');

test('rain delay preview and choices remain readable and explicit across screen sizes', async () => {
  const browser = await chromium.launch({headless: true, channel: 'msedge'});
  try {
    for (const width of [320, 390, 768, 1440]) {
      const page = await browser.newPage({viewport: {width, height: 1000}});
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.hostname !== 'localhost' || route.request().method() !== 'GET') return route.abort();
        const file = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
        if (!file.startsWith(publicRoot + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) return route.abort();
        await route.fulfill({path: file});
      });
      for (const state of ['initial', 'preview', 'applied']) {
        const html = fs.readFileSync(path.join(directory, `${state}.html`), 'utf8')
          .replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, script => script.includes('data-rain-') ? script : '');
        await page.setContent(html, {waitUntil: 'load'});
        await page.addStyleTag({content: '*,*::before,*::after {transition:none!important;animation:none!important}'});
        const panel = page.locator('[data-rain-delay]');
        assert.equal(await panel.count(), 1);
        assert.equal(await panel.getByRole('button', {name: 'Preview rain delay', exact: true}).count(), 1);
        const input = panel.getByLabel('Delay in minutes', {exact: true});
        assert.equal(await input.getAttribute('min'), '1');
        assert.equal(await input.getAttribute('max'), '720');
        assert.deepEqual(await panel.locator('#rain-durations option').evaluateAll(options => options.map(option => option.value)), ['60', '120', '180', '240']);
        assert.deepEqual(await panel.locator('[data-rain-minutes]').evaluateAll(buttons => buttons.map(button => button.dataset.rainMinutes)), ['60', '120', '180', '240']);
        if (state === 'preview') {
          assert.match(await panel.innerText(), /Matches to delay \(2\)/);
          assert.match(await panel.innerText(), /Future-day bookings to clear \(1\)/);
          assert.match(await panel.innerText(), /Published times stay unchanged/);
          assert.match(await panel.innerText(), /10:35:00/);
          assert.equal(await panel.getByRole('button', {name: 'Apply delay and clear listed bookings', exact: true}).count(), 1);
        }
        if (state === 'applied') {
          assert.match(await panel.innerText(), /Rain delay applied/);
          assert.match(await panel.innerText(), /Needs rescheduling \(1\)/);
          assert.match(await panel.innerText(), /Finishes after end of play/);
          assert.equal(await panel.getByRole('link', {name: 'Reschedule remaining matches', exact: true}).count(), 1);
          assert.equal(await panel.getByRole('button', {name: 'Apply delay and clear listed bookings', exact: true}).count(), 0);
        }
        await page.screenshot({path: path.join(directory, `${state}-${width}.png`), fullPage: true});
        assert.deepEqual(await panel.evaluate(element => {
          const failures = [];
          if (document.documentElement.scrollWidth > innerWidth + 1) failures.push('page overflow');
          for (const control of element.querySelectorAll('input:not([type=hidden]):not([type=checkbox]),select,button,.btn')) {
            const box = control.getBoundingClientRect();
            if (box.width && (box.left < -1 || box.right > innerWidth + 1)) failures.push(`clipped ${control.id || control.tagName}`);
            if (box.width && box.height < 43) failures.push(`short touch target ${control.id || control.textContent.trim()} (${box.height}px)`);
          }
          return failures;
        }), [], `${state} layout at ${width}px`);
        if (state === 'preview') {
          await input.fill('95');
          assert.equal(await panel.locator('#rain-apply-form').isVisible(), false, 'edited choices must invalidate old apply');
          assert.equal(await panel.locator('#rain-preview-stale').isVisible(), true);
          await panel.locator('[data-rain-minutes="180"]').click();
          assert.equal(await input.inputValue(), '180');
          assert.equal(await panel.locator('#rain-apply-form button').isDisabled(), true);
        } else {
          await panel.locator('[data-rain-minutes="240"]').click();
          assert.equal(await input.inputValue(), '240');
        }
      }
      assert.deepEqual(errors, [], `browser errors at ${width}px`);
      await page.close();
    }
  } finally { await browser.close(); }
});
