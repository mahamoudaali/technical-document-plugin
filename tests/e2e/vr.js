// Screenshot a list of URLs at desktop/tablet/mobile. Usage: URLS="http://a http://b" OUT=dir node vr.js
const { chromium } = require('playwright'); const fs = require('fs');
const OUT = process.env.OUT; fs.mkdirSync(OUT, { recursive: true });
const VP = { desktop: [1280, 900], tablet: [768, 1024], mobile: [375, 812] };
(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || '/opt/pw-browsers/chromium' });
  const urls = (process.env.URLS || '').split(/\s+/).filter(Boolean); let n = 0;
  for (const [vp, [w, h]] of Object.entries(VP)) {
    const ctx = await b.newContext({ viewport: { width: w, height: h }, reducedMotion: 'reduce' }); const p = await ctx.newPage();
    for (let i = 0; i < urls.length; i++) {
      await p.goto(urls[i], { waitUntil: 'load' });
      await p.addStyleTag({ content: '*{animation:none!important;transition:none!important;caret-color:transparent!important}' });
      // Compared set: the element the plugin owns. Informational set (full/): the whole page including theme chrome.
      fs.mkdirSync(`${OUT}/full`, { recursive: true }); await p.screenshot({ path: `${OUT}/full/p${i}-${vp}.png`, fullPage: true });
      const el = p.locator(process.env.ELEMENT || '.tdpub').first();
      if (await el.count()) await el.screenshot({ path: `${OUT}/p${i}-${vp}.png` }); else await p.screenshot({ path: `${OUT}/p${i}-${vp}.png`, fullPage: true });
      n++;
    }
    await ctx.close();
  }
  await b.close(); console.log(`captured ${n} screenshots in ${OUT}`);
})();
