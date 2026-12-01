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
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/__plus_qa') return route.fulfill({contentType:'text/html', body:pageHtml});
        if (url.pathname.endsWith('/player-overview/context')) {
          state.contexts++;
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
      assert.equal(state.cards.length, 0, 'No ratings loaded before a name is clicked');
      const trigger = page.locator('[data-plus-overview-ready]:visible').filter({hasText:context.participants[0].name}).first();
      await trigger.click();
      const dialog = page.locator('dialog.plus-player-dialog');
      await dialog.waitFor({state:'visible'});
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.match(await dialog.innerText(), /63\.4/);
      assert.match(await dialog.innerText(), /57\.2/);
      assert.equal(state.cards.at(-1).selected_player, '90001', 'Initial card uses server default rather than the first option');
      assert.equal(await page.evaluate(() => document.activeElement.hasAttribute('data-plus-card-heading')), true);
      assert.equal(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true, `${width}: dialog containment`);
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

      state.mode = 'recent';
      await trigger.click();
      await dialog.locator('[data-plus-player-card]').waitFor();
      const recent = dialog.locator('section').filter({has:page.getByRole('heading', {name:/Latest public results/})});
      assert.equal(await recent.locator('li').count(), 3, 'Three actual HTTP-rendered public result rows');
      for (const text of ['6-2 6-4', '4-6 3-6', '6-3 7-5', 'Win', 'Loss', 'Alexandra Extremelylongfictionalopponentname']) assert.ok((await recent.innerText()).includes(text));
      assert.equal(await recent.locator('script,b').count(), 0, 'Public names remain escaped');
      assert.equal(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true, `${width}: populated recent results containment`);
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
      await page.locator('#qa-known-slot[data-plus-overview-ready]').waitFor();
      assert.equal(await page.locator('#qa-imported-slot').getAttribute('data-plus-overview-ready'), null);
      await page.locator('#qa-known-slot').click();
      await dialog.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).slot, '900:home:0', 'Card request carries canonical expected slot, never a name lookup');
      await dialog.locator('[data-plus-close]').click();

      // A live fragment adds a new participant; one event-driven context refresh binds it.
      context.participants.push({id:90002,name:'New fictional draw participant'});
      context.registrations['90002'] = [90002];
      await page.evaluate(() => { const span = document.createElement('span'); span.dataset.publicDrawRegistration='90002'; span.textContent='New fictional draw participant'; span.id='qa-new-participant'; (document.getElementById('round-robin-app') || document.querySelector('main') || document.body).append(span); });
      await page.locator('#qa-new-participant[data-plus-overview-ready]').waitFor();
      assert.ok(state.contexts >= 2);
      assert.equal(await dialog.locator('[data-plus-selected]').inputValue(), '90001', 'Manual choice survives context refresh even when the server default differs');

      context.players = [{...context.players[0], preview:true}]; context.preview_allowed = true; context.default_player_id = context.players[0].id;
      await page.reload({waitUntil:'networkidle'});
      const single = page.locator('[data-plus-overview-ready]:visible').filter({hasText:context.participants[0].name}).first();
      await single.click(); await page.locator('[data-plus-player-card]').waitFor();
      const singleSelect = page.locator('[data-plus-selected]');
      assert.equal(await singleSelect.isVisible(), true, 'Comparison selector remains visible with one linked player');
      assert.equal(await singleSelect.locator('option').count(), 2, 'Super User can explicitly choose no-personal-comparison preview');
      assert.match(await singleSelect.locator('option').first().innerText(), /Super User preview/);
      await singleSelect.selectOption(''); await page.locator('[data-plus-player-card]').waitFor();
      assert.equal(state.cards.at(-1).preview, '1');
      assert.equal(state.cards.at(-1).selected_player, undefined);
      await page.close();
      console.log(`PASS ${width}px: actual public draw name, populated card, chooser, keyboard/focus, errors, late response, canonical team slots and live identity refresh`);
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode=1; });
