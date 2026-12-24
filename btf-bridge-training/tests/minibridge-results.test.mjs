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

const ranks = [...'AKQJT98765432'];
const hands = Object.fromEntries(['north', 'east', 'south', 'west'].map((seat, index) => [seat, ranks.map(rank => ['S', 'H', 'D', 'C'][index] + rank)]));
const fixtureDDS = process.argv.includes('--fixture-dds');
const expectedAnalysis = {
  tricks: {north: {C: 0, D: 13, H: 0, S: 13, NT: 0}, east: {C: 13, D: 0, H: 13, S: 0, NT: 0}, south: {C: 0, D: 13, H: 0, S: 13, NT: 0}, west: {C: 13, D: 0, H: 13, S: 0, NT: 0}},
  par: {score_ns: 1510, score_ew: -1510, contracts: ['7S by NS']}
};
function completedFixture(overrides = {}) {
  const base = {
    room: 'TABLE-1', player_count: 4, your_seat: 'north', is_host: true,
    seats: Object.fromEntries(['north', 'east', 'south', 'west'].map(seat => [seat, {id: seat, name: seat === 'north' ? 'Human' : 'Robot', robot: seat !== 'north'}])),
    game: {
      board: 1, vulnerability: 'none', phase: 'complete', hcp: {north: 10, east: 10, south: 10, west: 10},
      declaring_side: 'NS', declarer: 'north', dummy: 'south', contract: {level: 4, strain: 'S'}, turn: 'north',
      current_trick: [], hand: [], dummy_hand: [], declarer_hand: null, revealed_hands: hands,
      tricks: {NS: 11, EW: 2}, seat_tricks: {north: 7, east: 1, south: 4, west: 1},
      score: {score: 450, ns_score: 450, ew_score: -450, text: 'Made 11', non_vulnerable_score: 450, vulnerable_score: 650, declarer_vulnerable: false}
    }
  };
  return {...base, ...overrides, game: {...base.game, ...overrides.game}};
}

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
const url = `http://127.0.0.1:${server.address().port}/mini-bridge-robots.html?room=TABLE-1`;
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

async function preparePage({viewport = {width: 1440, height: 900}, fakeWorker = false} = {}) {
  const page = await browser.newPage({viewport});
  await page.route(/^https:\/\/(?:gc\.zgo\.at|[^/]+\.goatcounter\.com)\//, route => route.abort());
  page.on('pageerror', error => pageErrors.push(error.message));
  await page.addInitScript(fake => {
    window.__workerStarts = 0;
    window.__workers = [];
    const NativeWorker = window.Worker;
    if (fake) {
      window.Worker = class {
        constructor() { window.__workerStarts++; window.__workers.push(this); }
        postMessage(message) { this.request = message; }
        terminate() { this.terminated = true; }
      };
    } else {
      window.Worker = class extends NativeWorker {
        constructor(...args) { super(...args); window.__workerStarts++; window.__workers.push(this); }
      };
    }
  }, fakeWorker);
  await page.goto(url);
  await page.evaluate(() => { document.getElementById('login-overlay').hidden = true; });
  return page;
}

async function renderFixture(page, fixture) { await page.evaluate(data => render(data), fixture); }
async function deliverFixtureDDS(page, analysis = expectedAnalysis) {
  await page.evaluate(analysis => {
    const worker = window.__workers.at(-1);
    worker.onmessage({data: {request_id: worker.request.request_id, analysis}});
  }, analysis);
}
async function snapshot(page) {
  return page.evaluate(() => ({
    hidden: document.getElementById('board-results').hidden,
    scores: ['ns', 'ew'].map(side => document.getElementById(`result-score-${side}`).textContent),
    counts: ['north', 'east', 'south', 'west'].map(seat => document.getElementById(`result-tricks-${seat}`).textContent),
    cells: [...document.querySelectorAll('#dds-tricks td')].map(cell => Number(cell.textContent)),
    status: document.getElementById('dds-status').textContent,
    par: document.getElementById('dds-par').textContent,
    tableHidden: document.getElementById('dds-table').hidden,
    retryHidden: document.getElementById('dds-retry').hidden,
    workers: window.__workerStarts,
    reviewCards: document.querySelectorAll('#review-hands .review-card').length
  }));
}

// Completion reserves the middle for results, while all four hands keep their table positions.
const reviewViewports = [
  {width: 1884, height: 903}, {width: 1440, height: 900},
  {width: 1024, height: 900}, {width: 1024, height: 768}, {width: 820, height: 1180}, {width: 820, height: 900},
  {width: 1366, height: 768}
];
async function checkReviewLayout(page, viewport, label) {
  await page.setViewportSize(viewport);
  await page.evaluate(() => scrollTo(0, 0));
  const layout = await page.evaluate(() => {
    const rect = element => {
      const bounds = element.getBoundingClientRect();
      return {left: bounds.left, right: bounds.right, top: bounds.top, bottom: bounds.bottom,
        width: bounds.width, height: bounds.height};
    };
    const elementBounds = selector => [...document.querySelectorAll(selector)]
      .filter(element => !element.hidden && getComputedStyle(element).display !== 'none').map(rect);
    const intersects = (a, b) => Math.min(a.right, b.right) - Math.max(a.left, b.left) > .1 &&
      Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > .1;
    const inside = (a, b) => a.left >= b.left - .1 && a.right <= b.right + .1 &&
      a.top >= b.top - .1 && a.bottom <= b.bottom + .1;
    const resultElement = document.getElementById('board-results');
    const actionsElement = document.getElementById('table-complete-actions');
    const panel = rect(resultElement);
    const table = rect(document.querySelector('.table-room'));
    const dds = rect(document.getElementById('dds-table'));
    const actions = rect(actionsElement);
    const scrollingElement = [resultElement, actionsElement].find(element =>
      /^(auto|scroll)$/.test(getComputedStyle(element).overflowY));
    const visibleResults = scrollingElement ? rect(scrollingElement) : panel;
    const viewport = {left: 0, top: 0, right: innerWidth, bottom: innerHeight};
    const reviewCards = elementBounds('#review-hands .review-card');
    const labels = elementBounds('#review-hands .review-label,.table-room .seat');
    const sideCards = elementBounds('.review-west .review-card,.review-east .review-card');
    const horizontalCards = elementBounds('.review-north .review-card,.review-south .review-card');
    const summary = rect(document.querySelector('.table-summary'));
    const ddsParts = elementBounds('#dds-table caption,#dds-table th,#dds-table td,#dds-par');
    const overlaps = {
      resultsAndCards: reviewCards.some(card => intersects(visibleResults, card)),
      resultsAndLabels: labels.some(label => intersects(visibleResults, label)),
      actionsAndCards: reviewCards.some(card => intersects(actions, card)),
      actionsAndLabels: labels.some(label => intersects(actions, label)),
      cardsAndLabels: reviewCards.some(card => labels.some(label => intersects(card, label))),
      horizontalAndSideCards: horizontalCards.some(horizontal => sideCards.some(side => intersects(horizontal, side))),
      cardsAndSummary: reviewCards.some(card => intersects(summary, card)),
      summaryAndTopSeat: intersects(summary, rect(document.querySelector('.seat.north')))
    };
    return {width: innerWidth, height: innerHeight, scrollWidth: document.documentElement.scrollWidth,
      table, panel, dds, actions, cardCount: reviewCards.length, overlaps,
      resultsWithinTable: inside(visibleResults, table), actionsWithinTable: inside(actions, table),
      resultsWithinViewport: inside(visibleResults, viewport), actionsWithinViewport: inside(actions, viewport),
      ddsWithinResults: ddsParts.every(part => part.left >= panel.left - .1 && part.right <= panel.right + .1 &&
        (scrollingElement || inside(part, panel))),
      cardsWithinTable: reviewCards.every(card => inside(card, table)),
      cardsWithinViewport: reviewCards.every(card => inside(card, viewport)),
      pageScrollY: scrollY,
      panelScrollable: Boolean(scrollingElement && scrollingElement.scrollHeight > scrollingElement.clientHeight + 1),
      centeredDistance: Math.abs((visibleResults.left + visibleResults.right) / 2 - (table.left + table.right) / 2),
      centerContainsResults: document.querySelector('.table-room').contains(document.getElementById('board-results')),
      nextBoardVisible: document.getElementById('next-board-table').getBoundingClientRect().height > 0
    };
  });
  const context = `${label} at ${viewport.width}×${viewport.height}`;
  await page.screenshot({path: path.join(root, `tests/artifacts/minibridge-results-${label}-${viewport.width}x${viewport.height}.png`), fullPage: true});
  assert.ok(layout.scrollWidth <= viewport.width, `Unexpected horizontal scrolling: ${context}`);
  assert.equal(layout.centerContainsResults, true, `Results must be inside the table: ${context}`);
  assert.ok(layout.centeredDistance <= 1, `Results must be horizontally centered: ${context}`);
  assert.equal(layout.resultsWithinTable, true, `Results clipped outside table: ${context}`);
  assert.equal(layout.actionsWithinTable, true, `Completion actions clipped outside table: ${context}`);
  assert.equal(layout.resultsWithinViewport, true, `Results require page scrolling: ${context}`);
  assert.equal(layout.actionsWithinViewport, true, `Completion actions require page scrolling: ${context}`);
  assert.equal(layout.ddsWithinResults, true, `DDS table or par clipped outside result panel: ${context}`);
  assert.equal(layout.cardsWithinTable, true, `A full hand is clipped outside table: ${context}`);
  assert.equal(layout.cardsWithinViewport, true, `All four full hands must be visible immediately: ${context}`);
  assert.equal(layout.pageScrollY, 0, `Review should start without page scrolling: ${context}`);
  assert.equal(layout.cardCount, 52, `Every card remains available for review: ${context}`);
  assert.equal(layout.nextBoardVisible, true, `Next Board must remain available: ${context}`);
  for (const [collision, value] of Object.entries(layout.overlaps)) {
    assert.equal(value, false, `${collision}: ${context}`);
  }
  // Long analysis may scroll inside the bounded center pane; hands remain in the initial viewport.
  for (const selector of ['#dds-table caption', '#dds-par', '#next-board-table']) {
    await page.locator(selector).scrollIntoViewIfNeeded();
    const reachable = await page.locator(selector).evaluate(element => {
      const bounds = element.getBoundingClientRect();
      const inViewport = bounds.top >= -.1 && bounds.bottom <= innerHeight + .1 && bounds.left >= -.1 && bounds.right <= innerWidth + .1;
      const pane = [document.getElementById('board-results'), document.getElementById('table-complete-actions')]
        .find(candidate => /^(auto|scroll)$/.test(getComputedStyle(candidate).overflowY));
      const clip = pane?.getBoundingClientRect();
      const insidePane = !clip || bounds.top >= clip.top - .1 && bounds.bottom <= clip.bottom + .1;
      const cardsStillVisible = [...document.querySelectorAll('#review-hands .review-card')].every(card => {
        const cardBounds = card.getBoundingClientRect();
        return cardBounds.top >= -.1 && cardBounds.bottom <= innerHeight + .1;
      });
      return inViewport && insidePane && scrollY === 0 && cardsStillVisible;
    });
    assert.equal(reachable, true, `${selector} must be reachable without scrolling the page or moving the hands: ${context}`);
  }
  await page.locator('#next-board-table').click({trial: true});
  await page.evaluate(() => {
    for (const element of [document.getElementById('board-results'), document.getElementById('table-complete-actions')]) element.scrollTop = 0;
  });
  await page.evaluate(() => scrollTo(0, 0));
  return {...layout, label};
}

try {
  const page = await preparePage({fakeWorker: fixtureDDS});
  const fixture = completedFixture();
  await renderFixture(page, fixture);
  if (fixtureDDS) await deliverFixtureDDS(page);
  await page.waitForFunction(() => !document.getElementById('dds-table').hidden, null, {timeout: 90_000});
  const result = await snapshot(page);
  assert.deepEqual(result.scores, ['+450', '-450']);
  assert.deepEqual(result.counts, ['7', '1', '4', '1']);
  assert.deepEqual(result.cells, [0, 13, 0, 13, 0, 13, 0, 13, 0, 0, 0, 13, 0, 13, 0, 13, 0, 13, 0, 0]);
  assert.match(result.status, /actual 11.*DDS 13.*2 below DDS/);
  assert.match(result.par, /NS \+1510.*EW -1510/);
  assert.equal(result.reviewCards, 52);
  assert.equal(await page.locator('.dds-current-contract').count(), 1);
  await page.evaluate(data => { for (let count = 0; count < 8; count++) render(data); }, fixture);
  assert.equal((await snapshot(page)).workers, 1, 'Polling the same completed board must reuse its DDS analysis');

  await mkdir(path.join(root, 'tests/artifacts'), {recursive: true});
  const layouts = [];
  for (const viewport of reviewViewports) layouts.push(await checkReviewLayout(page, viewport, 'single-suit'));

  await renderFixture(page, completedFixture({game: {phase: 'contract', board: 2, contract: null, revealed_hands: null, score: null}}));
  assert.equal((await snapshot(page)).hidden, true, 'Next board must hide old results');
  await renderFixture(page, fixture);
  if (fixtureDDS) await deliverFixtureDDS(page);
  await page.waitForFunction(() => !document.getElementById('dds-table').hidden, null, {timeout: 90_000});
  assert.equal((await snapshot(page)).workers, 2, 'Reentering completed review after reset starts a new analysis');
  console.log(`${fixtureDDS ? 'Fixture DDS render' : 'Real bundled DDS Worker'}: 20 cells, par, comparison, pair scores, seat tricks, polling and reset passed.`);
  console.log('Layout checks:', JSON.stringify(layouts));
  await page.close();

  // A six-card suit creates two suit rows, with the three other suits making five rows in total.
  const tallSideHands = {
    east: [...'AKQJT9'].map(rank => 'H' + rank).concat([...'AKQ'].map(rank => 'S' + rank), [...'AKQ'].map(rank => 'D' + rank), ['CA']),
    west: [...'876543'].map(rank => 'H' + rank).concat([...'JT9'].map(rank => 'S' + rank), [...'JT9'].map(rank => 'D' + rank), ['CK'])
  };
  const remaining = Object.values(hands).flat().filter(card => !Object.values(tallSideHands).flat().includes(card));
  tallSideHands.north = remaining.slice(0, 13);
  tallSideHands.south = remaining.slice(13);
  const layoutPage = await preparePage({fakeWorker: true});
  await renderFixture(layoutPage, completedFixture({
    seats: Object.fromEntries(['north', 'east', 'south', 'west'].map(seat => [seat, {id: seat, name: `${seat} reviewer `.padEnd(30, 'x'), robot: seat !== 'north'}])),
    game: {revealed_hands: tallSideHands}
  }));
  await deliverFixtureDDS(layoutPage);
  for (const viewport of reviewViewports) layouts.push(await checkReviewLayout(layoutPage, viewport, 'five-rows'));
  console.log('Centered review with five-row side hands and long player names:', JSON.stringify(layouts.slice(reviewViewports.length)));
  // Several equally scored par alternatives are valid solver output, and can wrap on a tablet.
  await renderFixture(layoutPage, completedFixture({game: {board: 3, revealed_hands: tallSideHands}}));
  await deliverFixtureDDS(layoutPage, {...expectedAnalysis,
    par: {score_ns: 110, score_ew: -110, contracts: ['2H by N', '2S by S', '3C by N', '3D by S']}});
  const parLayouts = [];
  for (const viewport of [{width: 1440, height: 900}, {width: 820, height: 900}]) {
    parLayouts.push(await checkReviewLayout(layoutPage, viewport, 'multiple-par'));
  }
  console.log('Multiple par contract layouts:', JSON.stringify(parLayouts));
  await layoutPage.close();

  // A controlled Worker retains callbacks after terminate so late old results can be delivered deterministically.
  const lifecycle = await preparePage({fakeWorker: true});
  await renderFixture(lifecycle, fixture);
  await renderFixture(lifecycle, completedFixture({game: {board: 2, phase: 'contract', contract: null, score: null, revealed_hands: null}}));
  assert.equal(await lifecycle.evaluate(() => window.__workers[0].terminated), true, 'Changing board terminates the old calculation');
  await lifecycle.evaluate(() => {
    const old = window.__workers[0];
    old.onmessage({data: {request_id: old.request.request_id, analysis: {tricks: {}, par: {}}}});
  });
  assert.equal((await snapshot(lifecycle)).hidden, true);
  await renderFixture(lifecycle, completedFixture({game: {board: 2}}));
  await lifecycle.evaluate(() => {
    const old = window.__workers[0];
    old.onmessage({data: {request_id: old.request.request_id, error: 'Old result'}});
  });
  assert.match((await snapshot(lifecycle)).status, /Calculating/);
  assert.equal((await snapshot(lifecycle)).retryHidden, true);
  await lifecycle.evaluate(() => window.__workers[1].onerror(new Error('Worker failed')));
  assert.equal(await lifecycle.evaluate(() => window.__workers[1].terminated), true, 'Failed calculations terminate their worker');
  assert.match((await snapshot(lifecycle)).status, /unavailable/);
  assert.equal((await snapshot(lifecycle)).retryHidden, false);
  await lifecycle.locator('#dds-retry').click();
  assert.equal((await snapshot(lifecycle)).workers, 3);
  assert.match((await snapshot(lifecycle)).status, /Calculating/);
  assert.equal((await snapshot(lifecycle)).retryHidden, true);
  await lifecycle.evaluate(() => window.__workers[1].onerror(new Error('Late error from worker before retry')));
  assert.match((await snapshot(lifecycle)).status, /Calculating/, 'Stale callbacks after retry of the same board must be ignored');
  assert.equal((await snapshot(lifecycle)).retryHidden, true);
  await renderFixture(lifecycle, completedFixture({game: {declarer: 'east', dummy: 'west', declaring_side: 'EW', contract: {level: 4, strain: 'H'}, score: {score: 420, text: 'Made 10'}}}));
  assert.deepEqual((await snapshot(lifecycle)).scores, ['-420', '+420'], 'EW declarer scores are oriented to partnerships');
  await renderFixture(lifecycle, completedFixture({game: {score: {score: -100, ns_score: -100, ew_score: 100, text: 'Down 2'}}}));
  assert.deepEqual((await snapshot(lifecycle)).scores, ['-100', '+100'], 'Failed NS contracts credit EW');

  // Contract completion uses the declaring partnership's tricks, independently of the legacy score label.
  const contractResults = [
    {contract: {level: 4, strain: 'H'}, won: 10, heading: '4♥ made', detail: '10 tricks taken · 10 required'},
    {contract: {level: 4, strain: 'H'}, won: 11, heading: '4♥ made +1', detail: '11 tricks taken · 10 required'},
    {contract: {level: 4, strain: 'H'}, won: 9, heading: '4♥ down 1', detail: '9 tricks taken · 10 required'},
    {contract: {level: 3, strain: 'NT'}, won: 9, heading: '3NT made', detail: '9 tricks taken · 9 required'},
    {contract: {level: 6, strain: 'S'}, won: 11, heading: '6♠ down 1', detail: '11 tricks taken · 12 required'},
    {contract: {level: 7, strain: 'NT'}, won: 13, heading: '7NT made', detail: '13 tricks taken · 13 required'},
    {contract: {level: 4, strain: 'H', target: 10}, won: 11, side: 'EW', heading: '4♥ made +1', detail: '11 tricks taken · 10 required'},
    {contract: {level: 4, strain: 'H', target: 9}, won: 9, heading: '4♥ made', detail: '9 tricks taken · 9 required'},
    {contract: {type: 'game', strain: 'NT'}, won: 10, heading: '3NT made +1', detail: '10 tricks taken · 9 required'}
  ];
  for (const result of contractResults) {
    const side = result.side || 'NS';
    await renderFixture(lifecycle, completedFixture({game: {
      contract: result.contract, declaring_side: side,
      declarer: side === 'NS' ? 'north' : 'east', dummy: side === 'NS' ? 'south' : 'west',
      tricks: {NS: side === 'NS' ? result.won : 13 - result.won, EW: side === 'EW' ? result.won : 13 - result.won},
      score: {...fixture.game.score, text: 'Made 11'}
    }}));
    assert.equal(await lifecycle.locator('#table-result strong').textContent(), result.heading,
      `Contract outcome for ${result.heading}`);
    assert.equal(await lifecycle.locator('#table-result span').first().textContent(), result.detail,
      `Actual and required tricks for ${result.heading}`);
  }
  console.log('Central contract result: exact, overtricks, undertricks, NT, slam, EW and target compatibility passed.');

  const emptyTable = {room: 'TABLE-1', player_count: 0, your_seat: null, is_host: true,
    seats: {north: null, east: null, south: null, west: null}, game: null};
  await renderFixture(lifecycle, emptyTable);
  const cleared = await lifecycle.evaluate(() => ({
    resultsHidden: document.getElementById('board-results').hidden,
    completeHidden: document.getElementById('table-complete-actions').hidden,
    reviewHidden: document.getElementById('review-hands').hidden,
    dummyHidden: document.getElementById('dummy-table-hand').hidden,
    contractHidden: document.getElementById('contract-panel').hidden,
    viewerHidden: document.getElementById('viewer-position').hidden,
    reviewing: document.querySelector('.table-room').classList.contains('reviewing'),
    childCounts: ['player-hand', 'played-cards', 'review-hands', 'dummy-table-hand'].map(id => document.getElementById(id).childElementCount),
    hcp: ['north', 'east', 'south', 'west'].map(seat => document.getElementById(`hcp-${seat}`).textContent),
    board: document.getElementById('board-number').textContent,
    declarer: document.getElementById('declarer-value').textContent,
    contract: document.getElementById('contract-value').textContent,
    tricks: ['ns', 'ew'].map(side => document.getElementById(`table-tricks-${side}`).textContent),
    openSeats: document.querySelectorAll('.seat.available').length
  }));
  assert.deepEqual(cleared, {resultsHidden: true, completeHidden: true, reviewHidden: true,
    dummyHidden: true, contractHidden: true, viewerHidden: true, reviewing: false,
    childCounts: [0, 0, 0, 0], hcp: ['—', '—', '—', '—'], board: '—', declarer: '—',
    contract: 'Waiting', tricks: ['0', '0'], openSeats: 4}, 'A released completed table clears the old review, results and board metadata');

  await renderFixture(lifecycle, completedFixture({game: {phase: 'play', hand: hands.north,
    dummy_hand: hands.south, revealed_hands: null, current_trick: [{seat: 'east', card: 'HA'}]}}));
  assert.equal(await lifecycle.locator('#player-hand .playing-card').count(), 13);
  assert.equal(await lifecycle.locator('#dummy-table-hand .dummy-table-card').count(), 13);
  assert.equal(await lifecycle.locator('#played-cards .played-card').count(), 1);
  await renderFixture(lifecycle, emptyTable);
  assert.equal(await lifecycle.locator('#player-hand .playing-card, #dummy-table-hand .dummy-table-card, #played-cards .played-card').count(), 0,
    'A released table clears any hand, dummy or trick cards from a live board');
  await lifecycle.close();
  assert.deepEqual(pageErrors, [], 'No unhandled frontend exceptions');
  console.log('Controlled Worker: stale success/error ignored; error, termination and retry passed.');
  console.log('Shared-table release: old review, results, metadata, live cards and seat state cleared.');
} finally {
  await browser.close();
  await new Promise(resolve => server.close(resolve));
}
