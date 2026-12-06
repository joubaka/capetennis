// Actual fictional Laravel exports; all requests intercepted and polling uses a local fake clock.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),{chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'),pub=path.join(root,'public'),html=fs.readFileSync(path.join(root,'storage/app/testing/event-position-rankings.html'),'utf8'),initial=JSON.parse(fs.readFileSync(path.join(root,'storage/app/testing/event-position-rankings.json'),'utf8'));
(async()=>{const browser=await chromium.launch({channel:'msedge',headless:true}),reports=[];try{for(const width of [320,390,768,1440]){
 let payload=structuredClone(initial),status=200,calls=0;const errors=[],headers=[];const page=await browser.newPage({viewport:{width,height:900}});await page.clock.install();page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',route=>{const u=new URL(route.request().url());if(u.pathname==='/fixture')return route.fulfill({contentType:'text/html',body:html});
  if(u.pathname.endsWith('/live')){calls++;headers.push(route.request().headers());return route.fulfill({status,headers:{ETag:'"fixture-'+calls+'"'},...(status===200?{json:payload}:{body:''})});}
  const file=path.resolve(pub,'.'+decodeURIComponent(u.pathname));if(file.startsWith(pub+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});return route.fulfill({status:204,body:''});
 });await page.goto('http://localhost/fixture',{waitUntil:'networkidle'});await page.clock.pauseAt(await page.evaluate(()=>Date.now()+1000));
 const picker=page.locator('[data-position-division]'),search=page.locator('[data-position-search]'),section=page.locator(`[data-position-category="${initial.divisions[0].id}"]`);
 assert.equal(await page.locator('h1').textContent(),initial.title);assert.equal(await page.locator('[data-position-category]').count(),6);
 assert.deepEqual(await section.locator('.public-ranking-rank').allTextContents(),initial.divisions[0].rows.map(r=>'#'+r.position));
 assert.equal(await page.locator('[data-position-summary="divisions"]').textContent(),'6');
 assert.equal(await page.locator('[data-position-summary="players"]').textContent(),String(initial.divisions.reduce((sum,d)=>sum+d.rows.length,0)));
 assert.equal(await section.locator('thead th').count(),2);
 assert(!initial.divisions[0].rows.some(r=>[2,4,6].includes(r.position)));assert(initial.divisions[0].rows.some(r=>r.position===13));
 assert.equal(await section.locator('.position-draw-action').first().getAttribute('aria-label'),'View draw for '+initial.divisions[0].rows[0].name);
 assert.equal(await section.locator('.public-ranking-player__action').first().isVisible(),true);
 if(width<768){const widths=await section.locator('tbody tr').first().locator('td').evaluateAll(nodes=>nodes.map(n=>n.getBoundingClientRect().width));assert(widths[1]>widths[0],'Player gets the widest mobile column');const size=await section.locator('.position-draw-action').first().boundingBox();assert(size.width>=44&&size.height>=44);}
 const out=path.join(root,'storage/app/testing/event-position-rankings-browser');fs.mkdirSync(out,{recursive:true});await page.screenshot({path:path.join(out,`style-${width}.png`)});
 await search.fill('No matching fictional player');assert.equal(await page.locator('[data-position-category]:visible').count(),0);await search.fill('');
 await picker.selectOption(String(initial.divisions[0].id));await search.fill('Player 13');assert.equal(await section.locator('[data-position-name]:visible').count(),1);
 payload.divisions[0].rows.find(r=>r.position===13).name='Updated Player 13 Example';
 const next=page.waitForResponse(r=>r.url().endsWith('/live'));await page.clock.runFor(20001);await next;await page.waitForFunction(()=>document.body.textContent.includes('Updated Player 13 Example'));
 assert.equal(await picker.inputValue(),String(initial.divisions[0].id));assert.equal(await search.inputValue(),'Player 13');assert.equal(await section.locator('[data-position-name]:visible').count(),1);
 assert.equal(await section.locator('[data-position-name]:visible .position-draw-action').getAttribute('aria-label'),'View draw for Updated Player 13 Example');
 status=304;const unchanged=page.waitForResponse(r=>r.url().endsWith('/live'));await page.clock.runFor(20001);await unchanged;assert(headers.at(-1)['if-none-match']);assert((await section.textContent()).includes('Updated Player 13'));
 const count=calls;await page.evaluate(()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true});document.dispatchEvent(new Event('visibilitychange'));});await page.clock.runFor(60001);assert.equal(calls,count,'Hidden pages pause polling');
 payload.divisions[0].complete=false;payload.divisions[0].rows=[];status=200;const reopen=page.waitForResponse(r=>r.url().endsWith('/live'));await page.evaluate(()=>{Object.defineProperty(document,'hidden',{configurable:true,value:false});document.dispatchEvent(new Event('visibilitychange'));});await reopen;await page.waitForFunction(()=>document.querySelector('[data-position-divisions]').textContent.includes('Results under review'));
 assert.equal(await section.locator('[data-position-name]').count(),0);assert.equal(await search.inputValue(),'Player 13');
 assert.equal(await page.locator('[data-position-summary="complete"]').textContent(),'5');
 const resume=page.waitForResponse(r=>r.url().endsWith('/live'));await page.evaluate(()=>{window.dispatchEvent(new Event('pagehide'));window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}));});await resume;assert(!headers.at(-1)['if-none-match'],'BFCache resume resets ETag');
 await page.emulateMedia({media:'print'});assert.equal(await page.locator('.public-ranking-tools').isVisible(),false);assert((await page.locator('[data-position-print-context]').textContent()).includes('Player 13'));await page.emulateMedia({media:'screen'});
 assert(await page.locator('[data-event-position-ranking]').evaluate(n=>n.getBoundingClientRect().right<=innerWidth+1));
 await page.screenshot({path:path.join(out,`style-review-${width}.png`)});
 status=404;const hidden=page.waitForResponse(r=>r.url().endsWith('/live'));await page.clock.runFor(20001);await hidden;await page.waitForFunction(()=>document.querySelector('[data-position-status]').textContent.includes('currently unavailable'));assert.equal(await page.locator('[data-position-name]').count(),0);
 assert.deepEqual(errors,[]);reports.push({width,calls});await page.close();
 }console.log(JSON.stringify(reports,null,2));}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
