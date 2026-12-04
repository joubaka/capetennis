/* Actual Laravel-rendered fictional draw/card fixtures and shipped assets. No live requests. */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const root = path.resolve(__dirname, '../..');
const publicRoot = path.join(root, 'public');
const fixtureRoot = path.join(root, 'storage/framework/testing/plus-draw-overview');
const pageHtml = fs.readFileSync(path.join(fixtureRoot, 'page.html'), 'utf8');
const contextFixture = JSON.parse(fs.readFileSync(path.join(fixtureRoot, 'context.json'), 'utf8'));
const cardFixture = JSON.parse(fs.readFileSync(path.join(fixtureRoot, 'card.json'), 'utf8'));
const recentCardFixture = JSON.parse(fs.readFileSync(path.join(fixtureRoot, 'recent-card.json'), 'utf8'));

(async () => {
  const browser = await chromium.launch({channel:'msedge', headless:true});
  try {
    for (const width of process.env.CT_PLUS_DRAW_QA_WIDTHS ? process.env.CT_PLUS_DRAW_QA_WIDTHS.split(',').map(Number) : [320, 390, 768, 1440]) {
      const page = await browser.newPage({viewport:{width,height:950}});
      const state = {mode:'ok', delay:0, cards:[], contexts:0};
      const context = structuredClone(contextFixture);
      context.slots = {'900:home:0': context.participants[0].id};
      context.players.push({id:90001, name:'Second fictional linked Plus player'});
      context.default_player_id = 90001;
      context.registrations['90004'] = [context.players[0].id, context.participants[0].id];
      // Synthetic compatible second anchor exercises dialog selection; exact server audience is covered by plus-draw-rating-scope.cjs.
      context.opponents = Object.fromEntries(context.players.map(player => [player.id, context.participants.map(target => target.id)]));
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/__plus_qa') return route.fulfill({contentType:'text/html', body:pageHtml});
        if (url.pathname.endsWith('/name-ratings')) return route.fulfill({json:{ratings:{}}});
        if (url.pathname.endsWith('/player-overview/context')) {
          state.contexts++;
          if (state.mode === 'denied-context') return route.fulfill({status:403,json:{message:'Forbidden'}});
          return route.fulfill({json:context});
        }
        if (/\/player-overview\/\d+$/.test(url.pathname)) {
          state.cards.push(Object.fromEntries(url.searchParams));
          if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
          if (state.mode === 'network') return route.abort('failed');
          if (state.mode === 'malformed') return route.fulfill({contentType:'application/json', body:'not-json'});
          if (state.mode === 'revoked') return route.fulfill({status:403, json:{message:'Forbidden'}});
          return route.fulfill({json:state.mode === 'recent' ? recentCardFixture : cardFixture});
        }
        const target = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
        if (['localhost','127.0.0.1'].includes(url.hostname) && target.startsWith(publicRoot + path.sep)
          && fs.existsSync(target) && fs.statSync(target).isFile()) return route.fulfill({path:target});
        return route.fulfill({status:204,body:''});
      });
      await page.goto('http://localhost/__plus_qa', {waitUntil:'networkidle'});
      await page.locator('[data-plus-overview-ready]:visible').first().waitFor();
      assert.equal(state.cards.length, 0, 'No full card or result/history request before a name is clicked');
      assert.equal(await page.locator('svg .plus-player-name-hint').count(), 0, 'SVG identity text and geometry receive no extra nodes');
      assert.equal(await page.locator('.plus-player-draw-hint').isVisible(), true);
      assert.equal(await page.locator('[data-plus-overview-ready] .plus-player-name-hint .plus-player-name-hint').count(), 0);
      await page.evaluate(registration => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.id='qa-svg-cue'; svg.setAttribute('width','280'); svg.setAttribute('height','110');
        svg.innerHTML=`<line x1="5" y1="27" x2="245" y2="27" stroke="#172e45"/><text x="5" y="20" data-public-draw-registration="${registration}" id="qa-svg-name">Fictional player</text><text x="210" y="20" id="qa-svg-score">6 4</text>`;
        (document.getElementById('round-robin-app') || document.querySelector('main') || document.body).append(svg);
        const label=svg.querySelector('#qa-svg-name'); window.qaSvgBefore={text:label.textContent, box:label.getBBox().width, score:svg.querySelector('#qa-svg-score').getBBox().x};
        const foreign = document.createElementNS('http://www.w3.org/2000/svg','foreignObject');
        foreign.setAttribute('x','5'); foreign.setAttribute('y','40'); foreign.setAttribute('width','150'); foreign.setAttribute('height','50');
        foreign.innerHTML=`<div xmlns="http://www.w3.org/1999/xhtml" style="font:12px Arial;white-space:nowrap"><span id="qa-foreign-short" data-public-draw-registration="${registration}">Player Name</span><br/><span id="qa-foreign-long" data-public-draw-registration="${registration}">Alexandra Extremelylongfictionalname</span></div>`;
        svg.append(foreign);
        const canonical=document.createElementNS('http://www.w3.org/2000/svg','text');
        canonical.id='qa-canonical-svg'; canonical.setAttribute('x','5'); canonical.setAttribute('y','90');
        canonical.setAttribute('textLength','176'); canonical.setAttribute('lengthAdjust','spacingAndGlyphs');
        canonical.dataset.publicDrawRegistration=registration;
        canonical.innerHTML='<title>Alexandra Extremelylongfictionalname</title>Alexandra Extremelylongfictionalname<tspan data-rating-player="1" data-rating-svg="1" data-rating-done="1"><tspan class="player-rating-badge">[63]</tspan></tspan>';
        svg.append(canonical);
        const score=document.createElementNS('http://www.w3.org/2000/svg','text'); score.id='qa-canonical-score'; score.setAttribute('x','210'); score.setAttribute('y','90'); score.textContent='6 4'; svg.append(score);
      }, Object.keys(context.registrations)[0]);
      await page.locator('#qa-svg-name + [data-plus-overview-ready]').waitFor();
      assert.equal(await page.locator('#qa-svg-cue [data-plus-svg-cue]').count(), 0, 'Overview no longer owns floating numeric SVG cues');
      await page.locator('#qa-foreign-short + [data-plus-overview-ready]').waitFor();
      const badge = page.locator('#qa-foreign-short + [data-plus-overview-ready]');
      const svgBadge = page.locator('#qa-svg-name + [data-plus-overview-ready]');
      assert.match(await badge.getAttribute('title'), /CTR 63\.4\/100/);
      assert.match(await badge.getAttribute('title'), /Medium confidence/);
      assert.match(await badge.getAttribute('title'), /2026-12-01/);
      await badge.hover(); await badge.focus();
      assert.equal(state.cards.length, 0, 'Hover/focus uses the saved summary without another card request');
      assert.match(await svgBadge.getAttribute('title'), /CTR 63\.4\/100/);
      assert.match(await page.locator('#qa-foreign-long').innerText(), /Alexandra Extremelylongfictionalname/);
      assert.equal(await page.evaluate(() => { const label=document.querySelector('#qa-svg-name'); return label.firstChild.textContent===window.qaSvgBefore.text && label.getBBox().x+label.getBBox().width<document.querySelector('#qa-svg-score').getBBox().x && document.querySelector('#qa-svg-score').getBBox().x===window.qaSvgBefore.score; }), true, 'Dialog enhancement preserves original name and score geometry');
      assert.equal(await svgBadge.evaluate(el => el.getBBox().x + el.getBBox().width < document.querySelector('#qa-svg-score').getBBox().x), true, 'SVG badge and Click here clear the score');
      await page.locator('#qa-canonical-svg + [data-plus-overview-ready]').waitFor();
      assert.equal(await page.locator('#qa-canonical-svg + [data-plus-overview-ready]').evaluate(el => el.getBBox().x + el.getBBox().width < document.querySelector('#qa-canonical-score').getBBox().x), true, 'Title-first canonical SVG with textLength reserves control space');
      assert.equal(await page.locator('#qa-canonical-svg title').textContent(), 'Alexandra Extremelylongfictionalname');
      // Linked players keep the canonical numeric badge without a details action.
      await page.evaluate(({own, opponent}) => {
        const host=document.getElementById('round-robin-app') || document.querySelector('main') || document.body;
        const name=document.createElement('span'); name.id='qa-own-name'; name.dataset.publicDrawPlayer=own; name.textContent='Your linked player';
        name.innerHTML += '<span data-rating-player="'+own+'" data-rating-done="1"><span data-ctr-badge tabindex="0">57</span></span>';
        const mixed=document.createElement('span'); mixed.id='qa-mixed-own-name'; mixed.dataset.publicDrawRegistration='90004'; mixed.textContent='Own player / opponent';
        mixed.innerHTML += '<span data-rating-player="'+own+'" data-rating-done="1"><span data-ctr-badge>57</span></span>';
        host.append(name,mixed);
        const svg=document.createElementNS('http://www.w3.org/2000/svg','svg'); svg.setAttribute('width','280'); svg.setAttribute('height','40');
        svg.innerHTML='<text id="qa-own-svg" x="5" y="20" data-public-draw-player="'+own+'">Your linked player<tspan data-rating-player="'+own+'" data-rating-svg="1" data-rating-done="1">[57]</tspan></text>';
        host.append(svg);
      }, {own:context.players[0].id, opponent:context.participants[0].id});
      const ownBadge=page.locator('#qa-own-name + [data-plus-static-rating]');
      await ownBadge.waitFor();
      await page.locator('#qa-own-svg + [data-plus-static-rating]').waitFor();
      await page.locator('#qa-mixed-own-name + [data-plus-static-rating]').waitFor();
      assert.equal(await page.locator('#qa-mixed-own-name + [data-plus-static-rating] [data-ctr-badge]').innerText(), '57', 'Mixed own-player registration retains its existing canonical badge');
      assert.equal(await ownBadge.locator('[data-ctr-badge]').innerText(), '57', 'Own canonical numeric badge remains visible');
      assert.equal(await ownBadge.getAttribute('role'), null);
      assert.equal(await ownBadge.getAttribute('tabindex'), null);
      assert.equal(await ownBadge.locator('[data-ctr-badge]').getAttribute('tabindex'), null);
      assert.equal(await ownBadge.locator('.plus-player-details-label').isVisible(), false);
      assert.equal(await page.locator('#qa-own-svg + [data-plus-static-rating] .plus-player-details-plus').isVisible(), false);
      const cardsBeforeOwn=state.cards.length;
      await page.locator('#qa-own-name').click(); await ownBadge.click();
      assert.equal(state.cards.length,cardsBeforeOwn,'Own name and numeric badge do not open details');
      await page.locator('#qa-own-name').evaluate((el,id) => el.dataset.publicDrawPlayer=id,context.participants[0].id);
      await page.locator('#qa-own-name + [data-plus-overview-ready]').waitFor();
      await page.locator('#qa-own-name').evaluate((el,id) => el.dataset.publicDrawPlayer=id,context.players[0].id);
      await ownBadge.waitFor({state:'attached'});
      assert.equal(await page.locator('#qa-own-name + [data-plus-overview-ready]').count(),0,'Live remap back to own player removes interaction');
      const trigger = badge;
      assert.equal(await page.locator('#qa-foreign-short').getAttribute('role'), null);
      await page.locator('#qa-foreign-short').click();
      assert.equal(state.cards.length, 0, 'Player name is inert');
      assert.match(await trigger.innerText(), /Click here/);
      assert.equal(await trigger.locator('.plus-player-details-plus').innerText(), 'Plus+');
      assert.equal(await svgBadge.locator('.plus-player-details-plus').textContent(), 'Plus+');
      assert.equal(await trigger.evaluate(el => getComputedStyle(el).backgroundColor), 'rgba(0, 0, 0, 0)', 'Compact control has no heavy background');
      const plusBox = await trigger.locator('.plus-player-details-plus').boundingBox();
      const clickBox = await trigger.locator('.plus-player-details-label').boundingBox();
      assert.ok(plusBox.y + plusBox.height <= clickBox.y, 'Small Plus+ label sits above Click here');
      const svgPlusBox = await svgBadge.locator('.plus-player-details-plus').boundingBox();
      const svgClickBox = await svgBadge.locator('.plus-player-details-label').boundingBox();
      assert.ok(svgPlusBox.y < svgClickBox.y, 'SVG Plus+ also sits above Click here');
      assert.equal(await trigger.locator('.plus-player-details-plus').evaluate(el => getComputedStyle(el).color), 'rgb(133, 96, 0)', 'Plus+ retains gold ink');
      await trigger.click();
      const dialog = page.locator('dialog.plus-player-dialog');
      await dialog.waitFor({state:'visible'});
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.match(await dialog.innerText(), /63\.4/);
      assert.match(await dialog.innerText(), /57\.2/);
      assert.equal(state.cards.at(-1).selected_player, '90001', 'Initial card uses server default rather than the first option');
      assert.equal(await page.evaluate(() => document.activeElement.hasAttribute('data-plus-card-heading')), true);
      assert.equal(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true, `${width}: dialog containment`);
      const tiles = await dialog.locator('.plus-player-rating-tile').evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().top));
      assert.equal(tiles[0], tiles[1], `${width}: compact rating tiles remain side by side`);
      const scores = await dialog.locator('.plus-player-score strong').evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().top));
      assert.equal(scores[0], scores[1], `${width}: rating values align beneath wrapping player labels`);
      const heading = await dialog.locator('[data-plus-card-heading]').boundingBox();
      const bodyFrame = await dialog.locator('[data-plus-card-body]').boundingBox();
      assert.ok(heading.y >= bodyFrame.y, `${width}: player heading starts below the fixed comparison controls`);
      assert.equal(await dialog.locator('[data-plus-selected] option').count(), 2);
      context.default_player_id = context.players[0].id;
      await page.evaluate(() => { const span=document.createElement('span'); span.dataset.publicDrawSlot='900:home:0'; span.id='qa-default-refresh'; (document.getElementById('round-robin-app') || document.body).append(span); });
      await page.waitForFunction(expected => document.querySelector('[data-plus-selected]').value === String(expected), context.players[0].id);
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).selected_player, String(context.players[0].id), 'Automatic selection follows a refreshed default before manual override');
      await dialog.locator('[data-plus-selected]').selectOption('90001');
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).selected_player, '90001');
      await page.keyboard.press('Escape');
      assert.equal(await dialog.evaluate(el => el.open), false);
      assert.equal(await trigger.evaluate(el => document.activeElement === el), true);
      await page.keyboard.press('Enter');
      await dialog.locator('[data-plus-player-card]').waitFor();
      if (width === 390 || width === 1440) await dialog.screenshot({path:path.join(fixtureRoot, `card-${width}.png`)});
      await dialog.locator('[data-plus-close]').click();

      await svgBadge.focus();
      await page.keyboard.press('Enter');
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).registration, Object.keys(context.registrations)[0], 'SVG name opens its canonical registration binding');
      await dialog.locator('[data-plus-close]').click();

      // Reusing a live SVG label must update both the displayed rating and its click binding.
      const otherRegistration = Object.keys(context.registrations)[1];
      await page.locator('#qa-svg-name').evaluate((el, registration) => el.dataset.publicDrawRegistration=registration, otherRegistration);
      await page.waitForFunction(registration => document.querySelector('#qa-svg-name')?.dataset.publicDrawRegistration === registration, otherRegistration);
      await page.waitForFunction(() => document.querySelector('#qa-svg-name + [data-plus-overview-ready]').getAttribute('title').includes('unavailable in this ball level'));
      assert.match(await svgBadge.getAttribute('title'), /unavailable in this ball level/);
      await svgBadge.click(); await dialog.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).registration, otherRegistration, 'Reused SVG owner opens the new exact registration');
      await dialog.locator('[data-plus-close]').click();
      await page.locator('#qa-svg-name').evaluate((el, registration) => el.dataset.publicDrawRegistration=registration, Object.keys(context.registrations)[0]);
      await page.waitForFunction(registration => document.querySelector('#qa-svg-name')?.dataset.publicDrawRegistration === registration, Object.keys(context.registrations)[0]);

      // Context refresh updates the existing cue, including rating qualifications, without fetching a card.
      const cardsBeforeRefresh = state.cards.length;
      context.participants[0].rating = {...context.participants[0].rating, score:64.6, suggested:true, local:true, historical:true};
      context.rating_context.stale = true;
      await page.evaluate(() => { const span=document.createElement('span'); span.dataset.publicDrawSlot='900:home:0'; (document.getElementById('round-robin-app') || document.body).append(span); });
      await page.waitForFunction(() => document.querySelector('#qa-svg-name + [data-plus-overview-ready]')?.getAttribute('title').includes('64.6/100'));
      for (const detail of ['64.6/100', 'Suggested', 'Within-group estimate only', 'Historical connection', 'Update pending']) assert.ok((await svgBadge.getAttribute('title')).includes(detail));
      assert.equal(state.cards.length, cardsBeforeRefresh, 'Live summary refresh never loads a full card');
      // A doubles binding gives separate summaries rather than an invented team or averaged rating.
      context.registrations['90003'] = context.participants.slice(0,2).map(player => player.id);
      await page.evaluate(() => { const span=document.createElement('span'); span.dataset.publicDrawRegistration='90003'; span.id='qa-doubles'; span.textContent='Fictional doubles'; (document.getElementById('round-robin-app') || document.body).append(span); });
      await page.locator('#qa-doubles + [data-plus-overview-ready]').waitFor();
      assert.equal(await page.locator('#qa-doubles .plus-player-name-hint').count(), 0, 'No invented pair-average stamp');
      const doublesTitle = await page.locator('#qa-doubles + [data-plus-overview-ready]').getAttribute('title');
      for (const player of context.participants.slice(0,2)) assert.ok(doublesTitle.includes(player.name));
      assert.match(doublesTitle, /64\.6\/100/); assert.match(doublesTitle, /unavailable/);

      // Shared bracket identities retain one registration control for all profile names.
      await page.evaluate(registration => {
        const owner=document.createElement('span'); owner.className='fm-player-identity'; owner.id='qa-shared-identity'; owner.dataset.publicDrawRegistration=registration;
        owner.innerHTML='<span class="fm-player-name-text"><a class="fm-player-link" href="/players/1/public-profile">First name</a> / <a class="fm-player-link" href="/players/2/public-profile">Second name</a></span>';
        (document.getElementById('round-robin-app') || document.querySelector('main') || document.body).append(owner);
      }, '90003');
      await page.locator('#qa-shared-identity [data-plus-overview-ready]').waitFor();
      await page.waitForTimeout(100);
      assert.equal(await page.locator('#qa-shared-identity [data-plus-overview-ready]').count(), 1);
      await page.locator('#qa-shared-identity [data-plus-overview-ready]').click();
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).registration, '90003');
      assert.equal(await dialog.locator('#plus-player-target option').count(), 2);
      await dialog.locator('[data-plus-close]').click();

      // An href-only SVG identity keeps a stable fallback binding during unrelated enhancements.
      await page.evaluate(player => {
        const svg=document.createElementNS('http://www.w3.org/2000/svg','svg'); svg.id='qa-href-cue'; svg.setAttribute('width','280'); svg.setAttribute('height','40');
        svg.innerHTML=`<a class="fm-player-link" href="/players/${player}/public-profile"><text x="5" y="22">Linked player</text></a>`;
        (document.getElementById('round-robin-app') || document.body).append(svg);
      }, context.participants[0].id);
      await page.locator('#qa-href-cue [data-plus-overview-ready]').waitFor();
      const hrefBefore = null;
      assert.equal(await page.locator('#qa-href-cue a.fm-player-link').getAttribute('href'), null, 'Player name no longer links to a profile');
      await page.evaluate(() => { const span=document.createElement('span'); span.textContent='Unrelated refresh'; document.body.append(span); span.remove(); });
      assert.equal(await page.locator('#qa-href-cue a.fm-player-link').getAttribute('href'), hrefBefore, 'Dialog enhancement preserves the canonical public profile link');
      await page.locator('#qa-svg-name').evaluate(el => el.textContent='Longer fictional player');
      await page.waitForTimeout(40);
      assert.equal(await page.locator('#qa-svg-name').getAttribute('aria-label'), 'Longer fictional player');
      assert.equal(await svgBadge.evaluate(el => el.getBBox().x + el.getBBox().width < document.querySelector('#qa-svg-score').getBBox().x), true, 'Long SVG name retains a separate readable control lane');
      await page.emulateMedia({media:'print'});
      assert.equal(await page.locator('[data-plus-draw-overview]').isVisible(), false, 'Print excludes Plus controls');
      assert.equal(await badge.isVisible(), false, 'Print hides badge and Click here controls outside the dialog');
      assert.equal(await page.locator('#qa-svg-name').isVisible(), true);
      assert.equal(await page.locator('#qa-svg-score').isVisible(), true);
      await page.locator('#qa-svg-name').evaluate(el => el.textContent='Updated player');
      await page.emulateMedia({media:'screen'});
      await page.locator('#qa-svg-name + [data-plus-overview-ready]').waitFor();
      assert.equal(await page.locator('#qa-svg-name').getAttribute('aria-label'), 'Updated player', 'Returning from print preserves a live name correction');
      state.mode = 'recent';
      await trigger.click();
      await dialog.locator('[data-plus-player-card]').waitFor();
      const recent = dialog.locator('section').filter({has:page.getByRole('heading', {name:/Latest public results/})});
      assert.equal(await dialog.locator('[data-plus-card-body]').evaluate(el => el.scrollTop), 0, 'New card starts at its identity and ratings');
      const targetResults = recent.locator('[data-plus-results-player="target"]');
      const selectedResults = recent.locator('[data-plus-results-player="selected"]');
      assert.equal(await targetResults.locator('li').count(), 5, 'Five public results for the viewed player');
      assert.equal(await selectedResults.locator('li').count(), 1, 'Selected player has their own public results');
      assert.match(await selectedResults.innerText(), /Selected player opponent/);
      const panelBoxes = await Promise.all([targetResults.boundingBox(), selectedResults.boundingBox()]);
      if (width >= 768) assert.ok(Math.abs(panelBoxes[0].y - panelBoxes[1].y) < 1 && panelBoxes[1].x > panelBoxes[0].x, 'Results compare side by side on wider screens');
      else assert.ok(panelBoxes[1].y > panelBoxes[0].y, 'Both result panels stack on phones');
      assert.equal(await recent.locator('li.plus-player-result-win').first().evaluate(el => getComputedStyle(el).backgroundColor), 'rgb(239, 248, 241)', 'Wins have a faded green background');
      assert.equal(await recent.locator('li.plus-player-result-loss').first().evaluate(el => getComputedStyle(el).backgroundColor), 'rgb(255, 240, 240)', 'Losses have a faded red background');
      for (const text of ['6-2 6-4', '4-6 3-6', '6-3 7-5', 'Win', 'Loss', 'Alexandra Extremelylongfictionalopponentname']) assert.ok((await recent.innerText()).includes(text));
      assert.equal(await recent.locator('script,b').count(), 0, 'Public names remain escaped');
      assert.equal(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true, `${width}: populated recent results containment`);
      if (width === 390 || width === 1440) await dialog.screenshot({path:path.join(fixtureRoot, `recent-card-top-${width}.png`)});
      await dialog.locator('[data-plus-card-body]').evaluate(el => el.scrollTop = el.scrollHeight);
      assert.equal(await dialog.locator('[data-plus-close]').isVisible(), true);
      assert.equal(await dialog.locator('[data-plus-selected]').isVisible(), true);
      const controls = await dialog.locator('[data-plus-selected]').boundingBox();
      const frame = await dialog.boundingBox();
      assert.ok(controls.y >= frame.y && controls.y + controls.height <= frame.y + frame.height, 'Compare remains inside visible dialog while results scroll');
      await dialog.locator('.plus-player-explanation summary').click();
      assert.match(await dialog.locator('.plus-player-explanation').innerText(), /All ratings remain provisional/);
      if (width === 390 || width === 1440) await dialog.screenshot({path:path.join(fixtureRoot, `recent-card-${width}.png`)});
      await dialog.locator('[data-plus-close]').click();

      for (const mode of ['network','malformed','revoked']) {
        state.mode = mode;
        await trigger.click();
        await dialog.locator('[data-plus-status]').filter({hasText:mode === 'revoked' ? 'no longer available' : 'Unable to load'}).waitFor();
        assert.equal(await dialog.locator('[data-plus-card-body]').innerText(), '', 'Prior private card cleared on error');
        assert.doesNotMatch(await dialog.innerText(), /Unexpected token|Failed to fetch/);
        await dialog.locator('[data-plus-close]').click();
      }
      state.mode = 'ok'; state.delay = 300;
      await trigger.click();
      await dialog.locator('[data-plus-status]').filter({hasText:'Loading'}).waitFor();
      await dialog.locator('[data-plus-close]').click();
      await page.waitForTimeout(350);
      assert.equal(await dialog.locator('[data-plus-card-body]').innerText(), '', 'Closed dialog does not accept a late response');
      state.delay = 0;

      // Two visually identical team names: only the exact canonical slot binding is interactive.
      await page.evaluate(name => {
        const known = document.createElement('span'); known.dataset.publicDrawSlot = '900:home:0'; known.textContent = name; known.id = 'qa-known-slot';
        const imported = document.createElement('span'); imported.dataset.publicDrawSlot = '900:away:0'; imported.textContent = name; imported.id = 'qa-imported-slot';
        (document.getElementById('round-robin-app') || document.querySelector('main') || document.body).append(known, imported);
      }, context.participants[0].name);
      await page.locator('#qa-known-slot + [data-plus-overview-ready]').waitFor();
      assert.equal(await page.locator('#qa-imported-slot').getAttribute('data-plus-overview-ready'), null);
      await page.locator('#qa-known-slot + [data-plus-overview-ready]').click();
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).slot, '900:home:0', 'Card request carries canonical expected slot, never a name lookup');
      await dialog.locator('[data-plus-close]').click();

      // A live fragment adds a new participant; one event-driven context refresh binds it.
      context.participants.push({id:90002,name:'New fictional draw participant'});
      context.registrations['90002'] = [90002];
      Object.values(context.opponents).forEach(ids => ids.push(90002));
      await page.evaluate(() => { const span = document.createElement('span'); span.dataset.publicDrawRegistration='90002'; span.textContent='New fictional draw participant'; span.id='qa-new-participant'; (document.getElementById('round-robin-app') || document.querySelector('main') || document.body).append(span); });
      await page.locator('#qa-new-participant + [data-plus-overview-ready]').waitFor();
      assert.ok(state.contexts >= 2);
      assert.equal(await page.locator('#qa-svg-name').count(), 1, 'Live enhancement preserves one interactive SVG owner');
      assert.equal(await dialog.locator('[data-plus-selected]').inputValue(), '90001', 'Manual choice survives context refresh even when the server default differs');
      await page.evaluate(registration => {
        window.qaOldSvgCue=document.querySelector('#qa-svg-name');
        const original=document.querySelector('#qa-svg-name');
        const replacement=original.cloneNode(true);
        replacement.removeAttribute('data-plus-overview-ready');
        replacement.dataset.publicDrawRegistration=registration;
        replacement.textContent='Replacement player';
        original.replaceWith(replacement);
      }, '90002');
      await page.waitForFunction(() => !window.qaOldSvgCue.isConnected && document.querySelector('#qa-svg-name'));
      assert.equal(await page.locator('#qa-svg-name').count(), 1, 'Replacing the name retains one interactive owner');
      await page.locator('#qa-svg-name + [data-plus-overview-ready]').click();
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).registration, '90002', 'Replacement owner opens the new canonical identity while the old player remains in the draw');
      await dialog.locator('[data-plus-close]').click();

      context.players = [{...context.players[0], preview:true}]; context.preview_allowed = true; context.opponents = null; context.default_player_id = context.players[0].id;
      await page.reload({waitUntil:'networkidle'});
      const single = page.locator('[data-plus-overview-ready]:visible').first();
      await single.click(); await page.locator('[data-plus-player-card]').waitFor();
      const singleSelect = page.locator('[data-plus-selected]');
      assert.equal(await singleSelect.isVisible(), true, 'Comparison selector remains visible with one linked player');
      assert.equal(await singleSelect.locator('option').count(), 2, 'Super User can explicitly choose no-personal-comparison preview');
      assert.match(await singleSelect.locator('option').first().innerText(), /Super User preview/);
      await singleSelect.selectOption(''); await page.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).preview, '1');
      assert.equal(state.cards.at(-1).selected_player, undefined);
      await dialog.locator('[data-plus-close]').click();
      state.mode='denied-context'; const beforeDenied=state.cards.length;
      await page.reload({waitUntil:'networkidle'});
      assert.equal(await page.locator('[data-plus-overview-ready]').count(), 0, 'Viewer without eligible context receives no name badges or clickable enhancement');
      assert.equal(await page.locator('.plus-player-draw-hint').isVisible(), false);
      assert.equal(state.cards.length,beforeDenied,'Denied viewer causes no card request');
      await page.close();
      console.log(`PASS ${width}px: actual public draw name, populated card, chooser, keyboard/focus, errors, late response, canonical team slots and live identity refresh`);
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode=1; });
