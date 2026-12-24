import assert from 'node:assert/strict';
import nodeAssert from 'node:assert';
import {readFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import {stripTypeScriptTypes} from 'node:module';
import {spawnSync} from 'node:child_process';
import path from 'node:path';
import vm from 'node:vm';

const root = fileURLToPath(new URL('..', import.meta.url));
const upstream = path.join(root, 'vendor/bridge-engine/src');
// Execute the original sources, with annotations/imports stripped for a dependency-free harness.
const sandbox = vm.createContext({assert: nodeAssert, shuffle: {pick: (items, options) => items[Math.floor(options.rng() * items.length)]}, require: name => {
  assert.equal(name, 'utils-pad-string'); return (value, width) => String(value).padEnd(width);
}});
for (const file of ['common.ts', 'card.ts', 'card-suit.ts', 'card-set.ts', 'trick.ts', 'robots/basic-player.ts']) {
  let source = stripTypeScriptTypes(await readFile(path.join(upstream, file), 'utf8'), {mode: 'transform'});
  if (file === 'card-set.ts') {
    // Upstream compares rank letters lexically (A < K); use bridge rank order in both adapters.
    assert.ok(source.includes('slowest.rank < lowest.rank'));
    source = source.replace('slowest.rank < lowest.rank', 'CARD_RANKS.indexOf(slowest.rank) < CARD_RANKS.indexOf(lowest.rank)');
  }
  const names = [...source.matchAll(/\bexport\s+(?:class|const|function)\s+(\w+)/g)].map(match => match[1]);
  source = source.replace(/^import\b[^;]*;\s*/gm, '').replace(/\bexport\s+(?=class|const|function)/g, '');
  vm.runInContext(`(function(){${source}\nObject.assign(globalThis,{${names.join(',')}});})();`, sandbox, {filename: file});
}
const seats = ['north', 'east', 'south', 'west'];
const ranks = '23456789TJQKA', deck = [...'CDHS'].flatMap(suit => [...ranks].map(rank => suit + rank));
const card = value => new sandbox.Card(value[1], value[0]);
const next = seat => seats[(seats.indexOf(seat) + 1) % 4];
function legal(hand, trick) { const follow = hand.filter(value => trick.length && value[0] === trick[0].card[0]); return follow.length ? follow : hand; }
function context(test) {
  const strain = test.trump === 'NT' ? 'N' : test.trump;
  const trick = new sandbox.Trick({contract: {strain}}, (test.trick[0]?.seat || test.seat)[0].toUpperCase());
  for (const play of test.trick) trick.playCard({by: play.seat[0].toUpperCase(), card: card(play.card)});
  const suitCount = new Set(test.hand.map(value => value[0])).size;
  return {playCurrentTrick: trick, playContract: {strain}, randomGenerator: {random: ((test.leadIndex || 0) + 0.01) / suitCount}};
}
async function original(test, restricted = true) {
  const robot = new sandbox.BasicCardPlayer(); robot.seat = test.seat[0].toUpperCase();
  const hand = {unplayed: new sandbox.CardSet((restricted ? legal(test.hand, test.trick) : test.hand).map(card))};
  const result = test.dummy ? await robot.playFromDummy(context(test), hand, null) : await robot.play(context(test), hand, null);
  return result.suit + result.rank;
}
let seed = 0x13579;
function random() { seed ^= seed << 13; seed ^= seed >>> 17; seed ^= seed << 5; return (seed >>> 0) / 4294967296; }
function shuffled() { const cards = [...deck]; for (let i = cards.length - 1; i > 0; i--) { const j = Math.floor(random() * (i + 1)); [cards[i], cards[j]] = [cards[j], cards[i]]; } return cards; }
const cases = [], expected = [];
async function add(test) { const answer = await original(test); assert.ok(legal(test.hand, test.trick).includes(answer), 'Adapted upstream choice is legal'); cases.push(test); expected.push(answer); return answer; }

// Actual upstream fourth-hand behavior needs a follow-suit guard.
const safetyCase = {hand: ['H2', 'S2'], trick: [{seat: 'north', card: 'HA'}, {seat: 'east', card: 'H3'}, {seat: 'south', card: 'H4'}], trump: 'S', seat: 'west'};
assert.equal(await original(safetyCase, false), 'S2', 'Identify the upstream illegal-trump edge case');
assert.equal(await add(safetyCase), 'H2', 'Adapter enforces follow suit');
const third = {hand: ['HA', 'HT', 'H2'], trick: [{seat: 'north', card: 'H2'}, {seat: 'east', card: 'H9'}], trump: 'NT', seat: 'south'};
third.trick[0].card = 'H3'; assert.equal(await add(third), 'HA', 'Third hand high when opponent is winning');
const fourth = {hand: ['HA', 'HT', 'H2'], trick: [{seat: 'north', card: 'H9'}, {seat: 'east', card: 'H4'}, {seat: 'south', card: 'H3'}], trump: 'NT', seat: 'west'};
assert.equal(await add(fourth), 'HT', 'Fourth hand takes the trick with the cheapest winner');
const dummy = {hand: ['HA', 'H2'], trick: [{seat: 'north', card: 'HK'}, {seat: 'east', card: 'H3'}], trump: 'NT', seat: 'south', dummy: true};
assert.equal(await add(dummy), 'H2', 'Dummy recognizes the declaring partner and preserves a winning king');

// Thousands of possible public trick positions, including voids, ruffs and overruffs.
for (let i = 0; i < 6000; i++) {
  const cards = shuffled(), position = i % 4, leader = seats[i % 4];
  const trick = cards.splice(0, position).map((value, index) => ({seat: seats[(seats.indexOf(leader) + index) % 4], card: value}));
  const hand = cards.splice(0, 1 + Math.floor(random() * 13));
  const seat = seats[(seats.indexOf(leader) + position) % 4];
  const count = new Set(hand.map(value => value[0])).size;
  await add({hand, trick, seat, trump: ['NT', 'S', 'H', 'D', 'C'][i % 5], leadIndex: Math.floor(random() * count)});
}

// Full boards verify card removal, rotation, completed tricks and every dummy direction.
for (let board = 0; board < 40; board++) {
  const cards = shuffled(), hands = Object.fromEntries(seats.map((seat, i) => [seat, cards.slice(i * 13, i * 13 + 13)]));
  const trump = ['NT', 'S', 'H', 'D', 'C'][board % 5], declarer = seats[board % 4], dummySeat = seats[(board % 4 + 2) % 4];
  let turn = next(declarer), trick = [], tricks = 0;
  for (let play = 0; play < 52; play++) {
    const hand = [...hands[turn]], count = new Set(hand.map(value => value[0])).size;
    const test = {hand, trick: structuredClone(trick), seat: turn, trump, leadIndex: Math.floor(random() * count), dummy: turn === dummySeat};
    const chosen = await add(test); hands[turn].splice(hands[turn].indexOf(chosen), 1); trick.push({seat: turn, card: chosen}); turn = next(turn);
    if (trick.length === 4) {
      const full = context({...test, trick, seat: turn}).playCurrentTrick;
      turn = seats.find(seat => seat[0].toUpperCase() === full.winner.by); trick = []; tricks++;
    }
  }
  assert.equal(tricks, 13); assert.ok(Object.values(hands).every(hand => hand.length === 0));
}
const php = process.env.MINIBRIDGE_PHP || path.join(root, '.tools/php-8.5.11/php.exe');
const result = spawnSync(php, ['-d', 'error_reporting=24575', path.join(root, 'tests/bridge-engine-batch.php')], {input: JSON.stringify(cases), encoding: 'utf8', maxBuffer: 8 * 1024 * 1024});
assert.equal(result.status, 0, result.stderr || result.error?.message);
const actual = JSON.parse(result.stdout); assert.equal(actual.length, expected.length);
for (let i = 0; i < cases.length; i++) assert.equal(actual[i], expected[i], `Upstream parity at position ${i}: ${JSON.stringify(cases[i])}`);
console.log(`bridge-engine PHP adaptation matched ${cases.length} upstream strategy decisions with legal-card, rank-order and dummy-seat corrections, including 40 complete boards.`);
