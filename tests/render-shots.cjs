// render-shots.cjs - called by render-shots.sh: one harness page (BASE), screenshots of single panels to PREFIX-*.png:
// the stack (#fc-stack, glossary open) and the About tab (.kit-about, saved as PREFIX-about.png; the README uses one).
// Page errors are printed and make the run fail.
const { chromium } = require(process.env.PLAYWRIGHT_MODULE);
const BASE = process.env.BASE, PREFIX = process.env.PREFIX;
(async () => {
  const b = await chromium.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome' });
  const p = await b.newPage({ viewport: { width: 1300, height: 900 } });
  const errs = [];
  p.on('pageerror', e => errs.push('pageerror: ' + e.message));
  p.on('console', m => { if (m.type() === 'error') errs.push('console: ' + m.text()); });
  await p.goto(BASE + '/?tab=1'); await p.waitForTimeout(500);
  // the glossary is opened only on the empty page; with a result the findings are the subject
  await p.evaluate(() => { if (!document.querySelector('.fc-when')) document.querySelectorAll('details.fc-gloss').forEach(d => { d.open = true; }); });
  await p.locator('#fc-stack').screenshot({ path: PREFIX + '.png' });
  await p.goto(BASE + '/?tab=2'); await p.waitForTimeout(800);
  await p.locator('.kit-about').first().screenshot({ path: PREFIX + '-about.png' });
  await b.close();
  if (errs.length) { console.error(errs.join('\n')); process.exit(1); }
  console.log('shot ' + PREFIX);
})().catch(e => { console.error(e); process.exit(1); });
