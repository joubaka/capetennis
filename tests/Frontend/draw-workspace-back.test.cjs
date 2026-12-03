const test = require('node:test'), assert = require('node:assert/strict'), fs = require('node:fs'), vm = require('node:vm');
const source = fs.readFileSync('public/js/draw-workspace-navigation.js', 'utf8');
const guard = source.slice(source.indexOf("  document.addEventListener('click'"), source.indexOf('  const status ='));
test('Back to draws uses the common clean, dirty and busy navigation guard without changing its URL', () => {
  for (const [dirty, rrDirty, busy, expected] of [[false,false,false,false],[true,false,false,true],[false,true,false,true],[false,false,true,true]]) {
    let listener, blocked = false; const alerts = [];
    const link = {href:'/backend/headOffice/252'};
    const document = {querySelectorAll:()=>[], getElementById:()=>({dataset:{dirty:String(dirty)}}), addEventListener:(_,fn)=>{listener=fn;}};
    const window = {RRGroups:{isDirty:()=>rrDirty,isBusy:()=>busy},alert:message=>alerts.push(message)};
    vm.runInNewContext(guard,{document,window});
    listener({target:{closest:selector=>selector.includes('[data-workspace-back-to-draws]') ? link : null},preventDefault(){blocked=true;}});
    assert.equal(blocked,expected); assert.equal(alerts.length,expected ? 1 : 0);
    assert.equal(link.href,'/backend/headOffice/252');
  }
});
