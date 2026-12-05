// Real Blade snapshots exported by the isolated feature regression; fictional entrants only.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'),pub=path.join(root,'public');
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true});const reports=[];
 try{for(const role of ['admin','public'])for(const width of [320,390,768,1440]){
  const html=fs.readFileSync(path.join(root,`storage/app/testing/feed-in-live-slots-${role}.html`),'utf8');
  const config=JSON.parse(html.match(/<script id="fm-config"[^>]*>([\s\S]*?)<\/script>/)[1]);
  const page=await browser.newPage({viewport:{width,height:850}}),errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/*',route=>{
   const url=new URL(route.request().url());
   if(url.pathname==='/fixture')return route.fulfill({contentType:'text/html',body:html});
   const file=path.resolve(pub,'.'+decodeURIComponent(url.pathname));
   if(file.startsWith(pub+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
   return route.fulfill({status:204,body:''});
  });
  await page.goto('http://localhost/fixture',{waitUntil:'networkidle'});
  await page.locator('#fm-board .fm-match').first().waitFor();
  const cards=await page.locator('#fm-board .fm-match').evaluateAll(nodes=>nodes.map(n=>({key:n.dataset.match,text:n.textContent,unknown:[...n.querySelectorAll('.fm-source-name')].map(x=>({text:x.textContent,title:x.title})),buttons:n.querySelectorAll('.fm-score-button').length})));
  const matches=config.state.matches;let partial=0,ready=0,carried=0;
  for(const [key,m] of Object.entries(matches).filter(([,m])=>m.challenge_positions)){
   const card=cards.find(c=>c.key===key);assert(card,`missing ${key}`);
   const names=m.players.filter(Boolean).map(id=>config.state.players.find(p=>p.id===id)?.name);
   for(const name of names)assert(card.text.includes(name),`${key} missing ${name}`);
   if(m.challenge_status==='pending'){
    partial++;assert(card.text.includes('Awaiting player'));assert.equal(card.buttons,0);
    assert(card.unknown.some(x=>x.text==='Awaiting player'&&x.title.length>0),`${key} original source tooltip`);
   }else if(m.challenge_status==='ready'){
    ready++;assert.equal(card.buttons,role==='admin'?1:0);
   }else if(m.automatic==='previous_result'){
    carried++;assert.equal(card.buttons,0);assert(card.text.includes('Previous result · First result stands'));
    const resultCard=page.locator(`#fm-board .fm-match[data-match="${key}"]`);
    const badge=resultCard.locator('.fm-match-note-previous');
    assert.equal(await badge.count(),1);assert((await badge.getAttribute('title')).includes('match '+m.previous_result.number));
    assert.equal(await resultCard.locator('.fm-player-score').count(),2);
    assert.equal(await resultCard.locator('.fm-slot.winner').count(),1);
    const fits=await badge.evaluate(node=>{
     const b=node.getBoundingClientRect(),card=node.closest('.fm-match'),c=card.getBoundingClientRect();
     const overlaps=[...document.querySelectorAll('#fm-board .fm-match')].filter(other=>other!==card).some(other=>{
      const r=other.getBoundingClientRect();return Math.min(b.right,r.right)>Math.max(b.left,r.left)&&Math.min(b.bottom,r.bottom)>Math.max(b.top,r.top);
     });
     return b.left>=c.left&&b.right<=c.right+1&&!overlaps;
    });assert(fits,'Previous-result badge must fit width and avoid every other match');
   }
  }
  assert(partial&&ready&&carried);assert.deepEqual(errors,[]);
  if(role==='public'&&width===390){
   const out=path.join(root,'storage/app/testing/feed-in-challenge-slots');fs.mkdirSync(out,{recursive:true});
   for(const [label,predicate] of [['partial',m=>m.challenge_status==='pending'&&m.players.filter(Boolean).length===1],['previous-result',m=>m.automatic==='previous_result']]){
    const key=Object.keys(matches).find(k=>matches[k].challenge_positions&&predicate(matches[k]));
    const card=page.locator(`#fm-board .fm-match[data-match="${key}"]`);
    await card.scrollIntoViewIfNeeded();
    const box=await card.boundingBox(),note=await card.locator('.fm-match-note').boundingBox();
    await page.screenshot({path:path.join(out,`${label}-public-390.png`),clip:{x:box.x,y:box.y,width:box.width,height:Math.max(box.height+40,(note?.y||box.y)+(note?.height||0)-box.y+4)}});
   }
  }
  const scrolling=await page.locator('#fm-scroll').evaluate(n=>({width:n.clientWidth,content:n.scrollWidth}));
  assert(scrolling.content>=scrolling.width);
  reports.push({role,width,partial,ready,carried,errors});await page.close();
 }
 console.log(JSON.stringify(reports,null,2));
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
