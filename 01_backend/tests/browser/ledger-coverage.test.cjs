const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(__dirname+'/../../resources/views/admin-views/amial/ledger/index.blade.php','utf8');
function harness(get) {
    const elements = {};
    const document = {getElementById: key => elements[key] ??= {value:30}};
    const snippet = source.slice(source.indexOf('let flowRequest'), source.indexOf("document.getElementById('lg-flows-refresh').onclick"));
    const load = vm.runInNewContext(snippet + '\nloadFlows', {get,document,esc:String});
    return {load, list:document.getElementById('lg-flows-list'),badge:document.getElementById('lg-flows-count')};
}
const gap = {success:true,meta:{measurable:true,totals:{moves:3,covered:2,uncovered:1,percent:'66.7'},rows:[{type:'wallet',moves:3,covered:2,uncovered:1}]}};
test('ledger reads the Laravel meta envelope and lists gaps',async()=>{
    const page = harness(async()=>gap);
    await page.load();
    assert.equal(page.badge.textContent,1);
    assert.match(page.list.innerHTML,/wallet/);
});
test('no activity, missing source and request failure remain distinct',async()=>{
    const empty = harness(async()=>({success:true,meta:{measurable:true,totals:{moves:0,covered:0,uncovered:0},rows:[]}}));
    await empty.load();
    assert.match(empty.list.textContent,/لا توجد حركات/);
    const unknown = harness(async()=>({success:true,meta:{measurable:false,reason:'missing'}}));
    await unknown.load();
    assert.match(unknown.list.innerHTML,/missing/);
    const failed = harness(async()=>{throw new Error('offline')});
    await failed.load();
    assert.match(failed.list.innerHTML,/تغطية الدفتر/);
    assert.equal(failed.badge.textContent,'—');
});
test('older period cannot overwrite the newer report',async()=>{
    let resolveFirst;
    const page=harness(()=>resolveFirst?Promise.resolve(gap):new Promise(resolve=>resolveFirst=resolve));
    const first = page.load();
    await page.load();
    resolveFirst(null);
    await first;
    assert.equal(page.badge.textContent,1);
});
