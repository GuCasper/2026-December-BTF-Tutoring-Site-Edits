import assert from 'node:assert/strict';
import {spawn,execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {createServer} from 'node:net';
import {copyFile, mkdir, mkdtemp, readFile, rm, writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {createRequire} from 'node:module';

const root=fileURLToPath(new URL('..',import.meta.url));
const directory=await mkdtemp(path.join(tmpdir(),'minibridge-player-records-'));
const php=path.join(root,'.tools/php-8.5.11/php.exe');
const reservation=createServer();await new Promise(resolve=>reservation.listen(0,'127.0.0.1',resolve));
const port=reservation.address().port;await new Promise(resolve=>reservation.close(resolve));
const origin=`http://127.0.0.1:${port}`;
let server,browser,output='';
const seats=['north','east','south','west'];
const users=[{id:'human-001',code:'001'},{id:'human-002',code:'002'},{id:'guest-east'},{id:'guest-west'}];
async function call(file,fields={},user=null,expected=200){
  const response=await fetch(`${origin}/${file}`,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded',...(user?.cookie?{Cookie:user.cookie}:{})},body:new URLSearchParams(fields)});
  if(user&&response.headers.get('set-cookie'))user.cookie=response.headers.get('set-cookie').split(';')[0];
  const raw=await response.text();assert.equal(response.status,expected,raw);return JSON.parse(raw);
}
async function history(user,query='',expected=200){
  if(user&&user.entryRoom!=='TABLE-9')await loginForRoom(user,'TABLE-9');
  const parameters=new URLSearchParams(query);parameters.set('practice_mode',user?'player':'guest');if(user)parameters.set('player_id',user.id);
  const response=await fetch(`${origin}/minibridge-history-api.php?${parameters}`,{headers:user?.cookie?{Cookie:user.cookie,'X-MiniBridge-Table-Token':user.token}:{}});
  const raw=await response.text();assert.equal(response.status,expected,raw);return JSON.parse(raw);
}
async function loginForRoom(user,room){const data=await call('minibridge-player-api.php',{action:'login',code:user.code,password:'123456',room,player_id:user.id},user);user.token=data.table_token;user.entryRoom=room;}
async function logoutRoom(user){await call('minibridge-player-api.php',{action:'logout',room:user.entryRoom,player_id:user.id,table_token:user.token},user);user.token='';user.entryRoom=null;}
const roomFile=room=>path.join(directory,`minibridge-data/${room}.json`);
const roomCall=(room,user,action,fields={},expected=200)=>call('minibridge-room-api.php',{room,action,player_id:user.id,name:'Client name',practice_mode:user.code?'player':'guest',table_token:user.token||'',...fields},user,expected);
try{
  for(const file of ['minibridge-room-api.php','minibridge-player-api.php','minibridge-player-store.php','minibridge-play-store.php','minibridge-chat-store.php','minibridge-championship.php','minibridge-bridge-engine.php','minibridge-history-api.php','minibridge-history.php','minibridge-championship-record-index.json','bridge-board-database.js','mini-bridge-robots.html','minibridge-replay.html','minibridge-history.js','minibridge-records.js','minibridge-results.js','minibridge-countdown.js','minibridge-chat.js','minibridge-hidden-hands.js','minibridge-cards.css','styles-nabc-layout-fix.css','bridge-the-future-logo-transparent.png'])await copyFile(path.join(root,file),path.join(directory,file));
  await mkdir(path.join(directory,'scripts'));await copyFile(path.join(root,'scripts/backfill-player-records.php'),path.join(directory,'scripts/backfill-player-records.php'));
  server=spawn(php,['-n','-d','error_reporting=24575','-S',`127.0.0.1:${port}`,'-t',directory],{windowsHide:true,env:{...process.env,MINIBRIDGE_DDS_URL:'',MINIBRIDGE_DDS_TOKEN:''},stdio:['ignore','pipe','pipe']});
  for(const stream of [server.stdout,server.stderr])stream.on('data',data=>output=(output+data).slice(-10000));
  let ready=false;
  for(let attempt=0;attempt<100;attempt++){try{const response=await fetch(`${origin}/minibridge-room-api.php?action=lobby`);if(response.ok){ready=true;break}}catch{}await new Promise(resolve=>setTimeout(resolve,50))}
  assert.ok(ready,output);
  await call('minibridge-player-api.php',{action:'login',code:'001',password:'incorrect'},users[0],401);
  for(const user of users.filter(user=>user.code))await call('minibridge-player-api.php',{action:'login',code:user.code,password:'123456'},user);
  const other={id:'human-003',code:'003'};await call('minibridge-player-api.php',{action:'login',code:other.code,password:'123456'},other);
  for(let table=1;table<=4;table++){
    const room=`TABLE-${table}`;
    for(const [index,user] of users.entries()){
      if(user.code)await loginForRoom(user,room);
      await roomCall(room,user,'join');
      await roomCall(room,user,'sit',{seat:seats[index],player_code:'003'});
    }
    let state=JSON.parse(await readFile(roomFile(room),'utf8'));
    assert.equal(state.seats.north.player_code,'001');assert.equal(state.seats.east.player_code,'002');
    assert.equal(state.seats.south.player_code,undefined,'A posted player code cannot claim an account');
    assert.equal(state.seats.north.name,'001','Display name is taken from the authenticated account');
    if(table===1){
      const competing={id:users[1].id,code:'002'};
      for(const target of ['TABLE-1','TABLE-2','TABLE-9'])await call('minibridge-player-api.php',{action:'login',code:'002',password:'123456',room:target,player_id:competing.id},competing,409);
      await roomCall('TABLE-2',users[1],'join',{},401);
      await roomCall(room,users[1],'join',{table_token:''},401);
      await roomCall(room,users[1],'join',{practice_mode:'guest'},401);
    }
    state.start_at=Date.now()/1000-1;await writeFile(roomFile(room),JSON.stringify(state));
    await roomCall(room,users[0],'status');
    state=JSON.parse(await readFile(roomFile(room),'utf8'));
    assert.equal(state.game.phase,'contract');
    await roomCall(room,users[seats.indexOf(state.game.declarer)],'contract',{level:'1',strain:'NT'});
    assert.equal((await history()).total,0,'Anonymous viewers cannot access live player records');
    for(let play=0;play<52;play++){
      state=JSON.parse(await readFile(roomFile(room),'utf8'));const game=state.game;
      game.next_play_at=0;await writeFile(roomFile(room),JSON.stringify(state));
      const from=game.turn,controller=from===game.dummy?game.declarer:from;
      const lead=game.current_trick[0]?.card[0],hand=game.hands[from],card=hand.find(card=>card[0]===lead)||hand[0];
      await roomCall(room,users[seats.indexOf(controller)],'play',{from_seat:from,card});
    }
    state=JSON.parse(await readFile(roomFile(room),'utf8'));assert.equal(state.game.phase,'complete');
    const relative=`${room}/${state.game.archive_path}`,canonical=await readFile(path.join(directory,'minibridge-play-records',relative),'utf8');
    for(const code of ['001','002'])assert.equal(await readFile(path.join(directory,'minibridge-play-records/players',code,relative),'utf8'),canonical,'Every participant has an identical PBN in their own directory');
    assert.match(canonical,/\[MiniBridgePlayerCodes "001 002"\]/);
    for(const user of users){await roomCall(room,user,'leave');if(user.code)await roomCall(room,user,'join',{},401);user.entryRoom=null;user.token='';}
  }
  for(const user of users.slice(0,2)){
    const records=await history(user);assert.equal(records.total,4,'Shared records are counted once across all tables');
    assert.deepEqual(records.records.map(record=>record.table).sort(),[1,2,3,4]);
    const profile=await call('minibridge-player-api.php',{action:'profile'},user);assert.equal(profile.player.stats.completed,4);assert.equal(profile.player.stats.boards,4);
    await call('minibridge-player-api.php',{action:'table_heartbeat',room:'TABLE-9',player_id:user.id,table_token:user.token},user);
    for(const record of records.records){const replay=await history(user,`id=${record.id}`);assert.match(replay.pbn,/\[MiniBridgePhase "complete"\]/)}
  }
  const record=(await history(users[0])).records[0];
  const training=await call('minibridge-player-api.php',{action:'analysis',days:'30'},users[0]);assert.equal(training.metrics.boards,0,'Dedicated Table 5 declarer analysis does not include other tables');
  assert.equal((await history()).total,0);assert.equal((await history(other)).total,0);
  await history(other,`id=${record.id}`,404);await history(null,`id=${record.id}`,404);
  assert.equal((await history(users[0],'table=2')).total,1);
  for(let repeat=0;repeat<2;repeat++){
    const {stdout}=await promisify(execFile)(php,['-n',path.join(directory,'scripts/backfill-player-records.php')],{windowsHide:true});
    assert.match(stdout,/Backfilled 4 attributed boards/);assert.equal((await history(users[0])).total,4,'Backfill can be repeated without duplicate records');
  }
  assert.equal((await history(users[0])).total,4,'Leaving tables retains all completed records');
  await logoutRoom(users[0]);await loginForRoom(users[0],'TABLE-5');
  // Guest mode cannot take over a formerly signed-in seat.
  await roomCall('TABLE-5',users[0],'join');
  await roomCall('TABLE-5',users[0],'join',{practice_mode:'guest',name:'Guest'},401);
  await roomCall('TABLE-5',users[0],'leave');
  await roomCall('TABLE-5',users[0],'join',{practice_mode:'guest',name:'Guest'});
  assert.equal(JSON.parse(await readFile(roomFile('TABLE-5'),'utf8')).seats.south.player_code,undefined);
  await call('minibridge-player-api.php',{action:'logout'},users[0]);
  await roomCall('TABLE-1',users[0],'join',{},401);
  await logoutRoom(users[1]);await logoutRoom(other);
  const abandoned={id:'abandoned-004',code:'004'};await loginForRoom(abandoned,'TABLE-4');
  const leaseFile=path.join(directory,'minibridge-player-data/table-logins/004.json');
  const lease=JSON.parse(await readFile(leaseFile,'utf8'));lease['004'].seen_at=Math.floor(Date.now()/1000)-301;await writeFile(leaseFile,JSON.stringify(lease));
  const replacement={id:'replacement-004',code:'004'};await loginForRoom(replacement,'TABLE-1');
  await roomCall('TABLE-4',abandoned,'join',{},401);await roomCall('TABLE-1',replacement,'join');await roomCall('TABLE-1',replacement,'leave');
  // Empty the isolated live rooms for login-screen checks; completed archives stay intact.
  for(let table=1;table<=4;table++)await writeFile(roomFile(`TABLE-${table}`),JSON.stringify({room:`TABLE-${table}`,created_at:Date.now()/1000,seats:Object.fromEntries(seats.map(seat=>[seat,null])),game:null,start_at:null,host_id:null}));

  const require=createRequire(import.meta.url);let chromium;
  try{({chromium}=require('playwright'))}catch{({chromium}=require('C:/Users/muxin/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'))}
  browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
  await mkdir(path.join(root,'tests/artifacts'),{recursive:true});
  const browserContext=await browser.newContext({viewport:{width:1440,height:900}});
  const page=await browserContext.newPage(),errors=[];page.on('pageerror',error=>errors.push(error.message));
  await page.route('https://gc.zgo.at/**',route=>route.abort());
  for(const table of [1,2,3,4]){
    await page.goto(`${origin}/mini-bridge-robots.html?room=TABLE-${table}`);
    await page.locator('#player-code').waitFor({state:'visible'});
    assert.equal(await page.locator('#guest-tab').isVisible(),true);
    if(table===1)await page.screenshot({path:path.join(root,'tests/artifacts/table1-player-login.png')});
  }
  await page.locator('#player-code').fill('002');await page.locator('#player-password').fill('bad');await page.locator('#player-login-form button').click();
  await page.getByText('Incorrect code or password.').waitFor();assert.equal(await page.locator('#login-overlay').isVisible(),true);
  await page.locator('#player-password').fill('123456');await page.locator('#player-login-form button').click();await page.waitForFunction(()=>document.getElementById('login-overlay').hidden);
  const secondTab=await page.context().newPage();await secondTab.goto(`${origin}/mini-bridge-robots.html?room=TABLE-2`);
  await secondTab.locator('#player-code').waitFor({state:'visible'});assert.equal(await secondTab.locator('#player-password').inputValue(),'','A shared browser cookie cannot automatically enter another table');
  await secondTab.locator('#player-code').fill('002');await secondTab.locator('#player-password').fill('123456');await secondTab.locator('#player-login-form button').click();
  await secondTab.getByText(/already using Table 4/).waitFor();await secondTab.close();
  await page.waitForFunction(()=>document.getElementById('login-overlay').hidden);
  await page.locator('.back-link').click();await page.waitForURL('**/bridge-practice.html');
  const afterExit=await page.evaluate(async()=>{const response=await fetch('minibridge-player-api.php',{method:'POST',body:new URLSearchParams({action:'me'})});return response.json()});assert.equal(afterExit.player,null,'Exit table logs out the server session');
  for(const table of [1,2,3,4,5]){await page.goto(`${origin}/mini-bridge-robots.html?room=TABLE-${table}`);await page.locator('#player-code').waitFor({state:'visible'});assert.equal(await page.locator('#player-password').inputValue(),'','Every re-entry requires a password');}
  await page.goto(`${origin}/minibridge-replay.html`);await page.locator('#history-login-dialog').waitFor({state:'visible'});
  await page.locator('#history-player-code').fill('002');await page.locator('#history-player-password').fill('123456');await page.locator('#history-login-form button[type=submit]').click();await page.waitForFunction(()=>document.getElementById('history-count').textContent.endsWith('/ 4'));
  assert.match(await page.locator('#history-account').textContent(),/002/);assert.equal(await page.locator('#history-login-dialog').isVisible(),false);
  await page.locator('#history-replay').click();await page.waitForFunction(()=>document.getElementById('progress').textContent==='0 / 52');
  await page.locator('#end').click();assert.equal(await page.locator('#progress').textContent(),'52 / 52');
  await page.screenshot({path:path.join(root,'tests/artifacts/table9-player-records.png')});
  await page.locator('#history-login-toggle').click();await page.waitForFunction(()=>document.getElementById('history-count').textContent==='0 records');
  assert.equal(await page.locator('#progress').textContent(),'0 / 0','Logout clears private replay data');
  await page.locator('#source-import').click();await page.locator('#history-login-toggle').click();
  await page.screenshot({path:path.join(root,'tests/artifacts/table9-player-login.png')});
  await page.setViewportSize({width:1024,height:768});
  const bounds=await page.locator('#history-login-dialog').boundingBox();assert.ok(bounds.y>=0&&bounds.y+bounds.height<=768,'Login fits a tablet screen');
  await page.screenshot({path:path.join(root,'tests/artifacts/table9-player-login-tablet.png')});
  await page.locator('#history-player-code').fill('001');await page.locator('#history-player-password').fill('123456');await page.locator('#history-login-form button[type=submit]').click();
  await page.waitForFunction(()=>document.getElementById('history-count').textContent.endsWith('/ 4'));
  assert.equal(await page.locator('#history-panel').isVisible(),true,'Login always opens all saved records, including from the import tab');
  await page.locator('.back-link').click();await page.waitForURL('**/bridge-practice.html');
  await page.goto(`${origin}/minibridge-replay.html`);await page.locator('#history-login-dialog').waitFor({state:'visible'});assert.equal(await page.locator('#history-player-password').inputValue(),'','Table 9 also requires a fresh login after exit');
  assert.deepEqual(errors,[]);
  console.log('Passed: 208 card plays and private records; account 002 exclusive table admission, shared-cookie tabs, separate sessions, guest bypass rejection, Exit table logout, fresh login at Tables 1–5/9, expired-lease recovery and Table 9 replay.');
}finally{
  if(browser)await browser.close();
  if(server&&server.exitCode===null){const ended=new Promise(resolve=>server.once('exit',resolve));server.kill();await ended}
  // This path is a fresh test directory created above, never the website or live data.
  assert.ok(path.resolve(directory).startsWith(path.resolve(tmpdir())+path.sep));
  await rm(directory,{recursive:true,force:true});
}
