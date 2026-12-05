// Fictional Laravel capture, with the CURRENT workspace inline script substituted
// explicitly so an older capture cannot accidentally test an earlier repair.
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const {chromium} = require('playwright');
const root = path.resolve(__dirname, '../..'), publicRoot = path.join(root, 'public');
const capture = process.env.CT_DRAW_PREVIEW_QA_DIR || path.join(root, 'storage/framework/testing/draw-preview-qa');
const source = fs.readFileSync(path.join(root, 'resources/views/frontend/scoring/workspace.blade.php'), 'utf8');
const scriptPattern = /<script>\s*document\.addEventListener\('DOMContentLoaded', function \(\) \{[\s\S]*?<\/script>/;
const captured = fs.readFileSync(path.join(capture, 'workspace.html'), 'utf8');
const eventId = captured.match(/cape-tennis\.scoring\.venue\.(\d+)/)[1];
const currentScript = source.match(scriptPattern)?.[0].replace('{{ $event->id }}', eventId);
assert(currentScript?.includes('await closeWorkspaceOverlays(shell)'), 'Current repair script must be present');
assert(scriptPattern.test(captured), 'Capture must contain the real workspace script');
// This fictional queue can fit a desktop viewport; retain real overflow so
// restored scrolling is proven by movement at every tested width.
const html = captured.replace(scriptPattern, () => currentScript)
  .replace('</body>', '<div data-qa-scroll-spacer style="height:1200px" aria-hidden="true"></div></body>');
(async () => {
  const browser = await chromium.launch({channel: 'msedge', headless: true});
  try {
    for (const width of [320, 390, 768, 1440]) {
      for (const kind of ['modal', 'offcanvas']) {
        for (const phase of ['shown', 'showing', 'hiding', 'overlap']) {
          const page = await browser.newPage({viewport: {width, height: 850}});
          let responses = 0;
          await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/__scroll_qa') {
              const isRefresh = route.request().headers()['x-requested-with'] === 'XMLHttpRequest';
              const body = html.replace('class="scoring-shell"', `class="scoring-shell" data-qa-response="${isRefresh ? ++responses : 0}"`);
              return route.fulfill({contentType: 'text/html', body});
            }
            if (url.pathname.startsWith('/flexible-monrad/')) return route.fulfill({contentType: 'text/html', body: fs.readFileSync(path.join(capture, 'draw.html'), 'utf8')});
            const file = path.resolve(publicRoot, '.' + decodeURIComponent(url.pathname));
            if (file.startsWith(publicRoot + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({path: file});
            return route.fulfill({status: 204, body: ''});
          });
          await page.goto('http://localhost/__scroll_qa', {waitUntil: 'networkidle'});
          const id = kind === 'modal' ? 'scoring-draw-modal' : 'next-on-court-panel';
          await page.evaluate(({id, kind, phase}) => {
            const element = document.getElementById(id);
            const owner = kind === 'modal' ? bootstrap.Modal : bootstrap.Offcanvas;
            const overlay = owner.getOrCreateInstance(element);
            const refresh = () => window.dispatchEvent(new PopStateEvent('popstate'));
            if (phase === 'showing') {
              overlay.show(); refresh();
            } else {
              element.addEventListener('shown.bs.' + kind, () => {
                if (phase === 'hiding') { overlay.hide(); refresh(); }
                else {
                  if (phase === 'overlap') element.addEventListener('hide.bs.' + kind, refresh, {once:true});
                  refresh();
                }
              }, {once:true});
              overlay.show();
            }
          }, {id, kind, phase});
          const expected = phase === 'overlap' ? '2' : '1';
          await page.waitForFunction(expected => document.querySelector('.scoring-shell')?.dataset.qaResponse === expected, expected);
          await page.waitForFunction(() => !document.querySelector('.modal-backdrop, .offcanvas-backdrop') && !document.body.classList.contains('modal-open') && getComputedStyle(document.body).overflow !== 'hidden');
          assert.equal(await page.locator('#' + id).getAttribute('aria-modal'), null, 'Replacement overlay starts closed');
          await page.evaluate(() => window.scrollTo(0, 300));
          assert(await page.evaluate(() => window.scrollY > 0), 'Page scroll works after workspace replacement');
          assert.equal(await page.locator('.js-workspace-notice').count(), 0, 'No transition timeout or refresh error');
          await page.close();
        }
      }
      console.log(`PASS ${width}px: modal/offcanvas refresh while shown, showing, hiding and overlapping responses; no orphan lock/backdrop; page scroll restored`);
    }
  } finally { await browser.close(); }
})().catch(error => {console.error(error); process.exit(1);});
