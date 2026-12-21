const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');
const fs = require('node:fs');
(async () => {
  const browser = await chromium.launch({channel:'chrome', headless:true});
  try {
    const page = await browser.newPage();
    await page.route('**/*', route => route.abort());
    for (const edition of ['en', 'el', 'old']) {
      const html = fs.readFileSync(process.env.RUNNER_TEMP + '/document-' + edition + '.html', 'utf8');
      await page.setContent(html.replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, ''));
      await page.addStyleTag({path:'technical-document-publisher/assets/css/frontend.css'});
      await page.addScriptTag({path:require.resolve('axe-core/axe.min.js')});
      assert.equal(await page.locator('main h1').count(), 1);
      assert.equal(await page.locator('main').getAttribute('lang'), edition === 'el' ? 'el' : 'en');
      for (const width of [320, 768, 1366]) {
        await page.setViewportSize({width,height:900});
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), edition+' overflow '+width);
        const issues = await page.evaluate(async () => (await axe.run(document.querySelector('main'), {
          runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21a','wcag21aa']}
        })).violations.map(v=>[v.id,v.nodes.map(n=>n.target)]));
        assert.deepEqual(issues, [], edition+' '+width+' '+JSON.stringify(issues));
        await page.screenshot({path:process.env.RUNNER_TEMP+'/document-'+edition+'-'+width+'.png', fullPage:true});
      }
    }
  } finally { await browser.close(); }
})().catch(err=>{console.error(err); process.exitCode=1;});
