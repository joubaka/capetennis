/** Export fictional Laravel pages with INTERPRO_GUIDED_EXPORT=1 and InterproGuidedFlowTest first. */
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const assert = require('node:assert/strict');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../..');
const directory = path.join(root, 'storage/app/testing/interpro-guided');
const mutations = [];
const server = http.createServer((request, response) => {
  const url = new URL(request.url, 'http://localhost');
  if (url.pathname.startsWith('/audit/')) { request.resume(); response.writeHead(204); response.end(); return; }
  if (request.method === 'POST') {
    let body = ''; request.on('data', chunk => {body += chunk;}); request.on('end', () => {
      mutations.push({path:url.pathname,body});
      if (url.pathname.endsWith('/settings')) { response.writeHead(200, {'Content-Type':'application/json'}); response.end('{"success":true}'); }
      else { response.writeHead(302, {Location:'/workspace#settings'}); response.end(); }
    }); return;
  }
  if (url.pathname.includes('/individual-schedule/') && url.pathname.endsWith('/data')) {
    response.writeHead(200, {'Content-Type':'application/json'}); response.end('{"fixtures":[],"venues":[]}'); return;
  }
  if (['/setup','/workspace','/readonly'].includes(url.pathname) || /^\/backend\/draw\/roundrobin\/\d+$/.test(url.pathname)) {
    const html = fs.readFileSync(path.join(directory, url.pathname === '/setup' ? 'setup.html' : url.pathname === '/readonly' ? 'readonly.html' : 'workspace.html'), 'utf8')
      .replace(/https?:\\\/\\\/[^"'\\\s<>]+/g, '')
      .replace(/https?:\/\/[^/"'\s<>]+(?:\/ct)?/g, '');
    response.writeHead(200, {'Content-Type':'text/html'}); response.end(html); return;
  }
  const relative = decodeURIComponent(url.pathname).replace(/^\/(?:ct\/)?/, '');
  const file = path.resolve(root, 'public', relative);
  if (file.startsWith(path.join(root, 'public') + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
    const mime = {'.js':'application/javascript','.css':'text/css','.woff2':'font/woff2','.woff':'font/woff','.svg':'image/svg+xml','.png':'image/png'}[path.extname(file)] || 'application/octet-stream';
    response.writeHead(200, {'Content-Type':mime}); fs.createReadStream(file).pipe(response); return;
  }
  response.writeHead(404, {'Content-Type':'application/json'}); response.end('{"message":"Fictional browser fixture has no live endpoint."}');
});
(async () => {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const browser = await chromium.launch({channel:process.env.BROWSER_CHANNEL || 'msedge',headless:true});
  try {
    const url = `http://127.0.0.1:${server.address().port}`;
    for (const width of [360,390,768,1440]) {
      const page = await browser.newPage({viewport:{width,height:1050}});
      const pendingRequests = new Set();
      page.on('request', request => pendingRequests.add(request.url()));
      page.on('requestfinished', request => pendingRequests.delete(request.url()));
      page.on('requestfailed', request => pendingRequests.delete(request.url()));
      page.setDefaultNavigationTimeout(10000);
      page.on('dialog', dialog => dialog.accept());
      await page.route('**/*', route => route.request().url().startsWith(url) ? route.continue() : route.abort());
      await page.goto(url + '/setup', {waitUntil:'domcontentloaded'});
      await page.waitForSelector('[data-format-stage="format"]:visible');
      assert.equal(await page.locator('[data-format-stage="challenges"]').isVisible(), false);
      assert.equal(await page.locator('form .btn-primary:visible').count(),1);
      await page.getByRole('button',{name:'Continue to challenge matches'}).click();
      await page.waitForSelector('[data-format-stage="challenges"]:visible');
      assert.equal(await page.locator('[data-format-stage="format"]').isVisible(), false);
      assert.equal(await page.locator('#draw-progress-modal').isVisible(), false, 'Next step must not submit or open save progress');
      await page.locator('#challenge-playoffs').check();
      await page.locator('[name="challenge_pairs[]"][value="10"]').check();
      await page.locator('[name="challenge_continuation"][type="checkbox"]').check();
      assert.equal(await page.locator('[name="challenge_first_result_stands"][type="checkbox"]').isChecked(),true);
      const data = await page.locator('#draw-format-form').evaluate(form => Object.fromEntries(new FormData(form)));
      assert.equal(data.challenge_continuation,'winners');
      assert.equal(data.challenge_first_result_stands,'1');
      await page.screenshot({path:path.join(directory,`setup-${width}.png`),fullPage:true});
      await page.getByRole('button',{name:'Back',exact:true}).click();
      assert.equal(await page.locator('[data-format-stage="format"]').isVisible(),true);
      await page.getByRole('button',{name:'Continue to challenge matches'}).click();
      assert.equal(await page.locator('[name="challenge_pairs[]"][value="10"]').isChecked(),true);
      const setupOverflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 2);
      assert.equal(setupOverflow,false,`setup overflow at ${width}`);
      await page.getByRole('button',{name:'Back',exact:true}).click();
      await page.getByRole('button',{name:'Choose another format'}).click();
      await page.locator('[name="workflow"][value="round_robin"]').check();
      assert.equal(await page.locator('#draw-format-form button[type="submit"]').textContent(),'Continue to groups →');
      await page.goto(url + '/workspace#challenges', {waitUntil:'domcontentloaded'}).catch(error => {console.error('Pending fixture requests', Array.from(pendingRequests)); throw error;});
      await page.waitForSelector('#challenges-pane.active.show');
      assert.equal(await page.locator('#interpro-challenge-settings').isVisible(),true);
      assert.equal(await page.locator('#settings-pane').isVisible(),false);
      assert.equal(await page.locator('[data-guided-heading]').textContent(),'Challenge matches');
      assert.equal(await page.locator('.draw-journey-steps:visible').count(),0);
      assert.equal(await page.locator('[data-journey-next]').isVisible(),false);
      assert.equal(await page.locator('[data-draw-day-publication]').isVisible(),false);
      assert.equal(await page.locator('[data-rr-progression]').isVisible(),false);
      await page.screenshot({path:path.join(directory,`challenges-${width}.png`),fullPage:true});
      const beforeSkip = mutations.length;
      await page.getByRole('button',{name:'Continue without challenges'}).click();
      await page.waitForURL('**/*#groups');
      assert.equal(mutations.length,beforeSkip,'No challenge choices continues without a mutation');
      await page.waitForSelector('#groups-pane.active.show');
      assert.equal(await page.getByText('Four groups: A–D',{exact:true}).isVisible(),true);
      assert.equal(await page.locator('#groups-tab-boxes option').count(),1);
      assert.equal(await page.locator('#groups-tab-boxes').inputValue(),'4');
      assert.equal(await page.locator('[data-journey-next]').isVisible(),false,'Player save provides the initial primary action');
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 2),false);
      await page.goto(url + '/workspace#settings', {waitUntil:'domcontentloaded'});
      await page.waitForSelector('#settings-pane.active.show');
      assert.equal(await page.locator('#btn-save-settings').textContent(),'Continue to players →');
      const beforeScoring = mutations.length;
      await page.locator('#btn-save-settings').click();
      await page.waitForURL('**/*#groups');
      assert.equal(mutations.length,beforeScoring,'Unchanged scoring continues without a mutation');
      await page.goto(url + '/workspace#settings', {waitUntil:'domcontentloaded'});
      await page.locator('#score-format').selectOption('best_of_3_full');
      await page.locator('#btn-save-settings').click();
      await page.waitForURL('**/*#groups');
      assert.equal(mutations.length,beforeScoring+1,'Changed scoring saves once before continuing');
      await page.goto(url + '/setup', {waitUntil:'domcontentloaded'});
      await page.getByRole('button',{name:'Continue to challenge matches'}).click();
      await page.locator('#challenge-playoffs').check();
      await page.locator('[name="challenge_pairs[]"][value="10"]').check();
      await page.locator('#confirm-format-reset').check();
      await page.locator('#draw-format-form button[type="submit"]').click();
      await page.waitForURL('**/workspace#settings');
      assert.equal(await page.locator('#settings-pane').isVisible(),true);
      await page.locator('#btn-save-settings').click();
      await page.waitForURL('**/*#groups');
      await page.goto(url + '/readonly#settings', {waitUntil:'domcontentloaded'});
      await page.waitForSelector('#settings-pane.active.show');
      assert.equal(await page.locator('[data-journey-next]').isVisible(),true,'Read-only scoring keeps navigation forward');
      assert.equal(await page.locator('#btn-save-settings').isDisabled(),true,'Read-only scoring cannot submit');
      console.log(`PASS ${width}px staged setup, Back preserves choices, dedicated challenge workspace`);
      await page.close();
    }
  } finally { await browser.close(); server.close(); }
})().catch(error => {console.error(error);server.close();process.exitCode=1;});
