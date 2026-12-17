// DOCX-first browser journey in a real Chromium against a real WordPress: import screen, rejection messages, editor validity,
// publish, public page, no JS errors. Env: BASE, ADMIN_PASS, DOCX_DIR, SHOT_DIR (optional), EXTRA_IDS (comma list of draft post IDs to validate in the editor)
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8211', DIR = process.env.DOCX_DIR || '/home/user/technical-document-publisher/tests/fixtures/docx', SHOT = process.env.SHOT_DIR || '';
let pass = 0, fail = 0; const ok = (n, c, d = '') => { c ? pass++ : fail++; console.log(`${c ? 'PASS' : 'FAIL'} ${n} ${c ? '' : d}`); };
const phpErr = t => /(Warning|Notice|Deprecated|Fatal error|Parse error):/.test(t);
(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || '/opt/pw-browsers/chromium' });
  const ctx = await b.newContext({ viewport: { width: 1400, height: 900 } }); const p = await ctx.newPage();
  const jsErrors = []; p.on('pageerror', e => jsErrors.push(e.message));
  await p.goto(`${BASE}/wp-login.php`); await p.fill('#user_login', 'admin'); await p.fill('#user_pass', process.env.ADMIN_PASS || 'admin-pass-123'); await p.click('#wp-submit'); await p.waitForURL(/wp-admin/);
  await p.goto(`${BASE}/wp-admin/edit.php?post_type=document&page=tdpub-import`);
  ok('import page renders without PHP notices', (await p.locator('#tdpub-import').count()) === 1 && !phpErr(await p.content()));
  const h1 = await p.textContent('.wrap h1'); ok('page title says Word or PDF', /Word or PDF/.test(h1), h1);
  ok('file input accepts .docx and .pdf', /\.docx/.test(await p.getAttribute('#tdp-file', 'accept')) && /\.pdf/.test(await p.getAttribute('#tdp-file', 'accept')));
  ok('file input has a visible label', (await p.locator('label[for=tdp-file]').innerText()).length > 3);
  await p.click('#tdp-go'); ok('no file -> asks to choose a Word or PDF file', /Choose a Word or PDF/.test(await p.textContent('#tdp-status')));
  // bad files: each must produce a plain, human message and no draft
  for (const [f, re, label] of [['m10_text.docx', /Word \(\.docx\) and PDF/, 'text renamed .docx'], ['m04_macro.docx', /macro/i, 'macro document'], ['m09_legacy.docx', /old Word|\.doc/, 'old .doc format'], ['m01_xxe.docx', /unsafe|attack|declarations|rejected/i, 'XXE attack file']]) {
    await p.setInputFiles('#tdp-file', `${DIR}/${f}`); await p.click('#tdp-go');
    await p.waitForFunction(() => /err/.test(document.getElementById('tdp-status').className), null, { timeout: 30000 });
    const m = await p.textContent('#tdp-status'); ok(`rejected in UI with a clear message: ${label}`, re.test(m), m);
  }
  // good file
  await p.setInputFiles('#tdp-file', `${DIR}/d01_technical.docx`); await p.click('#tdp-go');
  await p.waitForFunction(() => /ok|err/.test(document.getElementById('tdp-status').className), null, { timeout: 120000 });
  const st = await p.textContent('#tdp-status'); ok('Word file imported through the UI -> "Draft created"', /Draft created/.test(st), st);
  const href = await p.getAttribute('#tdp-status a', 'href'); const id = new URL(href, BASE).searchParams.get('post');
  await p.click('#tdp-status a');
  await p.waitForFunction(() => window.wp && wp.data && wp.data.select('core/block-editor') && wp.data.select('core/block-editor').getBlocks().length > 0, null, { timeout: 60000 });
  const inv = await p.evaluate(() => { const f = []; const w = bs => bs.forEach(x => { f.push(x); w(x.innerBlocks); }); w(wp.data.select('core/block-editor').getBlocks()); return { n: f.length, bad: f.filter(x => !x.isValid).map(x => x.name) }; });
  ok('d01 draft opens in the block editor with 0 invalid blocks', inv.bad.length === 0 && inv.n > 10, JSON.stringify(inv));
  ok('d01 is a draft, not published', (await p.evaluate(() => wp.data.select('core/editor').getCurrentPost().status)) !== 'publish');
  await p.evaluate(() => wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false));
  const dlg = p.locator('.components-modal__header button[aria-label=Close], .components-guide button[aria-label=Close]'); if (await dlg.count()) await dlg.first().click().catch(() => {});
  await p.evaluate(() => { const t = document.querySelector('.edit-post-meta-boxes-main__presenter button'); if (t && t.getAttribute('aria-expanded') === 'false') t.click(); }); await p.waitForTimeout(800);
  const box = p.locator('#tdpub'); await box.waitFor({ timeout: 20000 });
  const bt = await box.innerText();
  ok('metabox: review shows engine docx and the Word-specific flags without "p." page numbers', /docx/i.test(bt) && !/\bp\.\d/.test(bt) && /Original document/.test(bt), bt.slice(0, 500));
  ok('metabox: coverage 100%', /coverage: 100%/.test(bt), bt.slice(0, 300));
  if (SHOT) await p.screenshot({ path: `${SHOT}/docx-editor-metabox.png`, fullPage: false });
  p.once('dialog', d => d.accept()); await p.click('#tdp-publish');
  await p.waitForFunction(() => /Published as the current/.test(document.getElementById('tdp-publish-status')?.textContent || '') || !document.getElementById('tdp-publish'), null, { timeout: 30000 }).catch(() => {});
  await p.waitForTimeout(1500);
  // public page
  const pub = await ctx.newPage(); const resp = await pub.goto(`${BASE}/?p=${id}`); await pub.waitForLoadState('networkidle');
  ok('published page reachable (HTTP 200)', resp.status() === 200, String(resp.status()));
  const txt = await pub.innerText('body');
  ok('public page shows title, version, headings and Word download link', /Network Security Guidelines/.test(txt) && /2\.1/.test(txt) && /1\.1 Scope/.test(txt) && /Download the original Word document/.test(txt) && /DOCX/.test(txt), txt.slice(0, 300));
  const m = await pub.evaluate(() => ({ h1: document.querySelectorAll('h1').length, toc: !!document.querySelector('.tdpub__toc, nav[aria-label]'), table: document.querySelectorAll('table').length, lists: document.querySelectorAll('ul,ol').length }));
  ok('public page structure: exactly one h1, a table of contents, lists present', m.h1 === 1 && m.toc && m.lists >= 2, JSON.stringify(m));
  if (SHOT) await pub.screenshot({ path: `${SHOT}/docx-public.png`, fullPage: true });
  // every other Word draft (created beforehand by the caller) must open in the editor with no invalid blocks
  for (const eid of (process.env.EXTRA_IDS || '').split(',').filter(Boolean)) {
    await p.goto(`${BASE}/wp-admin/post.php?post=${eid}&action=edit`);
    await p.waitForFunction(() => window.wp && wp.data && wp.data.select('core/block-editor') && wp.data.select('core/block-editor').getBlocks().length > 0, null, { timeout: 60000 });
    const r = await p.evaluate(() => { const f = []; const w = bs => bs.forEach(x => { f.push(x); w(x.innerBlocks); }); w(wp.data.select('core/block-editor').getBlocks()); return { n: f.length, bad: f.filter(x => !x.isValid).map(x => x.name + ':' + x.clientId.slice(0, 4)) }; });
    ok(`draft #${eid} opens in editor with 0 invalid blocks`, r.bad.length === 0, JSON.stringify(r));
  }
  ok('no uncaught JS errors in the whole journey', jsErrors.length === 0, jsErrors.join(' | '));
  console.log(`RESULT pass=${pass} fail=${fail}`); await b.close(); process.exit(fail ? 1 : 0);
})();
