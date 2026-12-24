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
const rooms = ['TABLE-1', 'TABLE-2', 'TABLE-3', 'TABLE-4', 'TABLE-5'];
const mime = {'.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.png': 'image/png'};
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
const pageErrors = [];
async function newPage(viewport = {width: 1440, height: 900}) {
  const page = await browser.newPage({viewport});
  page.on('pageerror', error => pageErrors.push(error.message));
  return page;
}

try {
  await mkdir(path.join(root, 'tests/artifacts'), {recursive: true});
  const page = await newPage();
  await page.goto(`${origin}/bridge-practice.html`);
  assert.equal(await page.locator('.practice-option').count(), 2, 'The lobby has the standard and special training sections');
  assert.equal((await page.locator('.practice-option').first().locator('h2').textContent()).trim(), 'MiniBridge (WBF Standard)');
  assert.equal((await page.locator('.special-training h2').textContent()).trim(), 'Special Training');
  const playerManager = page.getByRole('link', {name: 'Players Manager'});
  assert.equal(await playerManager.count(), 1, 'The player manager appears beside the special training tables');
  assert.equal(new URL(await playerManager.getAttribute('href'), origin).pathname, '/minibridge-players.html');
  assert.doesNotMatch(await page.locator('main').textContent(), /Pair\s*(?:vs\s*Robots|v\s*Pair)|Both formats|Robot practice|Coming soon/);
  const tableLinks = page.locator('a[href*="mini-bridge-robots.html"]');
  assert.equal(await tableLinks.count(), 5, 'Exactly five fixed table entry links exist');
  const entries = await tableLinks.evaluateAll(links => links.map(link => ({text: link.textContent.trim(), href: link.href})));
  assert.deepEqual(entries.map(entry => new URL(entry.href).searchParams.get('room')), rooms);
  assert.deepEqual(entries.map(entry => entry.text), ['Table 1', 'Table 2', 'Table 3', 'Table 4', 'Table 5']);
  for (const entry of entries) {
    assert.equal(new URL(entry.href).pathname, '/mini-bridge-robots.html');
    assert.equal([...new URL(entry.href).searchParams].length, 1, 'Table links do not create additional room parameters');
  }
  assert.equal(await page.getByRole('link', {name: /^Enter$/}).count(), 0, 'The generic random-room entry is removed');
  const layouts = [];
  for (const viewport of [{width: 1440, height: 900}, {width: 1024, height: 768}]) {
    await page.setViewportSize(viewport);
    await page.locator('#practice-options').scrollIntoViewIfNeeded();
    const layout = await page.evaluate(() => {
      const heading = document.querySelector('.practice-option h2').getBoundingClientRect();
      const card = document.querySelector('#practice-options').getBoundingClientRect();
      return {
        width: innerWidth, scrollWidth: document.documentElement.scrollWidth,
        headingBottom: heading.bottom, cardLeft: card.left, cardRight: card.right,
        links: [...document.querySelectorAll('a[href*="mini-bridge-robots.html"]')].map(link => {
          const bounds = link.getBoundingClientRect();
          return {top: bounds.top, left: bounds.left, right: bounds.right, bottom: bounds.bottom};
        })
      };
    });
    assert.ok(layout.scrollWidth <= viewport.width, `No horizontal overflow at ${viewport.width}px`);
    for (const bounds of layout.links) {
      assert.ok(bounds.top >= layout.headingBottom, 'Every table entry appears below the MiniBridge heading');
      assert.ok(bounds.left >= layout.cardLeft && bounds.right <= layout.cardRight, 'Every table entry stays inside the format card');
    }
    await page.locator('#practice-options').screenshot({path: path.join(root, `tests/artifacts/minibridge-lobby-${viewport.width}x${viewport.height}.png`)});
    layouts.push(layout);
  }
  await page.close();

  const manager = await newPage();
  const playerActions = [];
  await manager.route('**/minibridge-player-api.php', route => {
    const body = new URLSearchParams(route.request().postData());
    const action = body.get('action'); playerActions.push(action);
    if (action === 'me') return route.fulfill({json: {player: null}});
    if (action === 'login') return route.fulfill({json: {player: {code: '001', display_name: 'Player 001', active: true, admin: false, created_at: '2026-10-06T12:00:00Z'}}});
    if (action === 'profile') return route.fulfill({json: {player: {code: '001', display_name: 'Player 001', active: true, admin: false, created_at: '2026-10-06T12:00:00Z', stats: {boards: 8, completed: 6, made: 4, last_played: '2026.10.06 14:30:00'}, recent_boards: [{date: '2026.10.06 14:30:00', board: '010601173', best_contract: '4H by NS', contract: '3NT', tricks: 9, outcome: 'Made'}]}}});
    if (action === 'update_profile') return route.fulfill({json: {player: {code: '001', display_name: body.get('display_name'), active: true, role: 'player', admin: false}}});
    if (action === 'change_password') return route.fulfill({json: {ok: true}});
    if (action === 'analysis') return route.fulfill({json: {code: '001', days: 30, engine: 'ai', metrics: {boards: 8, make_rate: 67, average_result: -0.4, best_contract_match_rate: 50}, analysis: {summary: 'Your recent declarer play is improving.', strengths: ['Good notrump control.'], focus_areas: ['Plan entries earlier.'], recommendations: ['Count winners before trick one.']}}});
    return route.fulfill({status: 400, json: {error: 'Unexpected action'}});
  });
  await manager.goto(`${origin}/minibridge-players.html`);
  await manager.locator('#login-code').fill('001');
  await manager.locator('#login-password').fill('123456');
  await manager.getByRole('button', {name: 'Log in'}).click();
  await manager.locator('#player-dashboard').waitFor({state: 'visible'});
  assert.equal(await manager.locator('#profile-code').textContent(), '001');
  assert.equal(await manager.locator('#stat-completed').textContent(), '6');
  assert.match(await manager.locator('#recent-boards').textContent(), /010601173/);
  assert.match(await manager.locator('#recent-boards').textContent(), /4H by NS/);
  await manager.getByRole('button', {name: 'Analyze my training'}).click();
  await manager.getByRole('button', {name: 'Generate analysis'}).click();
  await manager.getByText('Your recent declarer play is improving.').waitFor();
  assert.match(await manager.locator('#analysis-recommendations').textContent(), /Count winners/);
  await manager.locator('#close-analysis').click();
  await manager.getByRole('button', {name: 'Change display name'}).click();
  await manager.locator('#my-display-name').fill('New Display Name');
  await manager.getByRole('button', {name: 'Update display name'}).click();
  await manager.getByText('Display name updated.').waitFor();
  assert.equal(await manager.locator('#profile-name').textContent(), 'New Display Name');
  await manager.getByRole('button', {name: 'Change password'}).click();
  await manager.locator('#current-password').fill('123456');
  await manager.locator('#new-password').fill('newpass1');
  await manager.locator('#confirm-password').fill('newpass1');
  await manager.getByRole('button', {name: 'Update password'}).click();
  await manager.getByText('Password updated.').waitFor();
  assert.ok(playerActions.includes('profile') && playerActions.includes('change_password'), 'Players can load their profile and change their password');
  await manager.close();

  const admin = await newPage();
  const adminActions = [];
  await admin.route('**/minibridge-player-api.php', route => {
    const body = new URLSearchParams(route.request().postData());
    const action = body.get('action'); adminActions.push({action, body: Object.fromEntries(body)});
    if (action === 'me') return route.fulfill({json: {player: null}});
    if (action === 'login') return route.fulfill({json: {player: {code: 'Admin', display_name: 'Administrator', active: true, role: 'admin', admin: true}}});
    if (action === 'list') return route.fulfill({json: {players: [{code: '001', display_name: 'Player 001', active: true, role: 'player', admin: false, created_at: '2026-10-06T12:00:00Z', stats: {boards: 2, completed: 1, made: 1, last_played: '2026.10.06 14:30:00'}}]}});
    if (action === 'records') return route.fulfill({json: {code: '001', report: {boards: 2, completed: 1, made: 1, incomplete: 1, make_rate: 100, average_tricks: 8, contracts_by_strain: {NT: 1}}, records: [{date: '2026.10.06 14:30:00', board: '1', declarer: 'N', contract: '1NT', outcome: 'Made +1', tricks: 8, opening_lead: 'SA', cards_played: 52}]}});
    if (action === 'save') return route.fulfill({json: {ok: true}});
    return route.fulfill({status: 400, json: {error: 'Unexpected action'}});
  });
  await admin.goto(`${origin}/minibridge-players.html`);
  await admin.locator('#login-code').fill('Admin');
  await admin.locator('#login-password').fill('2140099');
  await admin.getByRole('button', {name: 'Log in'}).click();
  await admin.locator('#admin-dashboard').waitFor({state: 'visible'});
  await admin.getByRole('button', {name: 'Edit'}).click();
  await admin.locator('#display-name').fill('Updated Player');
  await admin.locator('#role').selectOption('coach');
  await admin.locator('#password').fill('654321');
  await admin.getByRole('button', {name: 'Save account'}).click();
  await admin.getByRole('button', {name: 'Records'}).click();
  await admin.locator('#admin-records').waitFor({state: 'visible'});
  await admin.waitForFunction(() => document.getElementById('report-rate').textContent === '100%');
  assert.equal(await admin.locator('#report-rate').textContent(), '100%');
  assert.match(await admin.locator('#records').textContent(), /Made \+1/);
  const saveRequest = adminActions.find(item => item.action === 'save');
  assert.equal(saveRequest.body.display_name, 'Updated Player');
  assert.equal(saveRequest.body.password, '654321');
  assert.equal(saveRequest.body.role, 'coach');
  assert.ok(adminActions.some(item => item.action === 'records' && item.body.code === '001'), 'Admin can inspect any player record report');
  await admin.close();

  const coach = await newPage();
  const coachActions = [];
  await coach.route('**/minibridge-player-api.php', route => {
    const body = new URLSearchParams(route.request().postData()); const action = body.get('action'); coachActions.push(action);
    if (action === 'me') return route.fulfill({json: {player: null}});
    if (action === 'login') return route.fulfill({json: {player: {code: 'C01', display_name: 'Coach One', active: true, role: 'coach', admin: false}}});
    if (action === 'profile') return route.fulfill({json: {player: {code: 'C01', display_name: 'Coach One', active: true, role: 'coach', admin: false, created_at: '2026-10-06T12:00:00Z', stats: {boards: 1, completed: 1, made: 1, last_played: null}}}});
    if (action === 'list') return route.fulfill({json: {players: [{code: '001', display_name: 'Player 001', active: true, role: 'player', stats: {boards: 2, completed: 1, made: 1, last_played: null}}]}});
    if (action === 'records') return route.fulfill({json: {code: '001', report: {boards: 0, completed: 0, made: 0, incomplete: 0, make_rate: 0, average_tricks: 0, contracts_by_strain: {}}, records: []}});
    return route.fulfill({status: 403, json: {error: 'Not allowed'}});
  });
  await coach.goto(`${origin}/minibridge-players.html`);
  await coach.locator('#login-code').fill('C01'); await coach.locator('#login-password').fill('123456'); await coach.getByRole('button', {name: 'Log in'}).click();
  await coach.locator('#admin-dashboard').waitFor({state: 'visible'});
  assert.equal(await coach.locator('#player-form').isHidden(), true, 'Coach cannot create or edit accounts');
  assert.equal(await coach.getByRole('button', {name: 'Edit'}).count(), 0, 'Coach has no edit controls');
  await coach.getByRole('button', {name: 'Records'}).click();
  await coach.waitForFunction(() => document.getElementById('records-status').textContent.includes('No saved records'));
  assert.ok(coachActions.includes('records'), 'Coach can inspect player records');
  await coach.close();

  const coachTable = await newPage();
  const coachRoomRequests = [];
  await coachTable.route('**/minibridge-player-api.php', route => {
    const action = new URLSearchParams(route.request().postData()).get('action');
    if (action === 'me') return route.fulfill({json: {player: null}});
    if (action === 'login') return route.fulfill({json: {player: {code: 'C01', display_name: 'Coach One', active: true, role: 'coach', admin: false}}});
    return route.fulfill({json: {ok: true}});
  });
  await coachTable.route('**/minibridge-room-api.php', route => {
    const body = new URLSearchParams(route.request().postData()); coachRoomRequests.push(Object.fromEntries(body));
    return route.fulfill({json: {room: 'TABLE-5', player_count: 4, your_seat: 'south', is_host: true, seats: {north: {id: 'robot-north', name: 'Robot(DDS)', robot: true}, east: {id: 'robot-east', name: 'Robot(DDS)', robot: true}, south: {id: body.get('player_id'), name: 'Coach One', robot: false}, west: {id: 'robot-west', name: 'Robot(DDS)', robot: true}}, game: null}});
  });
  await coachTable.goto(`${origin}/mini-bridge-robots.html?room=TABLE-5`);
  await coachTable.locator('#player-code').fill('C01'); await coachTable.locator('#player-password').fill('123456'); await coachTable.getByRole('button', {name: 'Log in & practise'}).click();
  await coachTable.waitForFunction(() => document.getElementById('login-overlay').hidden);
  await coachTable.waitForTimeout(100);
  assert.ok(coachRoomRequests.some(request => request.action === 'join' && request.name === 'Coach One'), 'Coach can join Table 5 and play under the Coach account');
  await coachTable.close();

  for (const [index, room] of rooms.entries()) {
    const table = await newPage();
    const requests = [];
    await table.route('**/minibridge-player-api.php', route => route.fulfill({json: {player: null, ok: true}}));
    await table.route('**/minibridge-room-api.php', route => {
      const body = new URLSearchParams(route.request().postData());
      requests.push(Object.fromEntries(body));
      return route.fulfill({json: {room, player_count: 0, your_seat: null, is_host: true,
        seats: {north: null, east: null, south: null, west: null}, game: null}});
    });
    await table.goto(`${origin}/mini-bridge-robots.html?room=${room}`);
    assert.equal(new URL(table.url()).searchParams.get('room'), room);
    assert.equal((await table.locator('.game-title h1').textContent()).trim(), 'MiniBridge (WBF Standard)');
    assert.match(await table.locator('#header-room').textContent(), new RegExp(`Table ${index + 1}`));
    assert.equal((await table.locator('#room-heading').textContent()).trim(), `Table ${index + 1}`);
    await table.locator('#guest-tab').click();
    await table.locator('#player-name').fill('Table test player');
    await table.locator('#login-form button').click();
    await table.waitForFunction(() => document.getElementById('login-overlay').hidden);
    await table.waitForTimeout(100);
    assert.ok(requests.length > 0, 'Continuing the name form joins the selected fixed table');
    assert.ok(requests.every(request => request.room === room), 'All API requests keep the selected fixed table');
    assert.equal(requests[0].action, 'status', 'Opening a table first checks for an active board');
    assert.ok(requests.some(request => request.action === 'join'), 'Submitting a name joins an unstarted table');
    if (room === 'TABLE-5') {
      assert.equal(await table.locator('#chat-panel').isHidden(), true, 'Table 5 removes Table chat');
      assert.equal(await table.locator('#board-loader-panel').isVisible(), true, 'Table 5 shows the Championship Board loader');
      await table.locator('#championship-board-number').fill('010601173');
      await table.getByRole('button', {name: 'Load the Board'}).click();
      await table.waitForFunction(() => document.getElementById('board-load-status').textContent.includes('loaded'));
      assert.ok(requests.some(request => request.action === 'load_board' && request.board_code === '010601173'), 'Table 5 sends the requested Championship Board Number');
    }
    await table.close();
  }

  const canonical = await newPage();
  await canonical.goto(`${origin}/mini-bridge-robots.html?room=table-2`);
  assert.equal(new URL(canonical.url()).searchParams.get('room'), 'TABLE-2', 'Known lowercase room URLs are canonicalized');
  assert.equal((await canonical.locator('#room-heading').textContent()).trim(), 'Table 2');
  await canonical.close();

  for (const room of [null, '', 'UI-TEST', 'TABLE-6', 'TABLE-1-extra', 'BTF-RANDOM']) {
    const invalid = await newPage();
    let apiRequests = 0;
    await invalid.route('**/minibridge-room-api.php*', route => { if(new URL(route.request().url()).searchParams.get('action')!=='lobby')apiRequests++;return route.abort(); });
    const query = room === null ? '' : `?room=${encodeURIComponent(room)}`;
    await invalid.goto(`${origin}/mini-bridge-robots.html${query}`);
    await invalid.waitForURL(url => url.pathname === '/bridge-practice.html');
    assert.equal(new URL(invalid.url()).search, '', 'Invalid room routing does not retain or replace the unknown room ID');
    assert.equal(apiRequests, 0, 'Missing or unknown room IDs never reach the room API');
    assert.equal(await invalid.locator('a[href*="mini-bridge-robots.html"]').count(), 5);
    await invalid.close();
  }
  assert.deepEqual(pageErrors, [], 'No unhandled frontend exceptions');
  console.log('MiniBridge lobby: standard and special training cards, five fixed table links, valid-room joins and invalid-room redirects passed.');
  console.log('Lobby layouts:', JSON.stringify(layouts));
} finally {
  await browser.close();
  await new Promise(resolve => server.close(resolve));
}
