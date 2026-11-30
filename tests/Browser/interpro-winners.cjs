/* Actual Laravel-rendered fictional winner-continuation snapshots; no live requests. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');
const output = path.join(root, 'storage/app/testing/interpro-preview');
const publicRoot = path.join(root, 'public');
const mime = file => ({'.html':'text/html','.css':'text/css','.js':'application/javascript','.woff2':'font/woff2'}[path.extname(file)] || 'application/octet-stream');
(async () => {
  const browser = await chromium.launch({channel:'msedge', headless:true});
  try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
      const pathname = decodeURIComponent(new URL(route.request().url()).pathname);
      const preview = path.resolve(output, '.' + pathname);
      const asset = path.resolve(publicRoot, '.' + pathname.replace(/^\/ct(?:\/public)?\//, '/'));
      const file = [preview,asset].find(candidate =>
        (candidate.startsWith(output + path.sep) || candidate.startsWith(publicRoot + path.sep))
        && fs.existsSync(candidate) && fs.statSync(candidate).isFile());
      if (!file) return route.fulfill({status:404,body:''});
      await route.fulfill({contentType:mime(file),body:fs.readFileSync(file)});
    });
    for (const filename of ['winners-planning','winners-final']) {
      for (const width of [360,390,768,1440]) {
        await page.setViewportSize({width,height:1000});
        await page.goto('http://localhost/' + filename + '.html');
        await page.waitForSelector('ct-interpro-bracket[data-rendered="true"]');
        const board = page.locator('[data-board="challenges"]');
        assert.equal(await board.locator('.fm-match').count(),9);
        assert.deepEqual(await board.locator('.fm-round-title').allTextContents(),
          ['Challenge round 1','Challenge round 2','Challenge round 3','Challenge round 4']);
        assert.equal(await board.locator('[data-match="8001"]').count(),1);
        assert.match(await board.locator('[data-terminal-from="8001"]').innerText(),/Challenge winner/i);
        assert.equal(await board.locator('[data-match="8001"] .fm-slot').count(),2);
        const scroll = board.locator('..');
        assert.ok(await scroll.evaluate(element => element.scrollWidth > element.clientWidth), 'native bracket scroll remains available');
        await board.locator('[data-match="8001"]').evaluate(element => element.scrollIntoView({inline:'center',block:'nearest'}));
        const final = await board.locator('[data-match="8001"]').boundingBox();
        assert.ok(final.x < width && final.x + final.width > 0, 'final challenge can be reached: ' + JSON.stringify({width,final,scroll:await scroll.evaluate(element => ({left:element.scrollLeft,width:element.clientWidth,total:element.scrollWidth}))}));
        await board.locator('..').screenshot({path:path.join(output,filename+'-'+width+'.png')});
        if (filename === 'winners-final') assert.equal(await board.locator('[data-match="8001"] .fm-player-identity').count(),2);
      }
    }
    assert.deepEqual(errors,[]);
    process.stdout.write('Winner-continuation brackets passed at 360, 390, 768 and 1440 pixels.\n');
  } finally {await browser.close();}
})().catch(error => {console.error(error);process.exitCode=1;});
