// Pixel-compare two screenshot folders produced by vr.js. Exit 1 if any pair differs. Usage: node vrdiff.js dirA dirB [maxDiffPixelsPerImage]
const fs = require('fs'), { PNG } = require('pngjs'); const pm = require('pixelmatch');
const [A, B, tol] = [process.argv[2], process.argv[3], +(process.argv[4] || 0)]; let bad = 0, n = 0;
for (const f of fs.readdirSync(A).filter(x => x.endsWith('.png')).sort()) {
  n++; if (!fs.existsSync(`${B}/${f}`)) { console.log(`FAIL ${f}: missing in B`); bad++; continue; }
  const a = PNG.sync.read(fs.readFileSync(`${A}/${f}`)), b = PNG.sync.read(fs.readFileSync(`${B}/${f}`));
  if (a.width !== b.width || a.height !== b.height) { console.log(`FAIL ${f}: size ${a.width}x${a.height} vs ${b.width}x${b.height}`); bad++; continue; }
  const d = pm(a.data, b.data, null, a.width, a.height, { threshold: 0.1 });
  if (d > tol) { console.log(`FAIL ${f}: ${d} px differ`); bad++; } else console.log(`PASS ${f}: ${d} px differ`);
}
console.log(`VISUAL-DIFF: ${n - bad}/${n} identical`); process.exit(bad ? 1 : 0);
