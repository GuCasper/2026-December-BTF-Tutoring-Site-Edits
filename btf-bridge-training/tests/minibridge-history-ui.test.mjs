import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';
const require=createRequire(import.meta.url);let chromium;try{({chromium}=require('playwright'))}catch{({chromium}=require('C:/Users/muxin/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'))}
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const server=createServer(async(req,res)=>{try{res.end(await readFile(path.join(root,new URL(req.url,'http://local').pathname.slice(1))))}catch{res.statusCode=404;res.end()}});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const pbn='[Deal "N:AKQJT98765432... ...AKQJT98765432 ..AKQJT98765432. .AKQJT98765432.."]\n[Board "7"]\n[Contract "1NT"]\n[Declarer "N"]\n[Play "E"]\nHA D2 C2 S2\n*\n';
try{
  for(const viewport of [{width:1440,height:900},{width:1366,height:768}]){
    const page=await browser.newPage({viewport});const errors=[];page.on('pageerror',error=>errors.push(error.message));const queries=[];
    await page.route('**/minibridge-player-api.php',async route=>{const form=new URLSearchParams(route.request().postData());const action=form.get('action');if(action==='me')return route.fulfill({json:{player:null}});if(action==='login')return route.fulfill({json:{player:{code:'001',display_name:'Player 001',role:'player',active:true}}});if(action==='logout')return route.fulfill({json:{ok:true}});return route.fulfill({status:400,json:{error:'Unexpected action'}})});
    await page.route('**/minibridge-history-api.php?*',async route=>{const query=new URL(route.request().url()).searchParams;queries.push(Object.fromEntries(query));const body=query.has('id')?{pbn,filename:'Table1202610051320RRRR.pbn'}:{records:[{id:'a'.repeat(64),table:1,time:'2026-10-05 13:20:59',board:'7',contract:'1NT',filename:'Table1202610051320RRRR.pbn'}],total:11,scope:'anonymous'};await route.fulfill({json:body})});
    await page.goto(`http://127.0.0.1:${server.address().port}/minibridge-replay.html`);
    await page.waitForFunction(()=>!document.getElementById('history-replay').disabled);
    assert.equal(await page.locator('#history-panel').isVisible(),true,'History opens automatically');
    assert.match(await page.locator('#history-account').textContent(),/Anonymous/);
    await page.locator('#history-login-dialog').waitFor({state:'visible'});await page.locator('#history-player-code').fill('001');await page.locator('#history-player-password').fill('123456');await page.locator('#history-login-form button[type="submit"]').click();await page.waitForFunction(()=>document.getElementById('history-account').textContent.includes('Player 001'));
    assert.equal(await page.locator('#source-history').getAttribute('aria-pressed'),'true');
    await page.locator('#history-today').click();await page.waitForFunction(()=>!document.getElementById('history-replay').disabled);assert.equal(queries.at(-1).range,'today');
    await page.locator('#history-week').click();await page.waitForFunction(()=>!document.getElementById('history-replay').disabled);assert.equal(queries.at(-1).range,'week');
    assert.equal(await page.locator('#import-panel').isVisible(),false);
    await page.locator('#history-table').selectOption('1');await page.locator('#history-from').fill('2026-10-05T12:00');await page.locator('#history-to').fill('2026-10-05T14:00');await page.locator('#history-search').click();await page.waitForFunction(()=>!document.getElementById('history-replay').disabled);
    assert.ok(queries.some(query=>query.table==='1'&&query.from==='2026-10-05T12:00'&&query.to==='2026-10-05T14:00'));
    await page.locator('#history-next').click();await page.waitForFunction(()=>document.getElementById('history-count').textContent.startsWith('11'));assert.equal(queries.at(-1).page,'1');
    await page.locator('#history-replay').click();await page.waitForFunction(()=>document.getElementById('progress').textContent==='0 / 4');await page.locator('#next').click();assert.equal(await page.locator('#progress').textContent(),'1 / 4');
    const layout=await page.evaluate(()=>({end:document.getElementById('end').getBoundingClientRect().bottom,height:innerHeight,scroll:document.documentElement.scrollHeight}));
    await page.screenshot({path:path.join(root,`tests/artifacts/minibridge-history-${viewport.width}x${viewport.height}.png`)});
    assert.ok(layout.end<=layout.height,`History and controls fit on screen: ${JSON.stringify(layout)}`);assert.equal(layout.scroll,layout.height);
    await page.locator('#source-import').click();assert.equal(await page.locator('#import-panel').isVisible(),true);assert.deepEqual(errors,[]);await page.close();
  }
  console.log('History UI: source tabs, table/time filters, pagination, server PBN replay and desktop fit passed.');
}finally{await browser.close();await new Promise(resolve=>server.close(resolve))}
