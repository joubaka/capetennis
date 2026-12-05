// Actual renderer and compiler, fictional entrants only; every browser request is intercepted.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),{execFileSync}=require('node:child_process');
const {chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'),pub=path.join(root,'public'),out=path.join(root,'storage/framework/testing/feed-in-compact');
fs.mkdirSync(out,{recursive:true});
const php=`require 'app/Services/Draw/FlexibleMonradCompiler.php'; require 'app/Services/Draw/FlexibleMonradProgression.php';
  $slots=[];for($i=0;$i<32;$i++)$slots[strtr(str_pad(decbin($i),5,'0',STR_PAD_LEFT),['0'=>'a','1'=>'b'])]=['type'=>'player','id'=>$i+1];
  $draft=['size'=>32,'mode'=>'feed_in_monrad','slots'=>$slots,'show_seeds_publicly'=>true,'challenge_playoffs'=>true,'challenge_pairs'=>[2,4,6]];
  $graph=(new App\\Services\\Draw\\FlexibleMonradCompiler)->compile($draft);$input=[];$engine=new App\\Services\\Draw\\FlexibleMonradProgression;
  foreach($graph['nodes'] as $key=>$node)$input[$key]=['players'=>[null,null],'winner'=>null,'walkover'=>false,'retired'=>false,'played'=>false,'sets'=>[],'previous_eligible'=>false];
  foreach(App\\Services\\Draw\\FlexibleMonradCompiler::fixtureOrder($graph) as $key){$p=$engine->resolve($graph,$input,[])['matches'][$key]['players'];
    $input[$key]=['players'=>$p,'winner'=>$p[0],'walkover'=>false,'retired'=>false,'played'=>true,'sets'=>[[6,4],[4,6],[10,8]],'previous_eligible'=>true];}
  $projection=$engine->resolve($graph,$input,[])['matches'];$matches=[];$number=0;
  foreach($graph['nodes'] as $key=>$node)$matches[$key]=$node+$projection[$key]+['id'=>++$number,'number'=>$number,'sets'=>$input[$key]['sets'],'schedule'=>['time'=>'2026-12-06 09:30:00','court'=>'1','venue'=>'Fictional School Courts']];
  echo json_encode(['draft'=>$draft,'matches'=>$matches]);`;
const data=JSON.parse(execFileSync(process.env.CT_PHP||'php',['-r',php],{cwd:root,encoding:'utf8'}));
const shell=fs.readFileSync(path.join(root,'storage/framework/testing/draw-preview-qa/draw.html'),'utf8');
const config=JSON.parse(shell.match(/<script id="fm-config"[^>]*>([\s\S]*?)<\/script>/)[1]);
Object.assign(config,{demo:false,workflow:'feed_in_monrad',drawId:99001,readOnly:true,canScore:false,canEdit:false,canSwap:false,refreshUrl:null});
Object.assign(config.state,{...data,generated:true,locked:false,positions:[],players:Array.from({length:32},(_,i)=>({id:i+1,name:`Alexandria Fictional-Double-Surname ${i+1}`}))});
let html=shell.replace(/<link[^>]*scoring-draw-embed\.css[^>]*>/g,'')
  .replace(/(<script id="fm-config"[^>]*>)[\s\S]*?(<\/script>)/,(_,a,b)=>a+JSON.stringify(config)+b);
const stamp=fs.readFileSync(path.join(root,'storage/app/testing/standard-bracket/rating-stamp.html'),'utf8').replaceAll('98.7','__CTR_SCORE__');
html=html.replace('<script id="fm-config"','<script>window.CTPlayerRatingConfig='+JSON.stringify({endpoint:'/ratings',drawId:99001,stampTemplates:{standard:{shared:stamp,local:stamp}}})+';</script><script src="/assets/js/player-rating-badges.js"></script><script id="fm-config"');
const baseline={
  '/js/tennis-bracket-layout.js':execFileSync('git',['show','7c303f7b814bf6a14ac105b4dcb26706e372f2f9:public/js/tennis-bracket-layout.js'],{cwd:root,encoding:'utf8'}),
  '/js/flexible-monrad.js':execFileSync('git',['show','7c303f7b814bf6a14ac105b4dcb26706e372f2f9:public/js/flexible-monrad.js'],{cwd:root,encoding:'utf8'}),
};
async function evidence(page){
 return page.locator('#fm-board').evaluate(board=>{
   const bounds=board.getBoundingClientRect(),scale=bounds.width/parseFloat(board.style.width),cards=[...board.querySelectorAll('.fm-match')],endpoints=[...board.querySelectorAll('.fm-winner-endpoint')];
   const relative=el=>{const r=el.getBoundingClientRect();return{x:(r.x-bounds.x)/scale,y:(r.y-bounds.y)/scale,w:r.width/scale,h:r.height/scale};};
   const boxes=cards.map(relative),tips=endpoints.map(relative),overlap=(a,b)=>Math.min(a.x+a.w,b.x+b.w)-Math.max(a.x,b.x)>1&&Math.min(a.y+a.h,b.y+b.h)-Math.max(a.y,b.y)>1;
   const names=[...board.querySelectorAll('.fm-player-name-text')];
   const rows=[...board.querySelectorAll('.fm-slot')].map(row=>{const score=row.querySelector('.fm-player-score'),name=row.querySelector('.fm-player-identity');return{font:getComputedStyle(row).fontSize,score:score?.textContent,
     collision:score&&name?name.getBoundingClientRect().right>score.getBoundingClientRect().left+1:false};});
   return {width:parseFloat(board.style.width),height:parseFloat(board.style.height),cards:cards.length,endpoints:endpoints.length,below:endpoints.filter(el=>el.classList.contains('fm-winner-endpoint-below')).length,
     cardWidth:boxes[0]?.w,fonts:[...new Set(rows.map(row=>row.font))],scores:rows.filter(row=>row.score).length,badges:board.querySelectorAll('[data-ctr-badge]').length,schedules:board.querySelectorAll('.fm-match-schedule').length,
     nameCount:names.length,allEndpointsRight:endpoints.every(endpoint=>{const card=cards.find(card=>card.dataset.match===endpoint.dataset.terminalFrom);return card&&parseFloat(endpoint.style.left)>parseFloat(card.style.left)+parseFloat(card.style.width)
       &&parseFloat(endpoint.style.top)===(Number(card.dataset.slotTop)+Number(card.dataset.slotBottom))/2-32;}),
     scoreCollision:rows.some(row=>row.collision),endpointCollision:tips.some(tip=>boxes.some(box=>overlap(tip,box))),
     outside:[...boxes,...tips].some(box=>box.x<-.5||box.y<-.5||box.x+box.w>parseFloat(board.style.width)+1||box.y+box.h>parseFloat(board.style.height)+1),
     connectorsOutside:[...board.querySelectorAll('path[data-ct-edge]')].some(edge=>{const b=edge.getBBox();return b.x<-.5||b.y<-.5||b.x+b.width>parseFloat(board.style.width)+1||b.y+b.height>parseFloat(board.style.height)+1;})};
 });
}
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true}); const report=[];
 try{
  for(const [mode,width] of [['before',1366],['after',390],['after',1366],['after',1440],['after',1920]]){
   const page=await browser.newPage({viewport:{width,height:768}}),errors=[];
   page.on('pageerror',error=>errors.push(error.message));
   await page.route('**/*',route=>{
    const url=new URL(route.request().url());
    if(url.pathname==='/fixture')return route.fulfill({contentType:'text/html',body:html});
    if(url.pathname==='/ratings')return route.fulfill({json:{ratings:Object.fromEntries(url.searchParams.getAll('registrations[]').map(id=>['r:'+id,[{score:84.7,rating_scope:'ball',comparable:true,ball_type:'standard',confidence_label:'Medium',title:'Fictional Green/Yellow CTR'}]]))}});
    if(mode==='before'&&baseline[url.pathname])return route.fulfill({contentType:'application/javascript',body:baseline[url.pathname]});
    const file=path.resolve(pub,'.'+decodeURIComponent(url.pathname));
    if(file.startsWith(pub+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
    return route.fulfill({status:204,body:''});
   });
   await page.goto('http://localhost/fixture',{waitUntil:'networkidle'});
   await page.locator('#fm-board .fm-match').first().waitFor();
   await page.locator('#fm-board [data-ctr-badge]').first().waitFor();
   const current=await evidence(page); assert.deepEqual(errors,[]);assert(!current.outside&&!current.endpointCollision&&!current.scoreCollision&&!current.connectorsOutside,JSON.stringify(current));
   assert(current.badges>0&&current.schedules>0&&current.scores>0); assert.deepEqual(current.fonts,['13px']);
   assert(current.allEndpointsRight&&current.below===0,'Every winner/result remains in the normal right-hand position');
   if(mode==='after'){assert.equal(current.width,1710);assert.equal(Math.round(current.cardWidth),210);}
   else assert.equal(current.width,1880);
   await page.locator('#fm-scroll').evaluate(node=>node.scrollIntoView({block:'start'}));
   await page.screenshot({path:path.join(out,`${mode}-${width}.png`)});
   if(mode==='after'&&[1366,1440].includes(width)){
    await page.locator('#fm-board .fm-section-label').filter({hasText:/Feed-in/}).first().evaluate(node=>node.scrollIntoView({block:'start'}));
    await page.screenshot({path:path.join(out,`after-feedin-${width}.png`)});
    await page.locator('#fm-board .fm-winner-endpoint').evaluateAll((nodes,matches)=>{
      nodes.find(node=>matches[node.dataset.terminalFrom]?.section.endsWith(' · Feed-in'))?.scrollIntoView({block:'center'});
    },data.matches);
    await page.screenshot({path:path.join(out,`after-feedin-winner-${width}.png`)});
   }
   if(mode==='after'&&width===1440){
    await page.emulateMedia({media:'print'});const printed=await evidence(page);assert(!printed.outside&&!printed.endpointCollision&&!printed.scoreCollision&&!printed.connectorsOutside,JSON.stringify(printed));
    await page.pdf({path:path.join(out,'feed-in-print.pdf'),format:'A4',landscape:true,printBackground:true});
    await page.screenshot({path:path.join(out,'print-1440.png')});
   }
   report.push({mode,viewport:width,...current});await page.close();
  }
  for(const width of [390,1440]){
   const page=await browser.newPage({viewport:{width,height:768}});
   const workspace=fs.readFileSync(path.join(root,'storage/framework/testing/draw-preview-qa/workspace.html'),'utf8');
   await page.route('**/*',route=>{
    const url=new URL(route.request().url());
    if(url.pathname==='/workspace')return route.fulfill({contentType:'text/html',body:workspace});
    if(url.pathname.startsWith('/flexible-monrad/'))return route.fulfill({contentType:'text/html',body:html.replace('</head>','<link rel="stylesheet" href="/css/scoring-draw-embed.css"></head>')});
    if(url.pathname==='/ratings')return route.fulfill({json:{ratings:Object.fromEntries(url.searchParams.getAll('registrations[]').map(id=>['r:'+id,[{score:84.7,rating_scope:'ball',comparable:true,ball_type:'standard',confidence_label:'Medium',title:'Fictional Green/Yellow CTR'}]]))}});
    const file=path.resolve(pub,'.'+decodeURIComponent(url.pathname));
    if(file.startsWith(pub+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
    return route.fulfill({status:204,body:''});
   });
   await page.goto('http://localhost/workspace',{waitUntil:'networkidle'});await page.locator('[data-scoring-draw-open]').click();
   await page.locator('.scoring-draw-frame').waitFor({state:'visible'});
   await page.waitForFunction(()=>getComputedStyle(document.getElementById('scoring-draw-modal')).opacity==='1');
   const frame=page.frames().find(frame=>frame!==page.mainFrame());
   await frame.locator('#fm-board [data-ctr-badge]').first().waitFor();
   const current=await evidence(frame);assert.equal(current.width,1710);assert(current.allEndpointsRight&&current.below===0);assert(!current.outside&&!current.scoreCollision&&!current.endpointCollision&&!current.connectorsOutside,JSON.stringify(current));
   const scroll=await frame.locator('#fm-scroll').evaluate(node=>{node.scrollLeft=250;node.scrollTop=250;return{x:node.scrollLeft,y:node.scrollTop,needsX:node.scrollWidth>node.clientWidth};});
   assert(scroll.y>0&&(!scroll.needsX||scroll.x>0),'Scorer modal pans both axes where needed; compact desktop draw can fit without horizontal scrolling');
   await page.screenshot({path:path.join(out,`modal-${width}.png`)});report.push({mode:'scorer-modal',viewport:width,...current});await page.close();
  }
  fs.writeFileSync(path.join(out,'report.json'),JSON.stringify(report,null,2));console.log(JSON.stringify(report,null,2));
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exit(1);});
