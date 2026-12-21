const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const src = fs.readFileSync(path.resolve(__dirname, '../../technical-document-publisher/assets/js/admin.js'), 'utf8');

function setup(responses) {
  const elements = {}, requests = [], links = [];
  for (const id of ['tdpub-import','tdp-drop','tdp-go','tdp-file','tdp-pick','tdp-status','tdp-att','tdp-picked','tdp-lang']) {
    elements[id] = {
      value: '', disabled: false, classList: { add() {}, remove() {} },
      setAttribute() {}, addEventListener(event, handler) { this[event] = handler; },
      appendChild(a) { links.push(a.href); }
    };
  }
  elements['tdpub-import'].elements = Object.values(elements);
  const context = {
    document: { getElementById: key => elements[key], createElement: () => ({protocol:'https:'}) },
    window: { TDPUB: { rest:'/api', nonce:'original01', refresh:'/refresh', maxBytes:100, i18n:{succeeded:'Draft ready'} } },
    FormData: class extends Map { append(key,val) { this.set(key,val); } },
    setTimeout: fn => fn(),
    fetch: async (url,opt) => {
      requests.push([url,opt]);
      const [status,data] = responses.shift();
      return { status, ok:status<400, json:async()=>data, text:async()=>data, headers:{ get:()=>null } };
    }
  };
  vm.runInNewContext(src,context);
  return { elements, requests, links, drop(...files) {
    elements['tdp-drop'].drop({preventDefault(){},dataTransfer:{files}});
  }};
}

const file = { name:'δοκιμή.DOCX',size:50 };
const ready = [200,{id:5,status:'succeeded',edit_url:'https://example.org/edit',preview_url:'https://example.org/preview'}];
const tick = () => new Promise(resolve => setImmediate(resolve));
test('drop creates one draft, even when dropped again while busy',async()=>{
  const ui=setup([[202,{id:5,status:'queued'}],ready]);
  ui.drop(file);
  ui.drop(file);
  await tick();
  assert.deepEqual(ui.requests.map(r=>r[0]),['/api/imports','/api/imports/5/run']);
  assert.equal(ui.requests[0][1].body.get('file'),file);
  assert.equal(ui.links.length,2);
  assert.equal(ui.elements['tdp-go'].disabled,false);
});
test('rejects invalid batches and empty, oversized or unsupported files',()=>{
  const ui=setup([]);
  ui.drop(file,file);
  ui.drop({...file,size:0});
  ui.drop({...file,size:101});
  ui.drop({...file,name:'file.txt'});
  assert.equal(ui.requests.length,0);
});
test('refreshes an expired nonce before retrying the same import',async()=>{
  const ui=setup([[403,{code:'rest_cookie_invalid_nonce'}],[200,'newnonce01'],ready]);
  ui.drop({name:'file.pdf',size:5});
  await tick();
  assert.deepEqual(ui.requests.map(r=>r[0]),['/api/imports','/refresh','/api/imports']);
  assert.equal(ui.requests[2][1].headers['X-WP-Nonce'],'newnonce01');
  assert.equal(ui.requests[0][1].body,ui.requests[2][1].body);
});
test('does not retry a permission failure',async()=>{
  const ui=setup([[403,{code:'rest_forbidden',message:'Forbidden'}]]);
  ui.drop(file);
  await tick();
  assert.equal(ui.requests.length,1);
  assert.equal(ui.elements['tdp-status'].textContent,'Forbidden');
});
test('failed polling re-enables controls without repeating the upload',async()=>{
  const ui=setup([[202,{id:5,status:'running'}],[503,{message:'Unavailable'}]]);
  ui.drop(file);
  await tick();
  assert.equal(ui.elements['tdp-go'].disabled,false);
  assert.equal(ui.requests.length,2);
  assert.match(ui.elements['tdp-status'].textContent,/#5 Unavailable/);
});

function reviewPanel(dirty = false) {
  const calls = [];
  const submit = {dataset:{id:'17',op:'review'}, textContent:'Submit for review',
    addEventListener(event, callback) { this[event] = callback; }};
  const panel = {addEventListener(event, callback) {this[event] = callback;}, querySelectorAll:()=>[submit]};
  const status = {closest:()=>panel};
  vm.runInNewContext(src, {
    document:{getElementById:key=>key==='tdp-review-result'?status:null},
    window:{TDPUB:{rest:'/api',nonce:'example'}, confirm:()=>true,
      wp:{data:{select:()=>({isEditedPostDirty:()=>dirty,isSavingPost:()=>false})}}},
    fetch:async (url, opts)=>{calls.push({url,opts});return {ok:true,status:200,headers:{get:()=>null},json:async()=>({state:'review'})};},
    location:{reload:()=>calls.push('reloaded')}
  });
  return {calls,submit,status,panel};
}

test('unsaved body and metadata changes both prevent submission', async()=>{
  for (const dirty of [true,false]) {
    const ui = reviewPanel(dirty);
    if (!dirty) ui.panel.input({target:{name:'tdpub_owner'}});
    await ui.submit.click();
    assert.equal(ui.calls.length,0);
    assert.match(ui.status.textContent,/Save your changes/);
  }
});

test('filtering related records leaves a saved document eligible for review', async()=>{
  const ui = reviewPanel();
  ui.panel.input({target:{name:''}});
  await ui.submit.click();
  assert.equal(ui.calls[0].url,'/api/documents/17/review');
  assert.equal(ui.calls[0].opts.method,'POST');
  assert.equal(ui.calls[0].opts.headers['X-WP-Nonce'],'example');
  assert.equal(ui.calls[1],'reloaded');
});
