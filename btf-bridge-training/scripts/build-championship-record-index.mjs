import {createHash} from 'node:crypto';
import {readFile,writeFile} from 'node:fs/promises';
import {Dds,loadDds} from '../vendor/bridge-dds/api.js';

const root=new URL('../',import.meta.url),raw=await readFile(new URL('bridge-board-database.js',root),'utf8');
const database=JSON.parse(raw.replace(/^\s*window\.__bridgeBoardDatabase\s*=\s*/,'').replace(/;\s*$/,''));
const dds=new Dds(await loadDds());
const championshipNumbers={'2024-wroclaw':1,'2025-herning':2,'2025-salsomaggiore':3,'2026-hefei':4,'2026-katowice':5,'2024-buenos-aires':6};
const dealerIndex={'1':2,'2':3,'3':0,'4':1},vulnerability={'0':0,b:1,n:2,e:3};

function sourceParts(record){
  const id=database.tournaments[record.t]?.id||'',source=record.s||'';
  let day=Number(source.match(/\bDay (\d+)\b/i)?.[1]||0);const round=Number(source.match(/\b(?:Round|Session|Segment|Final) (\d+)\b/i)?.[1]||0);const sourceBoard=Number(source.match(/\bBoard (\d+)\b/i)?.[1]||0);
  if(!day&&id==='2025-herning'&&round){if(source.includes('Qualification'))day=Math.floor((round-1)/4)+1;else if(source.includes('Quarter Final'))day=Math.floor((round-1)/4)+7;else if(source.includes('Semi Final'))day=Math.floor((round-1)/4)+9;else if(source.includes('Final'))day=Math.floor((round-1)/4)+11}
  const difficulty={easy:1,normal:2,hard:3}[String(record.difficulty||'').toLowerCase()];
  return {championship:championshipNumbers[id],id,day,round,sourceBoard,difficulty};
}
const positions=new Map(),groups=new Map();for(const record of database.boards){const part=sourceParts(record),key=`${part.id}|${part.day}|${part.round}`;if(!groups.has(key))groups.set(key,[]);groups.get(key).push(record)}for(const records of groups.values()){records.sort((a,b)=>sourceParts(a).sourceBoard-sourceParts(b).sourceBoard||a.s.localeCompare(b.s));records.forEach((record,index)=>positions.set(record,index+1))}
function code(record){const part=sourceParts(record);return [part.championship,part.day,part.round,positions.get(record)].map(value=>String(value).padStart(2,'0')).join('')+part.difficulty}
function pbnDeal(record){
  const hands=record.d.slice(1).split(',').map(hand=>{const match=hand.match(/^S([AKQJT2-9]*)H([AKQJT2-9]*)D([AKQJT2-9]*)C([AKQJT2-9]*)$/);return match.slice(1).join('.')});
  return `N:${[hands[2],hands[3],hands[0],hands[1]].join(' ')}`;
}
const index={};
for(const record of database.boards){
  const deal=pbnDeal(record),par=dds.DealerPar({resTable:record.dds.resTable},dealerIndex[record.d[0]],vulnerability[record.v]);
  index[createHash('sha256').update(deal).digest('hex')]={board:code(record),best_contract:par.contracts.join(' / ')||'Passed out'};
}
await writeFile(new URL('minibridge-championship-record-index.json',root),JSON.stringify(index));
console.log(`Wrote ${Object.keys(index).length} championship board records.`);
