// usage: node fc-shot.js <outdir> <prefix> [run|auto|plugins|tips|links|axe|layout|history] [psu]
// Test VM only. Logs in, opens Settings > Flux Capacitor; with "run" starts a 10 s check and waits for the reload.
// Saves single-panel screenshots of the stack tab (#fc-stack, glossary open) and the About tab (.kit-about), the page
// text, and page errors. With "psu" it also saves the optional PSU form (model below) and records the reply.
const {chromium}=require(process.env.PWM);
const fs=require('fs');const B=process.env.B;
const pw=fs.readFileSync(process.env.PWFILE,'utf8').trim();
const [out,prefix,run,psu]=process.argv.slice(2); fs.mkdirSync(out,{recursive:true});
(async()=>{const b=await chromium.launch();
const c=await b.newContext({viewport:{width:1500,height:1000}});
const p=await c.newPage(); const errs=[];
p.on('pageerror',e=>errs.push('pageerror: '+e.message)); p.on('console',m=>{if(m.type()==='error')errs.push('console: '+m.text())});
p.on('response',async r=>{if(r.url().includes('/plugins/unraid-flux-capacitor/include/')){let t='';try{t=(await r.text()).slice(0,300)}catch(e){t='(no body: '+e.message+')'}errs.push('XHR '+r.status()+' '+r.url().split('/').pop()+' '+t)}});
p.on('requestfailed',r=>errs.push('REQFAILED '+r.url()+' '+(r.failure()||{}).errorText));
p.on('dialog',async d=>{errs.push('DIALOG '+d.message()); await d.dismiss();});
await p.goto(B+'/login');await p.fill('input[name=username]','root');await p.fill('input[name=password]',pw);await p.click('button[type=submit]');await p.waitForTimeout(2000);
await p.goto(B+'/Settings/FluxCapacitor'); await p.waitForTimeout(3000);
errs.push('DIAG '+JSON.stringify(await p.evaluate(()=>({started:(document.getElementById('fc-stack')||{getAttribute:()=>'NO ROOT'}).getAttribute('data-started'),scripts:[...document.scripts].map(s=>s.src).filter(s=>s.includes('flux')),btn:!!document.getElementById('fc-run'),n:document.querySelectorAll('#fc-stack').length}))));
errs.push('PROBE '+await p.evaluate(async()=>{const cs=document.getElementById('fc-stack').getAttribute('data-csrf')||'';const fd=new URLSearchParams({action:'status',csrf_token:cs});const c=new AbortController();setTimeout(()=>c.abort(),8000);try{const r=await fetch('/plugins/unraid-flux-capacitor/include/action.php',{method:'POST',body:fd,signal:c.signal,credentials:'same-origin'});return 'csrf len '+cs.length+' '+r.status+' '+(await r.text()).slice(0,300)}catch(e){return 'csrf len '+cs.length+' ERR '+e}}));
// extra modes (2026.12.05d): auto | plugins | tips | links | axe; each saves its files and ends the run
const save=(n,t)=>fs.writeFileSync(`${out}/${prefix}-${n}`,t);
const hideFixed0=()=>p.evaluate(()=>{for(const e of document.querySelectorAll('body *')){const ps=getComputedStyle(e).position;if(ps==='fixed'||ps==='sticky')e.style.setProperty('visibility','hidden','important');}});
if(run==='plugins'){
  await p.goto(B+'/Plugins'); await p.waitForTimeout(6000);
  const row=p.locator('tr',{hasText:/flux.capacitor/i}).first();
  try{await row.scrollIntoViewIfNeeded({timeout:5000}); await p.evaluate(()=>{for(const e of document.querySelectorAll('body *')){const ps=getComputedStyle(e).position;if(ps==='fixed'||ps==='sticky')e.style.setProperty('visibility','hidden','important');}}); await row.screenshot({path:`${out}/${prefix}-row.png`}); save('row.txt',await row.innerText());}catch(e){errs.push('plugins row: '+e.message.split('\n')[0]);}
  fs.writeFileSync(`${out}/${prefix}-errors.txt`, errs.join('\n')+'\n'); await b.close(); return;
}
if(run==='auto'){
  // the page opened with no result: a check must start by itself, show its progress, and render the result without a click
  save('auto-start.txt',JSON.stringify(await p.evaluate(()=>{const g=document.getElementById('fc-progress');return {progress:!!g,auto:g?g.getAttribute('data-auto'):null,text:(document.getElementById('fc-progress-text')||{}).textContent||'',msg:(document.getElementById('fc-msg')||{}).textContent||''};}))+'\n');
  await p.locator('#fc-stack').screenshot({path:`${out}/${prefix}-progress.png`});
  try{await p.waitForSelector('.fc-when',{timeout:90000});}catch(e){errs.push('no result after 90 s');}
  await p.waitForTimeout(1500); await p.locator('#fc-stack').screenshot({path:`${out}/${prefix}-result.png`});
  save('result.txt',await p.locator('#fc-stack').innerText());
  fs.writeFileSync(`${out}/${prefix}-errors.txt`, errs.join('\n')+'\n'); await b.close(); return;
}
if(run==='tips'){
  // a term opened by mouse, one by keyboard (Tab focus + Enter), and the popover's colours read back
  const res=[]; const terms=p.locator('#fc-stack button.fc-term');
  res.push('terms on the page: '+await terms.count());
  const t1=terms.nth(0); await t1.scrollIntoViewIfNeeded(); await t1.click(); await p.waitForTimeout(400);
  const open1=await p.evaluate(()=>{const o=document.querySelector('.fc-tip:popover-open');if(!o)return null;const cs=getComputedStyle(o);return {id:o.id,color:cs.color,bg:cs.backgroundColor,text:o.innerText.slice(0,400)};});
  res.push('mouse: '+JSON.stringify(open1));
  const bb=await t1.boundingBox(); const ob=await p.locator('.fc-tip:popover-open').boundingBox().catch(()=>null);
  if(bb&&ob){const x=Math.max(0,Math.min(bb.x,ob.x)-20),y=Math.max(0,Math.min(bb.y,ob.y)-20);await p.screenshot({path:`${out}/${prefix}-tip-mouse.png`,clip:{x,y,width:Math.min(1500-x,Math.max(bb.x+bb.width,ob.x+ob.width)-x+40),height:Math.max(bb.y+bb.height,ob.y+ob.height)-y+40}});}
  await p.keyboard.press('Escape'); await p.waitForTimeout(300);
  const t2=terms.nth(2); await t2.focus(); await p.keyboard.press('Enter'); await p.waitForTimeout(400);
  res.push('keyboard: '+JSON.stringify(await p.evaluate(()=>{const o=document.querySelector('.fc-tip:popover-open');return o?{id:o.id,focusOn:document.activeElement&&document.activeElement.className}:null;})));
  const kb=await t2.boundingBox(); const kob=await p.locator('.fc-tip:popover-open').boundingBox().catch(()=>null);
  if(kb&&kob){const x=Math.max(0,Math.min(kb.x,kob.x)-20),y=Math.max(0,Math.min(kb.y,kob.y)-20);await p.screenshot({path:`${out}/${prefix}-tip-keyboard.png`,clip:{x,y,width:Math.min(1500-x,Math.max(kb.x+kb.width,kob.x+kob.width)-x+40),height:Math.max(kb.y+kb.height,kob.y+kob.height)-y+40}});}
  await p.keyboard.press('Escape'); await p.waitForTimeout(300);
  res.push('after Escape open: '+await p.evaluate(()=>document.querySelectorAll('.fc-tip:popover-open').length));
  save('tips.txt',res.join('\n')+'\n');
  fs.writeFileSync(`${out}/${prefix}-errors.txt`, errs.join('\n')+'\n'); await b.close(); return;
}
if(run==='layout'){
  // the result layout: the chart, a part chosen as a filter, a row opened, a column sorted
  const res=[]; const hideF=()=>p.evaluate(()=>{for(const e of document.querySelectorAll('body *')){const ps=getComputedStyle(e).position;if(ps==='fixed'||ps==='sticky')e.style.setProperty('visibility','hidden','important');}});
  await hideF();
  const wf=p.locator('.fe-wf'); res.push('chart: '+await wf.count());
  if(await wf.count()) await wf.screenshot({path:`${out}/${prefix}-chart.png`});
  const tb=p.locator('#fe-t tbody.fe-g'); const total=await tb.count(); res.push('rows: '+total);
  const part=p.locator('button.fe-part').first();
  if(await part.count()){ const key=await part.getAttribute('data-part'); await part.click(); await p.waitForTimeout(600);
    res.push('filter '+key+': pressed='+await part.getAttribute('aria-pressed')+' visible='+await p.locator('#fe-t tbody.fe-g:not([hidden])').count()+' status="'+await p.locator('#fe-filter-txt').innerText()+'"');
    await hideF(); await p.locator('.fe-causes').screenshot({path:`${out}/${prefix}-filtered.png`});
    await p.click('#fe-all'); await p.waitForTimeout(300); res.push('after Show all: visible='+await p.locator('#fe-t tbody.fe-g:not([hidden])').count()); }
  const x=p.locator('button.fe-x').first(); await x.click(); await p.waitForTimeout(400);
  res.push('row open: expanded='+await x.getAttribute('aria-expanded')+' detail visible='+await p.locator('tr.fe-det:not([hidden])').count());
  await hideF(); await p.locator('.fe-causes').screenshot({path:`${out}/${prefix}-row-open.png`});
  await x.click(); await p.waitForTimeout(200);
  const sb=p.locator('thead button[data-sort="4"]'); await sb.click(); await p.waitForTimeout(300);
  res.push('sort saves-now: aria-sort='+await p.locator('thead th').nth(4).getAttribute('aria-sort')+' first row='+(await p.locator('#fe-t tbody.fe-g').first().locator('td').nth(4).getAttribute('data-v')));
  // keyboard: Tab to the first cause button and open it with Enter
  await p.locator('button.fe-x').first().focus(); await p.keyboard.press('Enter'); await p.waitForTimeout(300);
  res.push('keyboard open: expanded='+await p.locator('button.fe-x').first().getAttribute('aria-expanded'));
  save('layout.txt',res.join('\n')+'\n');
  fs.writeFileSync(`${out}/${prefix}-errors.txt`, errs.join('\n')+'\n'); await b.close(); return;
}
if(run==='history'){
  // the background history block: screenshot, text, axe on it with every details open
  await hideFixed0();
  const hb=p.locator('.fc-hist'); const n=await hb.count(); save('hist.txt','blocks: '+n+'\n'+(n?await hb.innerText():'')+'\n');
  if(n){ await p.evaluate(()=>document.querySelectorAll('.fc-hist details').forEach(d=>d.open=true)); await hideFixed0(); await hb.screenshot({path:`${out}/${prefix}-hist.png`});
    await p.addScriptTag({path:'/nm/node_modules/axe-core/axe.min.js'});
    const r=await p.evaluate(async()=>{const x=await axe.run(document.querySelector('.fc-hist'),{runOnly:['wcag2a','wcag2aa','wcag21aa','best-practice']});return {violations:x.violations.map(v=>({id:v.id,impact:v.impact,n:v.nodes.length,help:v.help})),passes:x.passes.length};});
    save('hist-axe.json',JSON.stringify(r,null,1)+'\n'); }
  // the prices form (Optional: your prices): opened, screenshot, text, axe
  const pf=p.locator('details.fc-refine:has(#fc-price-kwh)');
  if(await pf.count()){ await pf.evaluate(d=>d.open=true); await hideFixed0(); await pf.screenshot({path:`${out}/${prefix}-prices.png`}); save('prices.txt',await pf.innerText()+'\n');
    if(!(await p.evaluate(()=>typeof axe!=='undefined'))) await p.addScriptTag({path:'/nm/node_modules/axe-core/axe.min.js'});
    const r2=await p.evaluate(async()=>{const x=await axe.run(document.querySelector('#fc-price-kwh').closest('details'),{runOnly:['wcag2a','wcag2aa','wcag21aa','best-practice']});return {violations:x.violations.map(v=>({id:v.id,impact:v.impact,n:v.nodes.length,help:v.help})),passes:x.passes.length};});
    save('prices-axe.json',JSON.stringify(r2,null,1)+'\n'); } else save('prices.txt','no prices form\n');
  // end to end, black theme only: save 0.5792 / 20 / CHF through the form, the reloaded page must use them; then clear
  if(prefix.includes('black') && await pf.count()){
    const setp=async(k,t,c)=>{ await p.fill('#fc-price-kwh',k); await p.fill('#fc-price-tb',t); await p.fill('#fc-price-cur',c);
      await Promise.all([p.waitForEvent('load',{timeout:20000}).catch(()=>null), p.click('#fc-price-save')]); await p.waitForTimeout(1500); await p.evaluate(()=>document.querySelectorAll('.fc-hist details').forEach(d=>d.open=true)); };
    await setp('0.5792','20','CHF');
    const t1=await p.locator('.fc-hist').innerText();
    await p.evaluate(()=>{const d=document.querySelector('details.fc-refine:has(#fc-price-kwh)'); if(d) d.open=true;});
    await setp('','','');
    const t2=await p.locator('.fc-hist').innerText();
    save('prices-e2e.txt','after save: CHF shown='+t1.includes(' CHF')+' EUR shown='+t1.includes(' EUR')+' kwh 0.5792='+t1.includes('0.5792 CHF/kWh (your setting)')+' per TB 20='+t1.includes('x 20 CHF/TB (your setting)')
      +'\nafter clearing: EUR shown='+t2.includes(' EUR')+' default note='+t2.includes('EU average, Eurostat 2025-S2')+'\n');
  }
  fs.writeFileSync(`${out}/${prefix}-errors.txt`, errs.join('\n')+'\n'); await b.close(); return;
}
if(run==='links'){
  // every Unraid page link the result shows, plus the fixed list given in LINKS: HTTP status and title
  const hrefs=await p.evaluate(()=>[...new Set([...document.querySelectorAll('#fc-stack a.fc-ui, .fc-tips a.fc-ui')].map(a=>a.getAttribute('href')))]);
  const extra=(process.env.LINKS||'').split(' ').filter(Boolean); const res=[];
  for(const h of [...new Set([...hrefs,...extra])]){
    let st='',title='',head='',url='';
    try{const r=await p.goto(B+h,{waitUntil:'domcontentloaded'}); st=r?r.status():'none'; await p.waitForTimeout(1500); url=p.url().replace(B,''); title=await p.title();
      head=await p.evaluate(()=>{const t=[...document.querySelectorAll('.title, .tabs .tab, #title, span.left, h2')].map(e=>e.textContent.trim()).filter(Boolean);return t.slice(0,3).join(' | ').replace(/\s+/g,' ').slice(0,160);});}catch(e){st='ERR '+e.message.split('\n')[0];}
    res.push([hrefs.includes(h)?'page':'list',h,st,url,title,head].join('\t'));
  }
  save('links.tsv',res.join('\n')+'\n');
  fs.writeFileSync(`${out}/${prefix}-errors.txt`, errs.join('\n')+'\n'); await b.close(); return;
}
if(run==='axe'){
  await p.evaluate(()=>{document.querySelectorAll('details').forEach(d=>d.open=true);document.querySelectorAll('tr.fe-det').forEach(r=>r.hidden=false);document.querySelectorAll('button.fe-x').forEach(b=>b.setAttribute('aria-expanded','true'));});
  await p.addScriptTag({path:'/nm/node_modules/axe-core/axe.min.js'});
  const r=await p.evaluate(async()=>{const x=await axe.run(document.querySelector('#fc-stack'),{runOnly:['wcag2a','wcag2aa','wcag21aa','best-practice']});return {violations:x.violations.map(v=>({id:v.id,impact:v.impact,n:v.nodes.length,help:v.help,first:v.nodes.slice(0,3).map(n=>n.target.join(' ')+' :: '+(n.failureSummary||'').replace(/\s+/g,' ').slice(0,200))})),passes:x.passes.length};});
  save('axe.json',JSON.stringify(r,null,1)+'\n');
  fs.writeFileSync(`${out}/${prefix}-errors.txt`, errs.join('\n')+'\n'); await b.close(); return;
}
if(run==='run'){
  // the page keeps the previous result's .fc-when until flux.js reloads it at the end of the check (U27): wait for that
  // reload, set up before the click so it cannot be missed, then for the new result
  await p.selectOption('#fc-window','10');
  const reloaded=p.waitForEvent('framenavigated',{predicate:f=>f===p.mainFrame(),timeout:90000});
  await p.click('#fc-run');
  await p.waitForTimeout(3000); await p.screenshot({path:`${out}/${prefix}-running.png`});
  try{await reloaded; await p.waitForSelector('.fc-when',{timeout:30000});}catch(e){errs.push('no reload with a new result after 90 s');}
  await p.waitForTimeout(1500);
}
if(psu==='psu'||run==='psu'){
  await p.evaluate(()=>{const d=document.querySelector('details.fc-refine');if(d)d.open=true;});
  await p.fill('#fc-psu-model','Fractal Design Ion+ 2 Platinum 860W'); await p.click('#fc-psu-save');
  try{await p.waitForFunction(()=>(document.getElementById('fc-psu-msg')||{}).textContent!=='',null,{timeout:10000});}catch(e){}
  errs.push('PSU '+await p.locator('#fc-psu-msg').innerText().catch(e=>'NO MSG '+e.message));
}
await p.evaluate(()=>document.querySelectorAll('details.fc-gloss').forEach(d=>d.open=true));
// a full-page capture paints position:fixed bars (Unraid's footer with the array status) where the first viewport ended,
// i.e. in the middle of the page: hide fixed and sticky elements before every full-page shot
const hideFixed=()=>p.evaluate(()=>{for(const e of document.querySelectorAll('body *')){const ps=getComputedStyle(e).position;if(ps==='fixed'||ps==='sticky')e.style.setProperty('visibility','hidden','important');}});
await hideFixed();
await p.evaluate(()=>document.fonts.ready); await p.waitForTimeout(500);
await p.locator('#fc-stack').screenshot({path:`${out}/${prefix}-stack.png`});
fs.writeFileSync(`${out}/${prefix}-stack.txt`, await p.locator('#fc-stack').innerText().catch(e=>'NO #fc-stack: '+e.message));
const about=p.getByText('About',{exact:true}).first();
try{await about.click({timeout:5000}); await p.waitForTimeout(1500); await hideFixed(); await p.locator('.kit-about').first().screenshot({path:`${out}/${prefix}-about.png`});}catch(e){errs.push('about tab: '+e.message.split('\n')[0]);}
fs.writeFileSync(`${out}/${prefix}-errors.txt`, errs.join('\n')+'\n');
await b.close();})();
