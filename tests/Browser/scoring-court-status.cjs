// Fictional Laravel-rendered workspace; local assets and intercepted requests only.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'),publicRoot=path.join(root,'public');
const html=fs.readFileSync(path.join(root,'storage/framework/testing/court-status-workspace.html'),'utf8');
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true});
 try{
  for(const width of [320,390,768,1440]){
   const page=await browser.newPage({viewport:{width,height:850}});
   let current=html,posts=[];
   await page.route('**/*',async route=>{
    const req=route.request(),url=new URL(req.url());
    if(url.pathname==='/audit/interactions')return route.fulfill({status:204,body:''});
    if(req.method()==='POST'){
     posts.push({url:url.pathname,body:req.postDataJSON()});
     return route.fulfill({json:{success:true,status:'outstanding',message:'Players are now marked off court.'}});
    }
    if(url.pathname==='/__court_qa')return route.fulfill({contentType:'text/html',body:current});
    const file=path.resolve(publicRoot,'.'+decodeURIComponent(url.pathname));
    if(file.startsWith(publicRoot+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
    return route.fulfill({status:204,body:''});
   });
   await page.goto('http://localhost/__court_qa',{waitUntil:'networkidle'});
   const playing=page.locator('.match-card[data-score-state="playing"]');
   assert.equal(await playing.count(),2,'Two independent matches start on court');
   await playing.first().evaluate(el=>el.id='qa-first-court');
   await playing.nth(1).evaluate(el=>el.id='qa-second-court');
   const first=playing.first(),toggle=first.locator('.js-toggle-match'),secondId=await playing.nth(1).getAttribute('id');
   const firstId=await first.getAttribute('id'),expected=await toggle.getAttribute('data-playing-url');
   const prompt=page.locator('#mark-off-court-modal');
   for(const dismiss of ['cancel','escape','close']){
    await toggle.click();await prompt.waitFor({state:'visible'});
    await page.waitForFunction(()=>document.activeElement?.id==='mark-off-court-cancel');
    assert.equal(posts.length,0,'Opening confirmation never posts');
    const box=await prompt.locator('.modal-content').boundingBox();
    assert(box.x>=-1&&box.x+box.width<=width+1,'Confirmation fits viewport');
    if(dismiss==='cancel')await page.locator('#mark-off-court-cancel').click();
    else if(dismiss==='escape')await page.keyboard.press('Escape');
    else await prompt.getByRole('button',{name:'Keep match on court',exact:true}).click();
    await prompt.waitFor({state:'hidden'});
    assert.equal(posts.length,0,'Dismissal never posts');
    assert.equal(await playing.count(),2,'Dismissal preserves both courts');
   }
   // Model the successful server response using only the clicked card; server state is covered by PHPUnit.
   current=await page.evaluate(({firstId})=>{
    const clone=document.documentElement.cloneNode(true),card=clone.querySelector('#'+firstId);
    card.dataset.scoreState='outstanding';card.classList.remove('is-playing');
    const button=card.querySelector('.js-toggle-match');button.dataset.playing='true';button.textContent='Mark as on court';
    return '<!doctype html>'+clone.outerHTML;
   },{firstId});
   await toggle.click();await prompt.waitFor({state:'visible'});
   await page.locator('#mark-off-court-confirm').dblclick();
   await page.waitForFunction(id=>document.getElementById(id)?.dataset.scoreState==='outstanding',firstId);
   assert.equal(posts.length,1,'Explicit yes posts once, including rapid double click');
   assert.equal(posts[0].url,new URL(expected,'http://localhost').pathname,'Only clicked match endpoint receives request');
   assert.equal(posts[0].body.playing,false);
   assert.equal(await page.locator('#'+secondId).getAttribute('data-score-state'),'playing','Other court stays on');
   console.log(`PASS ${width}px: cancel, Escape, close preserve courts; explicit yes changes only selected match once`);
   await page.close();
  }
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
