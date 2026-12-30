// Render with CT_CARD_QA=1 and PlayerAchievementGalleryTest before running.
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '../..');
const assets = path.join(root, 'public');
const output = path.join(root, 'storage/framework/testing');
const html = fs.readFileSync(path.join(output, 'achievement-gallery.html'), 'utf8');

(async () => {
  const browser = await chromium.launch({ channel:'chrome', headless:true });
  try {
    for (const width of [320,390,768,1440]) {
      const page = await browser.newPage({ viewport:{width,height:900} });
      await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/cards') return route.fulfill({contentType:'text/html',body:html});
        const file = path.resolve(assets, '.' + decodeURIComponent(url.pathname));
        if (file.startsWith(assets + path.sep) && /\.(css|woff2?|png)$/.test(file) && fs.existsSync(file)) return route.fulfill({path:file});
        return route.abort();
      });
      await page.addInitScript(enabled => {
        Object.defineProperty(navigator,'canShare',{value:()=>enabled});
        Object.defineProperty(navigator,'share',{value:async data=>{
          window.shared = [Object.keys(data),data.files[0].type,data.files[0].size];
        }});
      },width === 390);
      await page.goto('https://example.test/cards');
      const canvas = page.locator('#achievement-studio canvas');
      await page.locator('#card-download[href]').waitFor();
      assert.equal(await canvas.getAttribute('width'),'1080');
      assert.equal(await canvas.getAttribute('height'),'1350');
      assert.ok(!(await canvas.getAttribute('aria-label')).includes('Alex'));
      assert.equal(await page.locator('#card-share').isVisible(),width===390);
      for (const wins of [10,25,50,100]) {
        const button = page.getByRole('button',{name:wins+' career singles wins, earned',exact:true});
        await button.click();
        assert.equal(await button.getAttribute('aria-pressed'),'true');
        assert.ok((await canvas.getAttribute('aria-label')).startsWith(wins+' career singles wins'));
        assert.equal(await page.locator('#card-download[href]').getAttribute('download'),'cape-tennis-'+wins+'-wins.png');
      }
      if (width===390) {
        await canvas.screenshot({path:path.join(output,'achievement-milestone.png')});
        await page.click('#card-share');
        assert.equal((await page.evaluate(()=>window.shared))[1],'image/png');
      }
      await page.locator('#achievement-choice').evaluate(select=>{
        const option = new Option('Tournament champion','champion');
        Object.assign(option.dataset,{title:'Tournament champion',detail:'Western Cape Junior Open · U14 Singles',date:'30 Dec 2026'});
        select.add(option);
      });
      await page.selectOption('#achievement-choice','champion');
      await page.getByText('First name',{exact:true}).click();
      assert.match(await canvas.getAttribute('aria-label'),/^Alex · Tournament champion/);
      await page.locator('#card-download[href]').waitFor();
      if (width===390) {
        await canvas.screenshot({path:path.join(output,'achievement-preview.png')});
        await page.click('#card-share');
        const shared = await page.evaluate(()=>window.shared);
        assert.deepEqual(shared.slice(0,2),[['files'],'image/png']);
        assert.ok(shared[2]>10000);
      }
      await page.click('label[for=card-story]');
      await page.click('label[for=card-name-2]');
      assert.match(await canvas.getAttribute('aria-label'),/^Alex Example ·/);
      assert.equal(await canvas.getAttribute('height'),'1920');
      const [download] = await Promise.all([page.waitForEvent('download'),page.click('#card-download[href]')]);
      const bytes = fs.readFileSync(await download.path());
      assert.equal(bytes.readUInt32BE(16),1080);
      assert.equal(bytes.readUInt32BE(20),1920);
      assert.ok(await page.locator('#achievement-studio').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
      console.log('Passed',width);
      await page.close();
    }
  } finally { await browser.close(); }
})().catch(error=>{ console.error(error);process.exitCode=1; });
