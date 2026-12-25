'use strict';
const $=id=>document.getElementById(id);
const compass='NESW',names={N:'North',E:'East',S:'South',W:'West'},symbols={S:'♠',H:'♥',D:'♦',C:'♣',NT:'NT'};
const face=c=>symbols[c[0]]+(c[1]==='T'?'10':c[1]);
const count=n=>n+' trick'+(n===1?'':'s');
const piece=(tag,cls,text='')=>{const el=document.createElement(tag);el.className=cls;el.textContent=text;return el};
const red=c=>'HD'.includes(c[0])?' red':'';
const side=s=>compass.indexOf(s)%2;
const hints={
 'Opening lead':'Which suit could help your team win tricks later?',
 'Later lead':'Count your sure tricks. Which suit could give you one more?',
 'Following suit':'Who is winning this trick? Can you save your high card for later?',
 'Ruff':'Is your team winning this trick already? Do you need to use a trump?',
 'Discard':'Which card might win later? Keep it. Which card can you let go?'
};
let daily,day,records,question,board,pos,busy=false,selected='';
async function api(payload){
 const r=await fetch('minibridge-player-api.php?action=daily_state',payload?{method:'POST',headers:{'Content-Type':'application/json','X-BTF-Quiz':'1'},body:JSON.stringify({day,...payload})}:{cache:'no-store'});
 const result=await r.json();
 if(!r.ok)throw Error(result.error||'Please reopen your quiz.');
 return result;
}
function fail(e){
 $('meter').hidden=true;$('error').hidden=false;
 $('error').textContent=e.message+' ';
 const reload=piece('button','','Reload');reload.onclick=()=>location.reload();$('error').append(reload);
}
async function scan(boards){
 if(!boards.length)return [];
 const w=new Worker('minibridge-player-api.php?action=daily_worker',{type:'module'}),list=[];
 let checked=0;
 try{
  $('meter').max=boards.length;
  for(const b of boards){
   $('status').textContent='Checking board '+(checked+1)+' of '+boards.length+'…';
   const result=await new Promise((resolve,reject)=>{
    const timer=setTimeout(()=>reject(Error('Analysis timed out.')),90000);
    w.onerror=()=>{clearTimeout(timer);reject(Error('Could not load DDS.'))};
    w.onmessage=e=>{clearTimeout(timer);resolve(e.data)};w.postMessage(b);
   });
   if(result.failed)throw Error('Could not load DDS.');
   if(result.losses)for(const x of result.losses)list.push({id:b.id,i:x.i,scores:x.scores});
   $('meter').value=++checked;
  }
 }finally{w.terminate()}
 return list;
}
function position(b,i){
 const seq=b.cards.trim().split(/\s+/),trump=b.contract.slice(1);
 const hands=Object.fromEntries(b.deal.slice(2).split(/\s+/).map((h,k)=>[compass[k],h.split('.').flatMap((s,j)=>[...s].map(r=>'SHDC'[j]+r))]));
 const won=[0,0],past=[],pile=[];
 for(let j=0;j<i;j++){
  const seat=b.seats[j],card=seq[j];
  hands[seat]=hands[seat].filter(c=>c!==card);pile.push({seat,card});
  if(pile.length===4){
   const value=c=>(c[0]===trump?30:c[0]===pile[0].card[0]?15:0)+'23456789TJQKA'.indexOf(c[1]);
   const winner=pile.reduce((a,x)=>value(x.card)>value(a.card)?x:a).seat;
   won[side(winner)]++;
   past.push(pile.map(x=>x.seat+' '+face(x.card)).join('  ·  ')+' → '+names[winner]);
   pile.length=0;
  }
 }
 return {hands,won,past,pile,turn:b.seats[i],dummy:compass[(compass.indexOf(b.dec)+2)%4],trump};
}
function drawHands(){
 $('felt').querySelectorAll('.hand').forEach(x=>x.remove());
 const order=['bottom','left','top','right'];
 for(const seat of compass){
  const dir=order[(compass.indexOf(seat)-compass.indexOf(board.me)+4)%4];
  const active=seat===pos.turn,hand=pos.hands[seat],shown=seat===board.me||seat===pos.dummy&&question.i>0;
  const box=piece('section','hand '+dir+(active?' active':''));
  box.append(piece('strong','',names[seat]+(seat===board.me?' · You':'')+(seat===board.dec?' · Declarer':seat===pos.dummy?' · Dummy':'')));
  if(!shown){
   const backs=piece('div','backs');backs.setAttribute('aria-hidden','true');
   for(const c of hand)backs.append(piece('i',''));
   box.append(backs,piece('span','hidden-count',hand.length+' cards'));
  }else if(active&&selected){
   const row=piece('div','options');
   for(const c of hand.filter(c=>c[0]===selected&&c in question.scores)){
    const b=piece('button','card'+red(c),face(c));b.dataset.card=c;b.onclick=()=>answer(c);row.append(b);
   }
   box.append(row);
  }else{
   const groups=piece('div','groups');
   for(const s of new Set([pos.trump,...'SHCD'])){
    const cards=hand.filter(c=>c[0]===s);
    if(!cards.length)continue;
    const enabled=active&&cards.some(c=>c in question.scores)&&!busy;
    const group=piece(enabled?'button':'div','suit'+red(s)+(active&&!enabled&&!busy?' dim':''));
    group.append(piece('b','',symbols[s]),piece('span','',cards.map(c=>c[1]==='T'?'10':c[1]).join(' ')));
    if(enabled)group.onclick=()=>{selected=s;drawHands();$('felt').querySelector('.options button').focus({preventScroll:true})};
    groups.append(group);
   }
   box.append(groups);
  }
  $('felt').append(box);
 }
 $('change').hidden=!selected||busy;
 $('prompt').textContent=(selected?'Choose a card':'Choose a suit')+(pos.turn===pos.dummy?' from dummy':' from your hand');
}
function show(){
 teacher?.terminate();teacher=null;
 const n=daily.answers.length;
 if(n===daily.questions.length)return finish();
 question=daily.questions[n];board=records.get(question.id);
 if(!board)throw Error('This board is no longer available.');
 pos=position(board,question.i);busy=false;selected='';
 $('intro').hidden=$('feedback').hidden=$('tip').hidden=true;
 $('round').hidden=$('controls').hidden=$('hint').hidden=false;
 $('progress').textContent='Question '+(n+1)+' / '+daily.questions.length;
 $('meta').replaceChildren();
 for(const text of [board.contract[0]+symbols[pos.trump]+' by '+names[board.dec],'Trick '+(1+pos.past.length),'NS '+pos.won[0]+' · EW '+pos.won[1], 'Vul · '+board.vul]){
  $('meta').append(piece('span','',text));
 }
 $('pile').replaceChildren();
 if(!pos.pile.length)$('pile').append(piece('strong','','Your lead'));
 for(const p of pos.pile){
  const el=piece('div','played'+red(p.card),face(p.card));el.prepend(piece('small','',p.seat));$('pile').append(el);
 }
 $('past').hidden=!pos.past.length;$('past').open=false;
 $('plays').replaceChildren(...pos.past.map((t,k)=>piece('p','',(k+1)+'. '+t)));
 $('tip').textContent=hints[question.category.split(' · ')[1]];
 $('hint').textContent='Hint';drawHands();window.scrollTo(0,0);
}
let weekly={},teacher=null,stopReplay=null;
const topic=q=>q.category.split(' · ')[1];
function feedback(q,a){
 const peak=Math.max(...Object.values(q.scores)),loss=peak-q.scores[a.card],saved=q.loss-loss;
 const best=Object.keys(q.scores).find(c=>q.scores[c]===peak);
 if(a.correct)return 'Correct! With '+face(a.card)+', your side can still win '+count(peak)+'.';
 if(saved>0)return 'Better! You saved '+count(saved)+' compared with last time. '+face(best)+' saves '+loss+' more. (+½ point)';
 return 'Try '+face(best)+'. Your side can win '+loss+' more '+(loss===1?'trick':'tricks')+' than with '+face(a.card)+'.';
}
function explain(example){
 const {lines,best,compareCard}=example;
 const winner=t=>names[compass[t.winner]]+' wins with '+face(t.high);
 const k=lines.better.findIndex((t,j)=>side(compass[t.winner])===side(board.me)&&side(compass[lines.played[j].winner])!==side(board.me));
 if(k<0)return 'Watch how '+face(best)+' helps your side win more tricks.';
 const t=lines.better[k],bad=lines.played[k],number=1+Math.floor(question.i/4)+k;
 const text='On trick '+number+', '+winner(t)+'. After '+face(compareCard)+', '+names[compass[bad.winner]]+' wins that trick with '+face(bad.high)+' instead.';
 if(!k){
  const wins=t.high===best;
  const lead=number<13?' and gets to lead next':'';
  if(wins&&compareCard[0]===best[0]&&bad.high[0]===best[0])
   return face(best)+' beats '+face(bad.high)+'. If you play '+face(compareCard)+', '+names[compass[bad.winner]]+' wins with '+face(bad.high)+lead+'.';
  return 'With '+face(best)+', '+winner(t)+lead+'. With '+face(compareCard)+', '+winner(bad)+' instead.';
 }
 const first=lines.better[0],other=lines.played[0];
 if(first.winner!==other.winner)return face(best)+' lets '+names[compass[first.winner]]+' lead next. '+text;
 return 'The difference shows up later. '+text;
}
function openReplay(example){
 const root=$('notebook');root.replaceChildren();
 $('movieTitle').textContent='Trick '+(1+Math.floor(question.i/4))+(example?.best?' · Watch '+face(example.best):' · Original hand');
 $('movie').showModal();
 stopReplay=window.quizReplay(root,{b:board,i:question.i,best:example?.best,lines:example?.lines,quiz:true});
 $('movie').scrollTop=0;
}
$('original').onclick=()=>openReplay(null);
function prepareLesson(card){
 teacher?.terminate();
 const w=teacher=new Worker('mistakes-worker.js?v=junior3',{type:'module'});
 const watch=$('watch');
 watch.hidden=false;watch.disabled=true;watch.textContent='Preparing replay…';
 $('why').textContent='Compare who wins the next trick and who gets to lead after that.';
 function display(example){
  if(w!==teacher)return;
  w.terminate();
  if(example?.lines)$('why').textContent=explain(example);
  else $('why').textContent='The best line could not be loaded. You can still review the original trick.';
  watch.hidden=!example?.lines;
  watch.disabled=false;watch.textContent='See what happens';
  watch.onclick=()=>openReplay(example);
 }
 w.onmessage=e=>display(e.data);w.onerror=()=>display(null);
 w.postMessage({lesson:{b:board,q:question,choice:card}});
}
$('closeMovie').onclick=()=>$('movie').close();
$('movie').onclose=()=>{stopReplay?.();$('notebook').replaceChildren()};
function encouragement(){
 const names={'Opening lead':'opening leads','Later lead':'later leads','Following suit':'following suit','Ruff':'using trumps','Discard':'choosing what to throw away'};
 const rows=Object.entries(weekly).sort((a,b)=>b[1].miss-a[1].miss||b[1].total-a[1].total);
 if(!rows.length||!rows[0][1].miss)return 'Great work! You found a best card every time this week.';
 const [category,r]=rows[0],type=category.split(' · ')[1];
 return 'Keep going! Practise '+names[type]+' as '+(category.startsWith('Defence')?'a defender':'declarer')+' next. You missed '+r.miss+' of '+r.total+' in the last 7 days.';
}
async function answer(card){
 if(busy)return;busy=true;
 document.querySelectorAll('.options button').forEach(b=>b.disabled=true);
 $('change').hidden=true;
 try{
  const response=await api({action:'answer',key:question.key,card});daily=response.daily;weekly=response.weekly;
  const a=daily.answers.at(-1);
  $('line').textContent=feedback(question,a);
  $('feedback').hidden=false;$('controls').hidden=$('hint').hidden=$('tip').hidden=true;
  $('next').textContent=daily.answers.length===daily.questions.length?'See results →':'Next question →';
  document.querySelectorAll('.options button').forEach(b=>b.classList.toggle('picked',b.dataset.card===card));
  $('remember').textContent='Hint · '+hints[topic(question)];
  prepareLesson(card);
  $('next').focus();
 }catch(e){fail(e)}
}
function finish(){
 $('round').hidden=$('intro').hidden=true;$('results').hidden=false;
 const score=daily.answers.reduce((n,a)=>n+(a.credit??Number(a.correct)),0),total=daily.questions.length;
 $('progress').textContent='Complete';
 $('score').textContent=score+' / '+total;
 $('week').textContent=encouragement();
 $('answers').replaceChildren(...daily.answers.map((a,k)=>piece('p',a.correct?'ok':a.credit?'partial':'miss',(k+1)+'. '+feedback(daily.questions[k],a))));
 $('return').textContent=(total<5?'Only '+total+' qualifying board'+(total===1?' was':'s were')+' available today. ':'')+(score<total?'Missed questions return in two days. ':'')+'Come back tomorrow for a new quiz.';
 window.scrollTo(0,0);
}
$('hint').onclick=()=>{$('tip').hidden=!$('tip').hidden;$('hint').textContent=$('tip').hidden?'Hint':'Hide hint'};
$('change').onclick=()=>{selected='';drawHands()};
$('next').onclick=()=>{try{show()}catch(e){fail(e)}};
async function init(){
 const data=await api();day=data.day;daily=data.daily;weekly=data.weekly;records=new Map(data.boards.map(b=>[b.id,b]));
 if(!daily)daily=(await api({action:'start',list:await scan(data.boards)})).daily;
 if(!daily){
  $('meter').hidden=true;$('status').textContent='No qualifying mistakes are due today. Play more boards or check back tomorrow.';return;
 }
 show();
}
init().catch(fail);
