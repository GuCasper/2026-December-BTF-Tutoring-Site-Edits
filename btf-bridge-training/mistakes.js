(()=>{
'use strict';
const el=id=>document.getElementById('nb-'+id);
const dayMs=86400000,day=s=>Date.parse(s+'T00:00:00Z')/dayMs;
const fmt=n=>new Date(n*dayMs).toLocaleDateString('en-CA',{day:'numeric',month:'short',year:'numeric',timeZone:'UTC'});
const card=c=>({S:'♠',C:'♣',D:'♦',H:'♥'})[c[0]]+(c[1]==='T'?'10':c[1]);
const count=(n,word)=>n+' '+word+(n===1?'':'s');
const label=b=>practiceClock(b.day+' '+b.time)+' · Board '+b.board+' · '+b.contract;
const node=(tag,value)=>{const e=document.createElement(tag);e.textContent=value;return e};
const seats={N:'North',E:'East',S:'South',W:'West'};
const tips={'Opening lead':'Which suit can you set up before declarer takes enough tricks?', 'Later lead':'Who will win this trick and what can they lead back?', 'Following suit':'Can a smaller card do the same job, or do you need to win now?',Ruff:'Can you save a trump or avoid being overruffed?',Discard:'Which suit still needs a guard or an entry?'};
let today,period=7,range=null,limit=8,started=false,finished=false,checked=0,skipped=0,worker,timer;
const plays=[],bids=[];
let activeReplay=null;
document.addEventListener('visibilitychange',()=>{if(document.hidden)activeReplay?.()});
const compass='NESW',suits='SHDC',rank='AKQJT98765432';
function part(tag,cls,value=''){const n=node(tag,value);n.className=cls;return n}
function fold(parent,title,open=true){
 const box=part('details','rec-fold');box.open=open;box.append(node('summary',title));parent.append(box);return box
}
function face(c){return part('span','rec-face'+('HD'.includes(c[0])?' rec-red':''),card(c))}
function recordPanel(root,x){
 const {b,i=-1,best,lines}=x,seq=b.cards.trim().split(/\s+/),strain=b.contract.slice(1);
 const symbol=strain==='NT'?'NT':'♠♥♦♣'[suits.indexOf(strain)];
 const target=6+Number(b.contract[0]),diff=Number(b.result)-target;
 const result=diff<0?'down '+(-diff):diff?'made +'+diff:'made';
 const game=part('div','rec-game',b.contract[0]+symbol+' by '+seats[b.dec]+' · '+result+' · '+b.result+' of 13 tricks');
 if(b.claimed)game.append(' · Claimed. Replay stops at the claim.');
 if(!x.quiz&&i>=0&&/^[a-f0-9]{64}$/.test(b.id)){
  const link=part('a','retry-link mistake-again','Play it again ↗');
  link.href='mini-bridge-robots.html?room=TABLE-5&retry=practice-'+b.id+'-'+i+
    (best?'#suggestion='+encodeURIComponent(best):'');
  link.target='_blank';link.rel='noopener noreferrer';
  link.setAttribute('aria-label','Play board '+b.board+' again · Trick '+(1+Math.floor(i/4))+' · Opens in a new tab');
  const action=part('div','mistake-action');
  action.append(part('small','','Three DDS robots · No history saved'),link);
  game.append(action);
 }
 root.append(game);
 const group=fold(root,'Hand replay');
 const field=part('div','rec-field'),legend=part('div','rec-key'),pile=part('div','rp-pile');
 const status=part('div','rp-status'),score=part('strong','rp-score'),note=part('span','rp-note');
 status.setAttribute('aria-live','polite');status.append(score,note);
 const controls=part('div','rp-controls'),main=part('div','rp-main'),extra=part('div','rp-extra');
 let cutoff=0,mode='actual',timer=null,playing=false,cards=seq,order=b.seats;
 const reduced=matchMedia('(prefers-reduced-motion: reduce)');
 function button(parent,text,cls,fn){
  const btn=part('button','rp-'+cls,text);btn.type='button';btn.onclick=fn;parent.append(btn);return btn;
 }
 function stop(){
  clearTimeout(timer);playing=false;play.textContent='▶︎ Play';
  if(activeReplay===stop)activeReplay=null;
 }
 function step(pos){stop();move(pos)}
 const prevTrick=button(main,'« Trick','prev-trick',()=>step(Math.max(0,cutoff-4)));
 const back=button(main,'‹ Card','back',()=>step(cutoff-1));
 const play=button(main,'▶︎ Play','play',()=>{
  if(playing){stop();return}
  activeReplay?.();
  if(cutoff===cards.length)move(mode==='actual'?0:i);
  activeReplay=stop;playing=true;play.textContent='Ⅱ Pause';advance();
 });
 const next=button(main,'Card ›','next',()=>step(cutoff+1));
 const nextTrick=button(main,'Trick »','next-trick',()=>step(Math.min(cards.length,cutoff+4)));
 [prevTrick,back,next,nextTrick].forEach((btn,k)=>btn.setAttribute('aria-label',['Back one trick','Previous card','Next card','Forward one trick'][k]));
 const progress=part('input','rp-slider');progress.type='range';progress.min=0;progress.step=1;
 progress.setAttribute('aria-label','Cards played');progress.oninput=()=>step(Number(progress.value));
 const counter=part('span','rp-counter'),track=part('div','rp-track');track.append(progress,counter);
 button(extra,'Start','start',()=>step(0));
 if(i>=0)button(extra,'My decision','decision',()=>step(i));
 button(extra,'End','end',()=>step(cards.length));
 const speed=part('select','rp-speed');speed.setAttribute('aria-label','Replay speed');
 for(const [delay,label] of [[1550,'Slow'],[900,'Normal'],[470,'Fast']])speed.add(new Option(label,delay,false,delay===900));
 extra.append(speed);
 controls.append(track,main,extra);
 group.append(field,status,controls,legend);
 if(lines){
  const compare=fold(group,'Compare with best play',false);
  compare.append(node('p','Choose a line, then press Play. The examples start at your decision and stop when the trick difference appears.'));
  if(x.quiz)compare.hidden=true;
  const modes=part('div','rec-tabs');compare.append(modes);
  for(const [key,title] of [['actual','Actual hand'],['played','DDS after '+card(seq[i])],['better','DDS after '+card(best)]]){
   const btn=button(modes,title,key,()=>{
    mode=key;cards=seq;order=b.seats;
    if(key!=='actual'){
     const start=i-i%4;
     cards=seq.slice(0,start).concat(lines[key].flatMap(t=>t.cards));
     order=b.seats.slice(0,start)+lines[key].map(t=>t.cards.map((_,k)=>compass[(t.leader+k)%4]).join('')).join('');
    }
    for(const other of modes.children)other.setAttribute('aria-pressed',other===btn);
    step(i);
   });
   btn.setAttribute('aria-pressed',key==='actual');
  }
 }
 const panels=[];
 b.deal.slice(2).trim().split(/\s+/).forEach((hand,n)=>{
  const s=compass[n],panel=part('div','rec-hand rec-'+s);
  const name=part('div','rec-name',seats[s]+(s===b.me?' · You':''));
  const points=[...hand].reduce((p,r)=>p+({A:4,K:3,Q:2,J:1}[r]||0),0);
  name.append(node('small',(s===b.dec?'Declarer':compass[(n+2)%4]===b.dec?'Dummy':'Defence')+' · '+points+' HCP'));
  panel.append(name);
  hand.split('.').forEach((h,j)=>{
   const suit=part('div','rec-suit');suit.append(part('b',j===1||j===2?'rec-red':'','♠♥♦♣'[j]));
   for(const r of rank){
    if(!h.includes(r))continue;
    const c=suits[j]+r,tile=part('span','rec-rank',r==='T'?'10':r);
    tile.dataset.card=c;
    if(c===seq[i])tile.classList.add('rec-bad');
    if(c===best)tile.classList.add('rec-good');
    suit.append(tile);
   }
   suit.append(part('span','rp-void','–'));panel.append(suit);
  });
  panels.push(panel);field.append(panel);
 });
 field.append(pile);
 const ranks=[...field.querySelectorAll('.rec-rank')];
 function winner(t){
  const start=t*4;
  const values=cards.slice(start,start+4).map(c=>(c[0]===strain?26:c[0]===cards[start][0]?13:0)-rank.indexOf(c[1]));
  return start+values.indexOf(Math.max(...values));
 }
 function move(to){
  const pos=Math.min(cards.length,Math.max(0,to)),forward=pos===cutoff+1,reverse=pos===cutoff-1;
  const c=cards[Math.min(pos,cutoff)],source=ranks.find(n=>n.dataset.card===c);
  const old=(forward?source:reverse?pile.querySelector('[data-index="'+pos+'"]'):null)?.getBoundingClientRect();
  cutoff=pos;
  const used=new Set(cards.slice(0,pos));
  for(const tile of ranks)tile.hidden=used.has(tile.dataset.card);
  for(const suit of field.querySelectorAll('.rec-suit'))suit.lastChild.hidden=!!suit.querySelector('.rec-rank:not([hidden])');
  const ended=pos===cards.length,complete=pos>0&&pos%4===0,decision=pos===i;
  const showLast=complete&&!(decision&&x.quiz);
  const start=showLast?pos-4:pos-pos%4;
  const win=showLast?winner(start/4):-1;
  let ns=0;
  for(let j=0;j<Math.floor(pos/4);j++)if('NS'.includes(order[winner(j)]))ns++;
  pile.replaceChildren();
  for(let j=start;j<pos;j++){
   const s=order[j],tile=part('div','rp-card rp-'+s);
   tile.dataset.index=j;tile.append(node('small',s),face(cards[j]));
   if(j===win)tile.classList.add('rp-won');
   if(j===i)tile.classList.add(mode==='better'?'rec-good':'rec-bad');
   pile.append(tile);
  }
  if(!pile.childElementCount)pile.append(part('span','rp-lead',seats[order[pos]]+' leads'));
  const target=forward?pile.lastChild:source;
  if(old?.width&&target?.animate&&!reduced.matches){
   const end=target.getBoundingClientRect();
   const dx=old.x+old.width/2-end.x-end.width/2,dy=old.y+old.height/2-end.y-end.height/2;
   target.animate([{transform:'translate('+dx+'px,'+dy+'px) scale(.75)'},{transform:'none'}],{duration:320,easing:'ease-out'});
  }
  panels.forEach((panel,n)=>panel.classList.toggle('rp-turn',!ended&&compass[n]===order[pos]));
  score.textContent='Trick '+(1+start/4)+' / 13  ·  NS '+ns+'  ·  EW '+(Math.floor(pos/4)-ns);
  note.textContent=decision?'Your decision · '+seats[order[pos]]+' to play':showLast?seats[order[win]]+' wins with '+card(cards[win])+(ended?(mode==='actual'?' · Board complete':' · Example ends'):''):seats[order[pos]]+' to play';
  progress.max=cards.length;progress.value=pos;counter.textContent=pos+' / '+cards.length;
  back.disabled=prevTrick.disabled=!pos;next.disabled=nextTrick.disabled=ended;
  legend.textContent=x.quiz?(lines?'Green shows the best play. Orange marks your original card.':'Original hand · Orange marks your original play. Use Start to watch from the first trick.'):(mode==='actual'?'Actual play':'DDS example after '+card(cards[i]))+(i<0?'':' · Played '+card(seq[i])+' (orange)'+(best?' · Try '+card(best)+' (green)':''));
  if(ended||(decision&&forward))stop();
 }
 function advance(){
  if(!playing||!root.isConnected||group.closest('details:not([open]),[hidden]')||document.hidden){stop();return}
  move(cutoff+1);
  if(playing)timer=setTimeout(advance,Number(speed.value)*(cutoff%4===0?1.75:1));
 }
 for(let box=group;box;box=box.parentElement?.closest('details'))box.addEventListener('toggle',()=>{if(!box.open)stop()});
 move(0);
 if(x.quiz){
   if(!lines){step(i);return stop}
   group.querySelector('.rp-better').click();
   legend.textContent='Watch '+card(best)+' in green. Orange marks the card from your original hand.';
   if(!reduced.matches)timer=setTimeout(()=>{if(root.isConnected&&!playing&&cutoff===i)play.click()},650);
   return stop;
 }
}
if(document.getElementById('movie')){
 window.quizReplay=recordPanel;
 return;
}
function attach(item,x){
 function build(){if(item.open&&!item.querySelector('.rec-game'))recordPanel(item,x)}
 item.addEventListener('toggle',build);
 return item;
}

function row(x){
 const {b,i,role,type,before,after,best}=x,seq=b.cards.trim().split(/\s+/),start=i-i%4;
 const item=document.createElement('details'),summary=node('summary',label(b)+' · Trick '+(1+start/4));
 summary.append(node('span',role+' · '+type+' · '+card(seq[i])+' · '+count(before-after,'trick')+' lost'));
 item.append(summary);
 const prior=seq.slice(start,i).map((c,j)=>seats[b.seats[start+j]]+' '+card(c));
 item.append(node('p',b.table.replace('TABLE-','Table ')+' · '+seats[b.dec]+' declared. '+(prior.length?'Before you played, the cards were '+prior.join(' → ')+'.':'You led this trick.')));
 item.append(node('strong','You played '+card(seq[i])+' from '+seats[b.seats[i]]+'. '+(best?'Try '+card(best)+' instead.':'')));
 item.append(node('p','With best play from here, your side’s total fell from '+before+' to '+after+' tricks. '+tips[type]));
 if(type==='Ruff'&&i%4>=2&&best&&best[0]!==seq[i][0]){
   const turn=seq.slice(start,i),trump=b.contract.slice(1);
   const strength=c=>(c[0]===trump?26:c[0]===turn[0][0]?13:0)-'AKQJT98765432'.indexOf(c[1]);
   if(turn.every(c=>strength(c)<=strength(seq[i-2])))item.append(node('p','The other hand’s '+card(seq[i-2])+' was already winning when you played. Discarding '+card(best)+' saves your trump for another trick.'));
 }
 const used=new Set(seq.slice(0,i));
 const holding=b.deal.slice(2).split(/\s+/)['NESW'.indexOf(b.seats[i])].split('.').map((r,j)=>'♠♥♦♣'[j]+([...r].filter(v=>!used.has('SHDC'[j]+v)).join('').replace('T','10')||'–'));
 item.append(node('p','Cards left before this play · '+holding.join('   ')));
 return attach(item,x);
}
function render(){
 const strain=el('strain').value;
 const matching=plays.filter(x=>(!el('type').value||x.type===el('type').value)&&(!el('role').value||x.role===el('role').value)&&(!strain||x.b.contract.slice(1)===strain));
 const recent=(x,n)=>!n||x.b.age<n;
 for(const button of el('period').children){
  const n=Number(button.dataset.days);
  button.setAttribute('aria-pressed',n===period);
  button.querySelector('b').textContent=matching.filter(x=>recent(x,n)).length;
 }
 const items=matching.filter(x=>recent(x,period));
 const span=period||Math.max(1,oldest+1),step=Math.ceil(span/30),first=today-span+1;
 const bins=Array.from({length:Math.ceil(span/step)},(_,i)=>({from:first+i*step,to:Math.min(today,first+(i+1)*step-1),n:0}));
 for(const x of items)bins[Math.floor((today-x.b.age-first)/step)].n++;
 const peak=Math.max(1,...bins.map(x=>x.n));
 el('chart').replaceChildren();
 for(const bin of bins){
  const btn=node('button',''),bar=node('i','');
  btn.type='button';btn.disabled=!bin.n;
  const title=fmt(bin.from)+(bin.to===bin.from?'':' – '+fmt(bin.to));
  btn.title=title+' · '+count(bin.n,'mistake');btn.setAttribute('aria-label',btn.title);
  btn.setAttribute('aria-pressed',range?.from===bin.from);
  bar.style.height=(bin.n/peak*80)+'%';
  if(bin.n&&(bins.length<=10||el('chart').clientWidth/bins.length>String(peak).length*8+5))bar.append(node('b',bin.n));
  btn.append(bar);el('chart').append(btn);
  btn.onclick=()=>{range=range?.from===bin.from?null:{...bin,title};limit=8;render();el('chart').children[bins.indexOf(bin)].focus({preventScroll:true})};
 }
 el('axis').replaceChildren(node('span',fmt(first)),node('span',step===1?'Daily':step+'-day groups'),node('span',fmt(today)));
 el('total').textContent=(finished?'':'So far · ')+count(items.length,'mistake')+' · '+count(items.reduce((n,x)=>n+x.before-x.after,0),'trick')+' lost';
 const opened=new Map([...el('list').children].map(e=>[e._play,e]));
 const visible=x=>!range||(today-x.b.age>=range.from&&today-x.b.age<=range.to);
 const list=items.filter(visible);
 el('caption').textContent=range?range.title+' · '+count(list.length,'play')+'. Select the bar again to clear.':list.length?'Select a bar to narrow the list. Open a play to see the cards.':!finished?'Checking your boards…':!checked?'No verified plays to review.':!matching.length&&plays.length?'No plays match these filters.':'No mistakes found for this selection.';
 el('list').replaceChildren(...list.slice(0,limit).map(x=>{const e=opened.get(x)||row(x);e._play=x;return e}));el('more').hidden=list.length<=limit;
 const advice=bids.filter(x=>recent(x,period)&&visible(x)&&(!strain||x.b.contract.slice(1)===strain));
 el('bids').hidden=!advice.length||!!el('type').value||!!el('role').value;
 el('bids').querySelector('summary').textContent='Bidding suggestions ('+advice.length+') · Excluded from totals';
 const bidBox=el('bids').querySelector('div');
 bidBox.replaceChildren();
 const fill=()=>{if(el('bids').open&&!bidBox.childElementCount)for(const x of advice){const item=fold(bidBox,label(x.b),false);item.append(node('p',x.advice.join(' ')));attach(item,x)}};
 el('bids').ontoggle=fill;fill();
}
let oldest=0;
function reset(){range=null;limit=8;render()}
for(const button of el('period').children)button.onclick=()=>{period=Number(button.dataset.days);reset()};
for(const key of ['role','type','strain'])el(key).onchange=reset;
el('reset').onclick=()=>{for(const key of ['role','type','strain'])el(key).value='';reset()};
el('more').onclick=()=>{limit+=8;render()};
function fail(message){
 clearTimeout(timer);worker?.terminate();started=false;el('content').hidden=true;
 el('status').textContent=message+' Select Retry to try again.';el('open').textContent='Retry';
}
async function load(){
 started=true;finished=false;checked=skipped=oldest=0;plays.length=bids.length=0;range=null;
 el('status').textContent='Loading your saved boards…';
 try{
  const r=await fetch('minibridge-mistakes.php',{cache:'no-store'}),data=await r.json();
  if(!r.ok)return fail(data.error||'Records unavailable.');
  today=day(data.today);skipped=data.missing;
  for(const b of data.boards){
   b.age=today-day(b.day);
   if(Number.isInteger(b.age)&&b.age>=0)oldest=Math.max(oldest,b.age);
  }
  let index=0,last=0;
  const next=()=>{
   finished=index===data.boards.length;
   el('status').textContent=count(checked,'board')+' checked'+(finished?'':' of '+data.boards.length)+' · '+skipped+' unverifiable · '+data.dummy+' seated as dummy';
   if(finished||Date.now()-last>1000){el('content').hidden=false;render();last=Date.now()}
   if(finished){worker?.terminate();return}
   const b=data.boards[index];
   timer=setTimeout(()=>fail('Analysis timed out.'),60000);worker.postMessage(b);
  };
  if(data.boards.length){
   worker=new Worker('mistakes-worker.js?v=claim7',{type:'module'});
   worker.onerror=()=>fail('The double-dummy engine could not start.');
   worker.onmessage=({data:result})=>{
    clearTimeout(timer);
    if(result.failed)return fail('The double-dummy engine could not load.');
    const b=data.boards[index++];
    if(result.skip||!Number.isInteger(b.age)||b.age<0)skipped++;
    else{
     checked++;oldest=Math.max(oldest,b.age);
     for(const x of result.losses)plays.push({...x,b});
     if(result.advice.length)bids.push({b,advice:result.advice});
    }
    next();
   };
  }
  next();
 }catch{fail('Unable to load practice history.')}
}
el('open').onclick=()=>{
 const hide=started&&!el('body').hidden;
 el('body').hidden=hide;el('open').setAttribute('aria-expanded',!hide);
 el('open').textContent=hide?'Review mistakes':'Hide review';
 if(!started)load();
};
})();
