import {Dds,loadDds} from './vendor/bridge-dds/api.js';
const seats = ['north', 'east', 'south', 'west'];
const strains = ['S', 'H', 'D', 'C', 'NT'];
const ranks = 'AKQJT98765432';

// The API sends completed tricks in play order, including plays from dummy.
function trace(dds, hands, review) {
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
  if (![Math.min(48,record.length)+1,record.length+1].includes(tricks.length) || (!review.claimed && tricks.at(-1) !== actual))
    throw Error('Incomplete DDS trace');
  return tricks;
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

function compare(dds, hands, record, index, trump, dec, before, after, remember, preferred) {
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
  const best = preferred || bestCard(dds, position, before);
  if (best === record[index].card) throw Error('No alternative');
  remember(best);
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

const compass='NESW';
function reviewBoard(dds,b){
  if(!/^N:/.test(b.deal)||!/^[1-7](NT|[SHDC])$/.test(b.contract)||!/^([0-9]|1[0-3])$/.test(b.result)||(!b.claimed&&b.seats.length!==52))throw Error();
  const all=b.deal.slice(2).trim().split(/\s+/).map(h=>h.split('.').flatMap((r,i)=>[...r].map(c=>'SHDC'[i]+c)));
  if(all.length!==4||all.some(h=>h.length!==13)||new Set(all.flat()).size!==52||all.flat().some(c=>!/^[SHDC][AKQJT2-9]$/.test(c)))throw Error();
  const hands=Object.fromEntries(seats.map((s,i)=>[s,all[i]]));
  const record=b.cards.trim().split(/\s+/).map((card,i)=>({card,seat:seats[compass.indexOf(b.seats[i])]}));
  const dec=compass.indexOf(b.dec),strain=b.contract.slice(1),own=b.me===b.dec;
  const values=trace(dds,hands,{record,claimed:b.claimed,declarer:seats[dec],actual:Number(b.result),strain});
  const losses=[];
  for(let i=0;i<values.length-1;i++){
    const before=values[i],after=values[i+1],seat=b.seats[i],card=record[i].card;
    if(before===after)continue;
    const declaring=compass.indexOf(seat)%2===dec%2;
    if(declaring!==(after<before)||!Number.isInteger(after)||after<0||after>13)throw Error();
    if(own?!declaring:seat!==b.me)continue;
    const led=record[i-i%4].card[0],type=i===0?'Opening lead':i%4===0?'Later lead':led===card[0]?'Following suit':card[0]===strain?'Ruff':'Discard';
    let best='',lines;
    try{lines=compare(dds,hands,record,i,strains.indexOf(strain),dec,before,after,c=>{best=c})}catch{}
    losses.push({type,role:own?(seat===b.me?'Declarer':'Dummy'):'Defence',i,best,lines,before:own?before:13-before,after:own?after:13-after});
  }
  const advice=[];
  if(own){
    const pair=all[dec].concat(all[(dec+2)%4]),hcp=pair.reduce((n,c)=>n+({A:4,K:3,Q:2,J:1}[c[1]]||0),0);
    const level=hcp>=37?7:hcp>=33?6:hcp<25?1:strain==='NT'?3:['H','S'].includes(strain)?4:5;
    if(level!==Number(b.contract[0]))advice.push('Your side had '+hcp+' high-card points. Compare your bid with the '+level+' level. Check your winners and quick losers before deciding.');
    const count=s=>pair.filter(c=>c[0]===s).length;
    const fit=['S','H','D','C'].find(s=>count(s)>=8);
    if(strain!=='NT'&&count(strain)<8)advice.push('Only '+count(strain)+' trumps together. Look for an eight-card fit or consider no-trump.');
    else if(strain==='NT'&&fit&&'SH'.includes(fit))advice.push('You have '+count(fit)+' '+(fit==='S'?'spades':'hearts')+' together. Could that fit help you win a trick by ruffing?');
  }
  return {losses,advice};
}
// Replay the original position, comparing the quiz choice with a best card.
function lesson(dds,{b,q,choice}){
 const i=q.i,dec=compass.indexOf(b.dec),trump=strains.indexOf(b.contract.slice(1));
 const hands=Object.fromEntries(b.deal.slice(2).trim().split(/\s+/).map((h,k)=>[seats[k],h.split('.').flatMap((r,j)=>[...r].map(c=>'SHDC'[j]+c))]));
 const record=b.cards.trim().split(/\s+/).map((card,j)=>({seat:seats[compass.indexOf(b.seats[j])],card}));
 const peak=Math.max(...Object.values(q.scores)),right=q.scores[choice]===peak;
 const best=right?choice:Object.keys(q.scores).find(c=>q.scores[c]===peak);
 const compareCard=right?record[i].card:choice;
 let won=0;
 for(let j=4;j<=i;j+=4)if(compass.indexOf(b.seats[j])%2===dec%2)won++;
 const total=score=>won+(b.me===b.dec?score:13-Math.floor(i/4)-score);
 record[i].card=compareCard;
 const lines=compare(dds,hands,record,i,trump,dec,total(peak),total(q.scores[compareCard]),()=>{},best);
 return {best,lines,compareCard};
}
let engine;
self.onmessage=async({data})=>{
  try{engine??=await loadDds().then(m=>new Dds(m))}
  catch{self.postMessage({failed:true});return}
  try{self.postMessage(data.lesson?lesson(engine,data.lesson):reviewBoard(engine,data))}
  catch{self.postMessage({skip:true})}
};
