// RC2 browser suite: responsive + accessibility + CSS isolation on a seeded site (see seed.php).
// BASE=http://127.0.0.1:8101 SEED=seed-urls.json CSS=../../technical-document-publisher/assets/<file>.css node rc2.js
const { chromium } = require('playwright'); const AxeBuilder = require('@axe-core/playwright').default; const fs = require('fs');
const BASE = process.env.BASE, SEED = JSON.parse(fs.readFileSync(process.env.SEED, 'utf8')), OUT = process.env.OUT || 'screens-rc2'; fs.mkdirSync(OUT, { recursive: true });
const VP = { desktop: [1280, 900], tablet: [768, 1024], mobile: [375, 812], reflow320: [320, 640] };
let pass = 0, fail = 0; const ok = (n, c, d = '') => { c ? pass++ : fail++; console.log(`${c ? 'PASS' : 'FAIL'} ${n} ${c ? '' : '-- ' + d}`); };
// Seeds are produced from the CLI where WordPress may not know the web port: re-base every URL onto BASE.
for (const d of Object.values(SEED)) for (const k of ['url', 'family']) if (d[k]) d[k] = d[k].replace(/^https?:\/\/[^/]+/, BASE);
(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || '/opt/pw-browsers/chromium' });
  // ---- CSS isolation (static): every plugin selector is scoped under .tdpub
  const cssFiles = (process.env.CSS || '').split(',').filter(Boolean);
  for (const f of cssFiles) {
    const css = fs.readFileSync(f, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
    const sels = []; const split = x => { const o = []; let d = 0, c = ''; for (const ch of x) { if (ch === '(') d++; if (ch === ')') d--; if (ch === ',' && !d) { o.push(c); c = ''; } else c += ch; } o.push(c); return o; };
    css.replace(/@[a-z-]+[^{;]*\{/g, ' ').replace(/(^|[};])\s*([^{};@][^{}]*)\{/g, (_, __, sel) => { split(sel).forEach(x => sels.push(x.trim())); return ''; });
    const leaks = sels.filter(s => s && !/^\.tdpub/.test(s) && !/^\d+%$|^from$|^to$/.test(s));
    ok(`CSS isolation: every selector in ${f.split('/').pop()} is scoped to .tdpub (${sels.length} selectors)`, leaks.length === 0, leaks.slice(0, 5).join(' | '));
  }
  for (const [key, d] of Object.entries(SEED)) {
    for (const [vp, [w, h]] of Object.entries(VP)) {
      const ctx = await b.newContext({ viewport: { width: w, height: h } }); const p = await ctx.newPage(); const errs = []; p.on('pageerror', e => errs.push(e.message));
      for (const [kind, url] of [['doc', d.url], ['family', d.family]]) {
        const r = await p.goto(url, { waitUntil: 'load' }); const tag = `${key}/${kind}/${vp}`;
        ok(`${tag}: HTTP 200`, r.status() === 200, String(r.status()));
        if (kind === 'family') ok(`${tag}: the stable family URL serves the page itself (no redirect away)`, decodeURIComponent(new URL(p.url()).pathname).toLowerCase() === decodeURIComponent(new URL(url).pathname).toLowerCase(), `landed on ${p.url()}`);
        if (kind === 'doc' && vp !== 'reflow320') await p.screenshot({ path: `${OUT}/${key}-${vp}.png`, fullPage: true });
        const m = await p.evaluate(() => {
          const root = document.querySelector('.tdpub'); if (!root) return { none: true };
          const clip = [...root.querySelectorAll('*')].filter(e => { const b = e.getBoundingClientRect(); return b.width > 0 && b.right > innerWidth + 1 && !e.closest('.wp-block-table,.tdpub__tablewrap,[data-scroll]') && getComputedStyle(e).position !== 'absolute'; }).slice(0, 3).map(e => e.tagName + '.' + e.className);
          const tables = [...root.querySelectorAll('table')].map(t => { const wrap = t.closest('.wp-block-table,[data-scroll],.tdpub__tablewrap') || t.parentElement; return { th: t.querySelectorAll('th').length, capOrLabel: !!(t.querySelector('caption') || t.getAttribute('aria-label')), scrollable: getComputedStyle(wrap).overflowX !== 'visible', focusable: wrap.getAttribute('tabindex') === '0' || wrap.scrollWidth <= wrap.clientWidth + 1, wrapOverflow: wrap.scrollWidth > wrap.clientWidth + 1 }; });
          const heads = [...root.querySelectorAll('h1,h2,h3,h4,h5,h6')].map(e => +e.tagName[1]); let skip = 0; heads.forEach((l, i) => { if (i && l > heads[i - 1] + 1) skip++; });
          const imgs = [...root.querySelectorAll('img')].map(i => i.hasAttribute('alt'));
          const lang = document.documentElement.lang; const dom = root.getAttribute('lang') || (root.closest('[lang]') || {}).lang;
          return { docW: document.documentElement.scrollWidth, winW: innerWidth, clip, tables, skip, imgsNoAlt: imgs.filter(x => !x).length, lang, dom, links: [...root.querySelectorAll('a')].length, text: root.innerText.length };
        });
        if (m.none) { ok(`${tag}: template root present`, false, 'no .tdpub'); continue; }
        ok(`${tag}: no horizontal page scroll (WCAG 1.4.10 reflow)`, m.docW <= m.winW + 1, `${m.docW}>${m.winW}`);
        ok(`${tag}: nothing clipped outside viewport except scroll-wrapped tables`, m.clip.length === 0, m.clip.join(','));
        ok(`${tag}: every <img> has an alt attribute`, m.imgsNoAlt === 0, String(m.imgsNoAlt));
        for (const [i, t] of m.tables.entries()) { if (t.wrapOverflow) ok(`${tag}: overflowing table #${i} is keyboard-scrollable (focusable region)`, t.focusable, JSON.stringify(t)); }
        if (key === 'el') ok(`${tag}: Greek page declares a Greek language (document or content)`, /^el/i.test(m.lang) || /^el/i.test(m.dom || ''), `html=${m.lang} root=${m.dom}`);
        if (key === 'en') ok(`${tag}: English page declares English`, /^en/i.test(m.lang) || /^en/i.test(m.dom || ''), `html=${m.lang}`);
        const ax = await new AxeBuilder({ page: p }).include('.tdpub').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
        ok(`${tag}: axe (plugin region) WCAG 2.2 A/AA violations = 0`, ax.violations.length === 0, ax.violations.map(v => `${v.id}:${v.nodes.length}`).join(','));
        if (ax.violations.length) fs.writeFileSync(`${OUT}/axe-${key}-${kind}-${vp}.json`, JSON.stringify(ax.violations, null, 1));
      }
      ok(`${key}/${vp}: no JavaScript errors`, errs.length === 0, errs.join(' | ')); await ctx.close();
    }
  }
  // ---- keyboard traversal (desktop): every link reachable by Tab, focus ring visible, TOC link moves focus target into view
  const ctx = await b.newContext({ viewport: { width: 1280, height: 900 } }); const p = await ctx.newPage(); await p.goto(SEED.en.url, { waitUntil: 'load' });
  const n = await p.evaluate(() => document.querySelectorAll('.tdpub a[href]').length); const seen = new Set(); let noRing = 0;
  for (let i = 0; i < n + 40 && seen.size < n; i++) { await p.keyboard.press('Tab'); const s = await p.evaluate(() => { const e = document.activeElement; if (!e.closest || !e.closest('.tdpub')) return null; const cs = getComputedStyle(e); return { id: e.href || e.id, ring: cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) >= 1 || cs.boxShadow !== 'none' }; }); if (s) { seen.add(s.id); if (!s.ring) noRing++; } }
  ok(`keyboard: all ${n} links inside the template are reachable with Tab (${seen.size}/${n})`, seen.size === n, `${seen.size}/${n}`);
  ok('keyboard: every focused link has a visible focus indicator (WCAG 2.4.7)', noRing === 0, `${noRing} without`);
  // ---- no template assets on non-document pages (CSS isolation, dynamic)
  const home = await ctx.newPage(); await home.goto(BASE + '/', { waitUntil: 'load' }); const leaked = await home.evaluate(() => [...document.querySelectorAll('link[rel=stylesheet],script[src]')].map(x => x.href || x.src).filter(u => /technical-document-publisher/.test(u)));
  ok('isolation: the front page loads NO plugin CSS/JS', leaked.length === 0, leaked.join(','));
  // ---- text-spacing override (WCAG 1.4.12) must not clip or overlap
  const sp = await ctx.newPage(); await sp.goto(SEED.en.url, { waitUntil: 'load' }); await sp.addStyleTag({ content: '*{line-height:1.5!important;letter-spacing:.12em!important;word-spacing:.16em!important} p{margin-bottom:2em!important}' });
  const ov = await sp.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1); ok('WCAG 1.4.12 text-spacing override: no horizontal overflow', ov);
  // ---- 200% zoom equivalent (1.4.4): 640px CSS width at 2x
  const z = await (await b.newContext({ viewport: { width: 640, height: 900 }, deviceScaleFactor: 2 })).newPage(); await z.goto(SEED.en.url, { waitUntil: 'load' });
  ok('WCAG 1.4.4 resize to 200% (640px effective): no horizontal overflow', await z.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  // ---- prefers-reduced-motion / forced colors do not break layout
  const fc = await (await b.newContext({ viewport: { width: 1280, height: 900 }, forcedColors: 'active', reducedMotion: 'reduce' })).newPage(); await fc.goto(SEED.en.url, { waitUntil: 'load' });
  ok('forced-colors (Windows High Contrast): page renders and links keep an underline', await fc.evaluate(() => [...document.querySelectorAll('.tdpub__side a')].every(a => getComputedStyle(a).textDecorationLine === 'underline')));
  await b.close(); console.log(`\nRC2-BROWSER: ${pass} passed, ${fail} failed`); process.exit(fail ? 1 : 0);
})();
