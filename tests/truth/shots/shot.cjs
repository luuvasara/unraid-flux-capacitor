// shot.cjs - the truth-audit views: single-panel screenshots of the parts the audit named, every row and <details> opened, and an
// axe run over the view. Env: PWM (playwright module), AXE (axe.min.js path), OUT, JOBS (JSON list of [name, baseUrl, view, width]).
const {chromium} = require(process.env.PWM);
const fs = require('fs');
const axe = fs.readFileSync(process.env.AXE, 'utf8');
const out = process.env.OUT; fs.mkdirSync(out, {recursive: true});
// view -> [part name, CSS selector or text the panel holds]
const PARTS = {
  stack: [['wakers', 'tbody[data-rule="waker-torrent"]'], ['pool', 'tbody[data-rule^="empty-pool"]'], ['notes', 'details.fe-more:has-text("Reading the numbers right")'],
          ['per-disk', 'details.fc-econ'], ['slots', 'details.fc-slots']],
  history: [['history', 'section.fc-hist']],
};
(async () => {
  const b = await chromium.launch(); const sum = [];
  for (const [name, base, view, width] of JSON.parse(process.env.JOBS)) {
    const c = await b.newContext({viewport: {width, height: 900}, deviceScaleFactor: 1});
    const p = await c.newPage(); const errs = [];
    p.on('pageerror', e => errs.push('pageerror: ' + e.message)); p.on('console', m => { if (m.type() === 'error') errs.push('console: ' + m.text()); });
    const r = await p.goto(`${base}/?v=${view}`); await p.waitForTimeout(300);
    await p.evaluate(() => { document.querySelectorAll('details').forEach(d => { d.open = true; }); document.querySelectorAll('tr.fe-det').forEach(t => { t.hidden = false; }); });
    const shots = {};
    for (const [part, sel] of PARTS[view]) {
      const loc = p.locator(sel).first();
      if (await loc.count() === 0) { shots[part] = 'absent'; fs.writeFileSync(`${out}/${name}-page.html`, await p.content()); continue; }
      await loc.screenshot({path: `${out}/${name}-${part}.png`});
      fs.writeFileSync(`${out}/${name}-${part}.txt`, await loc.innerText());
      shots[part] = 'shot';
    }
    await p.addScriptTag({content: axe});
    const res = await p.evaluate(async () => await axe.run(document.querySelector('#fc-stack') || document.querySelector('.fc-hist') || document, {runOnly: {type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']}}));
    const hs = await p.evaluate(() => ({doc: document.documentElement.scrollWidth, win: window.innerWidth}));
    sum.push({name, http: r.status(), shots, violations: res.violations.map(v => `${v.id} (${v.impact}) x${v.nodes.length}`), pageWidth: hs, errors: errs});
    await c.close();
  }
  fs.writeFileSync(`${out}/summary.json`, JSON.stringify(sum, null, 1));
  await b.close();
})();
