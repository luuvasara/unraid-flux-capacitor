// shot.cjs - the background history block (Disk Talkers per disk, spin-down off): single-panel screenshots of the background history block, its text,
// and an axe run per shot. Env: PWM (playwright module), AXE (axe.min.js path), OUT, JOBS (JSON list of
// [name, baseUrl, style, scenario, width]). The page is shot exactly as served: nothing is removed or hidden.
const {chromium} = require(process.env.PWM);
const fs = require('fs');
const axe = fs.readFileSync(process.env.AXE, 'utf8');
const out = process.env.OUT; fs.mkdirSync(out, {recursive: true});
const jobs = JSON.parse(process.env.JOBS);
(async () => {
  const b = await chromium.launch();
  const sum = [];
  for (const [name, base, style, sc, width, tip] of jobs) {
    const c = await b.newContext({viewport: {width, height: 900}, deviceScaleFactor: 1});
    const p = await c.newPage(); const errs = [];
    p.on('pageerror', e => errs.push('pageerror: ' + e.message)); p.on('console', m => { if (m.type() === 'error') errs.push('console: ' + m.text()); });
    const r = await p.goto(`${base}/?style=${style}&sc=${sc}`); await p.waitForTimeout(400);
    const sec = p.locator('section.fc-hist');
    if (tip) {   // a term opened by keyboard: focus its button, Enter
      const t = p.locator(`section.fc-hist button.fc-term[data-term="${tip}"]`).first();
      await t.focus(); await p.keyboard.press('Enter'); await p.waitForTimeout(300);
      const tb = await t.boundingBox(); const ob = await p.locator('.fc-tip:popover-open').boundingBox();
      if (tb && ob) { const x = Math.max(0, Math.min(tb.x, ob.x) - 16), y = Math.max(0, Math.min(tb.y, ob.y) - 16);
        await p.screenshot({path: `${out}/${name}.png`, clip: {x, y, width: Math.min(width - x, Math.max(tb.x + tb.width, ob.x + ob.width) - x + 32), height: Math.max(tb.y + tb.height, ob.y + ob.height) - y + 32}}); }
      sum.push({name, http: r.status(), tipOpen: !!ob, errors: errs}); await c.close(); continue;
    }
    await sec.screenshot({path: `${out}/${name}.png`});
    // where the parts that changed are, for the annotated copies on the review page (first match of each)
    fs.writeFileSync(`${out}/${name}-parts.json`, JSON.stringify(await sec.evaluate(e => { const o = e.getBoundingClientRect(); const r = {};
      for (const [k, q] of Object.entries({sd: '.fc-sd', status: 'p.fc-dt', lead: 'p.fc-dt-lead', who: '.fc-dt-who:not(.fc-muted)', cellA: '.fc-dtw:not(.fc-muted)', woke: '.fc-dtw-r', off: '.fc-hv-off', wait: '.fc-hv-wait', row: 'tbody tr:nth-child(2)'})) {
        const x = e.querySelector(q); if (x) { const b = x.getBoundingClientRect(); r[k] = {x: b.x - o.x, y: b.y - o.y, w: b.width, h: b.height}; } }
      return r; })));
    // shaded cells: where they are in the shot and their text colour, so their contrast can be measured on the pixels
    fs.writeFileSync(`${out}/${name}-cells.json`, JSON.stringify(await sec.evaluate(e => { const o = e.getBoundingClientRect();
      return [...e.querySelectorAll('td.fc-dtm-c')].map(t => { const r = t.getBoundingClientRect(); return {x: r.x - o.x, y: r.y - o.y, w: r.width, h: r.height, color: getComputedStyle(t).color, text: t.innerText}; }); })));
    fs.writeFileSync(`${out}/${name}.txt`, await sec.innerText());
    await p.addScriptTag({content: axe});
    const res = await p.evaluate(async () => await axe.run(document.querySelector('#fc-stack'), {runOnly: {type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']}, rules: {'target-size': {enabled: true}}}));
    fs.writeFileSync(`${out}/${name}-axe.json`, JSON.stringify({violations: res.violations, incomplete: res.incomplete.map(i => ({id: i.id, n: i.nodes.length}))}, null, 1));
    const hs = await sec.evaluate(e => ({w: e.scrollWidth, cw: e.clientWidth, doc: document.documentElement.scrollWidth}));
    sum.push({name, http: r.status(), violations: res.violations.map(v => `${v.id} (${v.impact}) x${v.nodes.length}`), incomplete: res.incomplete.map(i => i.id), sectionScroll: hs, errors: errs});
    await c.close();
  }
  fs.writeFileSync(`${out}/summary.json`, JSON.stringify(sum, null, 1));
  await b.close();
})();
