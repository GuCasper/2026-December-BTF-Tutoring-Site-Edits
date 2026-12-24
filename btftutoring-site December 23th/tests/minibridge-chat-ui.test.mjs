import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile, mkdir, access} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import path from 'node:path';
import {createRequire} from 'node:module';

const root = path.resolve(fileURLToPath(new URL('..', import.meta.url)));
const require = createRequire(import.meta.url);
let chromium;
try { ({chromium} = require('playwright')); }
catch { ({chromium} = require('C:/Users/muxin/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright')); }
const seats = ['north', 'east', 'south', 'west'];
const deck = ['S', 'H', 'C', 'D'].flatMap(suit => [...'AKQJT98765432'].map(rank => suit + rank));
const hands = Object.fromEntries(seats.map((seat, index) => [seat, deck.filter((_, card) => card % 4 === index)]));
const singleSuitHands = Object.fromEntries(seats.map((seat, index) => [seat, [...'AKQJT98765432'].map(rank => ['S', 'H', 'D', 'C'][index] + rank)]));
const occupants = Object.fromEntries(seats.map((seat, index) => [seat, {id: `p-${seat}`, name: ['Alice', 'Bob', 'Carol', 'David'][index], robot: false}]));
const initialMessages = [
  {id: 'first', seat: 'east', name: '<img src=x onerror="alert(1)">', text: '<script>window.chatInjected=true</script> & hello', created_at: '2026-10-02T12:34:00-04:00'},
  {id: 'second', seat: 'south', name: 'Carol', text: 'Good luck, everyone!', created_at: '2026-10-02T12:34:05-04:00'}
];
const analysis = {tricks: Object.fromEntries(seats.map(seat => [seat, {C: 7, D: 8, H: 10, S: 9, NT: 10}])), par: {score_ns: 420, score_ew: -420, contracts: ['4H by NS']}};
function fixture({spectator = false, phase = 'play', cards = hands, revision = 'initial'} = {}) {
  const complete = phase === 'complete';
  return {room: 'TABLE-1', test_revision: revision, seats: structuredClone(occupants), player_count: 4,
    your_seat: spectator ? null : 'north', is_host: !spectator, is_spectator: spectator, countdown: 0,
    chat: {session_id: 'table-1-chat-session', revision: initialMessages.length, messages: structuredClone(initialMessages), can_send: !spectator},
    game: {board: 1, vulnerability: 'none', phase, hcp: {north: 15, east: 7, south: 10, west: 8},
      declaring_side: 'NS', declarer: 'north', dummy: 'south', contract: {level: 4, strain: 'H', target: 10}, turn: 'north',
      current_trick: complete ? [] : [{seat: 'west', card: 'C2'}],
      hand: spectator || complete ? [] : cards.north, dummy_hand: spectator || complete ? null : cards.south, declarer_hand: null,
      spectator_hands: spectator && !complete ? structuredClone(cards) : null,
      revealed_hands: complete ? structuredClone(cards) : null,
      tricks: complete ? {NS: 10, EW: 3} : {NS: 0, EW: 1}, seat_tricks: {north: 4, east: 2, south: 6, west: 1},
      score: complete ? {score: 420, ns_score: 420, ew_score: -420, text: 'Made 10', non_vulnerable_score: 420, vulnerable_score: 620, declarer_vulnerable: false} : null
    }};
}
const mime = {'.html': 'text/html', '.js': 'text/javascript', '.mjs': 'text/javascript', '.wasm': 'application/wasm', '.css': 'text/css', '.png': 'image/png'};
const server = createServer(async (request, response) => {
  try {
    const pathname = decodeURIComponent(new URL(request.url, 'http://localhost').pathname);
    const filename = path.resolve(root, '.' + pathname);
    if (!filename.startsWith(root + path.sep)) throw new Error('Outside test root');
    response.writeHead(200, {'Content-Type': mime[path.extname(filename)] || 'application/octet-stream'});
    response.end(await readFile(filename));
  } catch { response.writeHead(404); response.end('Not found'); }
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = `http://127.0.0.1:${server.address().port}`;
let executablePath = process.env.MINIBRIDGE_BROWSER;
if (!executablePath) {
  try { await access(chromium.executablePath()); }
  catch {
    for (const candidate of ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe']) {
      try { await access(candidate); executablePath = candidate; break; } catch {}
    }
  }
}
const browser = await chromium.launch({headless: true, ...(executablePath ? {executablePath} : {})});
const pageErrors = [];
async function newPage({identity = 'p-north'} = {}) {
  const page = await browser.newPage({viewport: {width: 1440, height: 900}});
  page.on('pageerror', error => pageErrors.push(error.message));
  await page.route('https://gc.zgo.at/**', route => route.fulfill({contentType: 'text/javascript', body: ''}));
  await page.addInitScript(identity => {
    localStorage.setItem('btfPlayerId', identity);
    window.__workers = [];
    window.Worker = class {
      constructor() { window.__workers.push(this); }
      postMessage(message) { this.request = message; }
      terminate() { this.terminated = true; }
    };
  }, identity);
  await page.clock.install();
  return page;
}
function params(route) {
  return Object.fromEntries(new URLSearchParams(route.request().method() === 'GET' ? new URL(route.request().url()).search : route.request().postData()));
}
async function tick(page, revision) {
  await page.clock.runFor(1000);
  await page.waitForFunction(revision => lastState?.test_revision === revision, revision);
}
async function checkLayout(page, viewport, label) {
  await page.setViewportSize(viewport);
  // Media-query change handlers run on the next frame when the browser clock is mocked.
  await page.clock.runFor(50);
  await page.waitForFunction(width => document.getElementById('message-panel').parentElement.matches(width <= 1100 ? '.side-panel' : '.table-room'), viewport.width);
  await page.evaluate(() => scrollTo(0, 0));
  const layout = await page.evaluate(() => {
    const rect = element => { const r = element.getBoundingClientRect(); return {left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, height: r.height}; };
    const intersects = (a, b) => Math.min(a.right, b.right) - Math.max(a.left, b.left) > .1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > .1;
    const inside = (a, b) => a.left >= b.left - .1 && a.right <= b.right + .1 && a.top >= b.top - .1 && a.bottom <= b.bottom + .1;
    const visible = selector => [...document.querySelectorAll(selector)].filter(element => element.getBoundingClientRect().height > 0).map(rect);
    const table = rect(document.querySelector('.table-room')), hint = rect(document.getElementById('message-panel'));
    const chat = rect(document.getElementById('chat-panel'));
    const cards = visible('.playing-card,.dummy-table-card,.review-card,.played-card');
    const result = document.getElementById('board-results');
    return {horizontalOverflow: document.documentElement.scrollWidth > innerWidth,
      table, hint, chat, hintIsLeft: hint.left <= table.left + table.width / 3,
      hintIsLow: hint.top > table.top + table.height / 2,
      hintWithinTable: inside(hint, table),
      hintBelowTable: hint.top >= table.bottom - .1,
      hintAndCards: cards.some(card => intersects(card, hint)),
      chatAndCards: cards.some(card => intersects(card, chat)),
      chatAndTable: intersects(chat, table),
      hintAndResults: result.getBoundingClientRect().height > 0 && intersects(hint, rect(result)),
      chatContentOverflow: document.getElementById('chat-panel').scrollWidth > document.getElementById('chat-panel').clientWidth + 1};
  });
  const context = `${label} at ${viewport.width}×${viewport.height}`;
  assert.equal(layout.horizontalOverflow, false, `Horizontal page overflow: ${context}`);
  assert.equal(layout.hintIsLeft, true, `Step message should be at the left: ${context}`);
  assert.equal(layout.hintIsLow, true, `Step message should be at the bottom: ${context}`);
  if (viewport.width > 1100) assert.equal(layout.hintWithinTable, true, `Desktop step message should stay within the table: ${context}`);
  else assert.equal(layout.hintBelowTable, true, `Tablet step message should stay below the table at the left: ${context}`);
  for (const collision of ['hintAndCards', 'chatAndCards', 'chatAndTable', 'hintAndResults', 'chatContentOverflow']) assert.equal(layout[collision], false, `${collision}: ${context}`);
  for (const selector of ['#chat-input', '#chat-send']) {
    await page.locator(selector).scrollIntoViewIfNeeded();
    assert.equal(await page.locator(selector).evaluate(element => { const r = element.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth; }), true, `${selector} should be reachable: ${context}`);
  }
  await page.evaluate(() => scrollTo(0, 0));
  await page.screenshot({path: path.join(root, `tests/artifacts/minibridge-chat-${label}-${viewport.width}x${viewport.height}.png`), fullPage: true});
}

try {
  await mkdir(path.join(root, 'tests/artifacts'), {recursive: true});
  const player = await newPage();
  let state = fixture(), rejectSend = false, nextId = 3, delayNextPoll = false, releasePoll, startedPoll;
  const requests = [];
  const mock = route => {
    const request = params(route); requests.push(request);
    if (delayNextPoll && request.action === 'join') {
      delayNextPoll = false;
      const oldState = structuredClone(state); oldState.test_revision = 'late-poll-response';
      return new Promise(resolve => {
        releasePoll = async () => { await route.fulfill({json: oldState}); resolve(); };
        startedPoll();
      });
    }
    if (request.action === 'chat_send') {
      if (rejectSend) return route.fulfill({status: 503, json: {error: 'Chat could not be saved. Try again.'}});
      state.chat.messages.push({id: String(nextId++), seat: 'north', name: 'Alice', text: request.text, created_at: '2026-10-02T12:35:00-04:00'});
      state.chat.revision++;
    }
    return route.fulfill({json: structuredClone(state)});
  };
  await player.route('**/minibridge-room-api.php*', mock);
  await player.goto(`${origin}/mini-bridge-robots.html?room=TABLE-1&watch=1`);
  await player.waitForFunction(() => document.getElementById('chat-messages').textContent.includes('Good luck, everyone!'));
  assert.equal(await player.locator('#hint-button').count(), 0, 'Show Rules has been removed');
  assert.equal(await player.locator('#chat-panel').isVisible(), true);
  assert.equal(await player.locator('#chat-input').isDisabled(), false, 'A seated human can compose a message');
  assert.equal(await player.locator('#chat-messages img,#chat-messages script').count(), 0, 'Chat names and messages are rendered as plain text');
  assert.equal(await player.evaluate(() => window.chatInjected), undefined);
  assert.match(await player.locator('#chat-messages').textContent(), /<img src=x onerror="alert\(1\)">/);
  const logBefore = await player.locator('#chat-messages').textContent();
  await player.locator('#chat-input').fill('An unfinished draft');
  state.test_revision = 'repeat'; await tick(player, 'repeat');
  assert.equal(await player.locator('#chat-messages').textContent(), logBefore, 'Polling does not duplicate existing messages');
  assert.equal(await player.locator('#chat-input').inputValue(), 'An unfinished draft', 'Polling preserves a composing draft');
  state.chat.messages.push({id: 'remote', seat: 'east', name: 'Bob', text: 'A message from another player', created_at: '2026-10-02T12:35:05-04:00'});
  state.chat.revision++;
  state.test_revision = 'new-message'; await tick(player, 'new-message');
  assert.match(await player.locator('#chat-messages').textContent(), /A message from another player/);
  assert.equal(await player.locator('#chat-input').inputValue(), 'An unfinished draft');

  const secondTab = await newPage();
  await secondTab.route('**/minibridge-room-api.php*', mock);
  await secondTab.goto(`${origin}/mini-bridge-robots.html?room=TABLE-1&watch=1`);
  await secondTab.waitForFunction(() => document.getElementById('chat-messages').textContent.includes('A message from another player'));
  await player.locator('#chat-input').fill('Hello from North');
  const beforeComposition = requests.filter(request => request.action === 'chat_send').length;
  await player.locator('#chat-input').evaluate(input => input.dispatchEvent(new CompositionEvent('compositionstart', {bubbles: true})));
  await player.locator('#chat-input').press('Enter');
  assert.equal(requests.filter(request => request.action === 'chat_send').length, beforeComposition, 'Confirming an IME composition does not send the message');
  await player.locator('#chat-input').evaluate(input => input.dispatchEvent(new CompositionEvent('compositionend', {bubbles: true})));
  await player.locator('#chat-input').press('Enter');
  await player.waitForFunction(() => document.getElementById('chat-messages').textContent.includes('Hello from North'));
  assert.equal(requests.filter(request => request.action === 'chat_send' && request.text === 'Hello from North').length, 1, 'Enter sends exactly one message');
  assert.equal(await player.locator('#chat-input').inputValue(), '', 'Successful send clears the composer');
  state.test_revision = 'multitab'; await tick(secondTab, 'multitab');
  assert.match(await secondTab.locator('#chat-messages').textContent(), /Hello from North/, 'Other tabs receive the same room chat');
  await secondTab.close();

  const pollStarted = new Promise(resolve => { startedPoll = resolve; });
  delayNextPoll = true; await player.clock.runFor(1000); await pollStarted;
  await player.locator('#chat-input').fill('New message survives an older poll');
  await player.locator('#chat-send').click();
  await player.waitForFunction(() => document.getElementById('chat-messages').textContent.includes('New message survives an older poll'));
  await releasePoll();
  await player.waitForFunction(() => lastState?.test_revision === 'late-poll-response');
  assert.match(await player.locator('#chat-messages').textContent(), /New message survives an older poll/, 'A delayed poll cannot remove a successfully sent message');

  rejectSend = true;
  await player.locator('#chat-input').fill('Keep this draft after failure');
  await player.locator('#chat-send').click();
  await player.waitForFunction(() => document.getElementById('chat-status').textContent.includes('could not be saved'));
  const failedRequest = requests.filter(request => request.action === 'chat_send').at(-1);
  assert.ok(failedRequest.client_nonce, 'A message has a retry identity to avoid duplicate writes');
  assert.equal(await player.locator('#chat-input').inputValue(), 'Keep this draft after failure', 'Failed sends preserve the message for retry');
  assert.equal(await player.locator('#chat-input').isDisabled(), false, 'Composer is available after a failed send');
  state.test_revision = 'failure-poll'; await tick(player, 'failure-poll');
  assert.equal(await player.locator('#chat-input').inputValue(), 'Keep this draft after failure');
  assert.match(await player.locator('#chat-status').textContent(), /could not be saved/, 'Polling preserves the send error until retry');
  rejectSend = false;
  await player.locator('#chat-send').click();
  await player.waitForFunction(() => document.getElementById('chat-messages').textContent.includes('Keep this draft after failure'));
  assert.equal(requests.filter(request => request.action === 'chat_send').at(-1).client_nonce, failedRequest.client_nonce, 'Retrying unchanged text uses the same message identity');
  assert.equal(await player.locator('#chat-input').inputValue(), '');
  const newestVisible = await player.evaluate(() => {
    const list = document.getElementById('chat-messages'), message = list.querySelector('.chat-message:last-child');
    const a = list.getBoundingClientRect(), b = message.getBoundingClientRect();
    return {visible: b.bottom <= a.bottom + 1 && b.top >= a.top - 1, distance: list.scrollHeight - list.scrollTop - list.clientHeight};
  });
  assert.equal(newestVisible.visible, true, `The latest message should be visible when the user has not scrolled up (${JSON.stringify(newestVisible)})`);
  const viewports = [{width: 1884, height: 903}, {width: 1440, height: 900}, {width: 1024, height: 900}, {width: 820, height: 1180}, {width: 1366, height: 768}];
  for (const viewport of viewports) await checkLayout(player, viewport, 'play');

  const observer = await newPage({identity: 'observer'});
  let observerState = fixture({spectator: true});
  const observerRequests = [];
  await observer.route('**/minibridge-room-api.php*', route => { observerRequests.push(params(route)); return route.fulfill({json: observerState}); });
  await observer.goto(`${origin}/mini-bridge-robots.html?room=TABLE-1&watch=1`);
  await observer.waitForFunction(() => document.querySelectorAll('.review-card').length === 52);
  assert.equal(await observer.locator('#chat-input').isDisabled(), true, 'Spectators can read chat but cannot send');
  assert.equal(await observer.locator('#chat-send').isDisabled(), true);
  const before = observerRequests.length;
  await observer.evaluate(() => {
    document.getElementById('chat-input').value = 'Attempted observer post';
    document.getElementById('chat-form').dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
  });
  assert.equal(observerRequests.length, before, 'Forced spectator submission does not call chat_send');
  for (const viewport of viewports) await checkLayout(observer, viewport, 'watch');
  observerState = fixture({spectator: true, phase: 'complete', cards: singleSuitHands, revision: 'complete'});
  await tick(observer, 'complete');
  await observer.evaluate(analysis => {
    const worker = window.__workers.at(-1); worker.onmessage({data: {request_id: worker.request.request_id, analysis}});
  }, analysis);
  await observer.waitForFunction(() => !document.getElementById('dds-table').hidden);
  assert.equal(await observer.locator('.review-card').count(), 52);
  for (const viewport of viewports) await checkLayout(observer, viewport, 'complete');
  assert.ok(observerRequests.every(request => request.action === 'status'));
  await observer.close(); await player.close();

  // Exit waits for pending polling, saves the departure, then navigates away.
  const exitPage=await newPage();
  const exitRequests=[];
  let rejectExit=true,delayJoin=false,releaseJoin,joined,acknowledgeExit,leaveStarted;
  await exitPage.route('**/bridge-practice.html',route=>route.fulfill({contentType:'text/html',body:'<!doctype html><title>Table lobby</title><p>Waiting for players</p>'}));
  await exitPage.route('**/minibridge-room-api.php*',async route=>{
    const request=params(route);exitRequests.push(request);
    if(request.action==='join'&&delayJoin){delayJoin=false;joined();await new Promise(resolve=>{releaseJoin=resolve});}
    if(request.action==='leave'){
      assert.equal(route.request().method(),'POST');assert.equal(request.player_id,'p-north');
      if(rejectExit)return route.fulfill({status:500,json:{error:'Unable to leave. Please retry.'}});
      leaveStarted();await new Promise(resolve=>{acknowledgeExit=resolve});
      return route.fulfill({json:{...fixture(),your_seat:null,game:null,player_count:0,seats:Object.fromEntries(seats.map(seat=>[seat,null]))}});
    }
    return route.fulfill({json:fixture()});
  });
  await exitPage.goto(`${origin}/mini-bridge-robots.html?room=TABLE-1&watch=1`);
  await exitPage.waitForFunction(()=>lastState?.your_seat==='north');
  await exitPage.getByRole('link',{name:'Exit table',exact:true}).click();
  await exitPage.waitForFunction(()=>document.getElementById('turn-message').textContent.includes('Unable to leave'));
  assert.match(exitPage.url(),/mini-bridge-robots/,'A failed departure keeps the player at the table');
  assert.equal(await exitPage.locator('.back-link').textContent(),'Exit table','A failed departure enables retry');
  await exitPage.clock.runFor(1000);
  await exitPage.waitForFunction(()=>pendingRoomRequests.size===0);
  assert.equal(exitRequests.at(-1).action,'join','Polling resumes after the server rejects the departure');
  rejectExit=false;delayJoin=true;
  const joining=new Promise(resolve=>{joined=resolve});
  await exitPage.clock.runFor(1000);await joining;
  const leaving=new Promise(resolve=>{leaveStarted=resolve});
  await exitPage.getByRole('link',{name:'Exit table',exact:true}).click();
  assert.equal(await exitPage.locator('.back-link').getAttribute('aria-disabled'),'true');
  const beforeDrain=exitRequests.length;
  await exitPage.clock.runFor(3000);
  assert.equal(exitRequests.length,beforeDrain,'Exit stops polling while an existing request drains');
  assert.equal(exitRequests.filter(request=>request.action==='leave').length,1,'The second departure waits for the older join to finish');
  releaseJoin();await leaving;
  assert.match(exitPage.url(),/mini-bridge-robots/,'Navigation waits for the server to save the departure');
  const afterDeparture=exitRequests.length;
  await exitPage.clock.runFor(3000);
  assert.equal(exitRequests.length,afterDeparture,'No heartbeat can reacquire the table after departure');
  acknowledgeExit();await exitPage.waitForURL('**/bridge-practice.html');
  assert.deepEqual(exitRequests.slice(-2).map(request=>request.action),['join','leave']);
  await exitPage.close();
  assert.deepEqual(pageErrors, [], 'Table chat has no unhandled browser errors');
  console.log('Exit saves before navigation, drains polling and supports retry; safe chat text, shared polling, drafts, sends, spectators and 15 responsive table/chat layouts passed.');
} finally {
  await browser.close(); await new Promise(resolve => server.close(resolve));
}
