const seats = ['north', 'east', 'south', 'west'];
const strains = ['S', 'H', 'D', 'C', 'NT'];
const ranks = 'AKQJT98765432';

// The API sends completed tricks in play order, including plays from dummy.
export function highlights(dds, hands, review, optimal) {
  const {declarer, strain, record, actual} = review;
  const trump = strains.indexOf(strain), dec = seats.indexOf(declarer);
  if (trump < 0 || dec < 0 || !Array.isArray(record) || record.length !== 52)
    throw Error('Incomplete record');
  const first = (dec + 1) % 4;
  const remaining = seats.map(seat => new Set(hands[seat]));
  const remainCards = encode(remaining);
  let leader = first, won = 0;
  for (let i = 0; i < 52; i += 4) {
    const led = record[i].card[0];
    let best = -1, winner;
    for (let j = 0; j < 4; j++) {
      const {seat, card} = record[i+j], pos = (leader+j)%4, hand = remaining[pos];
      if (seats[pos] !== seat || !hand.delete(card) ||
          (card[0] !== led && [...hand].some(c => c[0] === led))) throw Error('Invalid play');
      const value = strength(card, led, strain);
      if (value > best) { best = value; winner = pos; }
    }
    leader = winner;
    if (leader%2 === dec%2) won++;
  }
  if (won !== actual) throw Error('Result mismatch');
  // The final four plays are forced. DDS returns initial position + 48 plays.
  const {tricks} = dds.AnalysePlayPBN({trump, first, remainCards,
    currentTrickSuit: [], currentTrickRank: []}, {cards: record.map(p => p.card).join('')});
  if (![49,53].includes(tricks.length) || tricks[0] !== optimal || tricks.at(-1) !== actual)
    throw Error('Incomplete DDS trace');
  const losses = [], defense = [];
  for (let i = 1; i < tricks.length; i++) {
    const before = tricks[i-1], after = tricks[i];
    if (before === after) continue;
    const {seat,card} = record[i-1];
    const declaring = seats.indexOf(seat)%2 === dec%2;
    if (declaring !== (after < before) || !Number.isInteger(after) || after < 0 || after > 13)
      throw Error('Invalid DDS trace');
    const entry = {trick: Math.ceil(i/4), seat, card, before, after};
    try { entry.lines = compare(dds, hands, record, i-1, trump, dec, before, after); }
    catch { /* Keep the verified loss even if an example line cannot be solved. */ }
    (declaring ? losses : defense).push(entry);
  }
  return {losses, defense};
}

// Solve from the exact decision point. Scores refer to the side on play.
function bestCard(dds, state, expected) {
  const {hands, trick, leader, trump, dec, won, number} = state;
  const pos = (leader + trick.length) % 4;
  const hand = hands[pos];
  const legal = [...hand].filter(c => c[0] === trick[0]?.[0]);
  const choices = legal.length ? legal : [...hand];
  if (choices.length === 1) return choices[0];
  const deal = {
    first: leader, trump,
    currentTrickSuit: trick.map(c => strains.indexOf(c[0])),
    currentTrickRank: trick.map(c => 14 - ranks.indexOf(c[1])),
    remainCards: encode(hands)
  };
  const result = dds.SolveBoardPBN(deal, -1, 1, 1);
  const card = strains[result.suit[0]] + ranks[14 - result.rank[0]];
  const needed = expected - won;
  const score = pos%2 === dec%2 ? needed : 14 - number - needed;
  if (!choices.includes(card) || result.score[0] !== score) throw Error('Inconsistent continuation');
  return card;
}

function encode(hands) {
  return 'N:' + hands.map(hand => strains.slice(0,4).map(suit =>
    [...ranks].filter(rank => hand.has(suit + rank)).join('')).join('.')).join(' ');
}

function strength(card, led, strain) {
  return (card[0] === strain ? 26 : card[0] === led ? 13 : 0) - ranks.indexOf(card[1]);
}

function* playOut(dds, position, firstCard, expected) {
  const state = {...position, hands: position.hands.map(h => new Set(h)), trick: [...position.trick]};

  let next = firstCard;
  while (state.number <= 13) {
    const {leader, trick, hands, trump, dec} = state;
    while (trick.length < 4) {
      const move = next || bestCard(dds, state, expected);
      next = null;
      if (!hands[(leader + trick.length)%4].delete(move)) throw Error('Illegal continuation');
      trick.push(move);
    }
    const values = trick.map(c => strength(c, trick[0][0], strains[trump]));
    const win = values.indexOf(Math.max(...values));
    state.leader = (leader + win)%4;
    if (state.leader%2 === dec%2) state.won++;
    yield {leader, cards:trick, winner:state.leader, high:trick[win], won:state.won};
    state.trick = [];
    state.number++;
  }

}

function compare(dds, hands, record, index, trump, dec, before, after) {
  const start = index - index%4;
  const position = {
    trump, dec, number: start/4 + 1, won: 0,
    leader: seats.indexOf(record[start].seat),
    trick: record.slice(start,index).map(p => p.card),
    hands: seats.map(seat => new Set(hands[seat]))
  };
  for (let i=0; i<index; i++) {
    const pos = seats.indexOf(record[i].seat);
    position.hands[pos].delete(record[i].card);
  }
  // Each new leader won the preceding trick.
  for (let i=4; i<=start; i+=4)
    if (seats.indexOf(record[i].seat)%2 === dec%2) position.won++;
  const best = bestCard(dds, position, before);
  if (best === record[index].card) throw Error('No alternative');
  const alternative = playOut(dds, position, best, before);
  const played = [], better = [];
  for (const line of playOut(dds, position, record[index].card, after)) {
    const other = alternative.next().value;
    played.push(line);
    better.push(other);
    // Stop at the first point where the full trick difference is visible.
    if (other.won - line.won === before - after)
      return {best, played, better, offset:index%4};
  }
  throw Error('No verified swing');
}
