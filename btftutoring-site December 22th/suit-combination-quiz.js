/* Curated answer keys only; source OCR is never loaded into the quiz. */
(() => {
  'use strict';
  const root = document.getElementById('suit-quiz');
  if (!root) return;
  const db = window.BTF_SUIT_COMBINATIONS;
  if (!db?.questions?.length) { root.textContent = 'The question bank could not load. Please refresh the page.'; return; }
  root.innerHTML = `<div class="sq-toolbar"><label>Practice topic <select id="sq-topic"><option value="all">All combinations</option></select></label><span class="sq-score" id="sq-score"></span></div><div class="sq-grid"><div class="sq-holding"><h3>Dummy · North</h3><div class="sq-cards" id="sq-north"></div><p>♠ One suit · West on the left · East on the right</p><h3>Declarer · South</h3><div class="sq-cards" id="sq-south"></div><p class="sq-target" id="sq-target"></p></div><div class="sq-question"><p id="sq-counter"></p><h3>What is the best way to play this suit?</h3><div class="sq-choices" id="sq-choices"></div><div class="sq-feedback" id="sq-feedback" role="status" aria-live="polite" hidden></div><div class="sq-actions"><button type="button" class="button secondary light" id="sq-retry" hidden>Retry this combination</button><button type="button" class="button primary" id="sq-next">Next combination</button></div><p class="sq-status" id="sq-status" aria-live="polite"></p></div></div><details class="sq-notes"><summary>How to read these questions</summary><p>“x” represents an unspecified small card; it is not an exact rank. The upper holding is North (dummy), the lower holding South (declarer). Directions such as “finesse the ten” refer to these positions.</p><p>These are isolated-suit exercises. Assume sufficient outside entries and time to carry out the stated line; no bidding or other-suit information is supplied. The introductory assumptions from the book have not yet been supplied.</p><p>Percentages are the book’s printed, rounded chance of reaching the stated target with the recommended line. They are not the probability of your selected wrong line. “Max” is a different objective: maximizing average tricks. Defensive-behavior qualifications are shown when applicable.</p><p>Source: user-supplied photographs of the Official Encyclopedia of Bridge, sixth edition, Suit Combinations. Only manually transcribed entries are enabled. The complete chapter transcription is still in progress.</p></details>`;
  const $ = id => document.getElementById(id);
  const shuffle = values => { const a = [...values]; for(let i=a.length-1;i>0;i--){const j=Math.floor(Math.random()*(i+1));[a[i],a[j]]=[a[j],a[i]];}return a; };
  for(const topic of [...new Set(db.questions.map(q=>q.topic))]) { const o=document.createElement('option');o.value=topic;o.textContent=topic;$('sq-topic').append(o); }
  let deck=[],current,answered=false,firstTry=true,correct=0,total=0,position=0;
  function score(){ $('sq-score').textContent=`${correct} / ${total} correct on first attempt · ${deck.length} questions in topic`; }
  function render(){
    answered=false;
    $('sq-north').textContent=current.north.split('').map(x=>x==='T'?'10':x).join(' ');
    $('sq-south').textContent=current.south==='-'?'—':current.south.split('').map(x=>x==='T'?'10':x).join(' ');
    $('sq-target').textContent=`Goal: at least ${current.target} tricks`;
    $('sq-counter').textContent=`Question ${position+1} of ${deck.length} · ${current.topic}`;
    $('sq-feedback').hidden=true;$('sq-feedback').replaceChildren();$('sq-retry').hidden=true;
    $('sq-status').textContent='';$('sq-choices').replaceChildren();
    const choices=shuffle([{text:current.play,correct:true},...current.distractors.map(text=>({text,correct:false}))]);
    choices.forEach((choice,i)=>{const b=document.createElement('button');b.type='button';b.className='sq-choice';b.textContent=`${String.fromCharCode(65+i)}. ${choice.text}`;b.addEventListener('click',()=>{
      if(answered)return;answered=true;
      if(firstTry){total++;if(choice.correct)correct++;firstTry=false;}score();
      [...$('sq-choices').children].forEach((el,j)=>{el.disabled=true;if(choices[j].correct)el.dataset.result='correct';else if(j===i)el.dataset.result='wrong';});
      const f=$('sq-feedback');f.hidden=false;
      for(const [tag,text,cls] of [['strong',choice.correct?'Correct.':'Not quite.'],['p',`${current.probability}% chance with the recommended play`,'sq-probability'],['p',`Best line: ${current.play}`],['p',current.note],['small',`Book combination ${current.id}. Printed percentage; not independently recalculated.`]]){if(!text)continue;const e=document.createElement(tag);e.textContent=text;if(cls)e.className=cls;f.append(e);}
      $('sq-retry').hidden=false;
    });$('sq-choices').append(b);});score();
  }
  function reset(){deck=shuffle(db.questions.filter(q=>$('sq-topic').value==='all'||q.topic===$('sq-topic').value));position=0;current=deck[0];firstTry=true;render();}
  $('sq-topic').addEventListener('change',reset);
  $('sq-next').addEventListener('click',()=>{position++;if(position>=deck.length){deck=shuffle(deck);position=0;}current=deck[position];firstTry=true;render();$('sq-choices').firstElementChild.focus();});
  $('sq-retry').addEventListener('click',()=>{render();$('sq-status').textContent='Try again. Retrying does not change your first-attempt score.';$('sq-choices').firstElementChild.focus();});
  reset();
})();
