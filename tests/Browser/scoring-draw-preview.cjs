// Uses fictional Laravel captures; intercepts every request and never touches live data.
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..'), publicRoot = path.join(root, 'public');
const capture = process.env.CT_DRAW_PREVIEW_QA_DIR || path.join(root, 'storage/framework/testing/scoring-draw-preview');
const ordinaryDraw = fs.readFileSync(path.join(capture, 'draw.html'), 'utf8');
// Actual shared-renderer Blade export with fictional entrants and challenge slots.
const challengeDraw = fs.readFileSync(path.join(root, 'storage/app/testing/feed-in-live-slots-public.html'), 'utf8')
  .replace('</head>', '<link rel="stylesheet" href="/css/scoring-draw-embed.css"></head>')
  .replace(/(<body[^>]*>)/, '$1<div style="height:650px" aria-hidden="true"></div>');
(async () => {
  const browser = await chromium.launch({channel: 'msedge', headless: true});
  try {
    for (const width of [320, 390, 768, 1440]) {
      const page = await browser.newPage({viewport: {width, height: 850}});
      const loads = [];
      const errors = [];
      let releaseDelayed;
      const delayed = new Promise(resolve => { releaseDelayed = resolve; });
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/__draw_qa') return route.fulfill({contentType: 'text/html', body: fs.readFileSync(path.join(capture, 'workspace.html'), 'utf8')});
        if (url.pathname.startsWith('/flexible-monrad/')) {
          loads.push(url.toString());
          if (url.pathname.endsWith('/qa-delayed')) {
            await delayed;
            if (route.request().failure()) return;
          }
          return route.fulfill({contentType: 'text/html', body: url.pathname.endsWith('/qa-unavailable') ? '<html><body>Unavailable</body></html>' : (url.pathname.endsWith('/qa-challenges') || url.pathname.endsWith('/qa-delayed') ? challengeDraw : ordinaryDraw)});
        }
        const file = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
        if (file.startsWith(publicRoot + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({path: file});
        return route.fulfill({status: 204, body: ''});
      });
      await page.goto('http://localhost/__draw_qa', {waitUntil: 'networkidle'});
      const button = page.locator('[data-scoring-draw-open]');
      const box = await button.boundingBox();
      assert(box && box.x >= 0 && box.x + box.width <= width && box.width >= 44);
      assert.equal(await button.evaluate(el => el.closest('.scoring-hero') === null), true, 'Floating button is outside blue header');
      await button.click();
      const modal = page.locator('#scoring-draw-modal');
      await modal.waitFor({state: 'visible'});
      await page.waitForFunction(() => getComputedStyle(document.getElementById('scoring-draw-modal')).opacity === '1');
      const dialogBox = await modal.locator('.modal-dialog').boundingBox();
      assert(dialogBox && Math.abs(dialogBox.x) < 1 && Math.abs(dialogBox.y) < 1 && Math.abs(dialogBox.width - width) < 1, 'Full-screen modal fits viewport without clipping');
      const frame = page.frameLocator('.scoring-draw-frame');
      const jump = page.locator('[data-scoring-draw-challenges]');
      await frame.locator('.fm-match').first().waitFor();
      await page.locator('.scoring-draw-frame').waitFor({state: 'visible'});
      await frame.locator('#fm-board').getByText('Fictional preview venue', {exact: false}).first().waitFor();
      assert.match(await frame.locator('#fm-board').innerText(), /09:30/);
      assert.equal(await jump.isVisible(), false, 'Ordinary draws have no challenge navigation');
      assert.equal(await jump.isDisabled(), true);
      const scroll = await frame.locator('#fm-scroll').evaluate(el => {
        el.scrollLeft = 300; el.scrollTop = 300;
        return {x: el.scrollLeft, y: el.scrollTop, w: el.scrollWidth, cw: el.clientWidth, h: el.scrollHeight, ch: el.clientHeight};
      });
      assert(scroll.x > 0 && scroll.y > 0, `Full bracket scrolls both axes at ${width}: ${JSON.stringify(scroll)}`);
      await page.screenshot({path: path.join(capture, `modal-${width}.png`)});
      await modal.getByRole('button', {name: 'Close draw', exact: true}).click();
      await modal.waitFor({state: 'hidden'});
      await page.waitForFunction(() => !document.querySelector('.scoring-draw-frame').getAttribute('src'));
      assert.equal(await page.locator('.scoring-draw-frame').getAttribute('src'), null);
      await page.waitForFunction(() => !document.querySelector('.modal-backdrop') && !document.body.classList.contains('modal-open'));
      assert.equal(await page.locator('.modal-backdrop').count(), 0, 'Closing removes the background overlay');
      assert.equal(await page.evaluate(() => getComputedStyle(document.body).overflow === 'hidden'), false, 'Closing restores page scrolling');
      assert.equal(await page.locator('.scoring-draw-frame').evaluate(el => el.hidden && el.onload === null && el.onerror === null && el.contentWindow.location.href === 'about:blank'), true, 'Closing unloads the draw and clears load handlers');
      await button.click();
      await page.locator('.scoring-draw-frame').waitFor({state: 'visible'});
      assert.equal(loads.length, 2);
      assert.notEqual(loads[0], loads[1], 'Every opening requests a fresh draw');
      await page.waitForFunction(() => getComputedStyle(document.getElementById('scoring-draw-modal')).opacity === '1');
      await page.keyboard.press('Escape');
      await modal.waitFor({state: 'hidden'});
      await page.waitForFunction(() => !document.querySelector('.modal-backdrop') && !document.body.classList.contains('modal-open') && !document.querySelector('.scoring-draw-frame').getAttribute('src'));
      await page.locator('#scoring-draw-select').evaluate(select => {
        for (const [value, label] of [['qa-challenges', 'Fictional challenge draw'], ['qa-empty', 'Fictional ordinary draw'], ['qa-delayed', 'Fictional delayed draw'], ['qa-unavailable', 'Fictional unavailable draw']]) {
          const option = new Option(label, value); option.dataset.url = '/flexible-monrad/' + value; select.append(option);
        }
      });
      await page.evaluate(() => window.scrollTo(0, 350));
      await button.click();
      await page.locator('.scoring-draw-frame').waitFor({state:'visible'});
      await page.locator('#scoring-draw-select').selectOption('qa-delayed');
      assert.equal(await jump.isVisible(), false, 'Switching disables the old document immediately');
      assert.equal(await jump.isDisabled(), true);
      const loading = await page.locator('.scoring-draw-frame').evaluate(node => ({hidden:node.hidden,visibility:getComputedStyle(node).visibility,width:node.clientWidth,height:node.clientHeight}));
      assert(!loading.hidden && loading.visibility==='hidden' && loading.width>0 && loading.height>0,'Loading stays invisible but measurable for the bracket renderer');
      await page.locator('#scoring-draw-select').selectOption('qa-empty');
      await page.locator('.scoring-draw-frame').waitFor({state:'visible'});
      releaseDelayed();
      assert.equal(await jump.isVisible(), false, 'A stale delayed challenge response cannot enable another draw');
      await page.locator('#scoring-draw-select').selectOption('qa-unavailable');
      await page.waitForFunction(()=>document.querySelector('[data-scoring-draw-status]').textContent.includes('could not be loaded'));
      assert.equal(await page.locator('.scoring-draw-frame').getAttribute('src'),null);
      assert.equal(await page.locator('.scoring-draw-frame').evaluate(node=>node.hidden&&node.style.cssText===''),true,'A failed load clears its frame and layout styles');
      assert.equal(await jump.isVisible(),false); assert.equal(await jump.isDisabled(),true);
      await page.locator('#scoring-draw-select').selectOption('qa-challenges');
      await jump.waitFor({state:'visible'});
      assert.equal(await jump.isEnabled(), true);
      const heading = frame.locator('.fm-section-label').filter({hasText:/^Challenge\b/}).first();
      await heading.evaluate(node => node.replaceWith(node.cloneNode(true)));
      await frame.locator('#fm-scroll').evaluate(el => { el.scrollLeft=300; el.scrollTop=0; window.scrollTo(0,0); });
      const outer = await page.evaluate(() => ({x:window.scrollX,y:window.scrollY}));
      await jump.click();
      const target = await heading.evaluate(node => {
        const scroll=node.closest('#fm-scroll'), box=node.getBoundingClientRect();
        const config=JSON.parse(document.getElementById('fm-config').textContent);
        const key=Object.keys(config.state.matches).find(key=>config.state.matches[key].challenge_positions);
        const card=document.querySelector(`.fm-match[data-match="${key}"]`).getBoundingClientRect();
        const explanation=document.querySelector('.fm-challenge-explanation').getBoundingClientRect();
        return {x:scroll.scrollLeft,y:scroll.scrollTop,bodyY:window.scrollY,top:box.top,bottom:box.bottom,
          focused:document.activeElement===node,cardTop:card.top,cardBottom:card.bottom,explanationBottom:explanation.bottom,height:window.innerHeight};
      });
      assert.equal(target.x,0); assert(target.y>0); assert(target.bodyY>0, 'The iframe document also scrolls when its nested draw is below the fold');
      assert(target.top>=-1 && target.bottom<=target.height+1, `Heading visible: ${JSON.stringify(target)}`);
      assert(target.cardTop>=-1 && target.cardBottom<=target.height+1, `First challenge card visible: ${JSON.stringify(target)}`);
      assert(target.explanationBottom<=target.cardTop,`Challenge instructions must not overlap the first card: ${JSON.stringify(target)}`);
      assert.equal(target.focused,true,'Jump focuses the current replacement heading');
      assert.deepEqual(await page.evaluate(()=>({x:window.scrollX,y:window.scrollY})),outer,'The outer scoring page stays in place');
      await page.screenshot({path:path.join(capture,`challenges-${width}.png`)});
      const settledHeading = await heading.evaluate(node => ({top:node.getBoundingClientRect().top,bottom:node.getBoundingClientRect().bottom,height:window.innerHeight}));
      assert(settledHeading.top>=-1 && settledHeading.bottom<=settledHeading.height+1,`Heading stays visible after painting: ${JSON.stringify(settledHeading)}`);
      const frameClip = await page.locator('.scoring-draw-frame').evaluate(node => ({frame:node.getBoundingClientRect().top,clip:node.parentElement.getBoundingClientRect().top}));
      assert(Math.abs(frameClip.frame-frameClip.clip)<1,`The iframe starts at its visible modal boundary: ${JSON.stringify(frameClip)}`);
      await modal.getByRole('button',{name:'Close draw',exact:true}).click();
      await modal.waitFor({state:'hidden'});
      await page.waitForFunction(()=>!document.querySelector('.modal-backdrop')&&!document.body.classList.contains('modal-open'));
      assert.equal(await jump.isVisible(),false); assert.equal(await jump.isDisabled(),true);
      assert.equal(await page.locator('.scoring-draw-frame').getAttribute('src'),null);
      assert.equal(await page.locator('.scoring-draw-frame').evaluate(node=>node.style.cssText===''),true,'Closing clears the measurable-loading styles');
      assert.deepEqual(errors,[]);
      console.log(`PASS ${width}px: full modal, fresh draw, challenge jump/focus, nested and iframe scrolling, stale switch, missing section and clean close`);
      await page.close();
    }
  } finally { await browser.close(); }
})().catch(error => {console.error(error); process.exit(1);});
