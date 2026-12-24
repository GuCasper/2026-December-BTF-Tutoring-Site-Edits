(function(root){
  'use strict';
  const seats=['north','east','south','west'],letters={north:'N',east:'E',south:'S',west:'W'},seatNames={N:'north',E:'east',S:'south',W:'west'};
  const suits=['S','H','D','C'],ranks='AKQJT98765432';
  function handToPbn(cards){return suits.map(suit=>cards.filter(card=>card[0]===suit).sort((a,b)=>ranks.indexOf(a.slice(1))-ranks.indexOf(b.slice(1))).map(card=>card.slice(1)).join('')||'-').join('.')}
  function pbnToHand(value){const groups=value.split('.');if(groups.length!==4)throw new Error('Invalid PBN hand in Deal tag.');return groups.flatMap((group,index)=>group==='-'?[]:[...group].map(rank=>suits[index]+rank))}
  function escapeTag(value){return String(value??'').replace(/\\/g,'\\\\').replace(/"/g,'\\"')}
  function createPbn(data){
    const game=data?.game;if(!game||game.phase!=='complete'||!game.revealed_hands||!Array.isArray(game.play_record))throw new Error('Complete a board before downloading its play record.');
    const dealer=game.dealer||'north',first=seats.indexOf(dealer),clockwise=[0,1,2,3].map(offset=>seats[(first+offset)%4]);
    const tags={Event:'Bridge the Future MiniBridge',Site:'btftutoring.ca',Date:new Date().toISOString().slice(0,10).replace(/-/g,'.'),Board:game.board,
      West:data.seats?.west?.name||'West',North:data.seats?.north?.name||'North',East:data.seats?.east?.name||'East',South:data.seats?.south?.name||'South',Dealer:letters[dealer],
      Vulnerable:game.vulnerability==='both'?'Both':game.vulnerability==='none'?'None':game.vulnerability,Deal:`${letters[dealer]}:${clockwise.map(seat=>handToPbn(game.revealed_hands[seat]||[])).join(' ')}`,
      Declarer:letters[game.declarer],Contract:`${game.contract.level}${game.contract.strain==='NT'?'NT':game.contract.strain}`,Result:game.tricks?.[game.declaring_side]??0,MiniBridgeTable:data.room||'',MiniBridgeFormat:'1',MiniBridgeSeats:game.play_record.map(play=>letters[play.seat]).join('')};
    if(game.settled)tags.MiniBridgeClaim=game.settled.side+' '+game.settled.amount+' of '+game.settled.remaining;
    const lines=Object.entries(tags).map(([key,value])=>`[${key} "${escapeTag(value)}"]`),plays=game.play_record;
    if(plays.length){lines.push('',`[Play "${letters[plays[0].seat]}"]`);for(let index=0;index<plays.length;index+=4)lines.push(plays.slice(index,index+4).map(play=>play.card).join(' '));lines.push('*')}
    return lines.join('\n')+'\n';
  }
  function parsePbn(text){
    if(typeof text!=='string'||text.length>1_000_000)throw new Error('Choose a valid PBN file smaller than 1 MB.');
    const tags={};for(const match of text.matchAll(/^\[([A-Za-z][A-Za-z0-9_]*)\s+"((?:\\.|[^"])*)"\]\s*$/gm))tags[match[1]]=match[2].replace(/\\"/g,'"').replace(/\\\\/g,'\\');
    const deal=tags.Deal?.match(/^([NESW]):(.+)$/);if(!deal)throw new Error('This PBN file has no valid Deal tag.');
    const values=deal[2].trim().split(/\s+/);if(values.length!==4)throw new Error('The PBN Deal tag must contain four hands.');
    const first='NESW'.indexOf(deal[1]),hands={};values.forEach((value,index)=>hands[seatNames['NESW'[(first+index)%4]]]=pbnToHand(value));
    if(Object.values(hands).some(hand=>hand.length!==13))throw new Error('Every imported hand must contain 13 cards.');
    const header=text.match(/^\[Play\s+"([NESW])"\]\s*$/m);if(!header&&tags.MiniBridgeClaim)return {tags,hands,plays:[],dealer:seatNames[tags.Dealer],declarer:seatNames[tags.Declarer],contract:tags.Contract,board:tags.Board};
    if(!header)throw new Error('This PBN file has no Play section.');
    const section=text.slice(header.index+header[0].length).split(/^\s*\*\s*$/m)[0],cards=(tags.MiniBridgeCards||section).match(/\b[SHDC][2-9TJQKA]\b/g)||[];if(!cards.length)throw new Error('The PBN Play section is empty.');
    let turn='NESW'.indexOf(header[1]);const recordedSeats=/^[NESW]+$/.test(tags.MiniBridgeSeats||'')&&tags.MiniBridgeSeats.length===cards.length?tags.MiniBridgeSeats:null;
    const plays=cards.map((card,index)=>({seat:seatNames[recordedSeats?recordedSeats[index]:'NESW'[turn++%4]],card}));
    return {tags,hands,plays,dealer:seatNames[tags.Dealer]||seatNames[deal[1]],declarer:seatNames[tags.Declarer]||null,contract:tags.Contract||'',board:tags.Board||'—'};
  }
  function pbnFilename(data,date=new Date()){
    const archived=data.game?.archive_filename;
    if(/^Table[1-5]\d{12}[\p{L}\p{N}]{4}\.pbn$/u.test(archived||''))return archived;
    const parts=Object.fromEntries(new Intl.DateTimeFormat('en-CA',{timeZone:'America/Toronto',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(date).map(part=>[part.type,part.value]));
    const time=['year','month','day','hour','minute'].map(key=>parts[key]).join('');
    const initials=['east','south','west','north'].map(seat=>{const player=data.seats?.[seat];if(player?.robot)return 'R';return String(player?.name||'').trim().match(/^[\p{L}\p{N}]/u)?.[0].toUpperCase()||'P'}).join('');
    return `Table${String(data.room||'').replace(/\D/g,'')}${time}${initials}.pbn`;
  }
  function downloadPbn(data){const text=createPbn(data),blob=new Blob([text],{type:'application/x-pbn;charset=utf-8'}),url=URL.createObjectURL(blob),link=document.createElement('a');link.href=url;link.download=pbnFilename(data);document.body.appendChild(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),0);return link.download}
  root.miniBridgeRecords={createPbn,parsePbn,downloadPbn,pbnFilename};
})(typeof window==='object'?window:globalThis);
