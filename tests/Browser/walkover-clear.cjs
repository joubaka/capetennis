// Fictional scoring modal using shipped handlers; every request stays offline.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

test('completed walkover clear confirms, restores its pending card and keeps errors reviewable', async () => {
  const browser = await chromium.launch({headless:true, channel:'msedge'});
  const artifacts = path.join(root, 'storage/app/testing/walkover-clear');
  fs.mkdirSync(artifacts, {recursive:true});
  try {
    const source = read('resources/views/frontend/scoring/workspace.blade.php');
    let grid = read('resources/views/shared/scoring/set-grid.blade.php');
    const row = grid.match(/  @for[^\n]*\n([\s\S]*?)  @endfor/)[1];
    grid = grid.replace(/  @for[^\n]*\n[\s\S]*?  @endfor/, Array.from({length:5}, (_, i) => row.replaceAll('{{ $setNumber }}', String(i+1))).join(''))
      .replace(/@php[^\n]*\n/, '').replace(/<link[^>]*>/, '').replace(/<script[\s\S]*?<\/script>/, '').replaceAll('{{ $scoreGridPrefix }}', 'score');
    const start = source.indexOf('<div class="modal fade" id="score-entry-modal"');
    const scriptStart = source.indexOf('<script>', start);
    const markup = source.slice(start, scriptStart).replace(/@include\('shared.scoring.set-grid'[^\n]*/, grid);
    const script = source.slice(scriptStart+8, source.indexOf('</script>', scriptStart));
    const styles = ['public/assets/vendor/css/core.css', 'public/assets/vendor/css/theme-default.css', 'public/css/set-score-grid.css'].map(read).join('\n') + source.match(/<style>([\s\S]*?)<\/style>/)[1];
    const button = '<button class="js-open-score" data-fixture="101" data-engine="flexible" data-home="Fictional Returning Player" data-away="Fictional Opponent" data-home-registration="11" data-away-registration="22" data-stage="FM" data-num-sets="3" data-store="/fixture/101" data-delete="/fixture/101" data-revision="7" data-walkover-winner="22" data-absence-scope="event" data-can-event-absence="1" data-clear-walkover="1" data-automatic-walkover="1" data-scores="[]" data-has-result="1">Clear result</button>';
    const shell = state => `<main class="scoring-shell"><button data-score-filter="completed" aria-pressed="true">Completed</button><button data-score-filter="uncompleted" aria-pressed="false">Uncompleted</button><span id="score-visible-count"></span><span id="score-visible-label"></span><div id="score-filter-empty" class="d-none"></div><article class="match-card" data-score-state="${state}" data-score-fixture="101"><h2>Fictional Returning Player vs Fictional Opponent</h2><p>09:00 · Fictional Court 1</p>${button}</article></main>`;
    for (const width of [375, 1440]) {
      const page = await browser.newPage({viewport:{width,height:900}});
      const errors = [], requests = [], confirmations = [];
      let accept = false;
      page.on('pageerror', error => errors.push(error.message));
      page.on('dialog', dialog => { confirmations.push(dialog.message()); return accept ? dialog.accept() : dialog.dismiss(); });
      const document = state => `<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="fictional"><style>${styles}</style>${shell(state)}${markup}`;
      await page.route('**/*', route => route.fulfill({contentType:'text/html', body:document('completed')}));
      await page.goto('http://scoring.test/');
      await page.addScriptTag({path:path.join(root,'node_modules/bootstrap/dist/js/bootstrap.bundle.min.js')});
      await page.addScriptTag({path:path.join(root,'public/js/set-score-grid.js')});
      await page.addScriptTag({path:path.join(root,'public/js/scoring-playoff-prompt.js')});
      await page.exposeFunction('captureClear', request => requests.push(request));
      await page.evaluate(({pending}) => {
        window.clearFailure = false;
        window.fetch = async (url, options={}) => {
          if (options.method === 'PUT') {
            await window.captureClear({url, body:JSON.parse(options.body)});
            return {ok:!window.clearFailure,status:window.clearFailure?409:200,json:async()=>window.clearFailure?{message:'Later played matches require review.'}:{success:true}};
          }
          return {ok:true,status:200,text:async()=>pending};
        };
      }, {pending:document('outstanding')});
      await page.addScriptTag({content:script});
      await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
      await page.locator('.js-open-score').click();
      await page.locator('#score-entry-modal').waitFor({state:'visible'});
      const modalBox=await page.locator('#score-entry-modal .modal-content').boundingBox();
      assert(modalBox.x>=-1 && modalBox.x+modalBox.width<=width+1,'Clear modal fits the viewport');
      assert.equal(await page.locator('#score-clear').isVisible(),true);
      assert.equal(await page.locator('#score-save').isVisible(),false,'Derived walkover only offers its explicit correction action');
      assert.equal(await page.locator('#score-result-type').inputValue(),'walkover');
      await page.screenshot({path:path.join(artifacts,`completed-modal-${width}.png`)});
      await page.locator('#score-clear').click();
      assert.match(confirmations[0],/original pairing/);
      assert.match(confirmations[0],/Later played results are protected/);
      assert.equal(requests.length,0,'Cancel leaves the result untouched');
      assert.equal(await page.locator('.match-card').getAttribute('data-score-state'),'completed');
      accept = true;
      await page.evaluate(() => window.clearFailure=true);
      await page.locator('#score-clear').click();
      await page.getByText('Later played matches require review.',{exact:true}).waitFor();
      assert.equal(requests.length,1);
      assert.equal(await page.locator('#score-clear').isEnabled(),true);
      assert.equal(await page.locator('.match-card').getAttribute('data-score-state'),'completed');
      await page.evaluate(() => window.clearFailure=false);
      await page.locator('#score-clear').click();
      await page.locator('.match-card[data-score-state="outstanding"]').waitFor({state:'attached'});
      await page.getByRole('button',{name:'Uncompleted',exact:true}).click();
      await page.locator('.match-card[data-score-state="outstanding"]').waitFor();
      assert.equal(requests.length,2,'Successful clear sends one request');
      assert.equal(requests[1].url,'/fixture/101');
      assert.deepEqual(requests[1].body,{sets:null,revision:7,clear_walkover:true});
      assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'Phone page has no overflow');
      assert.deepEqual(errors,[]);
      await page.screenshot({path:path.join(artifacts,`restored-${width}.png`)});
      fs.writeFileSync(path.join(artifacts,`request-${width}.json`),JSON.stringify(requests,null,2));
      await page.locator('#score-entry-modal').waitFor({state:'hidden'});
      await page.locator('.js-open-score').evaluate(button=>button.dataset.canEventAbsence='0');
      await page.locator('.js-open-score').click();
      await page.locator('#score-entry-modal').waitFor({state:'visible'});
      assert.equal(await page.locator('#score-clear').isVisible(),false,'A venue-only actor cannot restore event participation');
      assert.equal(requests.length,2,'Opening a restricted dialog never sends a request');
      await page.close();
    }
  } finally { await browser.close(); }
});
