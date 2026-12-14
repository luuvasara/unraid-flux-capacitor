// shot.cjs - the finding of the AS6706T's ASM1166 (01:00.0) with its row opened, plus an axe run over the view.
// Env: PWM (playwright module), AXE (axe.min.js path), OUT, JOBS (JSON list of [name, baseUrl, width]), CAP_BEFORE, CAP_AFTER.
const {chromium} = require(process.env.PWM);
const fs = require('fs');
const axe = fs.readFileSync(process.env.AXE, 'utf8');
const out = process.env.OUT; fs.mkdirSync(out, {recursive: true});
const SEL = 'tbody[data-rule="sata-card-no-l1"], tbody[data-rule="sata-onboard-no-l1"], tbody[data-rule="sata-onboard-no-l1-current"]';
// captions over the pair (CAP_BEFORE / CAP_AFTER, plain text; the 2026.12.12b pair's wording by default)
const esc = t => String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const CAP_B = esc(process.env.CAP_BEFORE || '(2026.12.12a): "add-on SATA controller"; disable it, move the disks, "ASM1166 firmware update"');
const CAP_A = esc(process.env.CAP_AFTER || '(2026.12.12b): "on-board"; the maker\'s update route, no move or replacement');
(async () => {
  const b = await chromium.launch(); const sum = [];
  for (const [name, base, width] of JSON.parse(process.env.JOBS)) {
    const c = await b.newContext({viewport: {width, height: 900}, deviceScaleFactor: 1});
    const p = await c.newPage(); const errs = [];
    p.on('pageerror', e => errs.push('pageerror: ' + e.message)); p.on('console', m => { if (m.type() === 'error') errs.push('console: ' + m.text()); });
    const r = await p.goto(`${base}/`); await p.waitForTimeout(300);
    await p.evaluate(() => { document.querySelectorAll('details').forEach(d => { d.open = true; }); document.querySelectorAll('tr.fe-det').forEach(t => { t.hidden = false; }); });
    const loc = p.locator(SEL).first(); let shot = 'absent';
    if (await loc.count() > 0) {
      if (width >= 800) await loc.screenshot({path: `${out}/${name}-finding.png`});
      else {   // narrow layout: the rows stack as blocks and overflow the tbody's own box, so clip the page to the union of its parts
        const r = await loc.evaluate(el => { const t = el.getBoundingClientRect(); let bottom = t.bottom;
          el.querySelectorAll('*').forEach(d => { const b = d.getBoundingClientRect(); if (b.height > 0) bottom = Math.max(bottom, b.bottom); });
          return {y: t.top + window.scrollY, h: bottom - t.top}; });
        await p.screenshot({path: `${out}/${name}-finding.png`, fullPage: true, clip: {x: 0, y: r.y, width, height: Math.ceil(r.h)}});
      }
      fs.writeFileSync(`${out}/${name}-finding.txt`, await loc.innerText()); shot = 'shot';
    } else fs.writeFileSync(`${out}/${name}-page.html`, await p.content());
    await p.addScriptTag({content: axe});
    const res = await p.evaluate(async () => await axe.run(document.querySelector('#fc-stack') || document, {runOnly: {type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']}}));
    const hs = await p.evaluate(() => ({doc: document.documentElement.scrollWidth, win: window.innerWidth}));
    sum.push({name, http: r.status(), shot, violations: res.violations.map(v => `${v.id} (${v.impact}) x${v.nodes.length}`), pageWidth: hs, errors: errs});
    await c.close();
  }
  fs.writeFileSync(`${out}/summary.json`, JSON.stringify(sum, null, 1));
  // the before/after pair per width, side by side with a caption over each (one picture to compare)
  for (const w of [1300, 390]) {
    const img = n => fs.existsSync(`${out}/${n}-${w}-finding.png`) ? 'data:image/png;base64,' + fs.readFileSync(`${out}/${n}-${w}-finding.png`).toString('base64') : '';
    if (!img('before') || !img('after')) continue;
    const c = await b.newContext({viewport: {width: 2 * w + 60, height: 600}, deviceScaleFactor: 1}); const p = await c.newPage();
    await p.setContent(`<body style="margin:0;background:#1c1b1b;color:#f2f2f2;font:16px sans-serif"><div style="display:flex;gap:20px;padding:20px;align-items:flex-start">
      <figure style="margin:0;width:${w}px"><figcaption style="margin-bottom:8px"><b>Before</b> ${CAP_B}</figcaption><img src="${img('before')}"></figure>
      <figure style="margin:0;width:${w}px"><figcaption style="margin-bottom:8px"><b>After</b> ${CAP_A}</figcaption><img src="${img('after')}"></figure></div></body>`);
    await p.screenshot({path: `${out}/pair-${w}.png`, fullPage: true}); await c.close();
  }
  await b.close();
})();
