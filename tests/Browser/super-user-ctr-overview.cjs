/* Fictional Laravel draw fixtures and actual shipped assets. Blocks external requests. */
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'),pub=path.join(root,'public');
const fixtures=path.join(root,'storage/framework/testing/plus-draw-ratings');
const output=path.join(root,'storage/app/testing/super-user-ctr-overview');
fs.mkdirSync(output,{recursive:true});
const read=name=>fs.readFileSync(path.join(fixtures,name),'utf8');
const json=name=>JSON.parse(read(name));
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true});const report=[];
 try{for(const audience of ['admin','plus','guest'])for(const width of [375,430,768,1440]){
  let html=read(audience==='admin'?'admin-monrad.html':audience==='guest'?'guest-monrad.html':'monrad.html');
  const cfg=JSON.parse(html.match(/<script id="fm-config"[^>]*>([\s\S]*?)<\/script>/)[1]);
  const longPlayer=cfg.state.players[0];longPlayer.name='Fictional Catherine Meissenheimer';
  for(const profile of longPlayer.profiles||[])profile.name=longPlayer.name;
  for(const key of ['main_a','main_b'])Object.assign(cfg.state.matches[key],{sets:[[7,6],[6,7],[10,8]],winner:cfg.state.matches[key].players[0],resolved:true});
  html=html.replace(/(<script id="fm-config"[^>]*>)[\s\S]*?(<\/script>)/,(_,a,b)=>a+JSON.stringify(cfg)+b);
  const context=audience==='guest'?null:json(audience==='admin'?'admin-context.json':'overview-context.json');
  const badges=audience==='guest'?{ratings:{}}:json(audience==='admin'?'admin-badges.json':'allowed.json');
  if(audience==='admin')for(const ratings of Object.values(badges.ratings))for(const rating of ratings)rating.suggested=true;
  const calls=[],errors=[];const page=await browser.newPage({viewport:{width,height:950},reducedMotion:'reduce'});
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/*',async route=>{const u=new URL(route.request().url());
   if(u.pathname==='/__ctr_overview')return route.fulfill({contentType:'text/html',body:html});
   if(u.pathname.endsWith('/player-overview/context'))return route.fulfill({status:context?200:403,json:context||{message:'Forbidden'}});
   if(/\/player-overview\/\d+$/.test(u.pathname)){calls.push(Object.fromEntries(u.searchParams));return route.fulfill({json:json(audience==='admin'?'admin-card.json':'overview-card.json')});}
   if(u.pathname.endsWith('/name-ratings')){const wanted=new Set([...u.searchParams.getAll('registrations[]').map(id=>'r:'+id),...u.searchParams.getAll('players[]').map(id=>'p:'+id)]);return route.fulfill({json:{ratings:Object.fromEntries(Object.entries(badges.ratings).filter(([k])=>wanted.has(k)))}});}
   const file=path.resolve(pub,'.'+decodeURIComponent(u.pathname));
   if(['localhost','127.0.0.1'].includes(u.hostname)&&file.startsWith(pub+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
   return route.fulfill({status:204,body:''});
  });
  await page.goto('http://localhost/__ctr_overview',{waitUntil:'networkidle'});
  await page.locator('#fm-board .fm-player-identity').first().waitFor();
  if(audience!=='guest')await page.locator('#fm-board [data-ctr-badge]').first().waitFor();
  assert.equal(calls.length,0,'No full card fetch before explicit interaction');
  const geometry=await page.locator('#fm-board .fm-slot').evaluateAll(rows=>rows.map(row=>{
   const name=row.querySelector('.fm-player-identity'),score=row.querySelector('.fm-player-score');
   if(!name||!score||!score.textContent.trim())return null;
   const n=name.getBoundingClientRect(),s=score.getBoundingClientRect();
   return {name:name.innerText,score:score.innerText,right:n.right,left:s.left,height:n.height};
  }).filter(Boolean));
  for(const g of geometry)assert.ok(g.right<=g.left+1,`${audience} ${width}: name/CTR overlaps score: ${g.name}`);
  const ctrCount=await page.locator('#fm-board [data-ctr-badge]').count();
  assert.equal(geometry.length,4,'All four scored player rows were geometrically checked');
  const compact=await page.locator('#fm-board .plus-player-rating-compact').count();
  if(audience==='admin'){
   assert.equal(compact,4,'Super User rating controls use compact presentation');
   assert.equal(await page.locator('#fm-board .plus-player-details-copy').count(),0,'No repeated Plus / Click here copy');
   assert.equal(await page.locator('#fm-board .fm-ctr-qualification').count(),4,'Suggested/local qualification remains visible');
   for(const g of geometry)assert.ok(g.height<=32,`Compact long name fits the player slot: ${g.name} (${g.height}px)`);
  }else assert.equal(compact,0,'Other viewers keep original presentation');
  if(audience==='guest')assert.equal(ctrCount,0,'Guest has no field ratings');
  else{
   const trigger=page.locator('#fm-board [data-plus-overview-ready]').first();await trigger.focus();await trigger.press('Enter');
   await page.locator('[data-plus-card-heading]').waitFor();assert.equal(calls.length,1,'Keyboard opens exactly one rating detail');
   await page.locator('[data-plus-close]').click();
  }
  assert.deepEqual(errors,[],'No browser runtime errors');
  await page.locator('#fm-board').screenshot({path:path.join(output,`${audience}-${width}.png`)});
  report.push({audience,width,ctrCount,geometry});await page.close();
 }fs.writeFileSync(path.join(output,'report.json'),JSON.stringify(report,null,2));console.log('Super User / Plus / guest CTR geometry and keyboard details: 12 states passed.');}
 finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
