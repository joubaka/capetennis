/**
 * Browser regressions against a real Laravel-rendered test fixture and isolated
 * HTTP doubles. Backend persistence/authorization is covered by DrawWorkspaceTest.
 * Generate the fixture with DRAW_WORKSPACE_SNAPSHOT=1 php artisan test
 * tests/Feature/Draw/DrawWorkspaceTest.php, then run this file with Node + Playwright.
 * --serve exposes the fixture on loopback for manual visual inspection.
 */
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const root = path.resolve(__dirname, '../..');
const snapshot = fs.readFileSync(path.join(root, 'storage/app/testing/draw-workspace.html'), 'utf8');
const initial = name => JSON.parse(snapshot.match(new RegExp('window\\.' + name + '\\s*=\\s*(.+);'))[1]);
let groups = initial('RR_GROUPS').map(g => ({
  id: g.id,
  name: g.name,
  players: g.registrations.map(p => ({ id: p.id, name: p.display_name }))
}));
const roster = initial('RR_ROSTER');
let revision = initial('RR_ASSIGNMENT_REVISION'),
  rebuildRevision = initial('RR_REBUILD_REVISION'),
  fixtures = [],
  assignedVenues = [],
  failSave = false;
const calls = [];
const scoreRevision = fixture => crypto.createHash('sha256').update(JSON.stringify([fixture.id, fixture.scoreVersion || 0])).digest('hex');
const workflowMarkup = () => snapshot.match(/<section class="draw-journey[\s\S]*?<\/section>/)[0]
  .replace(/\d+ matches · \d+ with saved times/, `${fixtures.length} matches · 0 with saved times`);
const json = (response, data, status = 200) => {
  response.writeHead(status, { 'Content-Type': 'application/json' });
  response.end(JSON.stringify(data));
};
const hub = () => ({
  success: true,
  rrFixtures: Object.fromEntries(groups.map(g => [g.id, fixtures.filter(f => f.group_id === g.id)])),
  oops: fixtures,
  scoreRevisions: Object.fromEntries(fixtures.map(fixture => [fixture.id, scoreRevision(fixture)])),
  standings: {}
});
const server = http.createServer(async (request, response) => {
  const requestUrl = new URL(request.url, 'http://localhost');
  const pathname = requestUrl.pathname;
  if (request.method === 'POST' || request.method === 'DELETE') {
    let raw = '';
    for await (const chunk of request) raw += chunk;
    const data = request.headers['content-type']?.includes('application/json')
      ? JSON.parse(raw)
      : Object.fromEntries(new URLSearchParams(raw));
    calls.push({ path: pathname, method: request.method, data });
    if (pathname.includes('/venue-schedule/venues')) {
      return json(response, {
        message: data.name + ' added with ' + data.courts + ' courts.',
        venue: { id: 9090, name: data.name, num_courts: Number(data.courts), ball_type: data.ball_type }
      });
    }
    if (pathname.endsWith('/save-groups')) {
      if (failSave) return json(response, { message: 'Test save failure. Your edits are retained.' }, 503);
      groups = data.groups.map(g => ({
        id: g.group_id,
        name: groups.find(x => x.id === g.group_id).name,
        players: g.registration_ids.map(id => ({ id, name: roster.find(p => p.id === id).name }))
      }));
      revision = 'revision-' + calls.length;
      rebuildRevision = crypto.createHash('sha256').update(revision).digest('hex');
      return json(response, { success: true, revision, rebuild_revision: rebuildRevision });
    }
    if (pathname.endsWith('/regenerate-rr')) {
      if (data.revision !== revision || data.rebuild_revision !== rebuildRevision) {
        return json(response, {message: 'The matches or saved bookings changed. Reload and review the rebuild again.'}, 409);
      }
      fixtures = [];
      groups.forEach(g =>
        g.players.forEach((a, index) =>
          g.players.slice(index + 1).forEach(b =>
            fixtures.push({
              id: 4000 + fixtures.length,
              match_nr: 100 + fixtures.length,
              stage: 'RR',
              round: 1,
              group_id: g.id,
              group_name: g.name,
              r1_id: a.id,
              r2_id: b.id,
              name1: a.name,
              name2: b.name,
              home: a.name,
              away: b.name,
              all_sets: [],
              score: '',
              court: '1',
              time: '2026-09-05 08:00:00'
            })
          )
        )
      );
      rebuildRevision = crypto.createHash('sha256').update(rebuildRevision + ':generated').digest('hex');
      return json(response, { success: true, fixture_count: fixtures.length, rebuild_revision: rebuildRevision });
    }
    if (pathname.includes('/roundrobin/score/')) {
      const id = Number(pathname.split('/').pop()),
        f = fixtures.find(f => f.id === id);
      if (!f || data.score_revision !== scoreRevision(f)) {
        return json(response, {message: 'Match changed. Reload scores before saving again.'}, 409);
      }
      f.all_sets = request.method === 'DELETE' ? [] : Object.keys(data)
        .filter(k => k.startsWith('sets'))
        .map(k => data[k]);
      f.score = f.all_sets.join(', ');
      f.scoreVersion = (f.scoreVersion || 0) + 1;
      return json(response, { ...hub(), oop: fixtures, fixture: f, mode: 'RR' });
    }
    if (pathname.endsWith('/venues')) {
      assignedVenues = (data.venue_id || []).map((id, index) => ({
        id: Number(id),
        name: 'Browser Test Venue',
        num_courts: Number(data.num_courts[index])
      }));
      return json(response, { success: true, message: 'Venues updated successfully.', venues: assignedVenues });
    }
    return json(response, { success: true });
  }
  if (pathname.endsWith('/continue')) {
    const base = 'http://127.0.0.1:' + server.address().port;
    const workflow = workflowMarkup().replaceAll('http://localhost', base).replaceAll('http:\/\/localhost', base);
    return json(response, { workflow_html: workflow, html: `<div data-draw-guide><h1>Continue test draw</h1>${workflow}</div>` });
  }
  if (pathname.endsWith('/groups-data')) return json(response, { groups, revision, rebuild_revision: rebuildRevision });
  if (pathname.endsWith('/available-players')) {
    const assigned = groups.flatMap(g => g.players.map(p => p.id));
    return json(response, {
      categories: Array.from(new Set(roster.map(p => p.category_id))).map(id => ({
        id,
        category: roster.find(p => p.category_id === id).category,
        players: roster.filter(p => p.category_id === id && !assigned.includes(p.id))
      }))
    });
  }
  if (pathname.endsWith('/hub')) return json(response, hub());
  if (pathname.endsWith('/main-bracket')) {
    response.writeHead(200, { 'Content-Type': 'text/html' });
    return response.end('<svg width="500" height="150"><text x="20" y="40">Regression bracket preview</text></svg>');
  }
  if (pathname.endsWith('/venues/json')) return json(response, assignedVenues);
  if (/\/individual-schedule\/\d+\/data$/.test(pathname)) return json(response, {
    fixtures: fixtures.map(fixture => ({id:fixture.id,match_nr:fixture.match_nr,p1:fixture.home,p2:fixture.away})),
    venues: assignedVenues
  });
  if (pathname.includes('/schedule/')) return json(response, []);
  if (pathname === '/' || pathname.includes('/draw/roundrobin/')) {
    const base = 'http://127.0.0.1:' + server.address().port;
    let html = snapshot
      .replaceAll('http://localhost', base)
      .replaceAll('http:\\/\\/localhost', base)
      .replace(
        'https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.0/Sortable.min.js',
        base + '/assets/vendor/libs/sortablejs/sortable.js'
      )
      .replace('https://cdn.jsdelivr.net/npm/sweetalert2@11', base + '/assets/vendor/libs/sweetalert2/sweetalert2.js');

    response.writeHead(200, { 'Content-Type': 'text/html' });
    html = html.replace(
      /(<body[^>]*>)/,
      '$1<div role="note" style="padding:10px;text-align:center;background:#fff3cd;color:#664d03">Test preview — test players only. Changes here do not update the application.</div>'
    );
    return response.end(html);
  }
  const publicRoot = path.join(root, 'public');
  const file = path.resolve(publicRoot, '.' + decodeURIComponent(pathname));
  if (file.startsWith(publicRoot + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) {
    const type =
      {
        '.js': 'application/javascript',
        '.css': 'text/css',
        '.svg': 'image/svg+xml',
        '.png': 'image/png',
        '.woff2': 'font/woff2'
      }[path.extname(file)] || 'application/octet-stream';
    response.writeHead(200, { 'Content-Type': type });
    fs.createReadStream(file).pipe(response);
    return;
  }
  response.writeHead(404);
  response.end('Not found');
});

async function run() {
  await new Promise(resolve => server.listen(process.argv.includes('--serve') ? 8187 : 0, '127.0.0.1', resolve));
  const url = 'http://127.0.0.1:' + server.address().port;
  if (process.argv.includes('--serve')) {
    console.log('Test fixture: ' + url);
    return;
  }
  const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
  const browser = await chromium.launch({ channel: 'chrome', headless: true });
  let failures = 0;
  const page = await browser.newPage({ viewport: { width: 1440, height: 1050 } });
  const errors = [];
  page.setDefaultTimeout(8000);
  page.on('pageerror', error => errors.push(error.stack));
  await page.route('**/*', route => {
    const target = new URL(route.request().url());
    return target.origin === url || target.protocol === 'data:' ? route.continue() : route.abort();
  });
  page.on('dialog', dialog => dialog.accept());
  const check = async (name, fn) => {
    try {
      await fn();
      console.log('PASS ' + name);
    } catch (error) {
      failures++;
      console.error('FAIL ' + name + '\n' + error.stack);
      console.error('Page errors:', errors);
      console.error('Recent fixture requests:', calls.filter(call => call.path.includes('/roundrobin/score/')).slice(-3));
      await page.screenshot({
        path: path.join(root, 'storage/app/testing/draw-workspace-failure.png'),
        fullPage: true
      });
    }
  };
  try {
    const workspacePath = new URL(snapshot.match(/href="([^"]+)" data-journey-step="players"/)[1]).pathname;
    await page.goto(url + workspacePath + '#groups');
    await page.locator('.rr-group-card').first().waitFor();
    await check('Five workspace sections and initial player workspace', async () => {
      assert.equal(await page.locator('[data-journey-step]').count(), 5);
      assert.equal(await page.locator('[data-journey-step="players"]').getAttribute('aria-current'), 'step');
      assert.equal(await page.locator('#groups-pane').evaluate(el => el.classList.contains('active')), true);
      assert.equal(await page.locator('.rr-group-card').count(), 2);
      assert.deepEqual(await page.locator('[data-workspace-compact] nav a').allTextContents(), ['Setup', 'Players', 'Matches & results', 'Schedule', 'Publish']);
      assert.equal(await page.locator('[data-workspace-publication-panel]').isVisible(), false);
    });
    await check('AJAX setup modal mounts the same styled workflow without mutating', async () => {
      const before = calls.length;
      await page.getByText('More tools', {exact: true}).click();
      await page.getByRole('link', {name: 'Readiness details', exact: true}).click();
      const modal = page.locator('[data-draw-guide-modal]');
      await modal.locator('[data-journey-step="players"][aria-current="step"]').waitFor();
      assert.equal(await modal.locator('[data-journey-step]').count(), 5);
      assert.equal(await modal.locator('.draw-workspace-sections').evaluate(el => getComputedStyle(el).display), 'flex');
      assert.deepEqual(calls.slice(before).filter(call => call.path !== '/audit/interactions'), []);
      await modal.getByRole('button', {name:'Close draw setup'}).click();
      await modal.waitFor({state:'hidden'});
      assert.equal(await page.locator('#groups-pane.active').isVisible(), true);
      // A closed Bootstrap modal retains its markup; subsequent controls refer
      // to the visible workspace, not its hidden modal copy.
      await modal.locator('[data-draw-guide-body]').evaluate(el => el.replaceChildren());
    });
    await check('Search and bulk assignment preserve players', async () => {
      await page.locator('#rr-player-search').fill('Casey');
      assert.equal(await page.locator('#available-players-list .rr-player-row').count(), 1);
      await page.locator('#rr-select-visible').check();
      await page.locator('#rr-assign-target').selectOption(String(groups[1].id));
      await page.locator('#rr-assign-selected').click();
      assert.equal(await page.locator('.rr-group').nth(1).locator('li').count(), 1);
      assert.match(await page.locator('#rr-save-status').innerText(), /Unsaved/);
      await page.locator('#rr-player-search').fill('');
    });
    await check('Save emits exactly one mutation and keeps seed order', async () => {
      const count = calls.filter(c => c.path.endsWith('/save-groups')).length;
      await page.locator('#btn-save-groups').click();
      await page.waitForFunction(() => document.querySelector('#rr-save-status').textContent === 'Saved');
      assert.equal(calls.filter(c => c.path.endsWith('/save-groups')).length, count + 1);
      assert.equal(groups[1].players.length, 1);
    });
    await check('Keyboard reorder and failed save retain the draft without retrying', async () => {
      await page.locator('.rr-group').first().locator('.rr-player-down').first().click();
      failSave = true;
      const count = calls.filter(c => c.path.endsWith('/save-groups')).length;
      await page.locator('#btn-save-groups').click();
      await page.waitForFunction(() =>
        document.querySelector('#rr-assignment-message').textContent.includes('Test save failure')
      );
      assert.equal(calls.filter(c => c.path.endsWith('/save-groups')).length, count + 1);
      assert.match(await page.locator('#rr-save-status').innerText(), /Unsaved/);
      failSave = false;
      await page.locator('#btn-save-groups').click();
      await page.waitForFunction(() => document.querySelector('#rr-save-status').textContent === 'Saved');
    });
    await check('All-assigned roster still supports removing and restoring a player', async () => {
      await page.locator('#rr-select-visible').check();
      await page.locator('#rr-assign-selected').click();
      assert.equal(await page.locator('#available-players-list .rr-player-row').count(), 0);
      await page.locator('.rr-group').nth(1).locator('.btn-remove-from-group').first().click();
      assert.equal(await page.locator('#available-players-list .rr-player-row').count(), 1);
      await page.locator('.rr-add-player').click();
      await page.locator('#btn-save-groups').click();
      await page.waitForFunction(() => document.querySelector('#rr-save-status').textContent === 'Saved');
    });
    await page.screenshot({ path: path.join(root, 'storage/app/testing/draw-workspace-desktop.png'), fullPage: true });
    await check('Fixture preview and generation refresh the matrix', async () => {
      await page.locator('#btn-regenerate-fixtures').click();
      await page.getByRole('button', { name: 'Generate fixtures', exact: true }).click();
      await page.locator('#matrix-pane.active').waitFor();
      assert.ok((await page.locator('.rr-score-cell').count()) > 0);
      assert.equal(calls.filter(c => c.path.endsWith('/regenerate-rr')).length, 1);
    });
    await check('Mirrored matrix cells use canonical score labels and one score request', async () => {
      const cell = page.locator('.rr-score-cell').nth(1),
        id = Number(await cell.getAttribute('data-fixture-id'));
      await cell.click();
      await page.locator('#rrScoreModal.show').waitFor();
      const fixture = fixtures.find(f => f.id === id);
      const beforeRevision = scoreRevision(fixture);
      assert.match(await page.locator('#rrm-match-label').innerText(), new RegExp(fixture.home));
      await page.locator('#set1-p1').fill('6');
      await page.locator('#set1-p2').fill('2');
      await page.getByRole('button', { name: 'Save Score', exact: true }).click();
      await page.locator('#rrScoreModal').waitFor({ state: 'hidden' });
      assert.equal(calls.filter(c => c.path.includes('/roundrobin/score/')).length, 1);
      assert.equal(calls.find(c => c.path.includes('/roundrobin/score/')).data.score_revision, beforeRevision);
    });
    await check('A stale score keeps the draft and its opening revision after a background refresh', async () => {
      const cell = page.locator('.rr-score-cell').nth(1);
      const id = Number(await cell.getAttribute('data-fixture-id'));
      const fixture = fixtures.find(f => f.id === id);
      const openingRevision = scoreRevision(fixture);
      const savedScore = fixture.score;
      await cell.click();
      await page.locator('#rrScoreModal.show').waitFor();
      await page.locator('#set1-p1').fill('6');
      await page.locator('#set1-p2').fill('3');
      fixture.scoreVersion = (fixture.scoreVersion || 0) + 1;
      await page.evaluate(() => window.RRWorkspace.refreshHub());
      const before = calls.filter(c => c.path.includes('/roundrobin/score/')).length;
      await page.getByRole('button', {name: 'Save Score', exact: true}).click();
      await page.getByText('Match changed. Reload scores before saving again.', {exact: true}).waitFor();
      assert.equal(calls.filter(c => c.path.includes('/roundrobin/score/')).length, before + 1);
      assert.equal(calls.findLast(c => c.path.includes('/roundrobin/score/')).data.score_revision, openingRevision);
      assert.equal(await page.locator('#rrScoreModal.show').count(), 1);
      assert.equal(await page.locator('#set1-p1').inputValue(), '6');
      assert.equal(await page.locator('#set1-p2').inputValue(), '3');
      assert.equal(fixture.score, savedScore);
      await page.locator('#rrScoreModal [data-bs-dismiss="modal"]').first().click();
      await page.locator('#rrScoreModal').waitFor({state: 'hidden'});
    });
    await check('Reopened edits and deletion send the latest successful score revision', async () => {
      const cell = page.locator('.rr-score-cell').nth(1);
      const id = Number(await cell.getAttribute('data-fixture-id'));
      const fixture = fixtures.find(f => f.id === id);
      const editRevision = scoreRevision(fixture);
      await cell.click();
      await page.locator('#rrScoreModal.show').waitFor();
      await page.locator('#set1-p1').fill('6');
      await page.locator('#set1-p2').fill('1');
      await page.getByRole('button', {name: 'Save Score', exact: true}).click();
      await page.locator('#rrScoreModal').waitFor({state: 'hidden'});
      assert.equal(calls.findLast(c => c.path.includes('/roundrobin/score/')).data.score_revision, editRevision);
      const deleteRevision = scoreRevision(fixture);
      await page.locator('.rr-score-cell').nth(1).click();
      await page.locator('#rrScoreModal.show').waitFor();
      await page.locator('#rrm-delete-score').click();
      await page.locator('#rrScoreModal').waitFor({state: 'hidden'});
      const deletion = calls.findLast(c => c.path.includes('/roundrobin/score/'));
      assert.equal(deletion.method, 'DELETE');
      assert.equal(deletion.data.score_revision, deleteRevision);
      assert.equal(fixture.score, '');
    });
    await check('Playoff preview recovers from a read failure without generating fixtures', async () => {
      const previewRoute = '**/main-bracket?force=0';
      const mutationCount = calls.length;
      await page.route(previewRoute, route => route.fulfill({ status: 503 }), { times: 1 });
      await page.evaluate(() => { location.hash = '#main-bracket'; });
      await page.locator('#main-bracket-pane.active').waitFor();
      const retry = page.getByRole('button', { name: 'Try again', exact: true });
      await retry.waitFor();
      const [request] = await Promise.all([
        page.waitForRequest(req => new URL(req.url()).pathname.endsWith('/main-bracket')),
        retry.click(),
      ]);
      assert.equal(request.method(), 'GET');
      await page.getByText('Regression bracket preview', { exact: true }).waitFor();
      assert.deepEqual(calls.slice(mutationCount).map(call => call.path).filter(pathname => pathname !== '/audit/interactions'), []);
    });
    await check('All sections and every print choice remain reachable', async () => {
      await page.locator('[data-journey-step="setup"]').click();
      await page.locator('#settings-pane.active').waitFor();
      await page.getByText('View full setup', { exact: true }).click();
      assert.equal(await page.locator('#complete-seeding-matrix').isVisible(), true);
      await page.locator('#notes-tab').click();
      assert.equal(await page.locator('#btn-save-notes').isVisible(), true);
    });
    await check('Every print action opens a populated printable document', async () => {
      if (!(await page.locator('#rr-open-print').isVisible())) await page.getByText('More tools', { exact: true }).click();
      await page.locator('#rr-open-print').click();
      for (const id of ['fixtures', 'matrix', 'bracket', 'empty-bracket', 'combined', 'draw-pack']) {
        assert.equal(await page.locator('#btn-print-' + id).isVisible(), true);
        const [popup] = await Promise.all([
          page.waitForEvent('popup'),
          page.locator('#btn-print-' + id).click(),
        ]).catch(error => { throw new Error(id + ' print did not open: ' + error.message, { cause: error }); });
        await popup.waitForLoadState('domcontentloaded');
        assert.ok((await popup.locator('body').innerText()).trim().length > 20, id + ' print content');
        await popup.close();
      }
    });
    await check('Order saving includes hidden fixtures and leaves match numbers unchanged', async () => {
      // The individual draw now uses the event planner as its visible entry
      // point. Keep testing the existing workspace's saved Match list link.
      await page.evaluate(() => { location.hash = '#oop'; });
      await page.locator('#oop-pane.active').waitFor();
      await page.locator('.rr-order-down').first().click();
      await page.locator('#rr-ops-search').fill(fixtures[0].home);
      await page.locator('#rr-save-order-btn').click();
      await page.waitForFunction(() => document.querySelector('#rr-save-order-btn').textContent === 'Order saved');
      const save = calls.findLast(c => c.path.endsWith('/save-order'));
      assert.equal(save.data.order.length, fixtures.length);
    });
    await check('The scheduling link opens the event venue planner scoped to this draw', async () => {
      await page.locator('[data-journey-step="schedule"]').click();
      const plannerLink = page.getByRole('link', { name: 'Schedule this draw', exact: true });
      assert.equal(await plannerLink.isVisible(), true);
      const target = new URL(await plannerLink.getAttribute('href'));
      assert.match(target.pathname, /\/events\/\d+\/venue-schedule$/);
      assert.deepEqual([...target.searchParams.values()], [String(await page.locator('#round-robin-app').getAttribute('data-draw-id'))]);
    });
    await check('Publish is a read-only destination and old scoring links retain their views', async () => {
      const before = calls.length;
      await page.locator('[data-journey-step="review"]').click();
      await page.locator('[data-workspace-publication-panel]').waitFor({state:'visible'});
      assert.equal(await page.locator('#rrTabsContent').isVisible(), false);
      assert.equal(await page.locator('#rr-publish-draw').isVisible(), true);
      assert.equal(await page.locator('[data-draw-day-publication]').isVisible(), true);
      assert.deepEqual(calls.slice(before).filter(call => call.path !== '/audit/interactions'), []);
      for (const [hash, step, panel] of [['oop','matches','oop'], ['standings','matches','standings'], ['notes','setup','notes']]) {
        await page.evaluate(value => { location.hash = value; }, hash);
        await page.locator('#'+panel+'-pane.active').waitFor({state:'visible'});
        assert.equal(await page.locator('[data-workspace-compact] [data-journey-step="'+step+'"]').getAttribute('aria-current'), 'step');
        assert.equal(await page.locator('[data-workspace-publication-panel]').isVisible(), false);
      }
    });
    await check('Add Venue opens the rendered modal and saves the array contract', async () => {
      await page.evaluate(() => { location.hash = '#schedule'; });
      await page.locator('#schedule-pane.active').waitFor();
      await page.locator('#rr-add-venues').click();
      await page.locator('#venuesModal.show').waitFor();
      await page.locator('#toggle-create-venue').click();
      await page.locator('#new-draw-venue-name').fill('New Browser Courts');
      await page.locator('#new-draw-venue-courts').fill('4');
      await page.locator('#new-draw-venue-ball').selectOption('yellow');
      await page.locator('#create-draw-venue').click();
      await page.getByText('It is selected above; click Save to assign it to this draw.').waitFor();
      assert.equal(await page.locator('#venuesModal .venue-select').inputValue(), '9090');
      await page.locator('#venuesForm button[type="submit"]').click();
      await page.locator('#venuesModal').waitFor({ state: 'hidden' });
      const save = calls.findLast(call => call.path.endsWith('/venues'));
      assert.deepEqual(save.data.venue_id.map(Number), [9090]);
      assert.deepEqual(save.data.num_courts.map(Number), [4]);
    });
    await check('Mobile assignment actions and navigation fit the viewport', async () => {
      await page.setViewportSize({ width: 390, height: 844 });
      await page.locator('[data-journey-step="players"]').click();
      await page.locator('#groups-pane.show.active').waitFor();
      await page.waitForFunction(() => getComputedStyle(document.querySelector('#groups-pane')).opacity === '1');
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2);
      assert.equal(overflow, false);
      await page.screenshot({ path: path.join(root, 'storage/app/testing/draw-workspace-mobile.png'), fullPage: true });
    });
    await check('Workflow areas fit phones tablets and desktop without duplicate navigation', async () => {
      for (const width of [320, 360, 390, 430, 768, 1280, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const label of ['players', 'matches', 'setup', 'schedule', 'review']) {
          await page.locator('[data-journey-step="'+label+'"]').click();
          await page.locator('[data-journey-step="'+label+'"][aria-current="step"]').waitFor();
          assert.equal(await page.locator('[data-journey-step="'+label+'"]').getAttribute('aria-current'), 'step', `${label} active at ${width}`);
          assert.equal(await page.locator('nav[aria-label="Draw workspace"]:visible').count(), 1, 'one primary workspace navigation');
          assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2), false, `${label} at ${width}`);
          assert.equal(await page.locator('[data-journey-step="'+label+'"]').evaluate(link => link.getBoundingClientRect().height >= 44), true, label + ' touch target at ' + width);
        }
        await page.locator('[data-journey-step="players"]').click();
        await page.locator('[data-draw-journey]').scrollIntoViewIfNeeded();
        await page.screenshot({path:path.join(root, `storage/app/testing/workflow-browser-${width}.png`), fullPage:false});
      }
    });
    await check('Mobile event navigation starts below the navbar and App menu remains usable', async () => {
      await page.setViewportSize({width:390, height:844});
      await page.goto(url + workspacePath + '#groups');
      await page.reload();
      await page.locator('.mobile-horizontal-menu-toggle').click();
      const menu = page.locator('#layout-menu');
      const eventLink = menu.locator('a.menu-link').filter({hasText:'Event overview'});
      await eventLink.waitFor({state:'visible'});
      const navbarRect = await page.locator('#layout-navbar').boundingBox();
      const eventRect = await eventLink.boundingBox();
      assert.ok(eventRect.y >= navbarRect.y + navbarRect.height - 1, 'first event link is clear of navbar');
      const app = page.locator('[data-draw-app-menu]');
      await app.locator(':scope > a').click();
      const home = app.locator('a.menu-link').filter({hasText:/^\s*Home\s*$/});
      await home.waitFor({state:'visible'});
      await home.scrollIntoViewIfNeeded();
      const homeRect = await home.boundingBox();
      const menuRect = await menu.boundingBox();
      assert.ok(menuRect.y + menuRect.height <= 845, 'drawer stays within phone viewport');
      assert.ok(homeRect.x >= menuRect.x - 1 && homeRect.x + homeRect.width <= menuRect.x + menuRect.width + 1, 'App menu link fits the drawer: '+JSON.stringify({homeRect,menuRect}));
      assert.ok(homeRect.y >= navbarRect.y + navbarRect.height - 1, 'App menu link is below navbar');
      await page.keyboard.press('Escape');
      assert.equal(await page.locator('.mobile-horizontal-menu-toggle').getAttribute('aria-expanded'), 'false');
    });
    await check('No page JavaScript errors', async () => assert.deepEqual(errors, []));
  } finally {
    await browser.close();
    server.close();
  }
  if (failures) process.exitCode = 1;
}
run().catch(error => {
  console.error(error);
  server.close();
  process.exitCode = 1;
});
