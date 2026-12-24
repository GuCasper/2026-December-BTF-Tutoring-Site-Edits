import assert from 'node:assert/strict';
import {spawn, execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {createServer} from 'node:net';
import {createServer as createHttpServer} from 'node:http';
import {access, copyFile, mkdtemp, readFile, readdir, realpath, rename, rm, writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

// Real HTTP requests run against a temporary copy of only the API and chat helper.
// The live configuration, room state, chat archives and DDS service are never loaded.
const root = fileURLToPath(new URL('..', import.meta.url));
const bundledPhp = path.join(root, '.tools/php-8.5.11/php.exe');
let php = process.env.MINIBRIDGE_PHP;
if (!php) {
  try { await access(bundledPhp); php = bundledPhp; }
  catch { php = 'php'; }
}
const execute = promisify(execFile);
const phpArgs = ['-n', '-d', 'error_reporting=24575'];
const environment = {...process.env, MINIBRIDGE_DDS_URL: '', MINIBRIDGE_DDS_TOKEN: ''};
const temporaryRoot = await realpath(tmpdir());
const docroot = await mkdtemp(path.join(temporaryRoot, 'minibridge-chat-api-'));
const chatDirectory = path.join(docroot, 'minibridge-chat');
let server;
let ddsServer;
let origin;
let serverOutput = '';

async function reservePort() {
  const reservation = createServer();
  await new Promise((resolve, reject) => {
    reservation.once('error', reject);
    reservation.listen(0, '127.0.0.1', resolve);
  });
  const port = reservation.address().port;
  await new Promise(resolve => reservation.close(resolve));
  return port;
}

async function startServer() {
  const port = await reservePort();
  origin = `http://127.0.0.1:${port}`;
  server = spawn(php, [...phpArgs, '-S', `127.0.0.1:${port}`, '-t', docroot], {
    cwd: docroot, env: environment, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe']
  });
  let startupError;
  server.once('error', error => { startupError = error; });
  for (const output of [server.stdout, server.stderr]) {
    output.on('data', chunk => { serverOutput = (serverOutput + chunk.toString()).slice(-12000); });
  }
  const deadline = Date.now() + 10000;
  while (Date.now() < deadline) {
    if (startupError) throw startupError;
    if (server.exitCode !== null) throw new Error(`PHP test server exited: ${serverOutput}`);
    try {
      const ready = await fetch(`${origin}/minibridge-room-api.php?action=lobby`, {signal: AbortSignal.timeout(500)});
      if (ready.ok) return;
    } catch {}
    await new Promise(resolve => setTimeout(resolve, 50));
  }
  throw new Error(`PHP test server did not become ready: ${serverOutput}`);
}

async function stopServer() {
  if (!server) return;
  const child = server;
  server = null;
  if (child.exitCode === null && child.signalCode === null) {
    const ended = new Promise(resolve => child.once('exit', resolve));
    child.kill();
    await Promise.race([ended, new Promise((_, reject) => setTimeout(() => reject(new Error('PHP server failed to stop')), 5000))]);
  }
  assert(child.exitCode !== null || child.signalCode !== null, 'No PHP server process is left running');
}

async function request(action, playerId = 'human-alice', fields = {}, {room = 'TABLE-1', method = 'POST', expected = 200} = {}) {
  const parameters = new URLSearchParams({action, room, player_id: playerId, ...fields});
  const response = await fetch(`${origin}/minibridge-room-api.php${method === 'GET' ? `?${parameters}` : ''}`, {
    method,
    ...(method === 'POST' ? {headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: parameters} : {}),
    signal: AbortSignal.timeout(3000)
  });
  const raw = await response.text();
  assert.equal(response.status, expected, `${action} returns HTTP ${expected}: ${raw}`);
  assert.match(response.headers.get('content-type') || '', /^application\/json/);
  let data;
  try { data = JSON.parse(raw); }
  catch { throw new Error(`${action} must return valid JSON without PHP filesystem warnings: ${raw}`); }
  return data;
}

function assertPublicChat(chat) {
  for (const message of chat.messages) {
    assert.deepEqual(Object.keys(message).sort(), ['created_at', 'id', 'name', 'seat', 'text']);
  }
  assert.doesNotMatch(JSON.stringify(chat), /player_id|client_nonce|human-alice|human-bob|chatnonce-/);
}

async function archive(room = 'TABLE-1') {
  const folder = path.join(chatDirectory, room);
  const files = (await readdir(folder)).filter(filename => filename.endsWith('.txt')).sort();
  assert(files.length > 0, 'At least one TXT archive is saved');
  const pattern = process.platform === 'win32' ? /^\d{4}-\d{2}-\d{2} \d{2}-\d{2}\.txt$/ : /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}\.txt$/;
  const contents = {};
  for (const filename of files) {
    assert.match(filename, pattern, 'Archive names follow date and minute, with Windows-safe local punctuation');
    contents[filename] = await readFile(path.join(folder, filename), 'utf8');
  }
  return contents;
}

try {
  for (const filename of ['minibridge-room-api.php', 'minibridge-chat-store.php', 'minibridge-championship.php']) {
    await copyFile(path.join(root, filename), path.join(docroot, filename));
    const {stdout} = await execute(php, [...phpArgs, '-l', path.join(docroot, filename)], {env: environment, windowsHide: true});
    assert.match(stdout, /No syntax errors detected/);
  }
  await copyFile(path.join(root, 'bridge-board-database.js'),path.join(docroot, 'bridge-board-database.js'));
  assert.deepEqual((await readdir(docroot)).sort(), ['bridge-board-database.js','minibridge-championship.php','minibridge-chat-store.php', 'minibridge-room-api.php'], 'The isolated docroot contains only public code/data and no private config');
  for (const filename of ['minibridge-room.test.php', 'minibridge-chat.test.php', 'minibridge-championship.test.php']) {
    const {stdout} = await execute(php, [...phpArgs, path.join(root, 'tests', filename)], {env: environment, windowsHide: true});
    assert.match(stdout, /passed/i, `${filename} passes`);
  }
  await startServer();
  const initial = await request('status', 'human-alice', {}, {method: 'GET'});
  assert.equal(initial.chat.can_send, false);
  assert.equal(initial.chat.revision, 0);
  assert.deepEqual(initial.chat.messages, []);
  const sessionId = initial.chat.session_id;
  assert.match(sessionId, /^[a-f0-9]{32}$/);

  await request('join', 'human-alice', {name: 'Alice'});
  const alice = await request('sit', 'human-alice', {seat: 'north', name: 'Alice'});
  assert.equal(alice.chat.can_send, true);
  await request('join', 'human-bob', {name: 'Bob'});
  const bob = await request('sit', 'human-bob', {seat: 'south', name: 'Bob'});
  assert.equal(bob.chat.can_send, true);
  assert.equal(bob.chat.session_id, sessionId);
  const sent = await request('chat_send', 'human-alice', {text: '  大家好\r\n 准备\t开始！  ', client_nonce: 'chatnonce-001'});
  assert.equal(sent.chat.revision, 1);
  assert.equal(sent.chat.messages.length, 1);
  assert.equal(sent.chat.messages[0].text, '大家好 准备 开始！');
  assert.equal(sent.chat.messages[0].name, 'Alice');
  assert.equal(sent.chat.messages[0].seat, 'north');
  const messageId = sent.chat.messages[0].id;
  assertPublicChat(sent.chat);

  const statusBefore = await readFile(path.join(docroot, 'minibridge-data/TABLE-1.json'), 'utf8');
  for (const id of ['human-bob', 'spectator-test']) {
    const visible = await request('status', id, {}, {method: 'GET'});
    assert.equal(visible.chat.messages[0].id, messageId, 'Other humans and spectators see the latest message');
    assert.equal(visible.chat.can_send, id === 'human-bob');
    assert.equal(visible.chat.session_id, sessionId);
    assert.equal(visible.chat.revision, 1);
    assertPublicChat(visible.chat);
  }
  assert.equal(await readFile(path.join(docroot, 'minibridge-data/TABLE-1.json'), 'utf8'), statusBefore, 'Status reads do not change the session, chat revision or player heartbeats');
  await request('chat_send', 'spectator-test', {text: 'No seat', client_nonce: 'spectator-001'}, {expected: 403});
  const basicRobot=await request('set_seat_mode', 'human-alice', {seat: 'east', mode: 'robot'});
  assert.equal(basicRobot.seats.east.name,'Robot(Basic)','Table 1 creates basic robots');
  await request('chat_send', 'robot-east', {text: 'Robot chat', client_nonce: 'robotnonce-001'}, {expected: 403});

  const retry = await request('chat_send', 'human-alice', {text: 'A retried request', client_nonce: 'chatnonce-001'});
  assert.equal(retry.chat.revision, 1);
  assert.equal(retry.chat.messages.length, 1);
  assert.equal(retry.chat.messages[0].id, messageId, 'Retry deduplication reuses the original message');
  const firstArchive = await archive();
  const firstText = Object.values(firstArchive).join('');
  assert.equal(firstText.split('\n').filter(Boolean).length, 1, 'Retry deduplication appends exactly one TXT line');
  assert.match(firstText, /^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} [+-]\d{2}:\d{2}\] NORTH \| Alice: 大家好 准备 开始！\n$/);
  assert.equal((await readFile(path.join(chatDirectory, '.htaccess'), 'utf8')).trim(), 'Require all denied', 'New archives include Apache access protection');

  const unicodeName = '桥'.repeat(29) + '😀';
  const longUnicodeName = unicodeName + '尾';
  await request('join', 'human-cora', {name: longUnicodeName}, {room: 'TABLE-2'});
  const unicodeSeat = await request('sit', 'human-cora', {seat: 'north', name: longUnicodeName}, {room: 'TABLE-2'});
  assert.equal(unicodeSeat.seats.north.name, unicodeName, 'Long player names are capped at 30 Unicode characters without corrupting UTF-8');
  const secondTable = await request('chat_send', 'human-cora', {text: 'Second table only', client_nonce: 'tablenonce-002'}, {room: 'TABLE-2'});
  assert.equal(secondTable.chat.messages.length, 1);
  assert.equal(secondTable.chat.messages[0].name, unicodeName, 'The complete Unicode display name appears in chat');
  assert.notEqual(secondTable.chat.session_id, sessionId);
  const firstTable = await request('status', 'human-bob', {}, {method: 'GET'});
  assert.equal(firstTable.chat.messages.length, 1);
  assert.doesNotMatch(JSON.stringify(firstTable.chat), /Second table only/);
  assert.doesNotMatch(Object.values(await archive()).join(''), /Second table only/);
  assert.match(Object.values(await archive('TABLE-2')).join(''), /Second table only/);

  await request('chat_send', 'human-alice', {text: 'GET is rejected', client_nonce: 'methodnonce-001'}, {method: 'GET', expected: 405});
  for (const fields of [
    {text: '   '}, {text: '桥'.repeat(501)}, {'text[]': 'A PHP array'},
    {text: 'Bad nonce', client_nonce: '../path'}, {text: 'Bad nonce type', 'client_nonce[]': 'arrayvalue'}
  ]) await request('chat_send', 'human-alice', fields, {expected: 400});
  await request('status', 'human-alice', {}, {room: 'TABLE-5', method: 'GET', expected: 400});

  const archiveBackup = path.join(docroot, 'chat-archive-backup');
  await rename(chatDirectory, archiveBackup);
  await writeFile(chatDirectory, 'A regular file blocks chat directory creation.', 'utf8');
  try {
    const failed = await request('chat_send', 'human-alice', {text: '恢复成功', client_nonce: 'failure-retry-001'}, {expected: 500});
    assert.equal(failed.error, 'Cannot save chat message. Please try again.');
    const unchanged = await request('status', 'human-bob', {}, {method: 'GET'});
    assert.equal(unchanged.chat.messages.length, 1);
    assert.equal(unchanged.chat.revision, 1, 'A failed TXT write does not mutate the room conversation');
  } finally {
    await rm(chatDirectory);
    await rename(archiveBackup, chatDirectory);
  }
  assert.deepEqual(await archive(), firstArchive, 'Failed storage does not alter previous TXT logs');
  const recovered = await request('chat_send', 'human-alice', {text: '恢复成功', client_nonce: 'failure-retry-001'});
  assert.equal(recovered.chat.messages.length, 2, 'The failed nonce can be retried after storage recovers');
  assert.equal(recovered.chat.revision, 2);
  const storedArchives = await archive();
  assert.equal(Object.values(storedArchives).join('').split('\n').filter(Boolean).length, 2);

  await stopServer();
  await startServer();
  const restarted = await request('status', 'human-bob', {}, {method: 'GET'});
  assert.equal(restarted.chat.session_id, sessionId, 'Conversation identity survives server restart');
  assert.equal(restarted.chat.revision, 2);
  assert.deepEqual(restarted.chat.messages, recovered.chat.messages, 'Conversation content survives server restart');
  assert.deepEqual(await archive(), storedArchives, 'Restart preserves TXT archives');
  await stopServer();

  const roomFile = path.join(docroot, 'minibridge-data/TABLE-1.json');
  const expired = JSON.parse(await readFile(roomFile, 'utf8'));
  const oldTimestamp = Math.floor(Date.now() / 1000) - 301;
  expired.created_at = oldTimestamp;
  expired.host_seen_at = oldTimestamp;
  for (const seat of Object.values(expired.seats)) if (seat) seat.seen_at = oldTimestamp;
  await writeFile(roomFile, JSON.stringify(expired), 'utf8');
  await startServer();
  const cleared = await request('status', 'spectator-test', {}, {method: 'GET'});
  assert.equal(cleared.player_count, 0);
  assert.equal(cleared.game, null);
  assert.equal(cleared.chat.can_send, false);
  assert.equal(cleared.chat.revision, 0);
  assert.deepEqual(cleared.chat.messages, []);
  assert.notEqual(cleared.chat.session_id, sessionId, 'Idle release starts a new empty conversation');
  assert.deepEqual(await archive(), storedArchives, 'Idle release preserves historical TXT files');
  assertPublicChat(cleared.chat);
  // A real Exit request releases the last human without waiting for idle cleanup.
  const exitRoom = {room:'TABLE-3'};
  await request('join','exit-alice',{name:'Alice'},exitRoom);
  await request('sit','exit-alice',{seat:'south',name:'Alice'},exitRoom);
  await request('join','exit-bob',{name:'Bob'},exitRoom);
  await request('sit','exit-bob',{seat:'west',name:'Bob'},exitRoom);
  for (const seat of ['north','east']) {
    const ddsRobot=await request('set_seat_mode','exit-alice',{seat,mode:'robot'},exitRoom);
    assert.equal(ddsRobot.seats[seat].name,'Robot(DDS)','Table 3 creates DDS robots');
  }
  const exitChat=await request('chat_send','exit-alice',{text:'Archive survives leaving',client_nonce:'exit-archive-001'},exitRoom);
  const exitArchive=await archive('TABLE-3');
  await stopServer();
  const exitFile=path.join(docroot,'minibridge-data/TABLE-3.json');
  const readyForExit=JSON.parse(await readFile(exitFile,'utf8'));
  readyForExit.start_at=Math.floor(Date.now()/1000)-1;
  await writeFile(exitFile,JSON.stringify(readyForExit),'utf8');
  await startServer();
  const active=await request('status','exit-observer',{},exitRoom);
  assert(active.game,'The table has started before anyone exits');
  await request('leave','exit-alice',{}, {...exitRoom,method:'GET',expected:405});
  const observerExit=await request('leave','exit-observer',{},exitRoom);
  assert.equal(observerExit.player_count,4,'An observer leaving preserves all four occupants');
  assert(observerExit.game,'An observer leaving preserves the board');
  const earlierExit=await request('leave','exit-alice',{},exitRoom);
  assert.equal(earlierExit.your_seat,null);
  assert.equal(earlierExit.seats.south,null,'The departing player immediately vacates their seat');
  assert.equal(earlierExit.player_count,3);
  assert(earlierExit.game,'The board remains while Bob is seated');
  assert.equal((await request('status','exit-bob',{},exitRoom)).is_host,true,'The remaining player inherits host ownership');
  const finalExit=await request('leave','exit-bob',{},exitRoom);
  assert.equal(finalExit.game,null,'The last human exit immediately ends the game');
  assert.equal(finalExit.player_count,0,'Robot seats are cleared on the last human exit');
  assert.deepEqual(Object.values(finalExit.seats),[null,null,null,null]);
  assert.equal(finalExit.start_at,null);
  assert.equal(finalExit.countdown,0);
  assert.equal(finalExit.chat.can_send,false);
  assert.deepEqual(finalExit.chat.messages,[]);
  assert.notEqual(finalExit.chat.session_id,exitChat.chat.session_id);
  assert.deepEqual(await archive('TABLE-3'),exitArchive,'Explicit release preserves the historical TXT archive');
  const observedRelease=await request('status','exit-observer',{},exitRoom);
  assert.equal(observedRelease.game,null,'Observers see the table waiting on their next poll');
  const retryExit=await request('leave','exit-bob',{},exitRoom);
  assert.equal(retryExit.chat.session_id,finalExit.chat.session_id,'An exit retry is idempotent');
  const lobby=await request('lobby','exit-observer',{},exitRoom);
  assert.equal(lobby.tables[2].phase,'waiting');
  assert.equal(lobby.tables[2].in_progress,false);
  assert.equal(lobby.tables[2].player_count,0);
  await request('join','new-player',{name:'New player'},exitRoom);
  const newPlayer=await request('sit','new-player',{seat:'south',name:'New player'},exitRoom);
  assert.equal(newPlayer.your_seat,'south');
  assert.equal(newPlayer.is_host,true,'The cleared table accepts a new host immediately');
  assert.equal(newPlayer.game,null);
  assert.equal(newPlayer.countdown,0,'One new player cannot trigger a stale countdown');
  // A local DDS endpoint chooses a different legal card than the basic robot.
  // All room data remains in the isolated temporary server, with no live DDS access.
  await stopServer();
  const ddsRequests=[];
  ddsServer=createHttpServer((request,response)=>{
    let body='';request.on('data',chunk=>{body+=chunk.toString()});
    request.on('end',()=>{
      const payload=JSON.parse(body);ddsRequests.push(payload);
      response.writeHead(200,{'Content-Type':'application/json'});
      response.end(JSON.stringify({card:payload.hands[payload.turn][0]}));
    });
  });
  await new Promise(resolve=>ddsServer.listen(0,'127.0.0.1',resolve));
  environment.MINIBRIDGE_DDS_URL=`http://127.0.0.1:${ddsServer.address().port}/play`;
  const ranks=[...'AKQJT98765432'];
  const robotHands={north:ranks.map(rank=>'H'+rank),east:ranks.map(rank=>'D'+rank),south:ranks.map(rank=>'C'+rank),west:ranks.map(rank=>'S'+rank)};
  const robotRooms=['TABLE-1','TABLE-2','TABLE-3','TABLE-4'];
  for(const room of robotRooms){
    const now=Math.floor(Date.now()/1000);
    const state={room,created_at:now,host_id:'route-human',host_seen_at:now,start_at:null,
      seats:Object.fromEntries(['north','east','south','west'].map(seat=>[seat,seat==='south'?{id:'route-human',name:'Human',seen_at:now}:{id:'robot-'+seat,name:'Robot',robot:true,seen_at:now,robot_engine:room==='TABLE-1'?'dds':'basic'}])),
      game:{board:1,vulnerability:'none',phase:'play',hcp:{north:10,east:10,south:10,west:10},declaring_side:'NS',declarer:'south',dummy:'north',
        hands:structuredClone(robotHands),initial_hands:structuredClone(robotHands),contract:{type:'partscore',level:1,strain:'NT',target:7},turn:'west',current_trick:[],completed_tricks:[],
        tricks:{NS:0,EW:0},seat_tricks:{north:0,east:0,south:0,west:0},robot_due_at:0,next_play_at:0,score:null}};
    await writeFile(path.join(docroot,'minibridge-data',room+'.json'),JSON.stringify(state),'utf8');
  }
  await startServer();
  for(const [index,room] of robotRooms.entries()){
    const played=await request('status','route-human',{}, {room});
    assert.equal(played.game.current_trick[0].card,index===0?'S2':'SA','The configured table type selects the basic or DDS move');
    assert.equal(ddsRequests.length,index,'Table 1 never calls DDS; each of Tables 2–4 calls it once');
    for(const seat of ['north','east','west'])assert.equal(played.seats[seat].name,index===0?'Robot(Basic)':'Robot(DDS)');
    const stored=JSON.parse(await readFile(path.join(docroot,'minibridge-data',room+'.json'),'utf8'));
    for(const seat of ['north','east','west'])assert.equal(stored.seats[seat].robot_engine,index===0?'basic':'dds','Old robot settings adopt the fixed table policy');
  }
  const robotLobby=await request('lobby','observer');
  for(const [index,table] of robotLobby.tables.entries())assert.equal(table.seats.west.name,index===0?'Robot(Basic)':'Robot(DDS)');
  for(const room of ['TABLE-3','TABLE-4']){
    const stateFile=path.join(docroot,'minibridge-data',room+'.json');
    const state=JSON.parse(await readFile(stateFile,'utf8'));
    state.game=null;state.start_at=Date.now()/1000-6;
    await writeFile(stateFile,JSON.stringify(state),'utf8');
    const started=await request('status','route-human',{}, {room});
    assert.match(started.game.board_code,/^0[1-6]\d{6}[1-3]$/,'Countdown starts with a championship source code');
    if(room==='TABLE-4')assert.equal(started.game.board_code.slice(-1),'3');
    assert.equal((await request('status','watcher',{}, {room})).game.board_code,started.game.board_code,'All viewers share the same source code');
    const stored=JSON.parse(await readFile(stateFile,'utf8'));const previousKey=stored.game.championship_key;
    stored.game.phase='complete';stored.game.tricks={NS:10,EW:3};
    stored.game.contract={type:'game',level:4,strain:'H',target:10};
    await writeFile(stateFile,JSON.stringify(stored),'utf8');
    const next=await request('next_board','route-human',{}, {room});
    assert.equal(next.game.board,2);assert.match(next.game.board_code,/^0[1-6]\d{6}[1-3]$/);
    if(room==='TABLE-4')assert.equal(next.game.board_code.slice(-1),'3');
    assert.notEqual(JSON.parse(await readFile(stateFile,'utf8')).game.championship_key,previousKey,'Next Board selects a fresh eligible championship deal');
    const exited=await request('leave','route-human',{}, {room});assert.equal(exited.game,null,'Final exit also clears the championship game');
  }
  console.log('MiniBridge chat HTTP integration passed: real human messages, UTF-8 TXT files, permissions, retry deduplication, table isolation, validation, storage failure/recovery, restart, idle cleanup, API lint and PHP unit suites.');
  console.log('Fixed robot routing passed: Table 1 bypasses DDS; Tables 2–4 use DDS moves, with consistent seat labels and migrated settings.');
} finally {
  await stopServer();
  if(ddsServer)await new Promise(resolve=>ddsServer.close(resolve));
  // Resolve and verify the exact temporary directory before recursive deletion.
  const resolved = await realpath(docroot);
  assert.equal(path.dirname(resolved).toLowerCase(), temporaryRoot.toLowerCase());
  assert(path.basename(resolved).startsWith('minibridge-chat-api-'));
  await rm(resolved, {recursive: true, force: true});
}
