const { spawn } = require('child_process'), http = require('http'), fs = require('fs');
const wait = ms => new Promise(r => setTimeout(r, ms));
// A server that writes down the request as it arrives, next to PHP's own server.
http.createServer((q, r) => { const cors = { 'Access-Control-Allow-Origin': '*' }; let n = 0; q.on('data', d => n += d.length); q.on('end', () => { r.writeHead(200, { ...cors, 'Content-Type': 'application/json' }); r.end(JSON.stringify({ te: q.headers['transfer-encoding'], cl: q.headers['content-length'], body: n })); }); }).listen(8091, '127.0.0.1');
(async () => {
  spawn('safaridriver', ['-p', '4777'], { stdio: 'ignore' }).unref(); await wait(3000);
  const call = async (m, p, b) => { const r = await fetch('http://127.0.0.1:4777' + p, { method: m, body: m === 'POST' ? JSON.stringify(b || {}) : undefined }); const j = await r.json(); if (!r.ok) throw Error(JSON.stringify(j.value).slice(0, 300)); return j.value; };
  const s = await call('POST', '/session', { capabilities: { alwaysMatch: { browserName: 'safari' } } }), at = '/session/' + s.sessionId;
  console.log(s.capabilities.browserVersion);
  await call('POST', at + '/timeouts', { script: 30000 });
  await call('POST', at + '/url', { url: 'http://127.0.0.1:8090/page.html' });
  fs.writeFileSync('/tmp/a.pdf', Buffer.alloc(60000, 65));
  const e = Object.values(await call('POST', at + '/element', { using: 'css selector', value: '#f' }))[0];
  await call('POST', at + `/element/${e}/value`, { text: '/tmp/a.pdf' });
  const run = code => call('POST', at + '/execute/async', { script: `const done = arguments[arguments.length-1]; (async () => { const file = document.getElementById('f').files[0]; const fd = new FormData(); ${code} })().then(done, e => done(String(e)));`, args: [] });
  for (const [n, make] of Object.entries({
    chosen: `fd.append('file', file); fd.append('lang','en');`,
    'in memory': `fd.append('file', new File([await file.arrayBuffer()], file.name, { type: file.type })); fd.append('lang','en');`,
    'no file': `fd.append('lang','en');`,
    'chosen, read first': `await file.arrayBuffer(); fd.append('file', file); fd.append('lang','en');`,
    'chosen, as Blob copy': `fd.append('file', file.slice(0, file.size, file.type), file.name); fd.append('lang','en');`,
  })) for (const url of ['http://127.0.0.1:8090/echo.php', 'http://127.0.0.1:8091/'])
    console.log(n, url, JSON.stringify(await run(make + `const r = await fetch('${url}', { method: 'POST', body: fd, signal: AbortSignal.timeout(8000) }); return [file.size, await r.text()];`)));
  await call('DELETE', at); process.exit(0);
})().catch(e => { console.error(e); process.exit(1); });
