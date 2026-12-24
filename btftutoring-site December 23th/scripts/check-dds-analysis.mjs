import {readFile} from 'node:fs/promises';
const config=await readFile(new URL('../minibridge-config.php',import.meta.url),'utf8');
const url=config.match(/'dds_url'\s*=>\s*'([^']+)'/)[1],token=config.match(/'dds_token'\s*=>\s*'([^']+)'/)[1];
const hands=Object.fromEntries(['north','east','south','west'].map((seat,index)=>[seat,[...'AKQJT98765432'].map(rank=>'SHDC'[index]+rank)]));
for(const route of ['/solve','/analyze']){
 try{const response=await fetch(url.replace(/\/solve\/?$/,route),{method:'POST',headers:{'Content-Type':'application/json',Authorization:`Bearer ${token}`},body:JSON.stringify({action:'analyze',hands,dealer:'north',vulnerability:'none',board:1}),signal:AbortSignal.timeout(40000)});const data=await response.json();console.log(route,response.status,JSON.stringify({analysis:!!data.analysis,error:data.error??null}));}catch(error){console.log(route,error.message)}
}
const started=Date.now();let checked=0;
for(const [index,seat] of ['north','east','south','west'].entries())for(const strain of ['S','H','C','D','NT']){
 const response=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json',Authorization:`Bearer ${token}`},body:JSON.stringify({hands,turn:['north','east','south','west'][(index+1)%4],current_trick:[],contract:{strain}}),signal:AbortSignal.timeout(5000)});
 const data=await response.json();if(response.status!==200||!Number.isInteger(data.score)||data.score<0||data.score>13)throw Error(`Legacy DDS failed: ${seat}/${strain}: ${response.status} ${JSON.stringify(data)}`);
 const expected=strain==='SHDC'[index]?13:0;
 if(strain!=='NT'&&13-data.score!==expected)throw Error(`Unexpected trick count: ${seat}/${strain}`);
 checked++;
}
console.log(`Legacy DDS verified ${checked} contracts in ${Date.now()-started}ms`);
