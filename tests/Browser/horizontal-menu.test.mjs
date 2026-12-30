import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { test } from 'node:test';

const { chromium } = createRequire(import.meta.url)('playwright');
const asset = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');

test('Super Admin hover, group navigation, dismissal and keyboard activation', async t => {
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  t.after(() => browser.close());
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  page.setDefaultTimeout(2000);
  await page.setContent(`
    <style>
      li { list-style:none } .menu-item:not(.open) > .menu-sub { display:none }
      summary, a { display:block; width:200px; height:40px }
    </style>
    <nav id="layout-menu" class="menu-horizontal"><ul class="menu-inner">
      <li class="menu-item"><a href="#" class="menu-link menu-toggle"><div>Super Admin</div></a>
        <ul class="menu-sub" data-sa-directory>
          <li class="menu-item"><details name="group"><summary>People</summary><a href="#">Players</a></details></li>
          <li class="menu-item"><details name="group"><summary>Finance</summary><a href="#">Refunds</a></details></li>
        </ul>
      </li>
    </ul></nav>`);
  await page.addScriptTag({ content: 'window.Helpers = { LAYOUT_BREAKPOINT:1200, isMobileDevice:()=>false, isRtl:()=>false, isDarkStyle:()=>false, scrollToActive(){} };' });
  await page.addScriptTag({ content: asset('public/assets/vendor/js/menu.js') });
  // Exercise the real initialization without loading unrelated dashboard plugins.
  const init = folder => asset(folder + '/assets/js/main.js').split('let menuToggler =')[0].trim();
  assert.equal(init('resources').replaceAll('\r', ''), init('public').replaceAll('\r', ''));
  await page.addScriptTag({ content: init('public') + '\n})();' });
  const toggle = page.locator('.menu-toggle');
  const directory = page.locator('[data-sa-directory]');
  await toggle.locator('div').hover();
  await page.getByText('People').hover({position:{x:190,y:20}});
  await page.getByText('Players').hover();
  await page.getByText('Finance').hover();
  await page.getByText('Refunds').hover();
  assert.equal(await page.getByText('Players').isVisible(), false);
  await page.mouse.move(800, 650);
  await directory.waitFor({state:'hidden'});
  assert.equal(await directory.locator('details[open]').count(), 0);
  await toggle.press('Enter');
  await page.getByText('People').press('Space');
  await page.getByText('Players').waitFor({state:'visible'});
});
