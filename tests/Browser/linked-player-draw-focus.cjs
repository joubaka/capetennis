/* Local fictional fixtures only. Actual Blade shells, canonical compiler and shipped assets.
 * Export PublishedDrawFamilyFocusTest with CT_FAMILY_FOCUS_QA_HTML=1 first.
 * Node20+, installed Playwright via NODE_PATH, installed Edge; no dependency installs.
 */
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const output = path.join(root, 'storage/app/testing/family-focus');
const read = name => fs.readFileSync(path.join(output, name), 'utf8');
const shell = read('flexible-monrad.html');
const initial = JSON.parse(shell.match(/<script id="fm-config"[^>]*>([\s\S]*?)<\/script>/)[1]);
const php = process.env.CT_PHP_BINARY || 'D:/wamp64/bin/php/php8.5.0/php.exe';
// Pure compiler invocation: no Laravel bootstrap, database, live requests or data writes.
const compiled = JSON.parse(execFileSync(php, ['-r', `require 'vendor/autoload.php';
$slots=[]; for($i=0;$i<32;$i++) $slots[strtr(str_pad(decbin($i),5,'0',STR_PAD_LEFT),'01','ab')]=['type'=>'player','id'=>$i+1];
$draft=['size'=>32,'mode'=>'feed_in_monrad','slots'=>$slots]; $compiler=new App\\Services\\Draw\\FlexibleMonradCompiler;
$full=['draft'=>$draft,'graph'=>$compiler->compile($draft)];
foreach($draft['slots'] as $path=>$slot) if($slot['id']>28) $draft['slots'][$path]=['type'=>'bye'];
$full['sparse']=['draft'=>$draft,'graph'=>$compiler->compile($draft)];
echo json_encode($full, JSON_THROW_ON_ERROR);`], {cwd:root, encoding:'utf8'}));
const fixtureMatches = graph => Object.fromEntries(Object.entries(graph.nodes).map(([key,node],index) => [key, {
  ...node,id:5001+index,number:index+1,players:node.sources.map(source=>source.type==='player'?source.id:null),
  winner:null,resolved:false,automatic:null,sets:[],byes:[false,false],vacant:[false,false],withdrawn_players:[null,null],
  schedule_hidden:true,walkover:false,retired:false,pending_withdrawal_players:[null,null]
}]));
const matches=fixtureMatches(compiled.graph);
const mainKey = 'main_final';
assert.ok(matches[mainKey], 'Canonical compiler has a main final');
const feedKeys = Object.keys(matches).filter(key => /feed-in/i.test(matches[key].section));
assert.ok(feedKeys.length, 'Canonical compiler has a feed-in section');
const feedKey = feedKeys.sort((a,b)=>matches[b].round-matches[a].round)[0];
const mainId = matches[mainKey].id, feedId = matches[feedKey].id;
matches[mainKey].players=[1,2]; matches[feedKey].players=[3,4];
matches[feedKey].winner=3; matches[feedKey].sets=[[6,2]]; matches[feedKey].resolved=true;
const family = {
  draw_id:999, selected_player_id:101,
  players:[{id:101,name:'Fictional Main Player',fixture_id:mainId,registration_id:1,kind:'next',stage:'FM'},
    {id:102,name:'Fictional Feed-in Player',fixture_id:feedId,registration_id:3,kind:'latest',stage:'FM'}]
};
function rail(config) {
  return `<div class="ct-family-focus" data-draw-family-focus><label for="qa-family">Your player</label>
    <select id="qa-family" data-family-player>${config.players.map(player=>`<option value="${player.id}"${player.id===config.selected_player_id?' selected':''}>${player.name}</option>`).join('')}</select>
    <button type="button" data-family-find>Find my match</button><span data-family-status role="status" aria-live="polite"></span>
    <script type="application/json" data-family-config>${JSON.stringify(config)}</script></div>`;
}
function withRail(html, config) {
  return html.replace(/<div class="ct-family-focus" data-draw-family-focus>[\s\S]*?<\/div>/, config?rail(config):'');
}
function fmPage({selected=101,nested=false,guest=false,sparse=false}={}) {
  const compilation=sparse?compiled.sparse:compiled;
  const config=structuredClone(initial);
  Object.assign(config,{drawId:999,workflow:'feed_in_monrad',demo:false,readOnly:true,canScore:false,canEdit:false,
    refreshUrl:'http://localhost/__family_live',urls:{}});
  Object.assign(config.state,{revision:1,draft:compilation.draft,generated:true,published:true,locked:false,matches:sparse?fixtureMatches(compilation.graph):matches,
    players:Array.from({length:32},(_,i)=>({id:i+1,name:'Fictional Player '+(i+1),profiles:[]})),
    positions:[],base_positions:[],challenge_playoffs:true,positions_complete:false});
  const choice={...family,selected_player_id:selected};
  let html=withRail(shell,guest?null:choice).replace(/(<script id="fm-config"[^>]*>)[\s\S]*?(<\/script>)/,(_,a,b)=>a+JSON.stringify(config)+b);
  html=html.replace('</head>',`<style>body{padding-top:58px!important}[data-fixed-header]{position:fixed;inset:0 0 auto;height:54px;background:#fff;border-bottom:1px solid #cbd5e1;z-index:99999;padding:14px;font:14px Arial;box-sizing:border-box}${nested?'#fm-scroll{height:500px;overflow:auto!important}':''}</style></head>`)
    .replace(/(<body[^>]*>)/,'$1<header data-fixed-header>Fictional tournament · local browser QA</header>');
  return {html,config};
}
function ordinaryPage(name, guest=false) {
  let html=read(name);
  const config=JSON.parse(html.match(/data-family-config[^>]*>([\s\S]*?)<\/script>/)[1]);
  if(guest)html=withRail(html,null);
  return {html,config};
}
const report=[];
const only=process.env.CT_FOCUS_QA_ONLY || '';
let browser;
async function open(width, source, hash='', {touch=false,motion='reduce'}={}) {
  const context=await browser.newContext({viewport:{width,height:900},reducedMotion:motion,hasTouch:touch,isMobile:touch});
  const page=await context.newPage();
  const errors=[]; let polls=0;
  page.on('pageerror',error=>errors.push(error.message));
  await page.addInitScript(()=>{
    window.__familyScrollCalls=[];
    const original=Element.prototype.scrollIntoView;
    Element.prototype.scrollIntoView=function(options){window.__familyScrollCalls.push(options);return original.call(this,options);};
  });
  await page.route('**/*',async route=>{
    const url=new URL(route.request().url());
    if(!['localhost','127.0.0.1'].includes(url.hostname))return route.fulfill({status:204,body:''});
    if(url.pathname==='/__family_qa')return route.fulfill({contentType:'text/html',body:source.html});
    if(url.pathname==='/__family_live'){
      polls++;
      const next=structuredClone(source.config);next.state.revision=2;next.state.players[0].name='Fictional Player Updated';
      return route.fulfill({json:next});
    }
    const target=path.resolve(publicRoot,'.'+decodeURIComponent(url.pathname));
    if(target.startsWith(publicRoot+path.sep)&&fs.existsSync(target)&&fs.statSync(target).isFile())return route.fulfill({path:target});
    return route.fulfill({status:204,body:''});
  });
  await page.goto('http://localhost/__family_qa'+hash,{waitUntil:'load'});
  return {page,context,errors,polls:()=>polls};
}
async function focused(page,id) {
  const target=page.locator('[data-family-fixture="'+id+'"] .ct-family-player, .ct-family-match[data-family-fixture="'+id+'"]');
  try { await target.waitFor({state:'visible',timeout:5000}); } catch(error) {
    console.error(JSON.stringify(await page.evaluate(id=>({hash:location.hash,panels:[...document.querySelectorAll('.tab-pane')].map(e=>({id:e.id,classes:e.className,display:getComputedStyle(e).display})),targets:[...document.querySelectorAll('[data-family-fixture="'+id+'"]')].map(e=>({html:e.outerHTML.slice(0,500),rect:e.getBoundingClientRect().toJSON(),display:getComputedStyle(e).display,ancestors:(()=>{const out=[];for(let n=e.parentElement;n;n=n.parentElement)out.push([n.id,n.className,getComputedStyle(n).display]);return out;})()}))}),id)));
    await screenshot(page,'failure');throw error;
  }
  try { await page.waitForFunction(id=>{
    const target=document.querySelector('[data-family-fixture="'+id+'"] .ct-family-player, .ct-family-match[data-family-fixture="'+id+'"]');
    const rect=target?.getBoundingClientRect();
    return rect&&rect.left>=-2&&rect.right<=innerWidth+2&&rect.top>=-2&&rect.bottom<=innerHeight+2;
  },id,{timeout:5000}); } catch(error) {
    console.error(JSON.stringify(await target.evaluate(element=>({target:element.getBoundingClientRect().toJSON(),viewport:[innerWidth,innerHeight],page:[scrollX,scrollY],active:document.activeElement?.tagName,ancestors:(()=>{const result=[];for(let node=element.parentElement;node;node=node.parentElement)result.push({id:node.id,tag:node.tagName,rect:node.getBoundingClientRect().toJSON(),overflow:getComputedStyle(node).overflow,left:node.scrollLeft,top:node.scrollTop,client:[node.clientWidth,node.clientHeight],size:[node.scrollWidth,node.scrollHeight]});return result;})()}))));
    await screenshot(page,'failure');
    throw error;
  }
  return target;
}
async function screenshot(page,name){await page.screenshot({path:path.join(output,name+'.png')});}
async function finish(state){assert.deepEqual(state.errors,[],'No uncaught browser errors');await state.context.close();}
(async()=>{
  browser=await chromium.launch({channel:'msedge',headless:true});
  try {
    for(const width of [375,430,768,1440]) {
      for(const [name,selected,id] of only==='tables'?[]:[['main',101,mainId],['feed-in',102,feedId]]) {
        const state=await open(width,fmPage({selected,nested:true}), '', {touch:width<=430});
        const {page}=state;
        const target=await focused(page,id);
        assert.equal(await page.locator('#fixture-undefined,#fixture-NaN').count(),0,'No synthetic fixture anchors');
        const metrics=await target.evaluate(element=>{
          const rect=element.getBoundingClientRect(),scroll=document.getElementById('fm-scroll'),clip=scroll.getBoundingClientRect();
          return {top:rect.top,bottom:rect.bottom,left:rect.left,right:rect.right,scrollLeft:scroll.scrollLeft,scrollTop:scroll.scrollTop,
            clipTop:clip.top,clipBottom:clip.bottom,windowTop:scrollY,active:document.activeElement===document.body,
            outline:getComputedStyle(element).outlineColor,outlineStyle:getComputedStyle(element).outlineStyle,background:getComputedStyle(element).backgroundColor};
        });
        assert.ok(metrics.active,'Initial automatic focus does not take keyboard focus');
        assert.equal(metrics.outline,'rgb(37, 99, 235)','Family focus retains blue outline independently of result colors');
        assert.ok(metrics.top>=metrics.clipTop-2&&metrics.bottom<=metrics.clipBottom+2,'Target fits nested vertical viewport');
        assert.ok(metrics.scrollTop>0,'Nested vertical scrolling reaches the assigned match');
        if(width<=430)assert.ok(metrics.scrollLeft>0,'Phone horizontal scrolling reaches later rounds');
        assert.ok((await page.evaluate(()=>__familyScrollCalls)).every(call=>call.behavior!=='smooth'),'Reduced motion avoids smooth scrolling');
        const railBox=await page.locator('[data-draw-family-focus]').boundingBox();
        assert.ok(railBox.x>=-1&&railBox.x+railBox.width<=width+1,'Family control fits viewport');
        assert.ok((await page.locator('[data-family-find]').boundingBox()).height>=40,'Touch target remains usable');
        assert.match(await page.locator('[data-family-status]').innerText(),selected===102?/Latest completed/:/Next assigned/);
        await screenshot(page,name+'-'+width);
        await page.emulateMedia({media:'print'});
        assert.equal(await page.locator('[data-draw-family-focus]').evaluate(element=>getComputedStyle(element).display),'none');
        assert.equal(await target.evaluate(element=>getComputedStyle(element).outlineStyle),'none','Print removes focus decoration');
        await page.emulateMedia({media:'screen'});
        // Explicit manual choice moves to the other linked player and supports keyboard Find.
        await page.locator('[data-family-player]').selectOption(String(selected===101?102:101));
        const other=selected===101?feedId:mainId;
        await focused(page,other);
        await page.locator('[data-family-find]').focus();
        await page.keyboard.press('Enter');
        await focused(page,other);
        assert.equal(await page.evaluate(()=>document.activeElement?.closest('[data-family-fixture]')?.dataset.familyFixture),String(other),'Keyboard Find places focus on the match');
        // An actual remote rerender must preserve the user's scroll instead of following again.
        await page.evaluate(()=>{document.activeElement.blur();window.scrollTo(0,100);const s=document.getElementById('fm-scroll');s.scrollLeft=35;s.scrollTop=80;});
        const before=await page.evaluate(()=>({x:scrollX,y:scrollY,left:document.getElementById('fm-scroll').scrollLeft,top:document.getElementById('fm-scroll').scrollTop}));
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await page.waitForFunction(()=>document.getElementById('fm-board').textContent.includes('Fictional Player Updated'));
        const after=await page.evaluate(()=>({x:scrollX,y:scrollY,left:document.getElementById('fm-scroll').scrollLeft,top:document.getElementById('fm-scroll').scrollTop}));
        assert.deepEqual(after,before,'Polling redraw preserves both page and nested scroll');
        assert.ok(state.polls()>0,'Test performed a real renderer refresh');
        report.push({surface:'flexible-monrad',name,width,...metrics,selection:true,keyboard:true,pollPreserved:true,reducedMotion:true});
        await finish(state);
      }
      if(only!=='tables') {
      const schedule=await open(width,fmPage(), '#schedule',{touch:width<=430});
      await schedule.page.waitForFunction(()=>document.getElementById('fm-schedule-tab')?.getAttribute('aria-selected')==='true');
      assert.equal(await schedule.page.locator('#fm-schedule-tab').getAttribute('aria-selected'),'true');
      assert.equal(new URL(schedule.page.url()).hash,'#schedule','Explicit Schedule remains selected');
      assert.equal(await schedule.page.locator('.ct-family-player:visible,.ct-family-match:visible').count(),0,'An unpublished timetable does not force a jump back to Draw');
      await schedule.page.locator('[data-family-find]').click();
      await focused(schedule.page,mainId);
      report.push({surface:'flexible-monrad',width,explicitSchedule:true});await finish(schedule);
      const guest=await open(width,fmPage({guest:true,nested:true}),'#fixture-'+mainId,{touch:width<=430});
      const guestName=await focused(guest.page,mainId);
      assert.equal(await guestName.getAttribute('data-family-registration'),'1','Guest final anchor reaches an actual name');
      assert.equal(new URL(guest.page.url()).hash,'#fixture-'+mainId);
      report.push({surface:'flexible-monrad',width,guestLargeFinalAnchor:true});await finish(guest);
      const secondSlot=fmPage({nested:true});
      secondSlot.html=withRail(secondSlot.html,{...family,players:[family.players[0],{...family.players[1],registration_id:4}]});
      const linkedAnchor=await open(width,secondSlot,'#fixture-'+feedId,{touch:width<=430});
      const linkedName=await focused(linkedAnchor.page,feedId);
      assert.equal(await linkedName.getAttribute('data-family-registration'),'4','Explicit fixture reaches the second-slot linked player');
      assert.equal(await linkedAnchor.page.locator('[data-family-player]').inputValue(),'101','An explicit link does not rewrite the parent selection');
      assert.equal(new URL(linkedAnchor.page.url()).hash,'#fixture-'+feedId);
      report.push({surface:'flexible-monrad',width,linkedSecondSlotAnchor:true});await finish(linkedAnchor);
      }
      for(const name of only==='monrad'?[]:['round_robin.html','playoffs.html']) {
        const source=ordinaryPage(name);
        const state=await open(width,source,'',{touch:width<=430});
        await focused(state.page,source.config.players[0].fixture_id);
        await screenshot(state.page,name.replace('.html','')+'-'+width);
        report.push({surface:name,width,automatic:true});await finish(state);
        const anchored=await open(width,ordinaryPage(name,true),'#fixture-'+source.config.players[0].fixture_id,{touch:width<=430});
        await focused(anchored.page,source.config.players[0].fixture_id);
        await anchored.page.waitForFunction(()=>!document.querySelector('.tab-pane.active:not(.show)'));
        assert.equal(new URL(anchored.page.url()).hash,'#fixture-'+source.config.players[0].fixture_id,'Explicit fixture URL remains shareable after tab transition');
        assert.equal(await anchored.page.locator('[data-draw-family-focus]').count(),0,'Guest anchor needs no family data');
        report.push({surface:name,width,guestExplicitAnchor:true});await finish(anchored);
      }
      if(only!=='monrad') {
        for(const hash of ['#standings','#fixtures']) {
          const explicit=await open(width,ordinaryPage('round_robin.html'),hash,{touch:width<=430});
          const tab=hash==='#standings'?'standings-tab':'oop-tab';
          await explicit.page.waitForFunction(tab=>document.getElementById(tab)?.getAttribute('aria-selected')==='true',tab);
          assert.equal(new URL(explicit.page.url()).hash,hash,'Explicit RR tab remains selected');
          if(hash==='#standings')assert.equal(await explicit.page.locator('.ct-family-player:visible,.ct-family-match:visible').count(),0,'Explicit standings is not overridden');
          else await focused(explicit.page,ordinaryPage('round_robin.html').config.players[0].fixture_id);
          report.push({surface:'round-robin',width,explicitTab:hash});await finish(explicit);
        }
      }
    }
    if(only!=='tables') {
      const sparse=await open(375,fmPage({guest:true,sparse:true}));
      await sparse.page.locator('.fm-match').first().waitFor();
      const anchors=await sparse.page.locator('[id^="fixture-"]').evaluateAll(nodes=>nodes.map(node=>node.id));
      assert.equal(new Set(anchors).size,anchors.length,'Sparse draw fixture anchors are unique');
      assert.ok(anchors.every(id=>/^fixture-[1-9][0-9]*$/.test(id)),'Byes have no fake fixture anchors');
      report.push({surface:'sparse-feed-in',width:375,uniqueAnchors:true});await finish(sparse);
      const smooth=await open(375,fmPage({nested:true}),'',{touch:true,motion:'no-preference'});
      await focused(smooth.page,mainId);
      assert.ok((await smooth.page.evaluate(()=>__familyScrollCalls)).some(call=>call.behavior==='smooth'),'Normal motion uses the intended smooth scroll');
      report.push({surface:'flexible-monrad',width:375,normalMotion:true});await finish(smooth);
      for(const gesture of ['keyboard','touch']) {
        const delayed={html:`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/draw-family-focus.css"><style>body{height:5000px}#qa-nav{height:80px;margin-top:150px}</style>${rail({draw_id:999,selected_player_id:101,players:[{id:101,name:'Fictional delayed player',fixture_id:900,kind:'next',stage:'RR'}]})}<div id="qa-nav">Manual page navigation</div><script>addEventListener('load',()=>setTimeout(()=>{const target=document.createElement('article');target.dataset.familyFixture='900';target.textContent='Fictional delayed match';target.style.cssText='position:absolute;top:3000px';document.body.append(target);},450));</script><script src="/js/draw-family-focus.js" defer></script>`};
        const interrupted=await open(375,delayed,'',{touch:true});
        if(gesture==='keyboard')await interrupted.page.keyboard.press('PageDown');
        else await interrupted.page.locator('#qa-nav').tap();
        await interrupted.page.locator('[data-family-fixture="900"]').waitFor();
        assert.equal(await interrupted.page.locator('.ct-family-player,.ct-family-match').count(),0,'Manual '+gesture+' navigation cancels delayed autofocus');
        report.push({surface:'delayed-fixture',width:375,userGesture:gesture,cancelled:true});await finish(interrupted);
      }
    }
    fs.writeFileSync(path.join(output,'browser-report.json'),JSON.stringify({states:report.length,cases:report},null,2));
    console.log(JSON.stringify({states:report.length,mainId,feedId,output}));
  }finally{await browser?.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
