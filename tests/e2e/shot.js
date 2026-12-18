const { chromium } = require('playwright');
(async () => {
  const [url, out, w, h] = process.argv.slice(2);
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || '/opt/pw-browsers/chromium' }); const p = await b.newPage({ viewport: { width: +w, height: +h || 1342 } });
  await p.goto(url, { waitUntil: 'networkidle' });
  const m = await p.evaluate(() => { const r = s => { const e = document.querySelector(s); if (!e) return null; const b = e.getBoundingClientRect(); return [Math.round(b.left), Math.round(b.top + scrollY), Math.round(b.width), Math.round(b.height)]; };
    return { crumbs: r('.tdpub__crumbs'), h1: r('.tdpub__title'), meta: r('.tdpub__meta'), main: r('.tdpub__main'), side: r('.tdpub__side'), desc: r('.tdpub__desc'), table: r('.tdpub__pubtable'), toc: r('.tdpub__toc'), font: getComputedStyle(document.querySelector('.tdpub')).fontFamily }; });
  console.log(JSON.stringify(m));
  await p.screenshot({ path: out, fullPage: false });
  await b.close();
})();
