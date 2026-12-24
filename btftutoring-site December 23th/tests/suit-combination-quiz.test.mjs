import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import http from 'node:http';
import path from 'node:path';
import {createRequire} from 'node:module';
import {DatabaseSync} from 'node:sqlite';
const context={window:{}};
vm.runInNewContext(fs.readFileSync('suit-combination-data.js','utf8'),context);
const db=context.window.BTF_SUIT_COMBINATIONS;
assert.equal(db.sourcePhotoCount,56);
assert.equal(new Set(db.questions.map(q=>q.id)).size,db.questions.length);
for(const q of db.questions){
  assert.match(q.north,/^[AKQJT98765432x-]+$/);assert.match(q.south,/^[AKQJT98765432x-]+$/);
  const h=(q.north+q.south).replaceAll('-','');
  assert(h.length<=13);assert(q.target<=Math.max(q.north.length,q.south.replace('-','').length));
  for(const r of 'AKQJT98765432')assert(h.split(r).length<=2,`${q.id}: duplicate rank ${r}`);
  assert(q.probability>=0&&q.probability<=100);assert.equal(q.distractors.length,2);
  assert.equal(new Set([q.play,...q.distractors]).size,3);
}
const sqlite=new DatabaseSync('minibridge-data/suit-combinations/database.sqlite',{readOnly:true});
assert.equal(sqlite.prepare('SELECT COUNT(*) AS n FROM questions').get().n,db.questions.length);
assert.equal(sqlite.prepare('SELECT COUNT(*) AS n FROM source_pages').get().n,56);sqlite.close();
const require=createRequire(import.meta.url);
const {chromium}=require('C:/Users/muxin/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const server=http.createServer((req,res)=>{
 const pathname=decodeURIComponent(new URL(req.url,'http://localhost').pathname);
 const file=path.resolve('.'+pathname);
 if(!file.startsWith(process.cwd()+path.sep)||pathname.includes('minibridge-data')){res.writeHead(403).end();return;}
 try{res.setHeader('Content-Type',file.endsWith('.js')?'text/javascript':file.endsWith('.css')?'text/css':'text/html');res.end(fs.readFileSync(file));}catch{res.writeHead(404).end();}
});
await new Promise(r=>server.listen(0,'127.0.0.1',r));
let browser;
try{
 let executablePath;
 for(const p of [chromium.executablePath(),'C:/Program Files/Google/Chrome/Application/chrome.exe','C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'])if(fs.existsSync(p)){executablePath=p;break;}
 browser=await chromium.launch({headless:true,...(executablePath?{executablePath}:{})});
 const page=await browser.newPage({viewport:{width:1280,height:900}});
 await page.goto(`http://127.0.0.1:${server.address().port}/bridge-converter.html`);
 await page.locator('.sq-choice').first().waitFor();
 assert.equal(await page.locator('.sq-choice').count(),3);
 assert(await page.locator('#training-board-generator').count());
 const goal=await page.locator('#sq-target').textContent();
 await page.locator('.sq-choice').first().click();
 assert(await page.locator('#sq-feedback').isVisible());
 assert.equal(await page.locator('.sq-choice:disabled').count(),3);
 assert.equal(await page.locator('[data-result=correct]').count(),1);
 assert.match(await page.locator('#sq-feedback').textContent(),/% chance/);
 const score=await page.locator('#sq-score').textContent();
 await page.locator('#sq-retry').click();
 assert.equal(await page.locator('#sq-target').textContent(),goal);
 assert.equal(await page.locator('.sq-choice:disabled').count(),0);
 assert(!(await page.locator('#sq-feedback').isVisible()));
 await page.locator('.sq-choice').first().click();
 assert.equal(await page.locator('#sq-score').textContent(),score);
 await page.locator('#sq-next').click();
 assert(!(await page.locator('#sq-feedback').isVisible()));
 await page.locator('#sq-topic').selectOption('Missing no honors');
 assert.equal(await page.locator('#sq-counter').textContent().then(s=>s.includes('Missing no honors')),true);
 await page.locator('#suit-combination-testing').scrollIntoViewIfNeeded();
 fs.mkdirSync('tests/artifacts',{recursive:true});
 await page.locator('#suit-combination-testing').screenshot({path:'tests/artifacts/suit-quiz-desktop.png'});
 await page.setViewportSize({width:390,height:844});
 assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth));
 await page.locator('#suit-combination-testing').screenshot({path:'tests/artifacts/suit-quiz-mobile.png'});
 console.log(`PASS: ${db.questions.length} records, SQLite parity, answers, feedback, retry scoring, next, filters, mobile layout.`);
}finally{await browser?.close();await new Promise(r=>server.close(r));}
