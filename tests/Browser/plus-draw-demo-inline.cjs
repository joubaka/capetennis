/* Fictional Laravel-rendered linked non-Plus draw; intercepted preview requests only. */
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..'), publicRoot = path.join(root, 'public');
const fixtureRoot = path.join(root, 'storage/framework/testing/plus-draw-ratings');
const html = fs.readFileSync(path.join(fixtureRoot, 'linked-nonplus-demo.html'), 'utf8');
const choices = JSON.parse(html.match(/<script type="application\/json" data-plus-demo-choices>([\s\S]*?)<\/script>/)[1]);
const eligible = choices.filter(choice => choice.inline);
assert.ok(eligible.length, 'Verified linked non-Plus opponent metadata exists');
(async () => {
  const browser = await chromium.launch({channel:'msedge', headless:true});
  try {
    for (const width of [320,390,768,1440]) {
      const page = await browser.newPage({viewport:{width,height:950}}), posts = [], privateRequests = [], errors = [];
      let used = false, unavailable = true;
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/__inline') return route.fulfill({contentType:'text/html', body:html});
        if (/player-overview|name-ratings/.test(url.pathname)) privateRequests.push(url.pathname);
        if (/\/draws\/\d+\/plus-demo$/.test(url.pathname)) {
          assert.equal(route.request().method(),'POST');
          const payload = route.request().postDataJSON(); posts.push(payload);
          if (used) return route.fulfill({json:{state:'used'}});
          if (unavailable) { unavailable=false; return route.fulfill({status:422,json:{message:'Both ratings are not yet available. Your preview has not been used.'}}); }
          const choice=choices.find(choice => choice.id === payload.fixture_id); assert.ok(choice);
          used=true;
          return route.fulfill({json:{state:'preview',matchup:{players:choice.names.map((name,i)=>({name,score:61.2+i,confidence:'Medium',suggested:false,local:false,historical:false})),pool:'Green/Yellow ball',label:'CTR',as_of:'2026-12-03',stale:false}}});
        }
        const target=path.resolve(publicRoot,'.'+decodeURIComponent(url.pathname));
        if (target.startsWith(publicRoot+path.sep) && fs.existsSync(target) && fs.statSync(target).isFile()) return route.fulfill({path:target});
        return route.fulfill({status:204,body:''});
      });
      await page.goto('http://localhost/__inline',{waitUntil:'networkidle'});
      const inline=page.locator('[data-plus-demo-inline]').first(); await inline.waitFor();
      assert.equal(posts.length,0,'No rating preload');
      assert.equal(await inline.locator('.plus-demo-inline-label').innerText(),'Click here');
      assert.equal(await inline.locator('.plus-demo-inline-plus').innerText(),'Plus+');
      assert.equal(await inline.locator('.plus-demo-inline-badge').innerText(),'CTR\n?','Teaser never invents or preloads a numeric rating');
      const plusBox=await inline.locator('.plus-demo-inline-plus').boundingBox(), labelBox=await inline.locator('.plus-demo-inline-label').boundingBox();
      assert.ok(plusBox.y+plusBox.height<=labelBox.y,'Tiny Plus+ sits above Click here');
      assert.ok((await inline.boundingBox()).height<=28,'Preview badge stays compact');
      assert.equal(await page.locator('[data-plus-demo-open]').isVisible(),true,'Top chooser remains');
      const fixtureId=Number(await inline.getAttribute('data-plus-demo-inline'));
      const selected=eligible.find(choice=>choice.id===fixtureId); assert.ok(selected);
      const bindings=await page.locator('[data-plus-demo-inline]').evaluateAll(nodes=>nodes.map(node=>({id:Number(node.dataset.plusDemoInline),registration:Number(node.closest('.fm-player-identity')?.dataset.publicDrawRegistration || node.previousElementSibling?.dataset.publicDrawRegistration),player:Number((node.closest('.fm-player-identity')?.querySelector('a.fm-player-link')?.getAttribute('href') || '').match(/\/players\/(\d+)\/public-profile/)?.[1] || node.previousElementSibling?.dataset.publicDrawPlayer || 0),match:node.closest('[data-match]')?.dataset.match})));
      for(const binding of bindings){const choice=eligible.find(choice=>choice.id===binding.id);assert.ok(choice);if(binding.registration)assert.equal(binding.registration,choice.inline.registration_id);else assert.equal(binding.player,choice.inline.player_id);if(binding.match!==undefined)assert.equal(binding.match,String(choice.key));}
      await page.evaluate(choice=>{
        const host=document.getElementById('round-robin-app') || document.querySelector('main') || document.body;
        const list=document.createElement('span'); list.id='qa-unbound-opponent'; list.dataset.publicDrawRegistration=choice.inline.registration_id; list.textContent='Unbound opponent list';
        const winner=document.createElement('div'); winner.className='fm-winner-endpoint'; winner.dataset.match=choice.key;
        winner.innerHTML='<span id="qa-winner-opponent" data-public-draw-registration="'+choice.inline.registration_id+'">Winner endpoint</span>';
        const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('width','280');svg.setAttribute('height','45');
        svg.innerHTML='<g data-fixture-id="'+choice.id+'"><text id="qa-inline-svg-name" x="5" y="20" data-public-draw-registration="'+choice.inline.registration_id+'">Opponent</text><text id="qa-inline-svg-score" x="230" y="20">6 4</text></g>';
        host.append(list,winner,svg);
      },selected);
      const svgControl=page.locator('#qa-inline-svg-name + [data-plus-demo-inline]');await svgControl.waitFor();
      assert.equal(await page.locator('#qa-unbound-opponent + [data-plus-demo-inline]').count(),0,'Unbound player lists never invent a fixture');
      assert.equal(await page.locator('.fm-winner-endpoint [data-plus-demo-inline]').count(),0,'Winner endpoints never receive assigned-match controls');
      const initialX=Number(await svgControl.getAttribute('x'));
      await page.locator('#qa-inline-svg-name').evaluate(el=>el.firstChild.data='Longer opponent');
      await page.waitForFunction(x=>Number(document.querySelector('#qa-inline-svg-name + [data-plus-demo-inline]')?.getAttribute('x'))>x,initialX);
      assert.equal(await page.locator('#qa-inline-svg-name').textContent(),'Longer opponent','Live SVG layout never truncates or changes the name');
      assert.equal(await svgControl.evaluate(el=>el.getBoundingClientRect().right<document.querySelector('#qa-inline-svg-score').getBoundingClientRect().left),true);
      await page.locator('#qa-inline-svg-name').evaluate(el=>el.firstChild.data='Extremely long opponent name without spare score lane');
      await svgControl.waitFor({state:'detached'});
      await page.locator('#qa-inline-svg-name').evaluate(el=>el.firstChild.data='Opponent');await svgControl.waitFor();
      await page.locator('#qa-inline-svg-name').evaluate(el=>el.dataset.publicDrawRegistration='999999');await svgControl.waitFor({state:'detached'});
      await page.locator('#qa-inline-svg-name').evaluate((el,id)=>el.dataset.publicDrawRegistration=id,selected.inline.registration_id);await svgControl.waitFor();
      await page.waitForTimeout(80);
      assert.equal(await svgControl.count(),1,'SVG remaps settle with one control');
      assert.equal(posts.length,0,'Live layout and remaps do not consume a preview');
      await inline.focus(); await inline.press('Enter');
      const dialog=page.locator('.plus-demo-dialog'); await dialog.waitFor();
      await page.getByText('Both ratings are not yet available. Your preview has not been used.',{exact:true}).waitFor();
      assert.equal(used,false,'Unavailable pair preserves chance');
      assert.deepEqual(posts,[{fixture_id:fixtureId}],'Intentional inline click selects exact fixture automatically');
      await dialog.press('Escape'); await inline.click();
      await page.locator('[data-plus-demo-sample]').waitFor({state:'visible'});
      for(const name of selected.names)assert.ok((await page.locator('[data-plus-demo-ratings]').innerText()).includes(name));
      assert.match(await page.locator('[data-plus-demo-benefit]').innerText(),/subscribe to Player Plus/);
      await page.screenshot({path:path.join(fixtureRoot,`linked-inline-preview-${width}.png`)});
      await dialog.press('Escape'); await inline.click();
      await page.locator('[data-plus-demo-gate]').waitFor({state:'visible'});
      assert.equal(posts.length,2,'Used inline click gates without another request');
      await dialog.press('Escape'); await page.locator('[data-plus-demo-open]').click();
      assert.equal(await page.locator('[data-plus-demo-gate]').isVisible(),true,'Top chooser shares successful-use gate');
      await dialog.press('Escape');
      await page.screenshot({path:path.join(fixtureRoot,`linked-inline-draw-${width}.png`)});
      assert.deepEqual(privateRequests,[]); assert.deepEqual(errors,[]);
      await page.close(); console.log(`PASS inline non-Plus ${width}px: exact opponent, intentional once-off request, retries, subscription gate, top prompt retained`);
    }
  } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
