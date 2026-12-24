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
const rooms = ['TABLE-1', 'TABLE-2', 'TABLE-3', 'TABLE-4', 'TABLE-5'];
const deck = ['S', 'H', 'C', 'D'].flatMap(suit => [...'AKQJT98765432'].map(rank => suit + rank));
const hands = Object.fromEntries(seats.map((seat, index) => [seat, deck.filter((_, card) => card % 4 === index)]));
const occupants = Object.fromEntries(seats.map((seat, index) => [seat, {id: `p-${seat}`, name: ['Alice', 'Bob', 'Carol', 'David'][index], robot: false}]));
function spectatorFixture(phase = 'play') {
  return {room: 'TABLE-1', seats: occupants, player_count: 4, your_seat: null, is_host: false,
    is_spectator: true, countdown: 0, game: {
      board: 1, vulnerability: 'none', phase, hcp: {north: 15, east: 7, south: 10, west: 8},
      declaring_side: 'NS', declarer: 'north', dummy: 'south',
      contract: phase === 'contract' ? null : {level: 4, strain: 'H', target: 10}, turn: 'north',
      current_trick: [], hand: [], dummy_hand: null, declarer_hand: null,
      spectator_hands: structuredClone(hands), revealed_hands: null,
      tricks: {NS: 0, EW: 0}, seat_tricks: {north: 0, east: 0, south: 0, west: 0}, score: null
    }};
}
const empty = {room: 'TABLE-1', seats: Object.fromEntries(seats.map(seat => [seat, null])),
  player_count: 0, your_seat: null, is_host: false, is_spectator: false, game: null};
const lobbyFixtures = rooms.map((room, index) => ({room, seats: index === 0 ? occupants : index === 1 ? {...occupants, south: null} : empty.seats,
  player_count: index === 0 ? 4 : index === 1 ? 3 : 0,
  phase: index === 0 ? 'play' : 'waiting', in_progress: index === 0, countdown: 0}));
const mime = {'.html': 'text/html', '.js': 'text/javascript', '.mjs': 'text/javascript', '.wasm': 'application/wasm', '.css': 'text/css', '.png': 'image/png'};
const server = createServer(async (request, response) => {
  try {
    const pathname = decodeURIComponent(new URL(request.url, 'http://localhost').pathname);
    const filename = path.resolve(root, '.' + pathname);
    if (!filename.startsWith(root + path.sep)) throw new Error('Outside test root');
    const contents = await readFile(filename);
    response.writeHead(200, {'Content-Type': mime[path.extname(filename)] || 'application/octet-stream'});
    response.end(contents);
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
const errors = [];
async function newPage() {
  const page = await browser.newPage({viewport: {width: 1440, height: 900}});
  page.on('pageerror', error => errors.push(error.message));
  await page.addInitScript(() => { window.Worker = class {postMessage() {} terminate() {}}; });
  await page.clock.install();
  return page;
}
function requestParams(route) {
  return Object.fromEntries(new URLSearchParams(route.request().method() === 'GET' ? new URL(route.request().url()).search : route.request().postData()));
}
async function assertObserver(page, expectedCards) {
  assert.equal(await page.locator('#login-overlay').isVisible(), false, 'Observers enter without a display-name prompt');
  assert.equal(await page.locator('#review-hands .review-hand').count(), 4);
  assert.equal(await page.locator('#review-hands .review-card').count(), expectedCards);
  assert.equal(await page.locator('#review-hands button,#player-hand button,#dummy-table-hand button').count(), 0, 'No observer card is playable');
  assert.equal(await page.locator('#player-hand .playing-card').count(), 0);
  for (const id of ['robot-setup', 'contract-panel', 'next-board-table']) assert.equal(await page.locator(`#${id}`).isVisible(), false, `${id} is unavailable to spectators`);
  assert.match(await page.locator('#viewer-position').textContent(), /Watching/);
  for (const seat of seats) assert.match(await page.locator(`.review-${seat} .review-label`).textContent(), new RegExp(seat.toUpperCase()));
}
async function assertGeometry(page) {
  const overlap = await page.evaluate(() => {
    const intersects = (a, b) => Math.min(a.right, b.right) - Math.max(a.left, b.left) > .1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > .1;
    const handCards = [...document.querySelectorAll('.review-card')].map(card => card.getBoundingClientRect());
    const played = [...document.querySelectorAll('.played-card')].map(card => card.getBoundingClientRect());
    const badge = document.getElementById('viewer-position').getBoundingClientRect();
    return {overflow: document.documentElement.scrollWidth > innerWidth,
      cardsAndTrick: handCards.some(card => played.some(trick => intersects(card, trick))),
      badgeAndCards: handCards.some(card => intersects(card, badge)),
      badgeAndTopSeat: intersects(badge, document.querySelector('.seat.north').getBoundingClientRect())};
  });
  assert.equal(overlap.overflow, false, 'Watching does not cause horizontal scrolling');
  assert.equal(overlap.cardsAndTrick, false, 'Current trick stays clear of all four hands');
  assert.equal(overlap.badgeAndCards, false, 'The watching indicator stays visible beside the cards');
  assert.equal(overlap.badgeAndTopSeat, false, 'The watching indicator stays clear of the top player name');
}
try {
  await mkdir(path.join(root, 'tests/artifacts'), {recursive: true});
  const lobby = await newPage();
  let tables = structuredClone(lobbyFixtures), unavailable = false, polls = 0;
  await lobby.route('**/minibridge-room-api.php*', route => {
    assert.deepEqual(requestParams(route), {action: 'lobby'}, 'Lobby polling reads only the table summary');
    assert.equal(route.request().method(), 'GET'); polls++;
    return route.fulfill(unavailable ? {status: 503, json: {error: 'Unavailable'}} : {json: {tables}});
  });
  await lobby.goto(`${origin}/bridge-practice.html`);
  await lobby.waitForFunction(() => document.querySelector('[data-room="TABLE-1"] [data-seat="north"]').textContent === 'Alice');
  assert.equal(await lobby.locator('.practice-table[data-room]').count(), 5);
  assert.deepEqual(await lobby.locator('[data-room="TABLE-1"] [data-seat]').allTextContents(), ['Alice', 'Bob', 'Carol', 'David']);
  assert.equal(await lobby.locator('[data-room="TABLE-2"] [data-seat="south"]').textContent(), 'Open');
  assert.equal(new URL(await lobby.locator('[data-room="TABLE-1"] a').evaluate(link => link.href)).searchParams.get('watch'), '1');
  assert.equal(new URL(await lobby.locator('[data-room="TABLE-2"] a').evaluate(link => link.href)).searchParams.get('watch'), null);
  for (const viewport of [{width: 1440, height: 900}, {width: 820, height: 1180}]) {
    await lobby.setViewportSize(viewport);
    await lobby.locator('.practice-option').first().screenshot({path: path.join(root, `tests/artifacts/minibridge-lobby-names-${viewport.width}x${viewport.height}.png`)});
    assert.equal(await lobby.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
  }
  tables[0].seats.north.name = '<img src=x onerror="alert(1)">';
  await lobby.clock.runFor(3000);
  await lobby.waitForFunction(() => document.querySelector('[data-room="TABLE-1"] [data-seat="north"]').textContent.startsWith('<img'));
  assert.equal(await lobby.locator('.practice-table img').count(), 0, 'Names remain text even if they resemble HTML');
  assert.equal(await lobby.locator('[data-room="TABLE-1"] [data-seat="north"]').textContent(), tables[0].seats.north.name);
  unavailable = true;
  await lobby.clock.runFor(3000);
  await lobby.waitForFunction(() => document.querySelector('.practice-table-status').textContent.includes('unavailable'));
  assert.equal(await lobby.locator('[data-room="TABLE-1"] [data-seat="north"]').textContent(), tables[0].seats.north.name, 'An outage preserves the last seat names');
  assert.ok(polls >= 3);
  await lobby.close();

  const observer = await newPage();
  let state = spectatorFixture('contract');
  const requests = [];
  await observer.route('**/minibridge-room-api.php*', route => { requests.push(requestParams(route)); return route.fulfill({json: state}); });
  await observer.goto(`${origin}/mini-bridge-robots.html?room=TABLE-1&watch=1`);
  await observer.waitForFunction(() => document.querySelectorAll('.review-card').length === 52);
  await assertObserver(observer, 52);
  state = spectatorFixture('play'); state.game.spectator_hands.north.shift(); state.game.current_trick = [{seat: 'north', card: hands.north[0]}]; state.game.turn = 'east';
  await observer.clock.runFor(1000);
  await observer.waitForFunction(() => document.querySelectorAll('.review-card').length === 51);
  await assertObserver(observer, 51);
  assert.equal(await observer.locator('.played-card').count(), 1);
  for (const viewport of [{width: 1440, height: 900}, {width: 1024, height: 768}, {width: 820, height: 1180}]) {
    await observer.setViewportSize(viewport); await assertGeometry(observer);
    await observer.screenshot({path: path.join(root, `tests/artifacts/minibridge-spectator-${viewport.width}x${viewport.height}.png`), fullPage: true});
  }
  state = spectatorFixture('complete'); state.game.spectator_hands = Object.fromEntries(seats.map(seat => [seat, []])); state.game.revealed_hands = hands;
  state.game.tricks = {NS: 10, EW: 3}; state.game.score = {score: 420, ns_score: 420, ew_score: -420, text: 'Made 10', non_vulnerable_score: 420, vulnerable_score: 620, declarer_vulnerable: false};
  await observer.clock.runFor(1000);
  await observer.waitForFunction(() => !document.getElementById('table-complete-actions').hidden);
  await assertObserver(observer, 52);
  assert.equal(await observer.locator('#board-results').isVisible(), true);
  const before = requests.length;
  await observer.evaluate(() => { document.getElementById('next-board-table').click(); document.getElementById('set-contract').click(); });
  assert.equal(requests.length, before, 'Even forced clicks on hidden observer controls issue no mutations');
  state = empty;
  await observer.clock.runFor(1000);
  await observer.waitForFunction(() => document.querySelectorAll('.review-card').length === 0);
  assert.equal(await observer.locator('#login-overlay').isVisible(), false);
  assert.equal(await observer.locator('.seat.available').count(), 0, 'Clearing a watched table does not make its viewer a player');
  assert.ok(requests.every(request => request.action === 'status'), 'Watching polls never join, sit or play');
  await observer.close();

  const direct = await newPage();
  await direct.route('**/minibridge-room-api.php*', route => route.fulfill({json: spectatorFixture('opening_lead')}));
  await direct.goto(`${origin}/mini-bridge-robots.html?room=TABLE-1`);
  await direct.locator('#player-code').waitFor({state:'visible'});
  await direct.locator('#guest-tab').click();await direct.locator('#player-name').fill('Observer');await direct.locator('#login-form button').click();
  await direct.waitForFunction(() => document.querySelectorAll('.review-card').length === 52);
  await assertObserver(direct, 52);
  await direct.close();

  const player = await newPage();
  await player.addInitScript(() => localStorage.setItem('btfPlayerId', 'p-north'));
  const playerRequests = [];
  let playerState = spectatorFixture('contract'); playerState.your_seat = 'north'; playerState.is_spectator = false; playerState.is_host = true;
  playerState.game.spectator_hands = null; playerState.game.hand = hands.north; playerState.game.dummy_hand = hands.south;
  await player.route('**/minibridge-room-api.php*', route => { playerRequests.push(requestParams(route)); return route.fulfill({json: playerState}); });
  await player.goto(`${origin}/mini-bridge-robots.html?room=TABLE-1&watch=1`);
  await player.waitForFunction(() => !document.getElementById('contract-panel').hidden);
  assert.equal(await player.locator('.review-card').count(), 0, 'A seated watch URL keeps the player visibility rules');
  assert.equal(await player.locator('#player-hand .playing-card').count(), 13);
  assert.equal(await player.locator('#dummy-table-hand .dummy-table-card').count(), 13);
  assert.equal(await player.locator('.table-room').evaluate(table => table.classList.contains('watching')), false);
  playerState = {...playerState, test_revision: 'heartbeat'};
  await player.clock.runFor(1000);
  await player.waitForFunction(() => lastState.test_revision === 'heartbeat');
  assert.ok(playerRequests.some(request => request.action === 'join' && request.name === 'Alice'), 'Existing players resume their own name and heartbeat');
  playerState = {...playerState, game: {...playerState.game, phase: 'play', contract: {level: 4, strain: 'H', target: 10}}};
  await player.locator('#set-contract').click();
  assert.equal(playerRequests.at(-1).action, 'contract', 'The seated declarer still controls bidding');
  await player.waitForFunction(() => lastState.game.phase === 'play');
  assert.equal(await player.locator('#player-hand button').count(), 13, 'The seated player retains legal card controls');
  await player.close();
  assert.deepEqual(errors, [], 'Lobby and spectator UI have no unhandled browser errors');
  console.log('Four live seat lists, safe names, lobby watch links, live spectator hands/polls, read-only controls, review and seated-player identity passed.');
} finally {
  await browser.close(); await new Promise(resolve => server.close(resolve));
}
