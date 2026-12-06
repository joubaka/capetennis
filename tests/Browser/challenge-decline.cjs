// Fictional Blade exports from ChallengeDeclineTest; every network request intercepted.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require('playwright');const root=path.resolve(__dirname,'../..'),pub=path.join(root,'public');
const html=Object.fromEntries(['before','pending','completed'].map(k=>[k,fs.readFileSync(path.join(root,`storage/app/testing/challenge-decline-${k}.html`),'utf8')]));
(async()=>{const browser=await chromium.launch({channel:'msedge',headless:true});const report=[];
try{for(const width of [320,390,1440]){
 let state='before',fail=false;const writes=[],errors=[];const page=await browser.newPage({viewport:{width,height:900}});
 page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',route=>{const req=route.request(),url=new URL(req.url());
  if(req.method()==='PUT'&&url.pathname.endsWith('/challenge-decline')){
   writes.push(req.postDataJSON());if(fail)return route.fulfill({status:409,json:{message:'The draw changed. Reload before saving.'}});
   state=req.postDataJSON().declined?'pending':'before';return route.fulfill({json:{message:'Saved'}});
  }
  if(url.pathname==='/fixture')return route.fulfill({contentType:'text/html',body:html[state]});
  const file=path.resolve(pub,'.'+decodeURIComponent(url.pathname));
  if(file.startsWith(pub+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
  return route.fulfill({status:204,body:''});
 });
 await page.goto('http://localhost/fixture',{waitUntil:'networkidle'});
 const modal=page.locator('#challenge-decline-modal');
 async function open(){await page.locator('.js-challenge-decline').first().click();await modal.waitFor({state:'visible'});await page.waitForTimeout(350);}
 async function clean(){await modal.waitFor({state:'hidden'});await page.waitForTimeout(350);assert.equal(await page.locator('.modal-backdrop').count(),0);assert.equal(await page.locator('body').evaluate(n=>n.classList.contains('modal-open')||getComputedStyle(n).overflow==='hidden'),false);}
 const button=page.locator('.js-challenge-decline').first(),revision=Number(await button.getAttribute('data-decline-revision')),candidates=JSON.parse(await button.getAttribute('data-decline-candidates'));
 assert.equal(candidates.length,1);
 await open();assert.deepEqual(await page.locator('#challenge-decline-player option').evaluateAll(n=>n.filter(x=>x.value).map(x=>({id:Number(x.value),name:x.textContent}))),candidates);
 assert.equal(await page.locator('#challenge-decline-cancel').isVisible(),false,'Unrecorded declaration must not offer cancellation');
 const out=path.join(root,'storage/app/testing/challenge-decline-browser');fs.mkdirSync(out,{recursive:true});
 assert(await modal.locator('.modal-content').evaluate(n=>{const r=n.getBoundingClientRect();return r.left>=0&&r.right<=innerWidth&&r.top>=0&&r.bottom<=innerHeight;}));
 await page.screenshot({path:path.join(out,`modal-${width}.png`)});
 await page.keyboard.press('Escape');await clean();
 await open();await modal.locator('.btn-close').click();await clean();
 await open();await page.mouse.click(2,2);await clean();
 await open();fail=true;await page.locator('#challenge-decline-save').click();await page.locator('#challenge-decline-error:not(.d-none)').waitFor();assert(await modal.isVisible());fail=false;
 await page.locator('#challenge-decline-save').click();await clean();await page.waitForFunction(()=>document.querySelector('.js-challenge-decline')?.dataset.declineRecorded!=='[]');
 assert.deepEqual(writes.at(-1),{revision,registration_id:candidates[0].id,declined:true});
 assert((await page.locator('.scoring-shell').textContent()).includes(candidates[0].name));
 await open();assert(await page.locator('#challenge-decline-cancel').isVisible());await page.locator('#challenge-decline-cancel').click();await clean();assert.equal(writes.at(-1).declined,false);assert.equal(writes.at(-1).registration_id,candidates[0].id);
 state='completed';await page.goto('http://localhost/fixture',{waitUntil:'networkidle'});
 const completed=page.locator('article[data-score-state="completed"][data-score-fixture="3"]');assert.equal(await completed.count(),1);assert((await completed.textContent()).includes('W/O'));assert.equal(await completed.locator('.js-toggle-match').count(),0);
 await page.screenshot({path:path.join(out,`completed-${width}.png`)});
 assert.deepEqual(errors,[]);report.push({width,writes:writes.length,errors});await page.close();
}console.log(JSON.stringify(report,null,2));}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
