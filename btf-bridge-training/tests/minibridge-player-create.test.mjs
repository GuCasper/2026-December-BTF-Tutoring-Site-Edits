import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {createServer} from 'node:net';
import {copyFile,mkdir,mkdtemp,readFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';

const root=fileURLToPath(new URL('..',import.meta.url));
const directory=await mkdtemp(path.join(tmpdir(),'minibridge-create-player-'));
const reservation=createServer();await new Promise(resolve=>reservation.listen(0,'127.0.0.1',resolve));
const port=reservation.address().port;await new Promise(resolve=>reservation.close(resolve));
const origin=`http://127.0.0.1:${port}`,admin={},player={},coach={};let server,browser,output='';
async function api(user,action,fields={},expected=200){
  const response=await fetch(`${origin}/minibridge-player-api.php`,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded',...(user?.cookie?{Cookie:user.cookie}:{})},body:new URLSearchParams({action,...fields})});
  if(user&&response.headers.get('set-cookie'))user.cookie=response.headers.get('set-cookie').split(';')[0];
  const raw=await response.text();assert.equal(response.status,expected,raw);return JSON.parse(raw);
}
const newPlayer={code:'005',display_name:'New player',role:'player',password:'player-pass-5',active:'1'};
try{
  for(const file of ['minibridge-player-api.php','minibridge-player-store.php','minibridge-play-store.php','minibridge-players.html','styles-nabc-layout-fix.css'])await copyFile(path.join(root,file),path.join(directory,file));
  server=spawn(path.join(root,'.tools/php-8.5.11/php.exe'),['-n','-d','error_reporting=24575','-S',`127.0.0.1:${port}`,'-t',directory],{windowsHide:true,stdio:['ignore','pipe','pipe']});
  for(const stream of [server.stdout,server.stderr])stream.on('data',data=>output=(output+data).slice(-5000));
  let ready=false;for(let attempt=0;attempt<100;attempt++){try{const response=await fetch(`${origin}/minibridge-player-api.php?action=me`);if(response.ok){ready=true;break}}catch{}await new Promise(resolve=>setTimeout(resolve,50))}assert.ok(ready,output);
  await api(null,'create',newPlayer,403);
  await api(admin,'login',{code:'Admin',password:'2140099'});
  await api(admin,'create',newPlayer);
  const listed=(await api(admin,'list')).players.find(entry=>entry.code==='005');assert.equal(listed.display_name,'New player');assert.equal(listed.role,'player');assert.equal(listed.active,true);assert.equal(listed.password_hash,undefined);
  const stored=JSON.parse(await readFile(path.join(directory,'minibridge-player-data/players.json'),'utf8')).players['005'];assert.notEqual(stored.password_hash,newPlayer.password);
  await api(player,'login',{code:'005',password:newPlayer.password});
  await api(admin,'create',{...newPlayer,display_name:'Overwrite attempt',password:'replacement-pass'},400);
  await api({},'login',{code:'005',password:'replacement-pass'},401);
  await api(player,'login',{code:'005',password:newPlayer.password});
  assert.equal((await api(player,'profile')).player.display_name,'New player');
  for(const invalid of [{code:'../secret'},{code:'Admin'},{password:''},{password:'short'},{display_name:''},{role:'admin'}])await api(admin,'create',{...newPlayer,code:'006',...invalid},400);
  await api(admin,'create',{code:'C02',display_name:'Coach Two',role:'coach',password:'coach-pass-2',active:'1'});
  await api(coach,'login',{code:'C02',password:'coach-pass-2'});
  for(const user of [player,coach])for(const action of ['create','save'])await api(user,action,{...newPlayer,code:'006',admin:'true',role:'admin'},403);
  await api(admin,'create',{...newPlayer,code:'007',display_name:'Inactive player',active:'0'});await api({},'login',{code:'007',password:newPlayer.password},401);
  assert.equal((await api(admin,'list')).players.some(entry=>entry.code==='006'),false,'Rejected requests never create accounts');

  const require=createRequire(import.meta.url);let chromium;try{({chromium}=require('playwright'))}catch{({chromium}=require('C:/Users/muxin/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'))}
  browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
  await mkdir(path.join(root,'tests/artifacts'),{recursive:true});const errors=[];
  const page=await browser.newPage({viewport:{width:1440,height:900}});page.on('pageerror',error=>errors.push(error.message));
  async function loginPage(target,code,password){await target.goto(`${origin}/minibridge-players.html`);await target.locator('#login-code').fill(code);await target.locator('#login-password').fill(password);await target.getByRole('button',{name:'Log in',exact:true}).click();}
  await loginPage(page,'Admin','2140099');await page.locator('#create-player').waitFor({state:'visible'});
  assert.equal(await page.locator('#player-editor').isHidden(),true);
  await page.screenshot({path:path.join(root,'tests/artifacts/players-manager-admin-create-button.png')});
  await page.locator('#create-player').click();assert.equal(await page.locator('#code').inputValue(),'');assert.equal(await page.locator('#code').evaluate(input=>input.readOnly),false);assert.equal(await page.locator('#role').inputValue(),'player');assert.equal(await page.locator('#active').isChecked(),true);assert.equal(await page.locator('#password').evaluate(input=>input.required),true);
  await page.locator('#code').fill('008');await page.locator('#display-name').fill('测试选手');await page.locator('#password').fill('player-pass-8');
  await page.setViewportSize({width:1024,height:768});assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
  await page.screenshot({path:path.join(root,'tests/artifacts/players-manager-create-tablet.png')});
  await page.getByRole('button',{name:'Create player',exact:true}).click();await page.getByText('New player created.',{exact:true}).waitFor();
  const row=page.locator('#players tr').filter({hasText:'测试选手'});await row.waitFor();assert.equal(await page.locator('#player-editor').isHidden(),true);assert.equal(await page.locator('#password').inputValue(),'');
  await api({},'login',{code:'008',password:'player-pass-8'});
  await row.getByRole('button',{name:'Edit',exact:true}).click();assert.equal(await page.locator('#code').evaluate(input=>input.readOnly),true);assert.equal(await page.locator('#password').evaluate(input=>input.required),false);
  await page.locator('#display-name').fill('Updated player 008');await page.getByRole('button',{name:'Save account',exact:true}).click();await page.getByText('Account saved.',{exact:true}).waitFor();await page.locator('#players tr').filter({hasText:'Updated player 008'}).waitFor();
  await page.locator('#players tr').filter({hasText:'Updated player 008'}).getByRole('button',{name:'Edit',exact:true}).click();await page.locator('#create-player').click();assert.equal(await page.locator('#code').inputValue(),'');assert.equal(await page.locator('#password').evaluate(input=>input.required),true,'Create resets edit state');
  await page.locator('#code').fill('005');await page.locator('#display-name').fill('Do not replace');await page.locator('#password').fill('duplicate-pass');await page.getByRole('button',{name:'Create player',exact:true}).click();await page.getByText('A player with this code already exists.',{exact:true}).waitFor();assert.equal(await page.locator('#player-editor').isVisible(),true);await page.locator('#cancel-player').click();
  await page.screenshot({path:path.join(root,'tests/artifacts/players-manager-player-created.png')});
  for(const [code,password] of [['005','player-pass-5'],['C02','coach-pass-2']]){
    const target=await browser.newPage({viewport:{width:1440,height:900}});target.on('pageerror',error=>errors.push(error.message));await loginPage(target,code,password);await target.locator('#player-dashboard').waitFor({state:'visible'});assert.equal(await target.getByRole('button',{name:'Create a new player',exact:true}).count(),0,'Only Admin sees create');assert.equal(await target.locator('#player-form').isHidden(),true);await target.close();
  }
  assert.deepEqual(errors,[]);console.log('Passed: Admin-only creation and UI, persisted new-account login, password hashing, duplicate protection, input validation, inactive accounts, Coach/Player/API restrictions, edit/create reset, cancellation and tablet layout.');
}finally{
  if(browser)await browser.close();if(server&&server.exitCode===null){const ended=new Promise(resolve=>server.once('exit',resolve));server.kill();await ended}
  assert.ok(path.resolve(directory).startsWith(path.resolve(tmpdir())+path.sep));await rm(directory,{recursive:true,force:true});
}
