/* Actual shipped renderers, fictional Laravel projections, no live requests or writes. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');
const output = path.join(root, 'storage/app/testing/standard-bracket');
const fixture = JSON.parse(fs.readFileSync(path.join(output, 'monrad32.json'), 'utf8'));
const ordinary = JSON.parse(fs.readFileSync(path.join(output, 'projection.json'), 'utf8'));
const legacy = JSON.parse(fs.readFileSync(path.join(output, 'legacy.json'), 'utf8'));
const interproHtml = fs.readFileSync(path.join(root, 'storage/app/testing/interpro-preview/carry.html'), 'utf8');
const interpro = JSON.parse(interproHtml.match(/data-interpro-payload>([\s\S]*?)<\/script>/)[1]);
const demoHtml = fs.readFileSync(path.join(output, 'monrad.html'), 'utf8');
const plusFixture = path.join(root, 'storage/framework/testing/plus-draw-overview/page.html');
let plusMarkup = fs.existsSync(plusFixture) ? fs.readFileSync(plusFixture, 'utf8').match(/<div data-plus-draw-overview[\s\S]*?<\/dialog>\s*<\/div>/)?.[0] || '' : '';
assert.ok(plusMarkup, 'Export the fictional Plus dialog fixture before browser QA');
if (!plusMarkup.includes('data-plus-rating-stamp')) plusMarkup = plusMarkup.replace('>', '><template data-plus-rating-stamp>'+fs.readFileSync(path.join(output,'rating-stamp.html'),'utf8')+'</template>');
const scores = id => ({score:id===100?100:72.4 + id % 10, rating_scope:'ball', comparable:true, ball_type:'standard', confidence_label:'Medium', suggested:id % 3 === 0, title:'Fictional Green/Yellow CTR · 2026'});
function fmConfig(readOnly = false, draftOnly = false) {
  let canonicalSeeds=[1,2];
  while(canonicalSeeds.length<32)canonicalSeeds=canonicalSeeds.flatMap(seed=>[seed,canonicalSeeds.length*2+1-seed]);
  const seeds=Object.fromEntries(canonicalSeeds.map((seed,index)=>[index+1,seed]));
  const config = JSON.parse(demoHtml.match(/<script id="fm-config"[^>]*>([\s\S]*?)<\/script>/)[1]);
  const matches = Object.fromEntries(Object.entries(fixture.graph.nodes).map(([key,node], index) => [key, {...node,
    id:index+1, number:fixture.graph.fixture_order.indexOf(key)+1, players:node.sources.map(source=>source.type==='player'?source.id:null), sets:[], winner:null}]));
  const first = Object.values(matches).filter(match=>match.players.every(Boolean));
  first[0].sets = [[6,2],[6,3]]; first[0].winner = first[0].players[0];
  matches.main_baaa.sets = [[6,2],[7,5]]; matches.main_baaa.winner = 17;
  first[1].schedule = {time:'2026-12-02 08:00:00', venue:'Fictional school tennis courts', court:'Court 10', preview:!readOnly};
  Object.assign(config, {demo:false, workflow:'monrad', readOnly, canScore:!readOnly, canSwap:!readOnly, drawId:999,
    urls:{...config.urls, swapPlayers:'/swap', score:'/score/__FIXTURE__'}});
  Object.assign(config.state, {revision:1, main_draw_seed_layout:true, draft:{...fixture.draft, seeds, show_seeds_publicly:true,
    placement_sources:Object.fromEntries(Array.from({length:32},(_,i)=>[i+1,{basis:'nomination',path:Object.keys(fixture.draft.slots)[i],seed:seeds[i+1]}]))},
    players:Array.from({length:32},(_,i)=>({id:i+1, name:i===0?'Fictional Double Surname Player':'Fictional Player '+(i+1),
      ...(readOnly ? {profiles:[{name:i===0?'Fictional Double Surname Player':'Fictional Player '+(i+1),url:'/players/'+(i+1)+'/public-profile'}]} : {})})),
    generated:!draftOnly, matches:draftOnly?{}:matches, positions:[], best_of:1, swappable_registration_ids:Array.from({length:32},(_,i)=>i+1)});
  return config;
}
function htmlFor(config) {
  let html = demoHtml.replace(/(<script id="fm-config"[^>]*>)[\s\S]*?(<\/script>)/,(_,a,b)=>a+JSON.stringify(config)+b);
  const stamp = fs.readFileSync(path.join(output,'rating-stamp.html'),'utf8').replaceAll('98.7','__CTR_SCORE__');
  if (!config.readOnly) html = html.replace('<script id="fm-config"', '<script>window.CTPlayerRatingConfig='+JSON.stringify({endpoint:'/ratings',drawId:999,stampTemplates:{standard:{shared:stamp,local:stamp}}})+';</script><script src="/assets/js/player-rating-badges.js"></script><script id="fm-config"');
  else if (plusMarkup) html = html.replace('</body>',plusMarkup+'<link rel="stylesheet" href="/css/plus-draw-player-overview.css"><script src="/js/plus-draw-player-overview.js"></script></body>');
  return html;
}
function payloadHtml(payload) {
  return '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}</style><link rel="stylesheet" href="/css/flexible-monrad.css"><link rel="stylesheet" href="/css/tennis-bracket.css"><div id="ajax"></div><script src="/js/tennis-bracket-layout.js"></script><script src="/js/tennis-bracket.js"></script><script src="/js/interpro-bracket.js"></script><script>document.querySelector("#ajax").innerHTML='+JSON.stringify('<ct-interpro-bracket class="interpro-board-host"><script type="application/json" data-interpro-payload>'+JSON.stringify(payload)+'</script></ct-interpro-bracket>').replaceAll('<','\\u003c')+';</script>';
}
function printFallbackChecks() {
  const script = fs.readFileSync(path.join(output,'print-script.js'),'utf8');
  const documents = [];
  for (const [kind, original] of [['ordinary',ordinary],['legacy',legacy]]) for (const button of ['#btn-print-bracket','#btn-print-empty-bracket','#btn-print-draw-pack']) {
    const data = structuredClone(original);
    if(button!=='#btn-print-bracket')Object.values(data.matches).forEach(match=>Object.assign(match,{players:[null,null],winner:null,sets:[],schedule:null,can_score:false,can_lucky_loser:false}));
    const handlers = {}, printed = [], errors = [];
    const chain = {on(_,handler){handlers[this.selector]=handler;return this;},prop(){return this;},html(){return this;},is(){return this.selector==='#pack-brackets';}};
    const jquery = selector => Object.assign(Object.create(chain),{selector});
    jquery.get = () => ({done(callback){callback('<ct-interpro-bracket class="interpro-board-host"><script data-interpro-payload type="application/json">'+JSON.stringify(data)+'</script></ct-interpro-bracket>');return this;},fail(){return this;},always(callback){callback();return this;}});
    const popup = {prints:0,print(){this.prints++;},document:{write:html=>printed.push(html),close(){},querySelectorAll:()=>[]}};
    vm.runInNewContext(script,{jQuery:jquery,console:{log(){},error(){}},APP_URL:'http://ct.test',DRAW_ID:999,toastr:{error:text=>errors.push(text),warning:text=>errors.push(text)},window:{RR_OOP:[],open:()=>popup}});
    handlers[button].call({});
    assert.equal(printed.length,1,button+' recognizes shared payload');
    assert.match(printed[0],/function renderScene/,'Generic popup embeds the shared renderer');
    popup.onload(); assert.equal(popup.prints,1);
    popup.document.querySelectorAll=selector=>selector==='ct-interpro-bracket'?[{dataset:{rendered:'error'}}]:[];
    popup.onload(); assert.equal(popup.prints,1,'Failed renderer cannot print');
    assert.ok(errors.some(message=>message.includes('retry before printing')));
    documents.push({kind,button,html:printed[0],matches:data.boards.reduce((sum,board)=>sum+board.sections.reduce((count,section)=>count+section.matches.length,0),0)});
  }
  return documents;
}
(async () => {
  const badgeOnly = process.env.CT_BRACKET_BADGE_ONLY === '1';
  const printDocuments = badgeOnly ? [] : printFallbackChecks();
  const browser = await chromium.launch({channel:'msedge',headless:true});
  const report = [];
  const identitySizes = {};
  try {
    const printPage = await browser.newPage();
    for(const document of printDocuments) {
      const popupPromise = printPage.waitForEvent('popup');
      await printPage.evaluate(html=>{const popup=window.open('','_blank');popup.print=()=>{};popup.document.write(html);popup.document.close();},document.html);
      const popup=await popupPromise;
      await popup.waitForSelector('ct-interpro-bracket[data-rendered="true"]');
      assert.equal(await popup.locator('.fm-match').count(),document.matches,document.kind+' real popup mounts the shared scene');
      if(document.button!=='#btn-print-bracket')assert.equal(await popup.locator('.fm-player-identity,.fm-player-score,.fm-match-schedule').count(),0,'Blank popup withholds identities, scores and schedules');
      await popup.close();
    }
    await printPage.close();
    for (const mode of badgeOnly ? ['admin32','public32'] : ['admin32','public32','draft32','legacy32','interpro','ordinary','legacy']) {
      for (const width of [375,1440]) {
        const config = fmConfig(mode==='public32'||mode==='legacy32',mode==='draft32');
        if(mode==='legacy32') {
          config.state.main_draw_seed_layout=false;
          delete config.state.draft.seeds; delete config.state.draft.placement_sources;
        }
        const publicIds = config.state.players;
        const page = await browser.newPage({viewport:{width,height:1000}});
        const errors = [];page.on('pageerror',error=>errors.push(error.message));
        await page.route('**/*',async route=>{
          const url=new URL(route.request().url());
          if(url.pathname==='/review')return route.fulfill({contentType:'text/html',body:mode.endsWith('32')?htmlFor(config):payloadHtml(mode==='interpro'?interpro:mode==='legacy'?legacy:ordinary)});
          if(url.pathname==='/ratings')return route.fulfill({json:{ratings:Object.fromEntries((url.searchParams.getAll('registrations[]')).map(id=>['r:'+id,[scores(Number(id))]]))}});
          if(url.pathname.endsWith('/player-overview/context'))return route.fulfill({json:{players:[{id:1,name:'Fictional player'}],participants:publicIds.map(player=>({...player,rating:{score:scores(player.id).score,confidence:'Medium',suggested:scores(player.id).suggested}})),registrations:Object.fromEntries(publicIds.map(player=>[player.id,[player.id]])),preview_allowed:true,default_player_id:1,rating_context:{label:'CTR',pool:'Green/Yellow'}}});
          const relative=decodeURIComponent(url.pathname).replace(/^\/ct\/public\//,'/');
          const file=path.resolve(root,'public','.'+relative);
          if(file.startsWith(path.join(root,'public')+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
          return route.fulfill({status:200,body:'',contentType:'text/plain'});
        });
        await page.goto('http://ct.test/review',{waitUntil:'networkidle'});
        await page.waitForSelector('.fm-match');
        if(mode==='admin32'||mode==='draft32')await page.waitForSelector('.fm-ctr-badge');
        if(mode==='public32')await page.waitForSelector('.plus-player-name-hint [data-ctr-badge]');
        const count=await page.locator('.fm-match').count();assert.ok(count>0);
        async function checkOuterSeeds() {
          if(!mode.endsWith('32'))return;
          const rows = await page.locator(mode==='draft32' ? '#fm-board .fm-slot' : '#fm-board .fm-match[data-match^="main_"] .fm-slot').evaluateAll(rows=>rows.filter(row=>row.closest('.fm-match').style.left==='0px').map(row=>({text:row.textContent,y:row.getBoundingClientRect().top})).sort((a,b)=>a.y-b.y));
          if(mode==='legacy32') {
            assert.match(rows[0].text,/Fictional Double Surname Player/);
            assert.match(rows.at(-1).text,/Fictional Player 32/,'Historical bottom-most path stays at bottom');
            assert.ok(rows.every(row=>!row.text.match(/\[\d+\]/)),'No historical seeds inferred');
            return;
          }
          assert.match(rows[0].text,/\[1\]/,mode+' seed 1 is outside top');
          assert.match(rows.at(-1).text,/\[2\]/,mode+' seed 2 is outside bottom');
          assert.deepEqual(rows.map(row=>Number(row.text.match(/\[(\d+)\]/)[1])),[1,32,17,16,9,24,25,8,5,28,21,12,13,20,29,4,3,30,19,14,11,22,27,6,7,26,23,10,15,18,31,2],mode+' all seed bands retain the conventional order');
          if(mode!=='draft32') {
            const scores=await page.locator('[data-match="main_baaa"] .fm-slot').evaluateAll(rows=>rows.map(row=>({text:row.textContent,score:row.querySelector('.fm-player-score').textContent,slot:row.querySelector('.fm-player-score').dataset.slot})));
            assert.deepEqual(scores.map(row=>[row.score,row.slot]),[['2 5','1'],['6 7','0']]);
            assert.match(scores[1].text,/\[2\]/);
          }
        }
        await checkOuterSeeds();
        const geometries=await page.locator('.fm-slot:has(.fm-player-identity)').evaluateAll(rows=>rows.map(row=>{const style=getComputedStyle(row);return [style.fontFamily,style.fontSize,style.height,style.padding,style.borderRadius].join('|');}));
        if(!geometries.length)geometries.push('empty');
        assert.equal(new Set(geometries).size,1,mode+' every player row shares geometry: '+JSON.stringify([...new Set(geometries)]));
        const clipping = await page.locator('.fm-slot .fm-player-name-text').evaluateAll(names=>names.flatMap(name=>{
          const row=name.closest('.fm-slot').getBoundingClientRect(),box=name.getBoundingClientRect();
          return box.top<row.top-1 || box.bottom>row.bottom+1 ? [name.textContent] : [];
        }));
        assert.deepEqual(clipping,[],mode+' full names stay inside their player rows');
        if(mode==='admin32'||mode==='public32') {
          const stamps=await page.locator('.fm-slot [data-ctr-badge]').evaluateAll(nodes=>nodes.map(node=>({width:node.getBoundingClientRect().width,height:node.getBoundingClientRect().height,score:node.querySelectorAll(':scope > span')[1]?.textContent,ring:node.querySelector('svg circle')!==null})));
          assert.ok(stamps.length>0);
          for(const stamp of stamps){assert.equal(stamp.width,26);assert.equal(stamp.height,26);assert.match(stamp.score,/^\d{1,3}$/);assert.ok(stamp.ring);}
          const escapedStamps=await page.locator('.fm-slot [data-ctr-badge]').evaluateAll(stamps=>stamps.filter(stamp=>{const box=stamp.getBoundingClientRect(),chip=stamp.closest('.fm-player-identity').getBoundingClientRect();return box.top<chip.top-1||box.bottom>chip.bottom+1||box.left<chip.left-1||box.right>chip.right+1;}).length);
          assert.equal(escapedStamps,0,mode+' stamps stay inside player chips');
          identitySizes[mode+'-'+width]=await page.locator('.fm-slot .fm-player-identity').first().evaluate(node=>({height:node.getBoundingClientRect().height,width:node.getBoundingClientRect().width}));
          if(mode==='public32')assert.equal(identitySizes['admin32-'+width].height,identitySizes['public32-'+width].height,'Matching admin/public long-name chips have the same height');
        }
        if(mode==='admin32') {
          const badge = page.locator('.fm-slot [data-ctr-badge]').first();
          await badge.hover();
          await badge.focus();
          assert.match(await badge.getAttribute('title'),/CTR 73\.4/);
          assert.match(await badge.getAttribute('aria-label'),/CTR 73\.4/);
          assert.equal((await badge.locator(':scope > span').nth(1).innerText()).trim(),'73');
          await page.evaluate(()=>{const list=document.createElement('div');list.id='private-list-rating';list.innerHTML=CTPlayerRatings.marker({registrationId:100});document.body.append(list);CTPlayerRatings.refresh();});
          const listBadge=page.locator('#private-list-rating [data-ctr-badge]');
          await listBadge.waitFor();
          assert.equal((await listBadge.locator(':scope > span').nth(1).innerText()).trim(),'100');
          assert.match(await listBadge.getAttribute('title'),/CTR 100\.0/);
          assert.ok(await page.locator('.fm-score-button').count()>0);
          assert.ok(await page.locator('.fm-player-identity[draggable="true"]').count()>0);
          await page.locator('.fm-score-button').first().click();
          assert.equal(await page.locator('#fm-score-dialog').evaluate(dialog=>dialog.open),true,'Admin result action opens real score dialog');
          await page.locator('#fm-score-dialog').evaluate(dialog=>dialog.close());
          assert.equal(await page.locator('.fm-player-identity .fm-placement-source').count(),0,'Provenance does not consume name width');
          assert.ok(await page.locator('.fm-player-identity[data-placement-source][aria-label]').count()>0,'Placement attribution remains accessible');
          assert.equal(await page.locator('.fm-player-identity[data-public-draw-registration]').count(),0,'Admin names do not acquire public Plus bindings');
        }
        if(mode==='public32')assert.equal(await page.locator('.fm-score-button,[draggable="true"]').count(),0);
        await page.screenshot({path:path.join(output,mode+'-'+width+'.png'),fullPage:true});
        if(width===1440)await page.screenshot({path:path.join(output,mode+'-viewport.png')});
        await page.emulateMedia({media:'print'});
        await checkOuterSeeds();
        if(mode.endsWith('32'))assert.ok(await page.locator('.fm-board,#fm-board').first().evaluate(board=>Number(getComputedStyle(board).zoom)>=0.4),'Tall Monrad print uses width scaling instead of shrinking every section onto one page');
        assert.equal(await page.locator('.fm-score-button').evaluateAll(nodes=>nodes.some(node=>getComputedStyle(node).display!=='none')),false,'Print omits result actions');
        assert.equal(await page.locator('.fm-match').first().isVisible(),true,'Printed bracket uses the same scene');
        assert.deepEqual(errors,[],mode);
        report.push({mode,width,matches:count,canonicalRows:true});
        await page.close();
      }
    }
    fs.writeFileSync(path.join(output,'shared-renderer-browser.json'),JSON.stringify(report,null,2));
    console.log(JSON.stringify({states:report.length,printPopups:printDocuments.length,adminResultDialog:true,adminDrag:true,output}));
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
