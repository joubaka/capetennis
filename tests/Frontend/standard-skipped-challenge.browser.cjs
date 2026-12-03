const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');

for (const width of [390, 1440]) test(`skipped challenge displays retained position without a played winner at ${width}px`, async () => {
  const browser = await chromium.launch({headless:true, executablePath:process.env.CT_BROWSER_EXECUTABLE});
  try {
    const page = await browser.newPage({viewport:{width,height:900}});
    await page.setContent('<style>' + fs.readFileSync('public/css/flexible-monrad.css', 'utf8') + '</style>');
    await page.addScriptTag({path:'public/js/tennis-bracket-layout.js'});
    await page.addScriptTag({path:'public/js/interpro-bracket.js'});
    const match = {number:1005, stage:'PC2', round:1, position:2,
      sources:[{type:'group',label:'Earlier runner-up'},{type:'group',label:'Earlier third place'}],
      players:[{id:11,name:'Fictional Runner Up'},{id:12,name:'Fictional Third Place'}],
      winner:null, retained_position_registration_id:11, sets:[], note:'Not played · earlier playoff stands'};
    const payload = {matches:{challenge:match}, boards:[{key:'standard',title:'Playoff bracket',
      sections:[{title:'Challenge 2 v 3',matches:['challenge'],roundLabels:['Final']}]}]};
    await page.evaluate(data => {
      const host = document.createElement('ct-interpro-bracket');
      const script = document.createElement('script');
      script.type = 'application/json'; script.dataset.interproPayload = ''; script.textContent = JSON.stringify(data);
      host.append(script); document.body.append(host);
    }, payload);
    const endpoint = page.locator('.fm-winner-endpoint');
    await endpoint.waitFor();
    assert.match(await endpoint.textContent(), /Position 2.*Fictional Runner Up/);
    assert.equal(await page.locator('.fm-slot.winner, .fm-slot.loser, .fm-player-score').count(), 0);
    assert.equal(await page.locator('.fm-pending-result').count(), 0);
    assert.match(await page.locator('.fm-match-note').textContent(), /Not played/);
    await page.emulateMedia({media:'print'});
    assert.match(await endpoint.textContent(), /Fictional Runner Up/);
  } finally { await browser.close(); }
});
