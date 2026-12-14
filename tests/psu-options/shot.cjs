// shot.cjs - the power supply form: single-panel screenshots (the form opened, as served) and an axe run per shot.
// Env: PWM (playwright module), AXE (axe.min.js path), OUT, JOBS (JSON list of [name, baseUrl, cfg, width, typed]); typed = text put in
// "or your own table" before pressing Save (the page's own message is then in the shot).
const {chromium} = require(process.env.PWM);
const fs = require('fs');
const axe = fs.readFileSync(process.env.AXE, 'utf8');
const out = process.env.OUT; fs.mkdirSync(out, {recursive: true});
(async () => {
  const b = await chromium.launch(); const sum = [];
  for (const [name, base, cfg, width, typed, disks] of JSON.parse(process.env.JOBS)) {
    const c = await b.newContext({viewport: {width, height: 900}, deviceScaleFactor: 1});
    const p = await c.newPage(); const errs = [];
    p.on('pageerror', e => errs.push('pageerror: ' + e.message)); p.on('console', m => { if (m.type() === 'error') errs.push('console: ' + m.text()); });
    const r = await p.goto(disks ? `${base}/?tab=2&wm=${cfg}` : `${base}/?cfg=${cfg}`); await p.waitForTimeout(300);
    if (!disks) await p.evaluate(() => { document.querySelector('details.fc-refine').open = true; });
    if (typed) { await p.fill('#fc-psu-curve', typed); await p.click('#fc-psu-save'); await p.waitForTimeout(600); }
    const sec = disks ? p.locator('section.fc-hist') : p.locator('details.fc-refine').first();
    await sec.screenshot({path: `${out}/${name}.png`});
    fs.writeFileSync(`${out}/${name}.txt`, await sec.innerText());
    await p.addScriptTag({content: axe});
    const res = await p.evaluate(async (disks) => await axe.run(document.querySelector(disks ? 'section.fc-hist' : 'details.fc-refine'), {runOnly: {type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']}}), disks);
    const hs = await p.evaluate(() => ({doc: document.documentElement.scrollWidth, win: window.innerWidth}));
    sum.push({name, http: r.status(), violations: res.violations.map(v => `${v.id} (${v.impact}) x${v.nodes.length}`), incomplete: res.incomplete.map(i => i.id), pageWidth: hs, errors: errs});
    await c.close();
  }
  fs.writeFileSync(`${out}/summary.json`, JSON.stringify(sum, null, 1));
  await b.close();
})();
