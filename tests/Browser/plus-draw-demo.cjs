/* Real Laravel-rendered fictional draw with exact two-player POST fixtures; never live requests. */
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..'), publicRoot = path.join(root,'public');
const fixtureRoot = path.join(root,'storage/framework/testing/plus-draw-ratings');
const html = fs.readFileSync(path.join(fixtureRoot,'guest-demo.html'),'utf8');
const choices = JSON.parse(html.match(/<script type="application\/json" data-plus-demo-choices>([\s\S]*?)<\/script>/)[1]);
assert.ok(choices.length >= 2, 'At least two actual assigned matchups in fixture');
(async()=>{
  const browser = await chromium.launch({channel:'msedge',headless:true});
  try {
    for (const width of [320,390,768,1440]) {
      const context = await browser.newContext({viewport:{width,height:900}});
      await context.addInitScript(()=>{ localStorage.setItem('ct.plus.matchup-demo.used.v1','1'); document.cookie='ct_plus_matchup_demo=1'; });
      const page = await context.newPage(), errors=[], posts=[], privateRequests=[];
      let serverUsed=false, unavailable=true, networkFailure=true;
      page.on('pageerror', e=>errors.push(e.message));
      await page.route('**/*', route=>{
        const request=route.request(), url=new URL(request.url());
        if (/player-overview|name-ratings/.test(url.pathname)) privateRequests.push(url.pathname);
        if (url.pathname==='/__demo') return route.fulfill({contentType:'text/html',body:html.replace('data-used="0"',`data-used="${serverUsed?'1':'0'}"`)});
        if (/\/draws\/\d+\/plus-demo$/.test(url.pathname)) {
          assert.equal(request.method(),'POST'); assert.ok(request.headers()['x-csrf-token']);
          const payload=request.postDataJSON(); posts.push(payload);
          if(serverUsed)return route.fulfill({json:{state:'used'}});
          if(unavailable){unavailable=false;return route.fulfill({status:422,json:{message:'Both ratings are not yet available. Your preview has not been used.'}});}
          if(networkFailure){networkFailure=false;return route.abort('failed');}
          const selected=choices.find(c=>c.id===payload.fixture_id); assert.ok(selected); serverUsed=true;
          return route.fulfill({json:{state:'preview',matchup:{players:selected.names.map((name,i)=>({name,score:64.2+i,confidence:'Medium',suggested:false,local:false,historical:false})),pool:'Green/Yellow ball',label:'CTR',as_of:'2026-12-03',stale:true}}});
        }
        const file=path.resolve(publicRoot,'.'+decodeURIComponent(url.pathname));
        return url.hostname==='localhost'&&file.startsWith(publicRoot+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile()?route.fulfill({path:file}):route.fulfill({status:204,body:''});
      });
      await page.goto('http://localhost/__demo',{waitUntil:'networkidle'});
      const button=page.locator('[data-plus-demo-open]'); await button.waitFor({state:'visible'});
      assert.equal(await button.innerText(), 'Plus+ · Click here');
      assert.equal(await button.evaluate(el=>getComputedStyle(el).backgroundColor),'rgb(18, 50, 83)');
      assert.equal(posts.length,0,'No score request before explicit matchup selection');
      assert.equal(await page.locator('[data-plus-demo-name], [data-plus-demo-match]').count(),0,'Bracket identities/geometry unchanged');
      assert.equal(await page.locator('.fm-player-link[role=button]').count(),0,'Profile links retain navigation');
      await button.focus();await button.press('Enter');
      const dialog=page.locator('dialog.plus-demo-dialog'); await dialog.waitFor({state:'visible'});
      assert.equal(posts.length,0,'Opening picker does not consume preview');
      await page.locator('[data-plus-demo-benefit]').waitFor({state:'visible'});
      assert.match(await page.locator('[data-plus-demo-benefit]').innerText(),/benefits you get when you subscribe to Player Plus/);
      assert.match(await page.locator('[data-plus-demo-benefit]').innerText(),/assigned opponents in published individual draws/);
      await page.locator('[data-plus-demo-fixture]').selectOption(String(choices[1].id));
      await page.locator('[data-plus-demo-view]').click();
      await page.getByText('Both ratings are not yet available. Your preview has not been used.',{exact:true}).waitFor();
      assert.equal(serverUsed,false);
      await page.locator('[data-plus-demo-view]').click();
      await page.getByText('The preview could not be loaded. Please try again.',{exact:true}).waitFor();
      assert.equal(serverUsed,false);
      await page.locator('[data-plus-demo-view]').click();
      await page.locator('[data-plus-demo-sample]').waitFor({state:'visible'});
      assert.deepEqual(posts.map(x=>x.fixture_id),[choices[1].id,choices[1].id,choices[1].id]);
      const ratings=await page.locator('[data-plus-demo-ratings]').innerText();
      choices[1].names.forEach(name=>assert.ok(ratings.includes(name),'Exact selected matchup names'));
      assert.match(ratings,/64\.2[\s\S]*65\.2/);assert.match(await dialog.innerText(),/Update pending/);
      assert.equal(await dialog.evaluate(e=>e.scrollWidth<=e.clientWidth+1),true,'Mobile dialog contains content');
      await page.screenshot({path:path.join(fixtureRoot,`demo-real-${width}.png`)});
      await dialog.press('Escape');assert.equal(await button.evaluate(e=>document.activeElement===e),true);
      await button.click();assert.equal(await page.locator('[data-plus-demo-gate]').isVisible(),true);
      assert.equal(posts.length,3,'Second click gates without requesting another pair');
      await dialog.press('Escape');await page.reload({waitUntil:'networkidle'});await button.click();
      assert.equal(await page.locator('[data-plus-demo-gate]').isVisible(),true,'Server-used state survives reload');
      await page.screenshot({path:path.join(fixtureRoot,`demo-real-gate-${width}.png`)});
      assert.deepEqual(privateRequests,[]);assert.deepEqual(errors,[]);
      await context.close();
    }
    console.log('Real matchup demo passed: 320/390/768/1440, exact selected pair POST, unavailable retry, once/reload gate, old-marker ignored, keyboard/focus, private endpoints untouched.');
  }finally{await browser.close();}
})();
