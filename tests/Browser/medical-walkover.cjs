// Fictional actual Blade captures; all network requests intercepted, no real scores.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),{chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'),pub=path.join(root,'public');
(async()=>{const browser=await chromium.launch({channel:'msedge',headless:true});const report=[];try{
 for(const mode of ['workspace','draw'])for(const width of [320,390,1440]){
  const html=fs.readFileSync(path.join(root,`storage/app/testing/medical-walkover-${mode}.html`),'utf8'),writes=[],errors=[];
  const page=await browser.newPage({viewport:{width,height:900}});page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/*',route=>{const req=route.request(),u=new URL(req.url());
   if(req.method()==='PUT'){writes.push(req.postDataJSON());return route.fulfill({status:409,json:{message:'Fictional stale draw; reload.'}});}
   if(u.pathname==='/fixture')return route.fulfill({contentType:'text/html',body:html});
   const file=path.resolve(pub,'.'+decodeURIComponent(u.pathname));if(file.startsWith(pub+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});return route.fulfill({status:204,body:''});
  });await page.goto('http://localhost/fixture',{waitUntil:'networkidle'});
  const workspace=mode==='workspace',modal=page.locator(workspace?'#score-entry-modal':'#fm-score-dialog'),type=page.locator(workspace?'#score-result-type':'#fm-result-type'),winner=page.locator(workspace?'#score-walkover-winner':'#fm-walkover-winner'),scope=page.locator(workspace?'#score-absence-scope':'#fm-absence-scope');
  await page.locator(workspace?'.js-open-score[data-walkover-reason="medical"]':'#fm-board .fm-score-button').first().click();await modal.waitFor({state:'visible'});
  assert.equal(await type.inputValue(),'medical_walkover');assert.equal(await winner.inputValue(),'1');assert.equal(await scope.inputValue(),'match');
  const save=page.locator(workspace?'#score-save':'#fm-score-save');await save.click();await page.waitForFunction(()=>document.body.textContent.includes('Fictional stale draw; reload.'));
  assert.equal(writes.at(-1).walkover_reason,'medical');assert.equal(Number(writes.at(-1).walkover_winner_id),1);assert.equal(writes.at(-1).absence_scope,'match');assert(writes.at(-1).sets==null);assert(writes.at(-1).retired_registration_id==null);
  await type.selectOption('walkover');await save.click();await page.waitForTimeout(100);assert.equal(writes.at(-1).walkover_reason,null);assert.equal(Number(writes.at(-1).walkover_winner_id),1);assert.equal(writes.at(-1).absence_scope,'match');assert(!writes.at(-1).clear_walkover);
  await type.selectOption('medical_walkover');assert.equal(await winner.inputValue(),'1');
  const out=path.join(root,'storage/app/testing/medical-walkover-browser');fs.mkdirSync(out,{recursive:true});await page.screenshot({path:path.join(out,`${mode}-${width}.png`)});
  if(workspace){await modal.locator('[data-bs-dismiss="modal"]').first().click();}else await page.keyboard.press('Escape');
  await modal.waitFor({state:'hidden'});await page.waitForTimeout(350);assert.equal(await page.locator('.modal-backdrop').count(),0);assert.equal(await page.locator('body').evaluate(n=>n.classList.contains('modal-open')||getComputedStyle(n).overflow==='hidden'),false);
  await page.locator(workspace?'.js-open-score':'#fm-board .fm-score-button').nth(1).click();await modal.waitFor({state:'visible'});assert.notEqual(await type.inputValue(),'medical_walkover','Opening another match resets the medical selection');
  if(workspace)await modal.locator('[data-bs-dismiss="modal"]').first().click();else await page.keyboard.press('Escape');await modal.waitFor({state:'hidden'});
  assert.deepEqual(errors,[]);report.push({mode,width,writes:writes.length});await page.close();
 }console.log(JSON.stringify(report,null,2));}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
