const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');

// Fictional existing renderer fixture, with current shipped menu/dialog markup.
function fixture(readOnly, hidden = false, drawId = 99001) {
  let html = fs.readFileSync('storage/app/testing/standard-bracket/monrad.html', 'utf8');
  const editor = fs.readFileSync('resources/views/backend/draw/partials/flexible-monrad-editor.blade.php', 'utf8');
  html = html.replace(/<div class="fm-board-heading">[\s\S]*?<div id="fm-scroll"/, editor.match(/<div class="fm-board-heading">[\s\S]*?<div id="fm-scroll"/)[0]);
  html = html.replace('<script id="fm-config"', editor.match(/<dialog id="fm-seed-display-dialog"[\s\S]*?<\/dialog>/)[0] + '<script id="fm-config"');
  const config = JSON.parse(html.match(/<script id="fm-config"[^>]*>([\s\S]*?)<\/script>/)[1]);
  const bracket = JSON.parse(fs.readFileSync('storage/app/testing/standard-bracket/monrad32.json', 'utf8'));
  Object.assign(config, {demo: false, drawId, readOnly, canEdit: false, canScore: false});
  Object.assign(config.state, {draft: {...bracket.draft, seeds: hidden ? {} : Object.fromEntries(Array.from({length:32}, (_, i) => [i+1,i+1]))},
    players: Array.from({length:32}, (_, i) => ({id:i+1,name:`Fictional Player ${i+1}`}))});
  return html.replace(/(<script id="fm-config"[^>]*>)[\s\S]*?(<\/script>)/, (_, a, b) => a + JSON.stringify(config) + b);
}

for (const width of [390, 1440]) test(`viewer seed choices persist without changing draw at ${width}px`, async () => {
  const browser = await chromium.launch({headless:true, executablePath:process.env.CT_BROWSER_EXECUTABLE});
  try {
    const page = await browser.newPage({viewport:{width,height:900}});
    const errors = [], mutations = [];
    page.on('pageerror', error => errors.push(error.message));
    let html = fixture(true);
    await page.route('**/*', route => {
      const req = route.request(), url = new URL(req.url());
      if (req.method() !== 'GET') mutations.push(req.method() + ' ' + url.pathname);
      if (url.pathname === '/review') return route.fulfill({contentType:'text/html',body:html});
      const file = path.resolve('public', '.' + url.pathname);
      return file.startsWith(path.resolve('public') + path.sep) && fs.existsSync(file) ? route.fulfill({path:file}) : route.fulfill({body:'{}'});
    });
    const seeds = () => page.locator('#fm-board .fm-player-seed').allTextContents();
    const positions = () => page.locator('#fm-board .fm-slot').allTextContents().then(rows => rows.map(text => text.replace(/\s*\[\d+\]/g,'')));
    async function select(value, count) {
      await page.locator('#fm-draw-options summary').click();
      await page.locator('#fm-seed-display-open').click();
      await page.locator('#fm-seed-display-mode').selectOption(value);
      if (count) await page.locator('#fm-seed-display-count').fill(String(count));
      await page.locator('#fm-seed-display-form button').click();
      assert.equal(await page.locator('#fm-seed-display-dialog').evaluate(dialog => dialog.open), false);
    }
    await page.goto('http://seed.test/review');
    await page.waitForSelector('#fm-board .fm-player-seed');
    const original = await positions();
    assert.equal((await seeds()).length,32);
    for (const [value, expected] of [['4',4],['8',8],['0',0],['all',32],['custom',6]]) {
      await select(value, value === 'custom' ? 6 : null);
      assert.equal((await seeds()).length,expected);
      const printed = await page.locator('#fm-print-content').textContent();
      assert.equal((printed.match(/\[\d+\]/g) || []).length,expected,'Printable player labels respect the choice');
      assert.deepEqual(await positions(),original);
      assert.equal(await page.locator('#fm-app').getAttribute('data-dirty'),'false');
    }
    await page.reload();
    assert.equal((await seeds()).length,6,'Preference survives reload');
    await page.emulateMedia({media:'print'});
    assert.equal(await page.locator('#fm-draw-options').isVisible(),false,'Draw menu is omitted from printing');
    await page.emulateMedia({media:'screen'});
    await page.locator('#fm-draw-options summary').click();
    await page.locator('#fm-seed-display-open').click();
    assert.equal(await page.locator('#fm-seed-display-dialog').evaluate(dialog => dialog.getBoundingClientRect().width <= innerWidth),true);
    await page.screenshot({path:`storage/app/testing/standard-bracket/seed-display-${width}.png`});
    await page.locator('#fm-seed-display-dialog .fm-close').click();
    html = fixture(false);
    await page.reload();
    assert.equal((await seeds()).length,6,'Same draw preference applies to admin renderer');
    html = fixture(true, false, 99002);
    await page.reload();
    assert.equal((await seeds()).length,32,'Different draw keeps its own preference');
    html = fixture(true,true);
    await page.reload();
    await select('all');
    assert.equal((await seeds()).length,0,'Hidden seed data cannot be recovered by choosing All');
    assert.deepEqual(mutations,[]);
    assert.deepEqual(errors,[]);
  } finally { await browser.close(); }
});
