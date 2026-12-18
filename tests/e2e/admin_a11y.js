// RC2 admin-side checks: System Health page, settings, import page: axe (WCAG 2.2 A/AA), no PHP notices, status not conveyed by colour alone,
// sanitised report download (valid JSON, no secrets), keyboard reachability. BASE=... ADMIN_PASS=... node admin_a11y.js
const { chromium } = require('playwright'); const AxeBuilder = require('@axe-core/playwright').default;
const BASE = process.env.BASE; let pass = 0, fail = 0; const ok = (n, c, d = '') => { c ? pass++ : fail++; console.log(`${c ? 'PASS' : 'FAIL'} ${n} ${c ? '' : '-- ' + d}`); };
(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || '/opt/pw-browsers/chromium' });
  const ctx = await b.newContext({ viewport: { width: 1280, height: 900 }, acceptDownloads: true }); const p = await ctx.newPage();
  await p.goto(`${BASE}/wp-login.php`); await p.fill('#user_login', 'admin'); await p.fill('#user_pass', process.env.ADMIN_PASS); await p.click('#wp-submit'); await p.waitForURL(/wp-admin/);
  for (const [name, path] of [['System Health', 'options-general.php?page=tdpub-health'], ['Settings', 'options-general.php?page=tdpub-settings'], ['Import', 'admin.php?page=tdpub-import']]) {
    const r = await p.goto(`${BASE}/wp-admin/${path}`, { waitUntil: 'load' }); const body = await p.content();
    ok(`${name}: page loads (HTTP ${r.status()})`, r.status() === 200);
    ok(`${name}: no PHP warnings/notices/fatal in output`, !/(Warning|Notice|Deprecated|Fatal error):/.test(await p.innerText('body')));
    // WordPress core's own "please update" nag (shown on deliberately older WP test installs) is core chrome, not plugin output; it is excluded and recorded as a core finding.
    const ax = await new AxeBuilder({ page: p }).include('#wpbody-content').exclude('.update-nag').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    ok(`${name}: axe WCAG 2.2 A/AA violations = 0`, ax.violations.length === 0, ax.violations.map(v => `${v.id}:${v.nodes.length}(${v.nodes[0].target})`).join(' '));
    if (name === 'System Health') {
      const t = await p.evaluate(() => { const rows = [...document.querySelectorAll('#wpbody-content table tbody tr')]; return { rows: rows.length, labelled: rows.filter(r => /PASS|WARNING|FAIL|UNVERIFIED/.test(r.innerText)).length, heads: document.querySelectorAll('#wpbody-content table th[scope=col],#wpbody-content table thead th').length }; });
      ok(`Health: ${t.rows} check rows, each carries a TEXT status (not colour alone)`, t.rows > 10 && t.labelled === t.rows, JSON.stringify(t));
      ok('Health: table has column headers', t.heads >= 3);
      const [dl] = await Promise.all([p.waitForEvent('download', { timeout: 20000 }).catch(() => null), p.click('a:has-text("Download"),button:has-text("Download")').catch(() => null)]);
      if (dl) { const fs = require('fs'); const path = await dl.path(); const txt = fs.readFileSync(path, 'utf8'); let j = null; try { j = JSON.parse(txt); } catch (e) {}
        ok('Health: sanitised report downloads as valid JSON', !!j); ok('Health: report contains no secret/password/cookie/nonce material', !/secret|password|nonce|cookie|ABSPATH|\/home\/|\/tmp\//i.test(txt.replace(/"secret_set"[^,]*,?/g, '')), (txt.match(/secret|password|nonce|cookie|\/home\/|\/tmp\//ig) || []).slice(0, 5).join(','));
      } else ok('Health: report download link works', false, 'no download event');
    }
    // keyboard: Tab through the page content; every focused element inside has a visible indicator
    await p.evaluate(() => { const w = document.querySelector('#wpbody-content'); w.setAttribute('tabindex', '-1'); w.focus(); }); let bad = 0, n = 0;
    for (let i = 0; i < 40; i++) { await p.keyboard.press('Tab'); const s = await p.evaluate(() => { const e = document.activeElement; if (!e || !e.closest('#wpbody-content')) return null; const cs = getComputedStyle(e); return cs.outlineStyle !== 'none' || cs.boxShadow !== 'none' || cs.borderBottomStyle !== 'none'; }); if (s !== null) { n++; if (!s) bad++; } }
    ok(`${name}: ${n} focusable controls reached by Tab, all with a visible focus style`, n > 0 && bad === 0, `${bad} without`);
  }
  await b.close(); console.log(`\nADMIN-A11Y: ${pass} passed, ${fail} failed`); process.exit(fail ? 1 : 0);
})();
