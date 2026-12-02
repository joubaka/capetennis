/* Fictional PHP projection mounted through the same AJAX/custom-element boundary. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '../..');
const output = path.join(root, 'storage/app/testing/standard-bracket');
const payload = JSON.parse(fs.readFileSync(path.join(output, 'projection.json'), 'utf8'));
(async () => {
  const browser = await chromium.launch({channel:'msedge', headless:true});
  try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    for (const width of [375, 768, 1440]) {
      await page.setViewportSize({width, height:1000});
      await page.setContent('<div id="ajax"></div><style>body{margin:0} #ajax{max-width:100%}</style>');
      for (const css of ['flexible-monrad', 'tennis-bracket']) await page.addStyleTag({path:path.join(root, 'public/css', css+'.css')});
      for (const js of ['tennis-bracket-layout', 'tennis-bracket', 'interpro-bracket']) await page.addScriptTag({path:path.join(root, 'public/js', js+'.js')});
      await page.evaluate(data => {document.querySelector('#ajax').innerHTML = '<ct-interpro-bracket class="interpro-board-host"><script type="application/json" data-interpro-payload>'+JSON.stringify(data)+'</script><p data-bracket-loading>Loading…</p></ct-interpro-bracket>';}, payload);
      await page.waitForSelector('ct-interpro-bracket[data-rendered="true"]');
      assert.equal(await page.locator('.fm-match').count(), 4);
      assert.equal(await page.locator('.fm-winner-endpoint').count(), 2);
      assert.equal(await page.locator('.fm-slot strong[data-slot]').count(), 2);
      assert.equal(await page.locator('.fm-match-schedule').count(), 1);
      assert.equal(await page.locator('body').evaluate(body => body.scrollWidth <= innerWidth), true, 'Page stays within viewport');
      assert.equal(await page.locator('.fm-section-label').evaluateAll(nodes => new Set(nodes.map(node => node.offsetLeft)).size), 1, 'All section titles share left alignment');
      assert.equal(await page.locator('.fm-slot').evaluateAll(nodes => nodes.every(node => getComputedStyle(node).height === '32px')), true, 'Rows use canonical 32px height');
      assert.equal(await page.locator('.fm-winner-label').evaluateAll(nodes => nodes.some(node => node.textContent.includes('null'))), false);
      await page.screenshot({path:path.join(output, 'width-'+width+'.png'), fullPage:true});
    }
    assert.deepEqual(errors, []);
    console.log('Passed standard playoff AJAX rendering at 375, 768 and 1440 pixels: 4 matches, 2 endpoints, aligned sections, canonical rows, per-player scores, schedule and contained horizontal scrolling.');
  } finally { await browser.close(); }
})().catch(error => {console.error(error); process.exitCode=1;});
