/* Real Laravel chooser + shipped jQuery/Select2/assets; intercepted identity results only. */
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'),fixture=path.join(root,'storage/framework/testing/plus-search');
const pageHtml=fs.readFileSync(path.join(fixture,'page.html'),'utf8');
const data=name=>JSON.parse(fs.readFileSync(path.join(fixture,name+'.json'),'utf8'));
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true});
 try{
  for(const width of process.env.CT_PLUS_SEARCH_QA_WIDTHS ? process.env.CT_PLUS_SEARCH_QA_WIDTHS.split(',').map(Number) : [320,390,768,1440]){
   const page=await browser.newPage({viewport:{width,height:950}}),requests=[],errors=[];
   let mode='ok',delayTerm='';
   page.on('pageerror',error=>errors.push(error.message));
   await page.route('**/*',async route=>{
    const url=new URL(route.request().url());
    if(url.pathname==='/__plus_search_qa')return route.fulfill({contentType:'text/html',body:pageHtml});
    if(url.pathname==='/player-plus'){
     requests.push(url);const term=url.searchParams.get('search');
     if(term===delayTerm)await new Promise(resolve=>setTimeout(resolve,550));
     if(mode==='network')return route.abort('failed');
     if(mode==='login')return route.fulfill({contentType:'text/html',body:'<html>Sign in</html>'});
     if(mode==='denied')return route.fulfill({status:401,json:{message:'Unauthenticated'}});
     return route.fulfill({json:term==='missing'?{results:[],pagination:{more:false}}:data(term==='Special'?'picker-escaped':url.searchParams.get('page')==='2'?'picker-second':'picker')});
    }
    if(/\/player-plus\/players\/\d+$/.test(url.pathname))return route.fulfill({contentType:'text/html',body:'<h1>Selected player offer</h1>'});
    const file=path.resolve(root,'public','.'+decodeURIComponent(url.pathname));
    if(file.startsWith(path.join(root,'public')+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
    return route.fulfill({status:204,body:''});
   });
   await page.goto('http://localhost/__plus_search_qa',{waitUntil:'networkidle'});
   const picker=page.locator('[data-plus-player-picker-wrap]'),form=page.locator('[data-plus-player-search]'),status=page.locator('[data-plus-search-status]');
   await picker.waitFor({state:'visible'});
   assert.equal(await form.isVisible(),false,'Enhanced picker removes the manual search button');
   assert.match(await page.locator('[data-plus-search-results]').innerText(),/Linked Household/,'Initial linked choices remain reachable');
   assert.equal(requests.length,0,'No field-wide request on initialization');
   await picker.getByRole('combobox').click();
   const input=page.locator('.select2-container--open .select2-search__field');
   for(const term of ['an','   ',' an ']){await input.fill(term);await page.waitForTimeout(400);assert.equal(requests.length,0,'Trimmed short/whitespace input never queries');}
   await input.fill('anje');
   const options=page.locator('.select2-results__option[aria-selected]');
   await page.waitForFunction(()=>document.querySelectorAll('.select2-results__option[aria-selected]').length===20);
   assert.equal(requests.at(-1).searchParams.get('search'),'anje');
   await page.locator('.select2-results__options').evaluate(el=>el.scrollTop=el.scrollHeight);
   await page.waitForFunction(()=>document.querySelectorAll('.select2-results__option[aria-selected]').length===21);
   assert.equal(requests.at(-1).searchParams.get('page'),'2','Server pagination loads the next twenty-bound page');
   await input.fill('Special');await status.filter({hasText:'Choose a player'}).waitFor();
   await options.filter({hasText:'Special <script>'}).waitFor();
   assert.equal(await options.locator('script,img').count(),0,'Identity text is escaped by Select2');
   assert.equal(await page.evaluate(()=>window.BAD_NAME),undefined);
   assert.ok((await options.first().innerText()).includes('& Example'),'Plain ampersand renders without double escaping');
   await input.fill('missing');await status.filter({hasText:'No players found'}).waitFor();
   delayTerm='anje';await input.fill('anje');await page.waitForTimeout(350);await input.fill('Special');
   await options.filter({hasText:'Special <script>'}).waitFor();await page.waitForTimeout(650);
   assert.equal(await options.count(),1,'Aborted stale query cannot overwrite current results');
   await input.fill('anje');await page.waitForTimeout(350);await input.fill('an');await page.waitForTimeout(650);
   assert.match(await status.innerText(),/at least 3 characters/,'Deleting below the minimum invalidates pending responses');
   delayTerm='';
   for(const errorMode of ['network','login','denied']){
    mode=errorMode;const request=page.waitForRequest(req=>new URL(req.url()).searchParams.get('search')==='error-'+errorMode);
    await input.fill('error-'+errorMode);await request;await status.filter({hasText:'Unable to search players'}).waitFor();
    assert.equal(await form.isVisible(),true,'A recoverable native search remains available on failure');
    assert.equal(await form.locator('[name="search"]').inputValue(),'error-'+errorMode,'Fallback retains the attempted search');
   }
   mode='ok';await input.fill('Special');await options.filter({hasText:'Special <script>'}).waitFor();
   if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1))console.log(JSON.stringify(await page.evaluate(()=>({viewport:innerWidth,width:document.documentElement.scrollWidth,overflow:[...document.querySelectorAll('body *')].map(el=>({tag:el.tagName,cls:el.className,id:el.id,right:el.getBoundingClientRect().right,width:el.getBoundingClientRect().width,scroll:el.scrollWidth,text:el.textContent.slice(0,90)})).filter(el=>el.right>innerWidth+1&&el.width>0).sort((a,b)=>b.right-a.right).slice(0,18)})),null,2));
   assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true,'Phone page has no horizontal overflow');
   const selection=await picker.getByRole('combobox').boundingBox();assert.ok(selection.height>=44,'Picker has a usable touch target');
   await page.screenshot({path:path.join(fixture,`select2-picker-${width}.png`)});
   await input.press('Enter');await page.waitForURL(data('picker-escaped').results[0].url);
   assert.equal(await page.locator('h1').innerText(),'Selected player offer','Selection directly opens exact server-generated membership URL');
   await page.close();console.log(`PASS ${width}px: Select2 typing, trim guard, pagination, escaped text, stale/error handling and direct selection`);
  }
  const fallback=await browser.newPage({javaScriptEnabled:false,viewport:{width:390,height:950}});
  await fallback.route('**/*',route=>{const url=new URL(route.request().url());const file=path.resolve(root,'public','.'+decodeURIComponent(url.pathname));if(url.pathname==='/__fallback')return route.fulfill({contentType:'text/html',body:pageHtml});if(file.startsWith(path.join(root,'public')+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});return route.fulfill({status:204,body:''});});
  await fallback.goto('http://localhost/__fallback');assert.equal(await fallback.locator('[data-plus-player-search]').isVisible(),true);assert.equal(await fallback.locator('[data-plus-player-picker-wrap]').isVisible(),false);assert.equal(await fallback.locator('#plus-search').isVisible(),true);await fallback.close();
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
