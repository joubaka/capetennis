/* Fictional Laravel-rendered chooser fixture, shipped JS, no live requests. */
const fs=require('node:fs'), path=require('node:path'), assert=require('node:assert/strict');
const {chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'), fixture=path.join(root,'storage/framework/testing/plus-search');
const pageHtml=fs.readFileSync(path.join(fixture,'page.html'),'utf8');
const data=name=>JSON.parse(fs.readFileSync(path.join(fixture,name+'.json'),'utf8'));
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true});
 try {for(const width of [390,1440]){
  const page=await browser.newPage({viewport:{width,height:950}}), requests=[];
  let mode='ok', delay=0;
  await page.route('**/*',async route=>{
   const url=new URL(route.request().url());
   if(url.pathname==='/__plus_search_qa')return route.fulfill({contentType:'text/html',body:pageHtml});
   if(url.pathname==='/player-plus'){
    requests.push(url); const wait=delay; if(wait)await new Promise(r=>setTimeout(r,wait));
    if(mode==='error')return route.abort('failed');
    if(mode==='login')return route.fulfill({contentType:'text/html',body:'<html>Sign in</html>'});
    const search=url.searchParams.get('search');
    return route.fulfill({json:search==='missing'?{html:'<p>No players found.</p>',total:0}:data(search?(url.searchParams.has('page')?'second':'found'):'linked')});
   }
   const file=path.resolve(root,'public','.'+decodeURIComponent(url.pathname));
   if(file.startsWith(path.join(root,'public')+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
   return route.fulfill({status:204,body:''});
  });
  await page.goto('http://localhost/__plus_search_qa',{waitUntil:'networkidle'});
  const input=page.locator('#plus-search'), status=page.locator('[data-plus-search-status]'), results=page.locator('[data-plus-search-results]');
  await input.fill('an'); await page.waitForTimeout(400); assert.equal(requests.length,0);
  await input.fill('anje'); await status.filter({hasText:'21 players found'}).waitFor();
  assert.equal(await results.locator('.list-group-item-action').count(),20);
  assert.ok(new URL(page.url()).searchParams.has('player')); assert.equal(new URL(page.url()).searchParams.get('search'),'anje');
  await results.locator('a[href*="page=2"]:visible').first().click(); await page.waitForFunction(()=>document.querySelectorAll('[data-plus-search-results] .list-group-item-action').length===1);
  assert.equal(new URL(page.url()).searchParams.get('page'),'2');
  await page.locator('[data-plus-linked-players]').click(); await status.filter({hasText:'1 player found'}).waitFor();
  assert.equal(await input.inputValue(),''); assert.equal(new URL(page.url()).searchParams.has('search'),false); assert.equal(new URL(page.url()).searchParams.has('page'),false);
  delay=650; await input.fill('anje'); await status.filter({hasText:'Searching'}).waitFor();
  delay=0; await input.fill('missing'); await status.filter({hasText:'No players found'}).waitFor(); await page.waitForTimeout(700);
  assert.equal(await results.locator('.list-group-item-action').count(),0,'Late previous request cannot replace current results');
  mode='error'; await input.fill('anje'); await page.locator('[data-plus-player-search]').evaluate(form=>form.requestSubmit());
  await status.filter({hasText:'Unable to search'}).waitFor(); assert.equal(await results.innerText(),'No players found.'); assert.equal(await status.locator('a').innerText(),'Open full search page');
  mode='login'; await page.locator('[data-plus-player-search]').evaluate(form=>form.requestSubmit()); await status.filter({hasText:'Unable to search'}).waitFor(); assert.doesNotMatch(await results.innerText(),/Sign in/);
  mode='ok'; await page.locator('[data-plus-player-search]').evaluate(form=>form.requestSubmit()); await status.filter({hasText:'21 players found'}).waitFor();
  assert.equal(await page.locator('#player-plus-page').evaluate(el=>el.scrollWidth<=el.clientWidth+1),true);
  await page.locator('.plus-player-choice').screenshot({path:path.join(fixture,`search-${width}.png`)});
  await page.close(); console.log(`PASS ${width}px: debounce, submit, pagination, linked reset, URL workspace, stale/error/login response and containment`);
 }}finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
