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
const ranks = [...'AKQJT98765432'];
const deck = ['S', 'H', 'C', 'D'].flatMap(suit => ranks.map(rank => suit + rank));
const reviewHands = Object.fromEntries(seats.map((seat, index) => [seat, deck.filter((_, card) => card % 4 === index)]));
const ownHand = ['SA', 'SK', 'SQ', 'SJ', 'ST', 'H9', 'H7', 'H2', 'C8', 'C6', 'DQ', 'D5', 'D3'];
const dummyHand = ['HA', 'HK', 'HQ', 'HJ', 'HT', 'S9', 'S8', 'S7', 'DA', 'DK', 'DJ', 'CA', 'CK'];
function waitingFixture(overrides = {}) {
  return {
    room: 'TABLE-1', player_count: 3, your_seat: 'south', is_host: false,
    seats: {north: {id: 'north', name: 'Nina'}, east: {id: 'east', name: 'Ethan'}, south: {id: 'south', name: 'Sofia'}, west: null},
    game: null, countdown: 0, start_at: null, server_time: 1_800_000_000,
    ...overrides
  };
}
function gameFixture(overrides = {}) {
  const base = waitingFixture({player_count: 4, seats: Object.fromEntries(seats.map(seat => [seat, {id: seat, name: seat[0].toUpperCase() + seat.slice(1)}]))});
  const game = {
    board: 1, vulnerability: 'none', phase: 'play', hcp: {north: 9, east: 7, south: 16, west: 8},
    declaring_side: 'NS', declarer: 'south', dummy: 'north', contract: {level: 3, strain: 'NT'}, turn: 'south',
    current_trick: [{seat: 'north', card: 'HA'}], hand: ownHand, dummy_hand: dummyHand,
    declarer_hand: null, revealed_hands: null, tricks: {NS: 0, EW: 0},
    seat_tricks: {north: 0, east: 0, south: 0, west: 0}, score: null
  };
  return {...base, ...overrides, game: {...game, ...overrides.game}};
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
const tableUrl = room => `http://127.0.0.1:${server.address().port}/mini-bridge-robots.html?room=${room}`;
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
async function preparePage(room = 'TABLE-1') {
  const page = await browser.newPage({viewport: {width: 1440, height: 900}});
  page.on('pageerror', error => errors.push(error.message));
  await page.addInitScript(() => {
    window.Worker = class { postMessage(message) { this.request = message; } terminate() {} };
  });
  await page.goto(tableUrl(room));
  await page.evaluate(() => { document.getElementById('login-overlay').hidden = true; });
  return page;
}
async function renderFixture(page, fixture) { await page.evaluate(data => render(data), fixture); }
async function countdown(page) {
  return page.locator('#table-start-countdown [data-countdown-value]').textContent();
}
async function cardStyles(page, selector) {
  return page.locator(selector).first().evaluate(element => {
    const styles = getComputedStyle(element), corner = getComputedStyle(element.querySelector('.card-corner.top'));
    return {background: styles.backgroundColor, color: styles.color, font: styles.fontFamily,
      radius: parseFloat(styles.borderTopLeftRadius), rankSize: parseFloat(corner.fontSize),
      cornerHeight: element.querySelector('.card-corner.top').getBoundingClientRect().height,
      cardHeight: element.getBoundingClientRect().height,
      bottomTransform: getComputedStyle(element.querySelector('.card-corner.bottom')).transform};
  });
}
async function assertSuitRows(page, selector, expectedCards) {
  const rows = await page.locator(`${selector} .card-suit-row`).evaluateAll(elements => elements.map(row => ({
    columns: getComputedStyle(row).gridTemplateColumns.split(' ').length,
    cards: [...row.querySelectorAll('.review-card,.dummy-table-card')].map(card => ({
      suit: card.querySelector('.card-suit').textContent,
      x: card.getBoundingClientRect().x, y: card.getBoundingClientRect().y,
      top: card.querySelector('.card-corner.top').getBoundingClientRect().top,
      bottom: card.querySelector('.card-corner.top').getBoundingClientRect().bottom,
      height: card.getBoundingClientRect().height
    }))
  })));
  assert.ok(rows.length > 0 && rows.length <= 4, 'Side hands use at most four suit rows');
  assert.equal(rows.flatMap(row => row.cards).length, expectedCards, 'Grouping retains every card');
  for (const row of rows) {
    assert.ok(row.cards.length > 0, 'Empty suit rows are omitted');
    assert.equal(new Set(row.cards.map(card => card.suit)).size, 1, 'Each side row contains one suit');
    if (row.cards.length <= row.columns) assert.ok(row.cards.every(card => Math.abs(card.y - row.cards[0].y) < 1), 'Suits that fit the available columns share one horizontal row');
    for (let index = 1; index < row.cards.length; index++) {
      const card = row.cards[index], previous = row.cards[index - 1];
      assert.ok(card.y > previous.y || (Math.abs(card.y - previous.y) < 1 && card.x > previous.x), 'Long suits wrap in order while exposing every rank and suit');
    }
    assert.ok(row.cards.every(card => card.bottom - card.top >= 40), 'Large rank and suit remain visible together');
  }
  for (let index = 1; index < rows.length; index++) assert.ok(rows[index].cards[0].y > rows[index - 1].cards[0].y, 'Suit rows are stacked vertically');
}
function handsWithSides(east, west) {
  const reserved = new Set([...east, ...west]);
  assert.equal(reserved.size, 26, 'Side distribution fixtures retain distinct cards');
  const remaining = deck.filter(card => !reserved.has(card));
  return {east, west, north: remaining.slice(0, 13), south: remaining.slice(13)};
}
async function assertHandGeometry(page, review = false) {
  const overlap = await page.evaluate(reviewing => {
    const intersects = (a, b) => Math.min(a.right, b.right) - Math.max(a.left, b.left) > 0.1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 0.1;
    const bounds = selector => [...document.querySelectorAll(selector)].map(element => element.getBoundingClientRect());
    const sideCards = bounds(reviewing ? '.review-west .review-card,.review-east .review-card' : '.table-hand-west .dummy-table-card,.table-hand-east .dummy-table-card');
    const horizontalCards = bounds(reviewing ? '.review-north .review-card,.review-south .review-card' : '.hand .playing-card,.table-hand-north .dummy-table-card,.table-hand-south .dummy-table-card');
    const center = bounds(reviewing ? '#table-complete-actions' : '.played-card');
    const table = document.querySelector('.table-room').getBoundingClientRect();
    const badge = document.getElementById('viewer-position').getBoundingClientRect();
    const seat = document.querySelector('.seat.south').getBoundingClientRect();
    const southLabels = bounds('.review-south .review-label');
    const reference = horizontalCards[0];
    const allCards = bounds('.playing-card,.dummy-table-card,.review-card,.played-card');
    return {
      uniformSizes: allCards.every(card => Math.abs(card.width-reference.width)<.1 && Math.abs(card.height-reference.height)<.1),
      sideAndCenter: sideCards.some(card => center.some(element => intersects(card, element))),
      horizontalAndSide: horizontalCards.some(card => sideCards.some(side => intersects(card, side))),
      labelAndSeat: southLabels.some(label => intersects(label, seat)),
      viewerAndCards: horizontalCards.some(card => intersects(card, badge)),
      outsideTable: [...sideCards, ...horizontalCards].some(card => card.left < table.left || card.right > table.right || card.top < table.top || card.bottom > table.bottom)
    };
  }, review);
  assert.deepEqual(overlap, {uniformSizes: true, sideAndCenter: false, horizontalAndSide: false, labelAndSeat: false, viewerAndCards: false, outsideTable: false}, 'All face-up cards match the South hand and remain clear of trick cards, actions, labels and table edges');
}
async function assertFirstScreenHands(page,expectedCards=52){
  await page.evaluate(()=>scrollTo(0,0));
  const layout=await page.evaluate(()=>{
    const cards=[...document.querySelectorAll('.playing-card,.dummy-table-card,.review-card,.concealed-card')].filter(card=>card.getBoundingClientRect().height>0);
    return {count:cards.length,pageY:scrollY,offscreen:cards.filter(card=>{const r=card.getBoundingClientRect();return r.top<0||r.bottom>innerHeight||r.left<0||r.right>innerWidth}).map(card=>card.className)};
  });
  assert.equal(layout.count,expectedCards,'All four full hands are rendered on first entry');
  assert.equal(layout.pageY,0,'First-entry checks never scroll the page to expose South');
  assert.deepEqual(layout.offscreen,[],'Every hand, including the South hand, fits the initial viewport');
}
async function assertBackGeometry(page) {
  await page.waitForFunction(() => document.getElementById('message-panel').parentElement.matches(matchMedia('(max-width:1100px)').matches ? '.side-panel' : '.table-room'));
  const geometry = await page.evaluate(() => {
    const intersects = (a, b) => Math.min(a.right, b.right) - Math.max(a.left, b.left) > .1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > .1;
    const backs = [...document.querySelectorAll('.concealed-card')].map(element => element.getBoundingClientRect());
    const other = [...document.querySelectorAll('.playing-card,.dummy-table-card,.played-card,.seat,.table-summary,.concealed-label,#message-panel')].map(element => element.getBoundingClientRect());
    const table = document.querySelector('.table-room').getBoundingClientRect();
    const reference = document.querySelector('#player-hand .playing-card').getBoundingClientRect();
    const centeredLogos = [...document.querySelectorAll('.concealed-card img')].every(image => {
      const logo=image.getBoundingClientRect(), card=image.parentElement.getBoundingClientRect();
      return Math.abs((logo.left+logo.right-card.left-card.right)/2)<.1 && Math.abs((logo.top+logo.bottom-card.top-card.bottom)/2)<.1;
    });
    return {uniformSizes: backs.every(back => Math.abs(back.width-reference.width)<.1 && Math.abs(back.height-reference.height)<.1),centeredLogos,overlap: backs.some(back => other.some(face => intersects(back, face))),
      outside: backs.some(back => back.left < table.left || back.right > table.right || back.top < table.top || back.bottom > table.bottom),
      overflow: document.documentElement.scrollWidth > innerWidth};
  });
  assert.deepEqual(geometry, {uniformSizes: true, centeredLogos: true, overlap: false, outside: false, overflow: false}, 'Backs match South card dimensions, center their logos and stay clear of cards, labels, instructions and table edges');
  const occlusion=await page.evaluate(()=>{
    const holder=document.getElementById('concealed-hands'),previousEvents=holder.style.pointerEvents;
    holder.style.pointerEvents='auto';
    const failures=[];let checked=0;
    try{
      for(const hand of holder.querySelectorAll('.concealed-hand')){
        const cards=[...hand.querySelectorAll('.concealed-card')];
        for(let earlier=0;earlier<cards.length;earlier++)for(let later=earlier+1;later<cards.length;later++){
          const a=cards[earlier].getBoundingClientRect(),b=cards[later].getBoundingClientRect(),logo=cards[earlier].querySelector('img').getBoundingClientRect();
          if(Math.abs(a.top-b.top)>1&&Math.abs(a.left-b.left)>1)continue;
          const left=Math.max(a.left,b.left,logo.left),right=Math.min(a.right,b.right,logo.right),top=Math.max(a.top,b.top,logo.top),bottom=Math.min(a.bottom,b.bottom,logo.bottom);
          if(right-left<2||bottom-top<2)continue;
          const x=(left+right)/2,y=(top+bottom)/2;if(x<0||x>innerWidth||y<0||y>innerHeight)continue;
          const foregroundLogo=cards[later].querySelector('img'),priorEvents=foregroundLogo.style.pointerEvents;
          // Exclude the foreground image's transparent pixels from hit testing so
          // its card background must itself cover the earlier logo's raised layer.
          foregroundLogo.style.pointerEvents='none';
          try{
            const paintedCard=document.elementsFromPoint(x,y).map(element=>element.closest('.concealed-card')).find(Boolean);
            checked++;if(paintedCard!==cards[later])failures.push({seat:hand.dataset.seat,earlier,later});
          }finally{foregroundLogo.style.pointerEvents=priorEvents;}
        }
      }
    }finally{holder.style.pointerEvents=previousEvents;}
    return {checked,failures};
  });
  assert.deepEqual(occlusion.failures,[],'A later card covers the entire earlier card, including its logo, in horizontal and vertical overlaps');
}
try {
  await mkdir(path.join(root, 'tests/artifacts'), {recursive: true});
  const page = await preparePage();
  await page.clock.install();
  await renderFixture(page, waitingFixture());
  assert.equal(await page.locator('#table-start-countdown').isVisible(), false, 'Three occupied seats do not start a countdown');
  const now = 1_800_000_000;
  const ready = waitingFixture({player_count: 4, seats: gameFixture().seats, start_at: now + 5, server_time: now, countdown: 5});
  await renderFixture(page, ready);
  assert.equal(await page.locator('#table-start-countdown').isVisible(), true, 'Filling the fourth seat displays the countdown');
  assert.equal((await countdown(page)).trim(), '5');
  const center = await page.evaluate(() => {
    const table = document.querySelector('.table-room').getBoundingClientRect(), overlay = document.getElementById('table-start-countdown').getBoundingClientRect();
    return {x: (overlay.left + overlay.right - table.left - table.right) / 2, y: (overlay.top + overlay.bottom - table.top - table.bottom) / 2};
  });
  assert.ok(Math.abs(center.x) < 2 && Math.abs(center.y) < 2, 'Countdown sits at the center of the table');
  await page.screenshot({path: path.join(root, 'tests/artifacts/minibridge-countdown-1440x900.png'), fullPage: true});
  for (let remaining = 4; remaining >= 1; remaining--) {
    await page.clock.runFor(1_000);
    assert.equal((await countdown(page)).trim(), String(remaining), 'Countdown advances locally between room polls');
    await renderFixture(page, {...ready, server_time: now + 5 - remaining, countdown: remaining});
    assert.equal((await countdown(page)).trim(), String(remaining), 'Room polling preserves the shared deadline');
  }
  await page.clock.runFor(1_000);
  assert.match((await countdown(page)).trim(), /^Starting/);
  assert.equal(await page.locator('#table-start-countdown').isVisible(), true, 'Expired countdown waits for the server’s dealt board');
  await renderFixture(page, waitingFixture({server_time: now + 5}));
  assert.equal(await page.locator('#table-start-countdown').isVisible(), false, 'Vacating a seat cancels the countdown');
  await page.clock.runFor(2_000);
  assert.equal(await page.locator('#table-start-countdown').isVisible(), false, 'A canceled countdown cannot reappear');
  await renderFixture(page, {...ready, start_at: now + 12, server_time: now + 7, countdown: 5});
  assert.equal((await countdown(page)).trim(), '5', 'Four seats ready again starts a fresh five-second countdown');
  await renderFixture(page, gameFixture({server_time: now + 12}));
  assert.equal(await page.locator('#table-start-countdown').isVisible(), false, 'Dealing hides the countdown');
  await page.clock.runFor(2_000);
  assert.equal(await page.locator('#table-start-countdown').isVisible(), false, 'Old timer cannot cover a dealt board');
  await renderFixture(page, {...ready, start_at: now + 20, server_time: now + 17, countdown: 3});
  assert.equal((await countdown(page)).trim(), '3', 'A client joining later uses the same server deadline');
  await renderFixture(page, waitingFixture());
  await renderFixture(page, {...ready, start_at: null, server_time: null, countdown: 5});
  assert.equal((await countdown(page)).trim(), '5', 'Countdown-only responses remain compatible');
  await renderFixture(page, waitingFixture());
  await page.close();
  const lateClient = await preparePage();
  await lateClient.clock.install();
  await renderFixture(lateClient, {...ready, server_time: now + 2, countdown: 3});
  assert.equal((await countdown(lateClient)).trim(), '3', 'A newly connected client joins the shared countdown at three seconds');
  await lateClient.clock.runFor(1_000);
  assert.equal((await countdown(lateClient)).trim(), '2');
  await lateClient.close();

  const cards = await preparePage();
  let currentFixture = gameFixture();
  const requests = [];
  await cards.route('**/minibridge-room-api.php', route => {
    const request = Object.fromEntries(new URLSearchParams(route.request().postData()));
    requests.push(request);
    if (request.action === 'play') {
      currentFixture = structuredClone(currentFixture);
      const key = request.from_seat === currentFixture.game.dummy ? 'dummy_hand' : 'hand';
      currentFixture.game[key] = currentFixture.game[key].filter(card => card !== request.card);
      currentFixture.game.current_trick.push({seat: request.from_seat, card: request.card});
      currentFixture.game.turn = seats[(seats.indexOf(request.from_seat) + 1) % 4];
    }
    return route.fulfill({json: currentFixture});
  });
  await renderFixture(cards, currentFixture);
  assert.equal(await cards.locator('#player-hand .playing-card').count(), 13);
  assert.equal(await cards.locator('#player-hand button').count(), 3, 'Only the three hearts may follow the opening heart');
  assert.equal(await cards.locator('#player-hand .card-corner.top').filter({hasText: '10'}).count(), 1, 'Ten renders as 10, not T');
  const black = await cardStyles(cards, '#player-hand .playing-card:not(.red)');
  const red = await cardStyles(cards, '#player-hand .playing-card.red');
  assert.equal(black.background, 'rgb(255, 255, 255)', 'BBO style cards have flat white faces');
  assert.ok(/Arial|Helvetica|sans-serif/i.test(black.font), 'BBO style rank uses a sans serif font');
  assert.ok(black.rankSize >= 28, 'Hand rank and suit are substantially larger than the old corner labels');
  assert.ok(black.radius <= 6, 'Card corners retain the reference’s slight rounding');
  assert.notEqual(black.color, red.color, 'Hearts and diamonds remain distinct from black suits');
  assert.equal(black.bottomTransform, 'none', 'Lower index matches the upright BBO reference');
  const horizontal = await cards.locator('#player-hand .playing-card').evaluateAll(elements => elements.map(element => {
    const bounds = element.getBoundingClientRect(); return {x: bounds.x, y: bounds.y};
  }));
  assert.ok(horizontal.every(card => Math.abs(card.y - horizontal[0].y) < 1), 'Own hand stays on one horizontal row');
  assert.ok(horizontal.slice(1).every((card, index) => card.x > horizontal[index].x), 'Every card exposes its top-left rank and suit');
  assert.equal(await cards.locator('#review-hands').isVisible(), false, 'Opponent hands stay private during play');
  await cards.getByRole('button', {name: '9 of hearts', exact: true}).click();
  await cards.waitForFunction(() => document.querySelectorAll('#player-hand .playing-card').length === 12);
  assert.equal(requests.at(-1).action, 'play');
  assert.equal(requests.at(-1).card, 'H9');
  assert.equal(requests.at(-1).from_seat, 'south', 'Card interactions preserve the logical seat');
  await cards.screenshot({path: path.join(root, 'tests/artifacts/minibridge-cards-play-1440x900.png'), fullPage: true});

  currentFixture = gameFixture({game: {turn: 'north', current_trick: [{seat: 'west', card: 'S2'}]}});
  await renderFixture(cards, currentFixture);
  assert.equal(await cards.locator('#dummy-table-hand button').count(), 3, 'Declarer may follow a spade only from the three spades in dummy');
  await cards.getByRole('button', {name: '9 of spades from Dummy', exact: true}).click();
  await cards.waitForFunction(() => document.querySelectorAll('#dummy-table-hand .dummy-table-card').length === 12);
  assert.equal(requests.at(-1).card, 'S9');
  assert.equal(requests.at(-1).from_seat, 'north', 'Playing from dummy retains dummy’s logical seat');
  currentFixture = gameFixture({game: {phase: 'opening_lead', turn: 'south', declarer: 'west', dummy: 'east', declaring_side: 'EW', dummy_hand: null, current_trick: []}});
  await renderFixture(cards, currentFixture);
  assert.equal(await cards.locator('#dummy-table-hand').isVisible(), false, 'Defenders cannot see dummy before the opening lead');
  assert.equal(await cards.locator('#review-hands .review-card').count(), 0);
  currentFixture = gameFixture({game: {declarer: 'west', dummy: 'east', turn: 'east', declaring_side: 'EW', current_trick: [{seat: 'west', card: 'C9'}, {seat: 'north', card: 'C2'}]}});
  await renderFixture(cards, currentFixture);
  await assertSuitRows(cards, '.table-hand-east', 13);
  assert.equal(await cards.locator('#dummy-table-hand button').count(), 0, 'A defender sees the side dummy without gaining control');
  for (const viewport of [{width: 1440, height: 900}, {width: 1024, height: 768}, {width: 820, height: 1180}]) {
    await cards.setViewportSize(viewport);
    await assertHandGeometry(cards);
    if (viewport.width === 1440) {
      await cards.evaluate(()=>scrollTo(0,0));
      const bottom = await cards.locator('#player-hand').evaluate(element => element.getBoundingClientRect().bottom);
      assert.ok(bottom <= viewport.height, 'The entire full-size own hand is visible immediately without scrolling');
    }
    await cards.screenshot({path: path.join(root, `tests/artifacts/minibridge-cards-side-dummy-${viewport.width}x${viewport.height}.png`), fullPage: true});
  }

  currentFixture = gameFixture({game: {
    phase: 'complete', hand: [], dummy_hand: [], current_trick: [], revealed_hands: reviewHands,
    tricks: {NS: 9, EW: 4}, seat_tricks: {north: 4, east: 2, south: 5, west: 2},
    score: {score: 400, ns_score: 400, ew_score: -400, text: 'Made 9', non_vulnerable_score: 400, vulnerable_score: 600, declarer_vulnerable: false}
  }});
  await renderFixture(cards, currentFixture);
  assert.equal(await cards.locator('#review-hands .review-card').count(), 52, 'Completed review retains all four original hands');
  assert.equal(await cards.locator('#replay-board-table').isVisible(), false, 'Replay is hidden on Tables 1–4');
  const delayedReview=await preparePage('TABLE-2');
  await delayedReview.clock.install();
  const beforeFinalTrick=gameFixture({game:{board:8,current_trick:[{seat:'north',card:'S2'},{seat:'east',card:'S3'},{seat:'south',card:'S4'}]}});
  const afterFinalTrick={...currentFixture,game:{...currentFixture.game,board:8,current_trick:[...beforeFinalTrick.game.current_trick,{seat:'west',card:'S5'}]}};
  await renderFixture(delayedReview,beforeFinalTrick);
  await renderFixture(delayedReview,afterFinalTrick);
  assert.equal(await delayedReview.locator('.played-card').count(),4,'The four cards from the final trick remain on the table');
  assert.equal(await delayedReview.locator('#review-hands').isVisible(),false,'The completed-board review does not replace the final trick immediately');
  await delayedReview.clock.runFor(999);
  assert.equal(await delayedReview.locator('#review-hands').isVisible(),false,'The final trick remains visible for the full one-second pause');
  await delayedReview.clock.runFor(1);
  assert.equal(await delayedReview.locator('#review-hands .review-card').count(),52,'The completed-board review appears after one second');
  await delayedReview.close();
  const trainingCards=await preparePage('TABLE-5');
  await renderFixture(trainingCards,{...currentFixture,room:'TABLE-5'});
  assert.equal(await trainingCards.locator('#replay-board-table').isVisible(),true,'Table 5 shows Play this board again below Next Board');
  const trainingButtons=await trainingCards.locator('#next-board-table,#replay-board-table').allTextContents();
  assert.deepEqual(trainingButtons,['Next Board','Play this board again']);
  await trainingCards.close();
  await assertSuitRows(cards, '.review-west', 13);
  await assertSuitRows(cards, '.review-east', 13);
  for (const viewport of [{width: 1440, height: 900}, {width: 1024, height: 768}, {width: 820, height: 1180}]) {
    await cards.setViewportSize(viewport);
    await cards.screenshot({path: path.join(root, `tests/artifacts/minibridge-cards-review-${viewport.width}x${viewport.height}.png`), fullPage: true});
    const overflow = await cards.evaluate(() => document.documentElement.scrollWidth > innerWidth);
    assert.equal(overflow, false, `Card layout does not cause horizontal page scrolling at ${viewport.width}px`);
    await assertSuitRows(cards, '.review-west', 13);
    await assertSuitRows(cards, '.review-east', 13);
    await assertHandGeometry(cards, true);
  }
  const distributionFixtures = [
    {name: '6-3-2-2', hands: handsWithSides(
      ['SA', 'SK', 'SQ', 'SJ', 'ST', 'S9', 'HA', 'HK', 'HQ', 'CA', 'CK', 'DA', 'DK'],
      ['HJ', 'HT', 'H9', 'H8', 'H7', 'H6', 'CQ', 'CJ', 'CT', 'DQ', 'DJ', 'S8', 'S7'])},
    {name: '5-4-3-1', hands: handsWithSides(
      ['SA', 'SK', 'SQ', 'SJ', 'ST', 'HA', 'HK', 'HQ', 'HJ', 'CA', 'CK', 'CQ', 'DA'],
      ['HT', 'H9', 'H8', 'H7', 'H6', 'CJ', 'CT', 'C9', 'C8', 'DK', 'DQ', 'DJ', 'S9'])}
  ];
  const finishedGame = currentFixture;
  for (const distribution of distributionFixtures) {
    currentFixture = gameFixture({game: {...finishedGame.game, contract: {level: 4, strain: 'H'}, revealed_hands: distribution.hands,
      tricks: {NS: 10, EW: 3}, seat_tricks: {north: 4, east: 1, south: 6, west: 2},
      score: {...finishedGame.game.score, score: 420, ns_score: 420, ew_score: -420, text: 'Made 10', non_vulnerable_score: 420, vulnerable_score: 620}}});
    await renderFixture(cards, currentFixture);
    assert.equal((await cards.locator('#table-result strong').textContent()).trim(), '4♥ made', 'Completion names the contract and result');
    assert.match(await cards.locator('#table-result').textContent(), /10 tricks taken.*10 required/, 'Taken tricks are explicit beside the contract target');
    for (const viewport of [{width: 1440, height: 900}, {width: 1024, height: 768}, {width: 820, height: 1180}]) {
      await cards.setViewportSize(viewport);
      await assertSuitRows(cards, '.review-west', 13);
      await assertSuitRows(cards, '.review-east', 13);
      await assertHandGeometry(cards, true);
      await cards.screenshot({path: path.join(root, `tests/artifacts/minibridge-cards-review-${distribution.name}-${viewport.width}x${viewport.height}.png`), fullPage: true});
    }
    const sideFixture = gameFixture({game: {declarer: 'west', dummy: 'east', declaring_side: 'EW', turn: 'east', dummy_hand: distribution.hands.east}});
    await renderFixture(cards, sideFixture);
    for (const viewport of [{width: 1440, height: 900}, {width: 1024, height: 768}, {width: 820, height: 1180}]) {
      await cards.setViewportSize(viewport);
      await assertSuitRows(cards, '.table-hand-east', 13);
      await assertHandGeometry(cards);
    }
  }
  await renderFixture(cards, gameFixture({game: {...currentFixture.game, tricks: {NS: 11, EW: 2}}}));
  assert.equal((await cards.locator('#table-result strong').textContent()).trim(), '4♥ made +1');
  await renderFixture(cards, gameFixture({game: {...currentFixture.game, tricks: {NS: 9, EW: 4}}}));
  assert.equal((await cards.locator('#table-result strong').textContent()).trim(), '4♥ down 1');
  await cards.setViewportSize({width: 1440, height: 900});
  await renderFixture(cards, gameFixture({game: {...currentFixture.game,
    contract: {level: 4, strain: 'H', target: 10}, vulnerability: 'NS', declaring_side: 'NS', tricks: {NS: 10, EW: 3},
    score: {...currentFixture.game.score, score: 620, ns_score: 620, ew_score: -620, text: 'Made 10', non_vulnerable_score: 420, vulnerable_score: 620, declarer_vulnerable: true}}}));
  await assertHandGeometry(cards, true);
  await cards.screenshot({path: path.join(root, 'tests/artifacts/minibridge-contract-result-4H-made.png'), fullPage: true});

  // North's South partner and East declarer stay concealed while West is dummy.
  const closed = gameFixture({your_seat: 'north', game: {declarer: 'east', dummy: 'west', declaring_side: 'EW', turn: 'north',
    hand: ['H6','D9'], dummy_hand: ['DQ'], hand_counts: {north: 2, east: 1, south: 1, west: 1},
    contract: {level: 4, strain: 'D'}, tricks: {NS: 2, EW: 9}, current_trick: [{seat: 'south', card: 'DJ'}, {seat: 'west', card: 'ST'}, {seat: 'east', card: 'SQ'}]}});
  await renderFixture(cards, closed);
  assert.deepEqual(await cards.locator('.concealed-hand').evaluateAll(hands => hands.map(hand => ({seat: hand.dataset.seat, count: hand.querySelectorAll('.concealed-card').length}))), [{seat: 'east', count: 1}, {seat: 'south', count: 1}]);
  assert.equal(await cards.locator('[data-seat="south"].concealed-north').count(), 1);
  assert.equal(await cards.locator('[data-seat="east"].concealed-west').count(), 1);
  assert.equal(await cards.locator('#dummy-table-hand .dummy-table-card').count(), 1, 'The exposed dummy keeps its face');
  assert.equal(await cards.locator('#concealed-hands button,#concealed-hands .card-corner,#concealed-hands .card-suit').count(), 0, 'Concealed cards contain no playable controls, ranks or suits');
  await cards.waitForFunction(() => [...document.querySelectorAll('.concealed-card img')].every(image => image.complete && image.naturalWidth > 0));
  assert.equal(await cards.locator('.concealed-card img').first().getAttribute('src'), await cards.locator('.game-header img').getAttribute('src'), 'Card backs use the exact header logo');
  for (const viewport of [{width: 1884, height: 903}, {width: 1440, height: 900}, {width: 1024, height: 768}, {width: 820, height: 1180}]) {
    await cards.setViewportSize(viewport);
    await assertBackGeometry(cards);
    await cards.screenshot({path: path.join(root, `tests/artifacts/minibridge-logo-backs-${viewport.width}x${viewport.height}.png`), fullPage: true});
  }
  const fullCounts = Object.fromEntries(seats.map(seat => [seat,13]));
  await renderFixture(cards, gameFixture({your_seat:'south', game:{phase:'contract',declarer:'south',dummy:'north',
    declaring_side:'NS',hand_counts:fullCounts,dummy_hand:null,dummy_distribution:{S:4,H:3,D:2,C:4},current_trick:[]}}));
  assert.equal(await cards.locator('#dummy-table-hand .dummy-table-card').count(),0,'Contract selection does not show Dummy card identities');
  assert.deepEqual(await cards.locator('#dummy-table-hand .dummy-distribution span').allTextContents(),['♠ 4','♥ 3','♣ 4','♦ 2'],'Contract selection shows Dummy suit lengths in spades, hearts, clubs, diamonds order');
  assert.deepEqual(await cards.locator('#bidding-box [data-bid-level="1"]').allTextContents(),['1♠','1♥','1♣','1♦','1NT'],'Every Bidding Box row uses spades, hearts, clubs, diamonds, no-trump order');
  for (const viewer of seats) {
    await renderFixture(cards, gameFixture({your_seat: viewer, game: {declarer: 'east', dummy: 'west', declaring_side: 'EW',
      hand_counts: fullCounts, current_trick: [], declarer_hand: ownHand}}));
    assert.equal(await cards.locator('.concealed-hand').count(), 2, 'Each seated view keeps the two unexposed hands face down');
    assert.equal(await cards.locator('.concealed-card').count(), 26);
    assert.equal(await cards.locator(`.concealed-hand[data-seat="${viewer}"]`).count(), 0, 'The viewer retains their own faces');
    for (const viewport of [{width: 1440, height: 900}, {width: 820, height: 1180}]) {
      await cards.setViewportSize(viewport); await assertBackGeometry(cards);
      if (viewer === 'east') await cards.screenshot({path: path.join(root, `tests/artifacts/minibridge-color-backs-full-${viewport.width}x${viewport.height}.png`), fullPage: true});
    }
  }
  await renderFixture(cards, gameFixture({your_seat: 'north', game: {phase: 'opening_lead', declarer: 'east', dummy: 'west',
    declaring_side: 'EW', hand_counts: fullCounts, dummy_hand: null, current_trick: []}}));
  assert.equal(await cards.locator('.concealed-card').count(), 39, 'Before the opening lead, defenders see all three other hands face down');
  await cards.setViewportSize({width:1440,height:900});
  await assertBackGeometry(cards);
  await cards.screenshot({path:path.join(root,'tests/artifacts/minibridge-unified-card-size-opening.png'),fullPage:true});
  const firstScreenViewports=[{width:1884,height:903},{width:1440,height:900},{width:1366,height:768},{width:1024,height:768},{width:820,height:1180}];
  for(const phase of ['contract','opening_lead','play']){
    const entry=gameFixture({your_seat:'south',game:{phase,declarer:phase==='contract'?'south':'east',dummy:phase==='contract'?'north':'west',
      hand_counts:fullCounts,declaring_side:phase==='contract'?'NS':'EW',current_trick:[],dummy_distribution:phase==='contract'?{S:4,H:3,D:2,C:4}:null,dummy_hand:phase==='play'?dummyHand:null}});
    await renderFixture(cards,entry);
    for(const viewport of firstScreenViewports){
      await cards.setViewportSize(viewport);await assertBackGeometry(cards);await assertHandGeometry(cards);await assertFirstScreenHands(cards);
      if(phase==='contract'&&viewport.width>1100){
        const confirm=await cards.locator('#set-contract').boundingBox();
        assert.ok(confirm.y+confirm.height<=viewport.height,'The initial bidding box includes its confirm action in the desktop viewport');
      }
      await cards.screenshot({path:path.join(root,`tests/artifacts/minibridge-first-screen-${phase}-${viewport.width}x${viewport.height}.png`),fullPage:false});
    }
  }
  await renderFixture(cards,{...finishedGame,is_spectator:true,your_seat:null});
  for(const viewport of firstScreenViewports){await cards.setViewportSize(viewport);await assertFirstScreenHands(cards);}
  await renderFixture(cards, {...closed, game: {...closed.game, hand_counts: {north:2,east:0,south:0,west:1}}});
  assert.equal(await cards.locator('.concealed-card').count(), 0, 'An empty hidden hand leaves no stale card backs');
  await renderFixture(cards, {...closed, your_seat:null, is_spectator:true, game:{...closed.game, spectator_hands:reviewHands}});
  assert.equal(await cards.locator('.concealed-card').count(), 0, 'Spectators continue seeing all four faces');
  assert.equal(await cards.locator('.review-card').count(), 52);
  await renderFixture(cards, finishedGame);
  assert.equal(await cards.locator('.concealed-card').count(), 0, 'Completed-board review removes all backs');
  await renderFixture(cards, waitingFixture());
  assert.equal(await cards.locator('#concealed-hands').isVisible(), false, 'A released table clears the old closed hands');
  assert.equal(await cards.locator('#board-code').isVisible(),false,'Waiting tables clear the source code');
  for(const viewport of [...firstScreenViewports,{width:820,height:768},{width:768,height:768}]){
    await cards.setViewportSize(viewport);
    currentFixture=gameFixture({room:'TABLE-4',game:{board_code:'010601173',hand_counts:fullCounts}});
    await renderFixture(cards,currentFixture);
    assert.equal(await cards.locator('#board-code').textContent(),'010601173','The UI shows only the nine requested digits');
    const geometry=await cards.evaluate(()=>{
      const rect=element=>{const r=element.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom};};
      const code=rect(document.getElementById('board-code')),table=rect(document.querySelector('.table-room'));
      const overlap=[...document.querySelectorAll('.playing-card,.dummy-table-card,.review-card,.concealed-card')].filter(e=>e.getBoundingClientRect().height>0).some(e=>{const r=rect(e);return r.left<code.right&&r.right>code.left&&r.top<code.bottom&&r.bottom>code.top;});
      return {code,table,overlap};
    });
    assert(!geometry.overlap,'The corner code does not cover any visible card');
    assert(geometry.code.right<=geometry.table.right&&geometry.code.bottom<=viewport.height,'The code stays inside the visible table');
    await cards.screenshot({path:path.join(root,`tests/artifacts/minibridge-board-code-${viewport.width}x${viewport.height}.png`),fullPage:false});
  }
  currentFixture={...finishedGame,room:'TABLE-3',game:{...finishedGame.game,board_code:'021104273'},your_seat:null,is_spectator:true};
  await renderFixture(cards,currentFixture);
  assert.equal(await cards.locator('#board-code').textContent(),'021104273','Spectator review retains the board code');
  currentFixture=gameFixture();await renderFixture(cards,currentFixture);
  assert.equal(await cards.locator('#board-code').isVisible(),false,'Ordinary random deals remove a previous source code');
  assert.deepEqual(errors, [], 'Countdown and card UI do not produce browser errors');
  console.log('BBO cards, logo backs/counts/seat rotation/privacy, review hands, legal play and synchronized countdown passed.');
  await cards.close();
} finally {
  await browser.close();
  await new Promise(resolve => server.close(resolve));
}
