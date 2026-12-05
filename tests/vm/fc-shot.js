// usage: node fc-shot.js <outdir> <prefix> [run]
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
if(run==='run'){
  await p.selectOption('#fc-window','10'); await p.click('#fc-run');
  await p.waitForTimeout(3000); await p.screenshot({path:`${out}/${prefix}-running.png`});
  try{await p.waitForSelector('.fc-when',{timeout:60000});}catch(e){errs.push('no result after 60 s');}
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
