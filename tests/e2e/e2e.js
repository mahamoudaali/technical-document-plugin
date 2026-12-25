// Real-browser checks: geometry vs reference, no horizontal overflow, forbidden design elements absent,
// axe-core WCAG 2.x A/AA scan, screenshots at three viewports. Run: BASE=http://127.0.0.1:8080 node e2e.js
const { chromium } = require('playwright');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const BASE = process.env.BASE || 'http://127.0.0.1:8080';
const FAM = process.env.FAMILY || 'sample-technical-guidelines-for-service-teams';
const SUP = process.env.SUPERSEDED || '/documents/sample-technical-guidelines-for-service-teams-4/';
const OUT = process.env.OUT || 'screens'; fs.mkdirSync(OUT, { recursive: true });
const VP = { desktop: [1280, 900], tablet: [768, 1024], mobile: [375, 812] };
let pass = 0, fail = 0; const log = [];
const ok = (n, c, d = '') => { (c ? pass++ : fail++); log.push(`${c ? 'PASS' : 'FAIL'} ${n} ${c ? '' : d}`); };
(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || '/opt/pw-browsers/chromium' });
  for (const [name, [w, h]] of Object.entries(VP)) {
    const ctx = await b.newContext({ viewport: { width: w, height: h } }); const p = await ctx.newPage();
    await p.goto(`${BASE}/document-family/${FAM}/`, { waitUntil: 'load' });
    await p.screenshot({ path: `${OUT}/current-${name}.png`, fullPage: true });
    const m = await p.evaluate(() => {
      const q = s => document.querySelector(s), r = e => { if (!e) return null; const b = e.getBoundingClientRect(); return { l: b.left, t: b.top + scrollY, w: b.width, h: b.height }; };
      const root = q('.tdpub'); const all = [...root.querySelectorAll('*')];
      const shadows = all.filter(e => getComputedStyle(e).boxShadow !== 'none').length;
      const pos = all.filter(e => ['fixed', 'sticky'].includes(getComputedStyle(e).position)).length;
      const order = [...root.querySelectorAll('.tdpub__crumbs,.tdpub__title,.tdpub__meta,.tdpub__desc,.tdpub__pubtable,.tdpub__toc,.tdpub__body,.tdpub__download,.tdpub__side')].map(e => e.className.split(' ')[0].replace('tdpub__', '')).map((c, i, a) => c);
      const tops = ['crumbs','title','meta','desc','pubtable','toc','body','download'].map(c => { const e = q('.tdpub__' + c); return e ? e.getBoundingClientRect().top + scrollY : null; });
      return { docW: document.documentElement.scrollWidth, winW: innerWidth, main: r(q('.tdpub__main')), side: r(q('.tdpub__side')), h1: r(q('.tdpub__title')),
        shadows, pos, tocDetails: !!q('.tdpub__toc details'), showAll: /show all subsections/i.test(root.innerText), cards: !!q('[class*="card"]'), svgIcons: root.querySelectorAll('svg').length,
        h1count: document.querySelectorAll('h1').length, tops, h1size: getComputedStyle(q('.tdpub__title')).fontSize, bodysize: getComputedStyle(q('.tdpub__body p')).fontSize,
        sideLinksUnderlined: [...root.querySelectorAll('.tdpub__side a')].every(a => getComputedStyle(a).textDecorationLine === 'underline'), sideLinks: root.querySelectorAll('.tdpub__side a').length,
        sideHeading: (q('.tdpub__side h2,.tdpub__side h3')||{}).innerText, relevant: /relevant content/i.test(root.innerText) };
    });
    ok(`${name}: no horizontal overflow`, m.docW <= m.winW, `${m.docW}>${m.winW}`);
    ok(`${name}: no shadows/fixed/sticky/cards/show-all`, !m.shadows && !m.pos && !m.cards && !m.showAll, JSON.stringify([m.shadows, m.pos, m.cards, m.showAll]));
    ok(`${name}: exactly one h1`, m.h1count === 1);
    ok(`${name}: template order monotonic`, m.tops.every((t, i, a) => t !== null && (i === 0 || t >= a[i - 1])), JSON.stringify(m.tops));
    ok(`${name}: no "Relevant content"`, !m.relevant);
    ok(`${name}: version-history links underlined`, m.sideLinksUnderlined);
    if (name === 'desktop') {
      ok('desktop: container 940 (main 616, side 292)', Math.abs(m.main.w - 616) <= 2 && Math.abs(m.side.w - 292) <= 2, JSON.stringify([m.main, m.side]));
      ok('desktop: gap 32', Math.abs(m.side.l - (m.main.l + m.main.w) - 32) <= 2);
      ok('desktop: H1 44px, body 20px', m.h1size === '44px' && m.bodysize === '20px', m.h1size + ' ' + m.bodysize);
      ok('desktop: container centred', Math.abs(m.main.l - 170) <= 2, String(m.main.l));
    } else ok(`${name}: sidebar stacks below main`, m.side.t >= m.main.t + m.main.h - 2 || m.side.l <= m.main.l + 2, JSON.stringify([m.main, m.side]));
    const ax = await new AxeBuilder({ page: p }).include('.tdpub').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    ok(`${name}: axe WCAG A/AA violations = 0`, ax.violations.length === 0, ax.violations.map(v => v.id + ':' + v.nodes.length).join(','));
    if (ax.violations.length) fs.writeFileSync(`${OUT}/axe-${name}.json`, JSON.stringify(ax.violations, null, 1));
    // keyboard: first Tab reaches a focusable thing with visible focus
    await p.keyboard.press('Tab'); const foc = await p.evaluate(() => { const e = document.activeElement; const cs = getComputedStyle(e); return e && e !== document.body && (cs.outlineStyle !== 'none' || cs.boxShadow !== 'none'); });
    ok(`${name}: focus indicator visible on first Tab`, foc);
    if (name === 'desktop') { // TOC anchors work
      const href = await p.$eval('.tdpub__toc a', a => a.getAttribute('href')); await p.click('.tdpub__toc a'); const hit = await p.evaluate(h => !!document.getElementById(h.slice(1)), href); ok('desktop: TOC link target exists', hit, href);
      if (SUP === '/') { await p.close(); continue; }
      const s = await p.goto(`${BASE}${SUP}`, { waitUntil: 'load' }); await p.screenshot({ path: `${OUT}/superseded-desktop.png` });
      ok('superseded page: 200 + notice linking to current', s.status() === 200 && await p.locator('.tdpub-superseded a, .tdpub__notice a').count() > 0);
    }
    await p.close();
  }
  await b.close();
  fs.writeFileSync(`${OUT}/e2e-results.txt`, log.join('\n') + `\nRESULT pass=${pass} fail=${fail}\n`);
  console.log(log.join('\n') + `\nRESULT pass=${pass} fail=${fail}`);
})();
