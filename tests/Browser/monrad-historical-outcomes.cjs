/* Fictional display regression, actual Blade shell/renderers/PDF templates. No live requests or writes.
 * Node20+, existing Playwright on NODE_PATH, installed Edge; set APP_ENV=testing,
 * DB_CONNECTION=sqlite, DB_DATABASE=:memory: and an isolated VIEW_COMPILED_PATH.
 */
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const {chromium}=require('playwright');
const root=path.resolve(__dirname,'../..'),publicRoot=path.join(root,'public');
const output=path.join(root,'storage/app/testing/monrad-historical-outcomes');
fs.mkdirSync(output,{recursive:true});
let html=fs.readFileSync(path.join(root,'storage/app/testing/family-focus/flexible-monrad.html'),'utf8');
const config=JSON.parse(html.match(/<script id="fm-config"[^>]*>([\s\S]*?)<\/script>/)[1]);
Object.assign(config,{drawId:999,demo:false,readOnly:true,canScore:false,canEdit:false,refreshUrl:null,urls:{}});
const base={players:[null,null],winner:null,sets:[],resolved:false,automatic:null,walkover:false,retired:false,
  retired_registration_id:null,withdrawn_players:[null,null],pending_withdrawal_players:[null,null],byes:[false,false],
  vacant:[false,false],schedule_hidden:true,round:1,label:'Round 1',path:null};
const direct=(a,b)=>[{type:'player',id:a},{type:'player',id:b}];
const matches={
  main_a:{...base,id:901,number:11,section:'Main draw',path:'a',sources:direct(1,2),players:[1,2],winner:2,sets:[[4,6],[3,6]],resolved:true},
  main_b:{...base,id:902,number:12,section:'Main draw',path:'b',sources:direct(3,4),players:[3,4],winner:3,sets:[[6,2],[6,4]],resolved:true},
  main_final:{...base,id:903,number:13,section:'Main draw',path:'',round:2,label:'Final',sources:[{type:'winner',match:'main_a'},{type:'winner',match:'main_b'}],players:[2,3],winner:2,sets:[[2,1]],resolved:true,retired:true,retired_registration_id:3},
  place_3:{...base,id:904,number:14,section:'Positions 3–4',sources:[{type:'loser',match:'main_a'},{type:'loser',match:'main_b'}],players:[1,4],winner:4,walkover:true,resolved:true},
  future_wo:{...base,id:905,number:15,section:'Future affected matches',sources:direct(2,1),players:[2,null],winner:2,automatic:'walkover',resolved:true,withdrawn_players:[null,1]},
  future_bye:{...base,id:906,number:16,section:'Future byes',sources:[{type:'loser',match:'future_wo'},{type:'player',id:4}],players:[null,4],winner:4,automatic:'walkover',resolved:true,byes:[true,false]},
  previous:{...base,id:907,number:17,section:'Carried previous result',sources:direct(1,2),players:[1,2],winner:2,sets:[[4,6],[3,6]],resolved:true,automatic:'previous_result',previous_result:{id:901,number:11,winner:2,sets:[[4,6],[3,6]]}},
  pending:{...base,id:908,number:18,section:'Unconfirmed withdrawal decision',sources:direct(1,4),players:[1,4],pending_withdrawal_players:[1,null]}
};
Object.assign(config.state,{generated:true,published:true,locked:false,challenge_playoffs:false,positions_complete:false,
  draft:{size:4,mode:'custom_monrad',slots:{aa:{type:'player',id:1},ab:{type:'player',id:2},ba:{type:'player',id:3},bb:{type:'player',id:4}}},
  players:[{id:1,name:'Fictional Absent Player',withdrawn:true,late_withdrawal:true,eligible:false,profiles:[]},
    {id:2,name:'Fictional Active Player',withdrawn:false,profiles:[]},
    {id:3,name:'Fictional Retired Player',withdrawn:true,late_withdrawal:true,eligible:false,profiles:[]},
    {id:4,name:'Fictional Other Player',withdrawn:false,profiles:[]}],matches,positions:[],base_positions:[],has_withdrawals:true,withdrawals_pending:false});
html=html.replace(/<div class="ct-family-focus" data-draw-family-focus>[\s\S]*?<\/div>/,'')
  .replace(/(<script id="fm-config"[^>]*>)[\s\S]*?(<\/script>)/,(_,a,b)=>a+JSON.stringify(config)+b);
fs.writeFileSync(path.join(output,'state.json'),JSON.stringify(config.state,null,2));
fs.writeFileSync(path.join(output,'browser.html'),html);
const report=[];
(async()=>{
  const browser=await chromium.launch({channel:'msedge',headless:true});
  try {
    for(const width of [375,1440]) {
      const page=await browser.newPage({viewport:{width,height:950},reducedMotion:'reduce'});
      page.setDefaultTimeout(5000);
      const errors=[];page.on('pageerror',error=>errors.push(error.message));
      await page.route('**/*',async route=>{
        const url=new URL(route.request().url());
        if(!['localhost','127.0.0.1'].includes(url.hostname))return route.fulfill({status:204,body:''});
        if(url.pathname==='/__history_qa')return route.fulfill({contentType:'text/html',body:html});
        const file=path.resolve(publicRoot,'.'+decodeURIComponent(url.pathname));
        if(file.startsWith(publicRoot+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile())return route.fulfill({path:file});
        return route.fulfill({status:204,body:''});
      });
      await page.goto('http://localhost/__history_qa',{waitUntil:'load'});
      await page.locator('[data-match="main_a"] .fm-player-identity').first().waitFor();
      const card=key=>page.locator('.fm-match[data-match="'+key+'"]');
      const identity=(key,id)=>card(key).locator('[data-family-registration="'+id+'"]');
      for(const key of ['main_a','main_b','previous']) {
        assert.equal(await card(key).locator('.fm-withdrawal-label,.fm-player-identity-withdrawal').count(),0,key+' historical result has no availability badge or override');
        assert.doesNotMatch(await card(key).innerText(),/\bLW\b|W\/O|Late withdrawal/,key+' names remain ordinary');
      }
      assert.equal(await identity('main_a',1).evaluate(e=>getComputedStyle(e).color),await identity('main_b',4).evaluate(e=>getComputedStyle(e).color),'Historical unavailable loser retains ordinary loser styling');
      assert.equal(await identity('main_b',3).evaluate(e=>getComputedStyle(e).color),await identity('main_a',2).evaluate(e=>getComputedStyle(e).color),'Historical unavailable winner retains ordinary winner styling');
      assert.match(await identity('place_3',1).innerText(),/W\/O/,'Actual walkover loser is labelled W/O');
      assert.match(await card('place_3').innerText(),/W\/O/);
      assert.doesNotMatch(await card('place_3').innerText(),/\bLW\b/);
      assert.match(await identity('main_final',3).innerText(),/RET/,'Retired side has retirement marker');
      assert.match(await card('main_final').innerText(),/RET/);
      assert.doesNotMatch(await card('main_final').innerText(),/\bLW\b|W\/O/);
      assert.match(await card('future_wo').locator('.fm-player-identity').filter({hasText:'Fictional Absent Player'}).innerText(),/W\/O/);
      assert.match(await card('future_wo').innerText(),/W\/O/,'Future awarded walkover remains clear');
      for(const key of ['place_3','future_wo']) {
        const winner=card(key).locator('.fm-slot.winner');
        assert.equal(await winner.locator('.fm-player-score').innerText(),'W/O',key+' winner uses the normal score slot');
        assert.equal(await card(key).locator('.fm-match-note').count(),0,key+' has no duplicate bottom walkover note');
        const geometry=await winner.evaluate(row=>{
          const name=row.querySelector('.fm-player-identity').getBoundingClientRect(),score=row.querySelector('.fm-player-score').getBoundingClientRect();
          return {nameRight:name.right,scoreLeft:score.left,nameTop:name.top,scoreTop:score.top};
        });
        assert.ok(geometry.scoreLeft>=geometry.nameRight-1,'Winner W/O does not overlap the player name');
        assert.ok(Math.abs(geometry.nameTop-geometry.scoreTop)<10,'Winner W/O aligns with the player row');
      }
      assert.match(await card('future_bye').innerText(),/Bye/,'A future bye remains a bye');
      assert.equal(await card('future_bye').locator('.fm-withdrawal-label').count(),0,'Bye does not invent a walkover participant');
      assert.match(await card('pending').innerText(),/LW/,'Unconfirmed future decision remains visibly pending');
      const normalScores=await card('main_a').locator('.fm-player-score').allTextContents();
      assert.deepEqual(normalScores.map(t=>t.replace(/\s+/g,' ').trim()),['4 3','6 6']);
      const retiredScores=await card('main_final').locator('.fm-player-score').allTextContents();
      assert.deepEqual(retiredScores.map(t=>t.trim()),['2','1']);
      const rows=page.locator('#fm-print-content tbody tr');
      const printRow=number=>rows.filter({has:page.locator('td:first-child').filter({hasText:new RegExp('^Match '+number+'$')})});
      const pastPrint=printRow(11);
      assert.equal(await pastPrint.count(),1);
      assert.doesNotMatch(await pastPrint.innerText(),/\bLW\b|W\/O|Late withdrawal/,'Print result names are match scoped too');
      assert.match(await printRow(14).innerText(),/W\/O/);
      assert.match(await printRow(13).innerText(),/RET/);
      assert.deepEqual(errors,[]);
      await page.screenshot({path:path.join(output,'history-'+width+'.png'),fullPage:true});
      await card('main_final').scrollIntoViewIfNeeded();
      await page.screenshot({path:path.join(output,'retirement-'+width+'.png')});
      await card('place_3').scrollIntoViewIfNeeded();
      await page.screenshot({path:path.join(output,'walkover-'+width+'.png')});
      report.push({width,normalHistoryClean:true,manualWalkover:true,winnerWalkoverScoreSlot:true,noDuplicateWalkoverNote:true,retirementScores:true,futureWalkover:true,bye:true,pendingDecision:true,print:true});
      await page.close();
    }
  }finally{await browser.close();}
  // Actual application PDF projection, SVG and document Blade rendered by Dompdf.
  const php=process.env.CT_PHP_BINARY||'D:/wamp64/bin/php/php8.5.0/php.exe';
  execFileSync(php,['-r',`require 'vendor/autoload.php'; $app=require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$state=json_decode(file_get_contents('storage/app/testing/monrad-historical-outcomes/state.json'),true,512,JSON_THROW_ON_ERROR);
$layout=app(App\\Services\\Draw\\FlexibleMonradPdfLayout::class)->build($state);
$svg=view('backend.draw.pdf.partials.flexible-monrad-board-svg',['drawName'=>'Fictional history display','layout'=>$layout])->render();
$html=view('backend.draw.pdf.flexible-monrad-brackets',['event'=>(object)['name'=>'Fictional display regression'],'draws'=>[['name'=>'Fictional history display','svg'=>$svg]]])->render();
$pdf=new Dompdf\\Dompdf(['isRemoteEnabled'=>false]); $pdf->loadHtml($html); $pdf->setPaper('A4','landscape'); $pdf->render();
file_put_contents('storage/app/testing/monrad-historical-outcomes/history.pdf',$pdf->output());
file_put_contents('storage/app/testing/monrad-historical-outcomes/pdf-layout.json',json_encode($layout,JSON_THROW_ON_ERROR));`],{cwd:root,stdio:'pipe'});
  const layout=JSON.parse(fs.readFileSync(path.join(output,'pdf-layout.json'),'utf8'));
  const pdfCards=layout.boards.flatMap(board=>board.cards);
  for(const key of ['main_a','main_b','previous']){
    const item=pdfCards.find(card=>card.key===key);
    assert.ok(item.participants.every(player=>player.style!=='withdrawn'));
    assert.ok(item.participants.every(player=>! /\(LW\)|\(W\)|W\/O|RET/.test(player.label)),key+' PDF historical identity is clean');
  }
  assert.match(pdfCards.find(card=>card.key==='place_3').participants[0].label,/W\/O/);
  assert.match(pdfCards.find(card=>card.key==='main_final').participants[1].label,/RET/);
  assert.deepEqual(pdfCards.find(card=>card.key==='place_3').scores,['','W/O']);
  assert.deepEqual(pdfCards.find(card=>card.key==='future_wo').scores,['W/O','']);
  assert.equal(pdfCards.find(card=>card.key==='place_3').note,null);
  assert.equal(pdfCards.find(card=>card.key==='future_wo').note,null);
  fs.writeFileSync(path.join(output,'report.json'),JSON.stringify({states:report,pdf:true},null,2));
  console.log(JSON.stringify({states:report.length,pdf:true,output}));
})().catch(error=>{console.error(error);process.exitCode=1;});
