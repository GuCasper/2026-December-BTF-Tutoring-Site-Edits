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
function encode(hands) {
  return 'N:' + hands.map(hand => strains.slice(0,4).map(suit =>
    [...ranks].filter(rank => hand.has(suit + rank)).join('')).join('.')).join(' ');
}

function strength(card, led, strain) {
  return (card[0] === strain ? 26 : card[0] === led ? 13 : 0) - ranks.indexOf(card[1]);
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

    if(Math.abs(before-after)<2)continue;
    const remaining=seats.map(s=>new Set(hands[s]));
    for(const p of record.slice(0,i))remaining[seats.indexOf(p.seat)].delete(p.card);
    const trick=record.slice(i-i%4,i).map(p=>p.card);
    const legal=[...remaining[compass.indexOf(seat)]],follow=legal.filter(c=>c[0]===trick[0]?.[0]);
    const choices=follow.length?follow:legal;
    const result=dds.SolveBoardPBN({first:compass.indexOf(b.seats[i-i%4]),trump:strains.indexOf(strain),
      remainCards:encode(remaining),currentTrickSuit:trick.map(c=>strains.indexOf(c[0])),
      currentTrickRank:trick.map(c=>14-ranks.indexOf(c[1]))},-1,3,1);
    const scores={};
    for(let j=0;j<result.cards;j++){
      for(let r=2;r<=14;r++)if(r===result.rank[j]||(result.equals[j]&(1<<r))){
        scores[strains[result.suit[j]]+ranks[14-r]]=result.score[j];
      }
    }
    const peak=Math.max(...Object.values(scores));
    if(choices.some(c=>!Number.isInteger(scores[c]))||peak-scores[card]!==Math.abs(before-after))continue;
    losses.push({i,type,scores});
  }
  return {losses};
}
let engine;
self.onmessage=async({data})=>{
  try{engine??=await loadDds().then(m=>new Dds(m))}
  catch{self.postMessage({failed:true});return}
  try{self.postMessage(reviewBoard(engine,data))}
  catch{self.postMessage({skip:true})}
};
