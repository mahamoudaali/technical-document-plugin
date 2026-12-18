const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const script = require('node:fs').readFileSync(__dirname + '/../technical-document-publisher/assets/js/admin.js','utf8');

for (const [name, available, allowed] of [['blocked.pdf',false,false],['working.PDF',true,true],['offline.docx',false,true]]) {
  test(name, async () => {
    const calls = [], links = [], elements = {};
    const get = id => id === 'tdp-publish' ? null : elements[id] ||= {
      elements: [], value: '', classList: {remove() {}}, setAttribute() {},
      addEventListener(event, fn) { this[event] = fn; },
      appendChild(link) { links.push(link.href); }
    };
    const fetch = async path => {
      calls.push(path);
      return { ok: true, headers: {get() {}}, json: async () => path === '/pdf-ready'
        ? {available} : {status:'succeeded', id:1, preview_url:'https://example.test/preview'} };
    };
    vm.runInNewContext(script, {
      document:{getElementById:get, createElement:()=>({protocol:'https:'})},
      window:{TDPUB:{rest:'',maxBytes:100,i18n:{}}}, fetch, FormData
    });
    get('tdp-drop').drop({preventDefault(){},dataTransfer:{files:[{name,size:10}]}});
    await new Promise(resolve=>setImmediate(resolve));
    assert.deepEqual(calls,allowed ? ['/pdf-ready','/imports'] : ['/pdf-ready']);
    assert.equal(links.length,allowed ? 1 : 0);
    if (!allowed) assert.match(get('tdp-status').textContent,/unavailable/);
  });
}
