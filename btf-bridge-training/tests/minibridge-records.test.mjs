import assert from 'node:assert/strict';
await import('../minibridge-records.js');

const seats=['north','east','south','west'],suits=['S','H','D','C'],ranks='AKQJT98765432';
const hands=Object.fromEntries(seats.map((seat,index)=>[seat,[...ranks].map(rank=>suits[index]+rank)]));
const plays=[];for(let trick=0;trick<13;trick++){const leader=seats[trick%4];const first=seats.indexOf(leader);for(let offset=0;offset<4;offset++){const seat=seats[(first+offset)%4];plays.push({seat,card:hands[seat][trick]})}}
const fixture={room:'TABLE-3',seats:Object.fromEntries(seats.map(seat=>[seat,{name:seat}])),game:{phase:'complete',board:12,dealer:'east',vulnerability:'NS',declarer:'south',declaring_side:'NS',contract:{level:4,strain:'H'},tricks:{NS:10,EW:3},revealed_hands:hands,play_record:plays}};
const pbn=globalThis.miniBridgeRecords.createPbn(fixture);
assert.equal(globalThis.miniBridgeRecords.pbnFilename({...fixture,seats:{east:{name:'Alice'},south:{robot:true},west:{name:'Bob'},north:{robot:true}}},new Date('2026-10-04T19:30:00Z')),'Table3202610041530ARBR.pbn');
assert.equal(globalThis.miniBridgeRecords.pbnFilename({...fixture,game:{...fixture.game,archive_filename:'Table3202610041430ARBR.pbn'}}),'Table3202610041430ARBR.pbn','Download uses the server archive filename');
assert.match(pbn,/\[Deal "E:/,'PBN contains a standard dealer-oriented Deal tag');
assert.match(pbn,/\[Play "N"\]/,'PBN contains a standard Play section');
const parsed=globalThis.miniBridgeRecords.parsePbn(pbn);
assert.deepEqual(parsed.hands,hands,'PBN round trip preserves all four original hands');
assert.deepEqual(parsed.plays,plays,'PBN round trip preserves the exact player and card sequence');
assert.equal(parsed.contract,'4H');assert.equal(parsed.declarer,'south');assert.equal(parsed.board,'12');
assert.throws(()=>globalThis.miniBridgeRecords.parsePbn('[Board "1"]'),/Deal tag/);
console.log('MiniBridge PBN export/import preserves deal metadata and all 52 plays.');
