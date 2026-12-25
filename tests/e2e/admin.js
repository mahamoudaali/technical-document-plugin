// Admin UI journey in a real browser: import (valid + invalid), editor validity, metabox publish, settings page, PHP notices.
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8080', GOOD = process.env.GOOD_PDF, BAD = process.env.BAD_PDF;
let pass = 0, fail = 0; const ok = (n, c, d = '') => { c ? pass++ : fail++; console.log(`${c ? 'PASS' : 'FAIL'} ${n} ${c ? '' : d}`); };
const phpErr = t => /(Warning|Notice|Deprecated|Fatal error|Parse error):/.test(t);
(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || '/opt/pw-browsers/chromium' });
  const p = await (await b.newContext({ viewport: { width: 1400, height: 900 } })).newPage();
  const jsErrors = []; p.on('pageerror', e => jsErrors.push(e.message));
  await p.goto(`${BASE}/wp-login.php`); await p.fill('#user_login', 'admin'); await p.fill('#user_pass', (process.env.ADMIN_PASS || 'admin-pass-123')); await p.click('#wp-submit'); await p.waitForURL(/wp-admin/);
  // settings page
  await p.goto(`${BASE}/wp-admin/options-general.php?page=tdpub-settings`);
  ok('settings page renders without PHP notices', (await p.locator('h1').count()) > 0 && !phpErr(await p.content()));
  ok('settings: every input has an associated label', await p.evaluate(() => [...document.querySelectorAll('.tdpub-admin input:not([type=hidden]):not([type=submit]),.wrap form select')].filter(e => e.closest('form[action="options.php"]')).every(e => e.id && document.querySelector(`label[for="${e.id}"]`))));
  // import page: invalid first
  await p.goto(`${BASE}/wp-admin/edit.php?post_type=document&page=tdpub-import`);
  ok('import page renders without PHP notices', (await p.locator('#tdpub-import').count()) === 1 && !phpErr(await p.content()));
  await p.click('#tdp-go'); ok('no file -> asks to choose a Word or PDF file', /Choose a Word or PDF/.test(await p.textContent('#tdp-status')));
  await p.setInputFiles('#tdp-file', BAD); await p.click('#tdp-go');
  await p.waitForFunction(() => /err/.test(document.getElementById('tdp-status').className), null, { timeout: 30000 });
  ok('invalid file rejected with message in UI', (await p.textContent('#tdp-status')).length > 5, await p.textContent('#tdp-status'));
  // valid import
  await p.setInputFiles('#tdp-file', GOOD); await p.click('#tdp-go');
  await p.waitForFunction(() => /ok|err/.test(document.getElementById('tdp-status').className), null, { timeout: 120000 });
  const st = await p.textContent('#tdp-status'); ok('valid PDF imported via UI', /A draft was created/.test(st), st);
  const href = await p.getAttribute('#tdp-status a', 'href'); await p.click('#tdp-status a');
  await p.waitForFunction(() => window.wp && wp.data && wp.data.select('core/block-editor') && wp.data.select('core/block-editor').getBlocks().length > 0, null, { timeout: 60000 });
  const inv = await p.evaluate(() => { const f = []; const w = bs => bs.forEach(x => { f.push(x); w(x.innerBlocks); }); w(wp.data.select('core/block-editor').getBlocks()); return f.filter(x => !x.isValid).length; });
  ok('imported draft opens in editor with 0 invalid blocks', inv === 0, String(inv));
  const status = await p.evaluate(() => wp.data.select('core/editor').getCurrentPost().status); ok('imported document is not published', status !== 'publish', status);
  // metabox + publish
  await p.evaluate(() => wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false));
  const dlg = p.locator('.components-modal__header button[aria-label=Close], .components-guide button[aria-label=Close]'); if (await dlg.count()) await dlg.first().click().catch(() => {});
  await p.evaluate(() => { const t = document.querySelector('.edit-post-meta-boxes-main__presenter button'); if (t.getAttribute('aria-expanded') === 'false') t.click(); }); await p.waitForTimeout(800);
  const box = p.locator('#tdpub'); await box.waitFor({ timeout: 20000 }); ok('metabox present with review section', /Conversion review/.test(await box.innerText()));
  await p.click('#tdp-publish'); ok('PDF: publishing without confirmed headings is refused and the box gets focus', /compare the headings/.test(await p.textContent('#tdp-publish-status')) && await p.evaluate(() => document.activeElement.id === 'tdp-headings'));
  await p.check('#tdp-headings');
  p.once('dialog', d => d.accept()); await p.click('#tdp-publish');
  await p.waitForFunction(() => /Published as the current/.test(document.getElementById('tdp-publish-status')?.textContent || '') || !document.getElementById('tdp-publish'), null, { timeout: 30000 }).catch(() => {});
  await p.waitForTimeout(1500);
  const id = new URL(href, BASE).searchParams.get('post');
  const r = await p.request.get(`${BASE}/?p=${id}`); ok('published version reachable publicly', r.status() === 200, String(r.status()));
  await p.goto(`${BASE}/wp-admin/post.php?post=${id}&action=edit`); await p.evaluate(() => wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false)); await p.waitForTimeout(500);
  ok('metabox shows current after publish (button gone)', (await p.locator('#tdp-publish').count()) === 0);
  // REST authorisation over real HTTP
  const rest = `${BASE}/?rest_route=/tdpub/v1/imports/1`; const anon = await (await b.newContext()).request.get(rest);
  ok('REST: anonymous request denied (401/403)', [401, 403].includes(anon.status()), String(anon.status()));
  const noNonce = await p.request.get(rest); ok('REST: logged-in cookie WITHOUT nonce denied', [401, 403].includes(noNonce.status()), String(noNonce.status()));
  const nonce = await p.evaluate(() => window.TDPUB && TDPUB.nonce); await p.goto(`${BASE}/wp-admin/edit.php?post_type=document&page=tdpub-import`);
  const n2 = await p.evaluate(() => TDPUB.nonce); const withN = await p.request.get(rest, { headers: { 'X-WP-Nonce': n2 } });
  ok('REST: cookie + valid nonce reaches the handler (200/404, not auth error)', [200, 404].includes(withN.status()), String(withN.status()));
  ok('no uncaught JS errors in admin journey', jsErrors.length === 0, jsErrors.join(' | '));
  console.log(`RESULT pass=${pass} fail=${fail}`); await b.close();
})();
