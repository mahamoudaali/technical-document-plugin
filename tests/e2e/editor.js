// Loads generated documents in the real block editor and asks it whether any block fails validation.
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8080';
const IDS = (process.env.IDS || '101,91,87,83').split(',');
(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || '/opt/pw-browsers/chromium' });
  const ctx = await b.newContext({ viewport: { width: 1400, height: 900 } }); const p = await ctx.newPage();
  await p.goto(`${BASE}/wp-login.php`); await p.fill('#user_login', 'admin'); await p.fill('#user_pass', (process.env.ADMIN_PASS || 'admin-pass-123')); await p.click('#wp-submit'); await p.waitForURL(/wp-admin/);
  let bad = 0, total = 0;
  for (const id of IDS) {
    await p.goto(`${BASE}/wp-admin/post.php?post=${id}&action=edit`, { waitUntil: 'load' });
    await p.waitForFunction(() => window.wp && wp.data && wp.data.select('core/block-editor') && wp.data.select('core/block-editor').getBlocks().length > 0, null, { timeout: 60000 });
    await p.waitForTimeout(1500);
    const r = await p.evaluate(() => { const flat = []; const walk = bs => bs.forEach(x => { flat.push(x); walk(x.innerBlocks); }); walk(wp.data.select('core/block-editor').getBlocks());
      const invalid = flat.filter(x => !x.isValid); const types = {}; flat.forEach(x => types[x.name] = (types[x.name] || 0) + 1);
      return { n: flat.length, invalid: invalid.map(x => x.name + ' :: ' + (x.originalContent || '').slice(0, 120)), freeform: flat.filter(x => x.name === 'core/freeform' || x.name === 'core/missing').length, types }; });
    total += r.n; bad += r.invalid.length + r.freeform;
    console.log(`post ${id}: blocks=${r.n} invalid=${r.invalid.length} freeform/missing=${r.freeform}`, JSON.stringify(r.types)); r.invalid.forEach(i => console.log('  INVALID', i));
  }
  console.log(`RESULT blocks=${total} problems=${bad}`); await b.close();
})();
