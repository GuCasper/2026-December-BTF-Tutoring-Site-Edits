const seats = ['north', 'east', 'south', 'west'];
const strains = ['S', 'H', 'D', 'C', 'NT'];
const ranks = 'AKQJT98765432';

// The API sends completed tricks in play order, including plays from dummy.
export function highlights(dds, hands, review, optimal) {
  const {declarer, strain, record, actual} = review;
  const trump = strains.indexOf(strain), dec = seats.indexOf(declarer);
  if (trump < 0 || dec < 0 || !Array.isArray(record) || (!review.claimed && record.length !== 52) || !record.length || record.length>52)
    throw Error('Incomplete record');
  const first = (dec + 1) % 4;
  const remaining = seats.map(seat => new Set(hands[seat]));
  const remainCards = encode(remaining);
  let leader = first, won = 0;
  for (let i = 0; i < record.length; i += 4) {
    const led = record[i].card[0];
    let best = -1, winner;
    for (let j = 0; j < 4 && i+j<record.length; j++) {
      const {seat, card} = record[i+j], pos = (leader+j)%4, hand = remaining[pos];
      if (seats[pos] !== seat || !hand.delete(card) ||
          (card[0] !== led && [...hand].some(c => c[0] === led))) throw Error('Invalid play');
      const value = strength(card, led, strain);
      if (value > best) { best = value; winner = pos; }
    }
    leader = winner;
    if (leader%2 === dec%2) won++;
  }
  if (!review.claimed && won !== actual) throw Error('Result mismatch');
  // The final four plays are forced. DDS returns initial position + 48 plays.
  const {tricks} = dds.AnalysePlayPBN({trump, first, remainCards,
    currentTrickSuit: [], currentTrickRank: []}, {cards: record.map(p => p.card).join('')});
  if (![Math.min(48,record.length)+1,record.length+1].includes(tricks.length) || tricks[0] !== optimal || (!review.claimed && tricks.at(-1) !== actual))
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
  return {losses, defense, choices:decisions(dds,hands,record,tricks,dec,trump)};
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

// Reconstruct declarer decisions, including choices tied on trick count.
// The trace remains authoritative. Only show another card if DDS confirms it.
function decisions(dds, hands, record, tricks, dec, trump) {
  const remaining = seats.map(s => new Set(hands[s]));
  const result = [];
  let won = 0;
  for (let i=0; i<record.length; i++) {
    const {card,seat} = record[i], pos = seats.indexOf(seat);
    const offset = i%4, start = i-offset, leader = seats.indexOf(record[start].seat);
    if (!offset && i && leader%2===dec%2) won++;
    const trick = record.slice(start,i).map(p=>p.card);
    const led = trick[0]?.[0], inSuit = [...remaining[pos]].filter(c=>c[0]===led);
    const legal = inSuit.length ? inSuit : [...remaining[pos]];
    if (pos%2===dec%2) {
      const number = 1 + start/4;
      const before = tricks[Math.min(i,tricks.length-1)], after = tricks[Math.min(i+1,tricks.length-1)];
      const item = {trick:number,seat,card,before,after,forced:legal.length===1,options:legal.length};
      result.push(item);
      if (!item.forced && before===after) {
        const value = c=>strength(c,led,strains[trump]);
        const high = trick.reduce((a,c)=>!a||value(c)>value(a)?c:a,null);
        const partnerHigh = high && (leader+trick.indexOf(high))%4===(pos+2)%4;
        const top = c=>!remaining.some(h=>[...h].some(v=>v[0]===c[0]&&ranks.indexOf(v[1])<ranks.indexOf(c[1])));
        let candidates=[], reason;
        if (offset && card[0]!==led && card[0]!==strains[trump] && top(card)) {
          candidates=legal.filter(c=>c[0]!==strains[trump]&&!top(c));
          reason='discard';
        } else if (offset===3 && partnerHigh && value(card)>value(high)) {
          candidates=legal.filter(c=>value(c)<value(high));
          reason='partner';
        } else if (offset===3 && !partnerHigh && value(card)<value(high)) {
          candidates=legal.filter(c=>value(c)>value(high));
          reason='duck';
        } else if (offset===3 && value(card)>value(high)) {
          candidates=legal.filter(c=>c[0]===card[0]&&value(c)<value(card)&&value(c)>value(high));
          reason='lower';
        } else if (!offset && !top(card)) {
          candidates=legal.filter(top);
          reason='lead';
        }
        {
          try {
            const solutions=dds.SolveBoardPBN({first:leader,trump,remainCards:encode(remaining),
              currentTrickSuit:trick.map(c=>strains.indexOf(c[0])),
              currentTrickRank:trick.map(c=>14-ranks.indexOf(c[1]))},-1,2,1);
            const optimal=legal.filter(c=>solutions.suit.some((s,j)=>strains[s]===c[0] && solutions.score[j]===before-won &&
                (solutions.rank[j]===14-ranks.indexOf(c[1]) || (solutions.equals[j] & (1<<(14-ranks.indexOf(c[1])))))));
            if (optimal.includes(card)) item.tied=optimal.length;
            const alt=candidates.sort((a,b)=>ranks.indexOf(b[1])-ranks.indexOf(a[1])).find(c=>optimal.includes(c));
            if (alt) Object.assign(item,{reason,alt,high});
          } catch { /* A tied example is optional. */ }
        }
      }
    }
    remaining[pos].delete(card);
  }
  return result;
}
