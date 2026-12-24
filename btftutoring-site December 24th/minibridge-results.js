// Post-board review uses only the hands revealed after all 13 tricks are played.
const miniBridgeResults = (() => {
  const seats = ['north', 'east', 'south', 'west'];
  const strains = ['C', 'D', 'H', 'S', 'NT'];
  const symbols = {C: '♣', D: '♦', H: '♥', S: '♠', NT: 'NT'};
  const signed = value => value > 0 ? `+${value}` : String(value);
  let activeKey = null, latestData = null, worker = null, timeout = null;

  function stopWorker() {
    clearTimeout(timeout);
    if (worker) worker.terminate();
    worker = null;
  }

  const panel = document.getElementById('dds-highlights');
  const preview=document.getElementById('review-preview');
  const dialog=document.getElementById('board-review-dialog');
  const analysisPanel=document.getElementById('review-analysis');
  function dismissReview(){
    if (!dialog.open) return;
    dialog.close();
    document.getElementById('board-results').appendChild(analysisPanel);
  }
  document.getElementById('open-review').addEventListener('click',()=>{
    document.getElementById('review-content').appendChild(analysisPanel);
    dialog.showModal();
    dialog.scrollTop=0;
  });
  document.getElementById('close-review').addEventListener('click',dismissReview);
  dialog.addEventListener('cancel',event=>{event.preventDefault();dismissReview();});
  const seatName = seat => seat[0].toUpperCase()+seat.slice(1);
  const faceCard = c => symbols[c[0]]+(c[1]==='T'?'10':c[1]);
  const tricksText = n => n+' trick'+(n===1?'':'s');
  const roleFor = ({your_seat:s,game:g}) => !seats.includes(s)?'observer':
    s===g.declarer?'declarer':s===g.dummy?'dummy':'defender';
  const defenseSide = g => g.declaring_side==='NS'?'EW':'NS';
  const goal = g => 14-Number(g.contract.target??(6+Number(g.contract.level)));
  const node = (tag,text,cls='') => {
    const n=document.createElement(tag); n.textContent=text; n.className=cls; return n;
  };
  function describeRole(data) {
    const {game:g,your_seat:s}=data, role=roleFor(data);
    const title=role==='observer'?'Spectator':seatName(s)+' · '+seatName(role);
    const dec=seatName(g.declarer), partner=seats[(seats.indexOf(s)+2)%4];
    const label=document.getElementById('review-label'), heading=analysisPanel.querySelector('.dds-heading');
    document.getElementById('review-title').textContent=title;
    document.getElementById('board-results-heading').textContent=(new URLSearchParams(location.search).has('retry')?'Replay · ':'')+title;
    if(role==='declarer'){
      label.textContent='Review contract & play';
      heading.textContent='Contract check';
      showContract(g);
      return;
    }
    const status=document.getElementById('dds-status');
    if(role==='defender'){
      label.textContent='Review your defense';
      heading.textContent='Defense · '+seatName(s);
      status.textContent='You and '+seatName(partner)+' took '+tricksText(g.tricks[defenseSide(g)])+'. You needed '+goal(g)+' to defeat '+dec+'’s contract.';
      preview.textContent='Checking your cards…';
    }else{
      label.textContent=role==='dummy'?'Review dummy play':'Review both sides';
      heading.textContent=role==='dummy'?'Playing from dummy':'Board highlights';
      status.textContent=role==='dummy'?dec+' chose the contract and played both hands. Look at how declarer used your cards.':dec+' declared. '+defenseSide(g)+' needed '+tricksText(goal(g))+' to defeat the contract.';
      preview.textContent='Checking the play…';
    }
  }
  function showSeatReview(g,report) {
    const seat=latestData.your_seat, role=roleFor(latestData);
    const defense=report.defense, losses=report.losses;
    const total=items=>items.reduce((n,e)=>n+Math.abs(e.before-e.after),0);
    const row=e=>{
      const defending=e.after>e.before;
      const before=defending?13-e.before:e.before, after=defending?13-e.after:e.after;
      const cost=before-after, lines=e.lines, detail=node('details','');
      const head=node('summary','','why-play'), line=node('span','','play-row');
      const first=g.play_record[(e.trick-1)*4];
      const lead=first.seat===e.seat;
      const kind=lead?(e.trick===1?'Opening lead':'Lead'):first.card[0]===e.card[0]?'Follow suit':e.card[0]===g.contract.strain?'Ruff':'Discard';
      line.append(node('span','Trick '+e.trick+' · '+seatName(e.seat)+' '+faceCard(e.card)),
        node('span',before+' → '+after+' (−'+cost+')','loss'),node('span',lines?'Try '+faceCard(lines.best):'Why?'));
      head.append(line);detail.append(head);
      const note=node('div','','play-note');
      note.append(node('strong',kind),node('p',(lead?'':seatName(first.seat)+' led '+faceCard(first.card)+'. ')+seatName(e.seat)+' played '+faceCard(e.card)+'. With best play from here, '+(defending?'the defenders':'the declaring side')+' can take '+tricksText(after)+' instead of '+before+'.'));
      const target=defending?goal(g):14-goal(g);
      if(before>=target&&after<target)note.append(node('p',defending?'That gives declarer a chance to make the contract. The defense needed '+tricksText(target)+'.':'The defenders can now defeat the contract.'));
      if(lines){
        const {played,better,best}=lines;
        const winner=t=>seatName(seats[t.winner])+' wins with '+faceCard(t.high);
        const change=better.findIndex((t,i)=>t.winner%2!==played[i].winner%2);
        const i=Math.max(0,change),a=played[i],b=better[i];
        note.append(node('strong','Try '+faceCard(best)),node('p',
          (i?'The first change in which side wins comes on trick '+(e.trick+i)+'. ':'')+
          'After '+faceCard(e.card)+', '+winner(a)+'. After '+faceCard(best)+', '+winner(b)+'.'));
        if(defending){
          const partner=(seats.indexOf(e.seat)+2)%4;
          const tip=lead?'Before leading, check which hand will win and what it can lead back.':
            better[0].winner===partner?'Check whether partner can win this trick. Can you save a high card for later?':
            kind==='Discard'?'Before discarding, look at dummy’s long suits. Which cards do you need to keep to stop them?':
            kind==='Ruff'?'Check whether a trump is needed now or could win a later trick.':
            'Look at the cards already played. Which card can win now, and which one might you need later?';
          note.append(node('p',tip));
        }
        const compare=node('details','');compare.append(node('summary','Compare both plays, trick by trick'));
        for(const [card,path] of [[e.card,played],[best,better]]){
          compare.append(node('strong','After '+faceCard(card)));
          path.forEach((t,j)=>compare.append(node('p','Trick '+(e.trick+j)+' · '+t.cards.map((c,k)=>seatName(seats[(t.leader+k)%4])+' '+faceCard(c)).join(' → ')+'. '+winner(t)+'.')));
        }
        note.append(compare);
      }
      detail.append(note);return detail;
    };
    const group=(title,items)=>{
      const section=node('details','');section.append(node('summary',title+' · '+tricksText(total(items))+' lost'),...items.map(row));panel.append(section);
    };
    if(role==='defender'){
      const played=g.play_record.filter(p=>p.seat===seat).length;
      const own=defense.filter(e=>e.seat===seat),other=defense.filter(e=>e.seat!==seat);
      const partner=seats[(seats.indexOf(seat)+2)%4];
      preview.textContent=own.length?tricksText(total(own))+' lost on your plays':'No tricks lost on your plays';
      panel.append(node('strong',own.length?'Your plays · '+tricksText(total(own))+' lost':(played?'Your plays kept the best available defensive result.':'You did not play a card before the claim.')));
      if(own.length){
        const biggest=own.reduce((a,b)=>a.after-a.before>=b.after-b.before?a:b);
        for(const e of own){const detail=row(e);detail.open=e===biggest;panel.append(detail)}
      }
      const all=node('details','');all.append(node('summary','Your cards ('+played+')'));
      g.play_record.forEach(({seat:s,card},index)=>{
        if(s!==seat)return;
        const trick=1+Math.floor(index/4),loss=own.find(e=>e.trick===trick);
        all.append(node('p',(index===0?'Opening lead':'Trick '+trick)+' · '+faceCard(card)+' · '+(loss?tricksText(loss.after-loss.before)+' lost':'No loss')));
      });
      if(played)panel.append(all);
      if(other.length)group('Partner · '+seatName(partner),other);
    }else if(role==='dummy'){
      const plays=losses.filter(e=>e.seat===g.dummy);
      preview.textContent=plays.length?tricksText(total(plays))+' lost from dummy':'No tricks lost from dummy';
      panel.append(node('strong',plays.length?'Declarer’s plays from dummy':'Declarer kept the best available result on the cards played from dummy.'),...plays.map(row));
      const hand=losses.filter(e=>e.seat===g.declarer);
      if(hand.length)group('Declarer’s own hand',hand);
    }else{
      preview.textContent='Declarer and defense';
      group('Declaring side',losses);group('Defense',defense);
    }
    panel.append(node('small','DDS sees all four hands. Each change compares the total tricks available before and after one card. A choice can still be reasonable with hidden cards.'));
  }

  function showHighlights(g, report) {
    panel.replaceChildren();
    if(g.settled)panel.append(node('small','Review covers only cards played before the claim.'));
    if (!report) {
      preview.textContent='Play review unavailable · Retry';
      document.getElementById('dds-retry').hidden=false;
      panel.textContent = 'Play highlights unavailable for this board.';
      return;
    }
    if(g.settled&&roleFor(latestData)==='declarer'&&!report.choices?.length){panel.append(node('p','No declarer decisions before the claim.'));return}
    if(roleFor(latestData)!=='declarer')return showSeatReview(g,report);
    const {losses, defense} = report;
    const total = plays => plays.reduce((sum, p) => sum + Math.abs(p.after - p.before), 0);
    const count = n => n + (n === 1 ? ' trick' : ' tricks');
    const element = (tag, text, cls = '') => {
      const node = document.createElement(tag);
      node.textContent = text;
      node.className = cls;
      return node;
    };
    preview.textContent=preview.textContent.split(' · ')[0]+' · '+count(total(losses))+' lost';
    const heading = document.createElement('header');
    if (losses.length) heading.append(element('strong', 'Declarer highlights'), element('b', count(total(losses)) + ' lost', 'loss'));
    else heading.append(element('strong',g.settled?'No tricks lost on the cards reviewed.':'Excellent play! No tricks lost.'));
    panel.append(heading);
    if (losses.length) {
      const main = losses.reduce((a,b)=>a.before-a.after>=b.before-b.after?a:b);
      const fmt = c=>symbols[c[0]]+(c[1]==='T'?'10':c[1]);
      panel.append(element('p','Start with trick '+main.trick+'. '+(main.seat===g.dummy?'Dummy':'Declarer')+' played '+fmt(main.card)+'. '+(main.lines?'Try '+fmt(main.lines.best)+' instead. ':'')+'That decision cost '+count(main.before-main.after)+'.'));
    }
    const face = c => symbols[c[0]] + (c[1] === 'T' ? '10' : c[1]);
    const name = i => ['North','East','South','West'][i];
    const suits = {S:'spades', H:'hearts', D:'diamonds', C:'clubs'};
    const ranks = '23456789TJQKA';
    const trump = g.contract.strain;
    const suitRule = trump === 'NT' ? 'In no-trump, the highest card of the suit led wins.' :
      'The highest trump (' + suits[trump] + ') wins. If nobody plays a trump, the highest card of the suit led wins.';
    const role = i => seats[i] === g.declarer ? 'declarer' : seats[i] === g.dummy ? 'dummy' : 'defender';
    const win = line => name(line.winner) + ' wins with ' + face(line.high);
    function explain({trick,seat,card,before,after,lines}) {
      const body = element('div', '', 'play-note');
      function step(title, text) {
        body.append(element('strong', title), element('p', text));
      }
      const pos = seats.indexOf(seat), partner = (pos+2)%4;
      const declaring = before > after, side = declaring ? 'your side' : 'the defenders';
      const cost = Math.abs(before-after), target = 6 + Number(g.contract.level);
      const used = face(card);
      if (lines) {
        const {best,offset,played,better} = lines;
        const alt = face(best), a = played[0], b = better[0];
        const ours = i => i%2 === pos%2;
        const led = a.cards[0][0];
        const previous = a.cards.slice(0,offset);
        const rank = c => (c[0] === trump ? 26 : c[0] === led ? 13 : 0) + ranks.indexOf(c[1]);
        const high = previous.reduce((top,c)=>!top || rank(c)>rank(top) ? c : top, null);
        const seatName = name(pos) + ' (' + role(pos) + ')';
        const earlier = previous.map((c,i)=>name((a.leader+i)%4)+' played '+face(c)).join(', ');
        const current = high ? (a.leader + previous.indexOf(high))%4 : -1;
        const later = better.findIndex((l,i)=>i>0 && l.high===card);
        const thisHand = declaring ? (seat===g.dummy ? 'dummy' : 'your hand') : name(pos);
        let question, why, reminder, describedNext = false;
        if (offset && card[0]===trump && led!==trump && best[0]!==trump && a.winner===pos && b.winner===partner) {
          question = 'Does this trick need a trump?';
          why = 'There are no '+suits[led]+' left in '+thisHand+'. Playing a trump when you cannot follow suit is called ruffing. Here '+used+' takes a trick that '+name(partner)+' can already win with '+face(b.high)+'. Both hands are on the same team, so that still earns just one trick. Discard '+alt+' instead. That means throwing away a card from another suit.';
          reminder = 'Before you ruff, check who is winning. Could you save the trump for a trick your side would otherwise lose?';
        } else if (a.winner===pos && b.winner===pos && card[0]===best[0] && rank(card)>rank(best)) {
          question = 'Can a smaller card do the same job?';
          why = 'Both '+used+' and '+alt+' win this trick in these examples. Play '+alt+' first. That keeps '+used+' available for a tougher trick.';
          reminder = 'When two cards can win, ask what the higher card could beat later.';
        } else if (a.winner===pos && b.winner===partner) {
          question = 'Which hand should play first next?';
          why = 'The winner of a trick starts the next one. With '+used+', '+win(a)+'. With '+alt+', '+win(b)+'. Both choices win this trick for the same team, but the lead ends up in a different hand.';
          reminder = 'Before taking a trick from your other hand, look at the cards you want to lead next.';
        } else if (!ours(a.winner) && ours(b.winner)) {
          question = 'Who can take this trick?';
          why = 'After '+used+', '+win(a)+'. '+(offset?'Play ':'Lead ')+alt+' instead and '+win(b)+'. ';
          if (b.high[0]===trump && b.cards[0][0]!==trump) why += suitRule;
          else if (offset && b.winner===pos && a.high[0]===best[0] && rank(best)>rank(a.high))
            why += alt+' beats '+face(a.high)+' because it is higher in the same suit.';
          else why += 'That also puts '+name(b.winner)+' in charge of the next lead.';
          reminder = offset ? 'Look at the highest card so far and count how many players still have to play.' : 'Before leading, picture who might win and what they could lead back.';
        } else {
          question = offset ? 'Which card will you need later?' : 'Which suit should you play first?';
          why = (offset?'Play ':'Lead ')+alt+' instead of '+used+'. After '+used+', '+win(a)+'. After '+alt+', '+win(b)+'.';
          if (!offset && b.winner===pos && better[1]?.winner===pos && better[1].high[0]===best[0] && a.winner===partner) {
            describedNext = true;
            why += ' Start with '+alt+' and then play '+face(better[1].high)+'. Both cards win, one after the other. If you start with '+used+', the lead moves to '+name(partner)+' before you collect those winners.';
            reminder = 'Before moving to the other hand, check whether you can get back to collect your winners.';
          }
          reminder ??= 'Plan the next two tricks. Which hand needs to win so it can lead the suit you want?';
        }
        const situation = offset ? earlier+'. '+name(current)+' is winning so far with '+face(high)+'. '+seatName+' plays next.' : seatName+' leads, which means choosing the first card of this trick.';
        if (!offset && !ours(a.winner) && ours(b.winner) && better.length>1) {
          const run = path => {
            const n=path.findIndex(l=>ours(l.winner)!==ours(path[0].winner));
            return path.slice(0,n===-1?path.length:n).map(l=>face(l.high)).join(', ');
          };
          why += ' In one best-play continuation the defenders start by winning with '+run(played)+'. Starting with '+alt+', your side collects '+run(better)+'.';
          reminder='Count your sure winners before giving up the lead. Which winners can the defenders take if they get in?';
        }
        step(question, situation + (trump==='NT' ? ' This is no-trump.' : ' The trump suit is '+suits[trump]+'.'));
        const observed = g.play_record.slice((trick-1)*4,trick*4);
        step('At the table',observed.map(p=>name(seats.indexOf(p.seat))+' '+face(p.card)).join(' → ')+'.');
        step('Try '+alt+' · example with best play', why);
        const future = [];
        if (later>0) {
          const l = better[later];
          const ruff = card[0]===trump && l.cards[0][0]!==trump;
          future.push('Save '+used+' to '+(ruff?'ruff '+face(l.cards[0])+' on':'win')+' trick '+(trick+later)+'.');
        }
        if (better.length>1) {
          const last=better.length-1;
          if (last===1 && later===1) {
            if (played[1].cards.includes(best) && better[1].cards.includes(played[1].high) && !ours(played[1].winner) && played[1].high[0]===best[0] && best[0]===card[0]) {
              future.push(name(played[1].winner)+' still has '+face(played[1].high)+'. It beats '+alt+', but '+used+' beats it.');
            } else {
              future.push('After playing '+used+' too early, the example continues with '+name(played[1].leader)+' leading '+face(played[1].cards[0])+'. '+win(played[1])+'.');
            }
          } else if (!describedNext) {
            future.push('In the better example, '+name(better[1].leader)+' leads '+face(better[1].cards[0])+' next and '+win(better[1])+'.');
          }
          const taken = path => path.filter(l=>ours(l.winner)).length;
          future.push('Across tricks '+trick+'–'+(trick+last)+', '+side+' '+(declaring?'wins ':'win ')+count(taken(played))+' after '+used+' and '+count(taken(better))+' after '+alt+'.');
        }
        if (future.length) step('Where the difference shows up',future.join(' '));
        step('Next time',reminder);
      }
      let result = 'With all four hands visible and everyone playing their best from here, declarer can take '+count(after)+' in total instead of '+before+'.';
      if (before>=target && after<target) result+=' You need '+target+' to make the contract. The defenders can now beat it by '+count(target-after)+'.';
      else if (before<target && after>=target) result+=' You need '+target+' to make the contract. The defenders just gave you a chance to make it.';
      else if (after>=target) result+=' You can still reach the goal of '+target+'.';
      else result+=' The goal is '+target+'. Even when you cannot make it, each extra trick helps your score.';
      step(declaring ? count(cost)+' lost' : count(cost)+' gained by declarer',result);
      if (lines) {
        const detail = document.createElement('details');
        detail.append(element('summary','Compare both plays, trick by trick'));
        detail.append(element('p','These are examples from the double-dummy solver (DDS). It can see all four hands. In a real game, you have to work with clues.'));
        for (const [title,path] of [['After '+used,lines.played],['After '+face(lines.best),lines.better]]) {
          detail.append(element('strong',title));
          path.forEach((l,i)=>{
            const order=l.cards.map((c,j)=>name((l.leader+j)%4)+' '+face(c)).join(' → ');
            detail.append(element('p','Trick '+(trick+i)+'. '+order+'. '+win(l)+'.'));
          });
        }
        body.append(detail);
      }
      const help=document.createElement('details');
      help.append(element('summary','What do the words and symbols mean?'),
        element('p','♠ spades · ♥ hearts · ♦ diamonds · ♣ clubs. A is ace, K is king, Q is queen and J is jack. Ace is highest.'),
        element('p','You are declarer ('+name(seats.indexOf(g.declarer))+'). You also choose cards for dummy ('+name(seats.indexOf(g.dummy))+'). The other two players defend.'),
        element('p','Each player plays one card. Those four cards form one trick. Follow the suit led if you can. '+suitRule));
      body.append(help);
      return body;
    }
    const row = entry => {
      const {trick, seat, card, before, after} = entry;
      const line = element('span', '', 'play-row');
      const role = seat === g.declarer ? 'Declarer' : seat === g.dummy ? 'Dummy' : seat[0].toUpperCase() + seat.slice(1);
      const label = element('span', 'Trick ' + trick + ' · ' + role + ' ');
      label.append(element('b', symbols[card[0]] + (card[1] === 'T' ? '10' : card[1]), 'HD'.includes(card[0]) ? 'red-card' : ''));
      line.append(label, element('span', before + ' → ' + after + ' (' + signed(after - before) + ')', before > after ? 'loss' : ''));
      const details = document.createElement('details');
      const summary = element('summary', '', 'why-play');
      line.append(element('span', entry.lines?'Try '+face(entry.lines.best):'Why?'));
      summary.append(line);
      details.append(summary, explain(entry));
      return details;
    };

    panel.append(...losses.map(row));
    // Look for a top run split between the hands with a low entry card.
    // Only teach this pattern at NT when each transfer can actually be made.
    if (losses.length && trump==='NT' && g.revealed_hands?.[g.dummy]) {
      const runs=[];
      for (const suit of ['C','D','H','S']) {
        const holding = seat=>g.revealed_hands[seat].filter(c=>c[0]===suit).sort((a,b)=>ranks.indexOf(b[1])-ranks.indexOf(a[1]));
        const [short,long]=[holding(g.declarer),holding(g.dummy)].sort((a,b)=>a.length-b.length);
        if(short.length<2 || short.length>=long.length || long.length<4) continue;
        const n=short.length-1;
        const winners=[...short.slice(0,n),...long.slice(0,long.length-n)];
        if (!winners.every((c,i)=>c[1]==='AKQJT98765432'[i]) || ranks.indexOf(short[n][1])>ranks.indexOf(long[0][1])) continue;
        const side=seat=>seat===g.declarer?'declarer':'dummy';
        const owner=side(g.revealed_hands[g.declarer].includes(short[0])?g.declarer:g.dummy);
        const tip='You can take '+long.length+' tricks in '+suits[suit]+' once the short hand is on lead. Start with '+short.slice(0,n).map(face).join(', ')+' in '+owner+', playing low from the long hand. Then lead '+face(short[n])+' across to '+face(long[0])+'. That puts you in the hand with the remaining winners.';
        runs.push({tip,suit,size:long.length});
      }
      if (runs.length) {
        const run=runs.sort((a,b)=>b.size-a.size)[0];
        const plan=document.createElement('details');
        plan.append(element('summary','Plan from trick one · '+suits[run.suit]),element('p',run.tip));
        panel.append(plan);
      }
    }
    const choices=report.choices || [];
    const tied=losses.length ? choices.filter((c,i)=>c.alt && choices.findIndex(x=>x.reason===c.reason && x.alt)===i) : [];
    if (tied.length) {
      const learn=document.createElement('details');
      learn.append(element('summary','Other choices to explore ('+tied.length+')'));
      learn.append(element('p','Both cards allow the same total with best play. These are questions to practise, not extra losses.'));
      for(const c of tied){
        const alt=face(c.alt), used=face(c.card), high=c.high && face(c.high);
        const tip={
          lead:alt+' is the highest card left in its suit. Would you take it now or keep it as a way back to this hand?',
          discard:used+' is highest in its suit. Discarding '+alt+' keeps it. Can you get back to this hand to use it?',
          duck:'Playing '+alt+' beats '+high+' right away. What can the opponents lead if you let them win instead?',
          lower:alt+' also beats '+high+'. Which card would you like to keep for later?',
          partner:'Your other hand already has '+high+' winning. Playing '+alt+' leaves the lead there. Which hand should lead next?'
        }[c.reason];
        learn.append(element('strong','Trick '+c.trick+' · '+(c.seat===g.dummy?'Dummy':'Declarer')+' '+used),element('p',tip));
      }
      panel.append(learn);
    }
    if (choices.length) {
      const all=document.createElement('details');
      all.append(element('summary','Review all '+choices.length+' cards'));
      all.append(element('p','Forced means only one legal card. A tie means other cards keep the same total. Arrows show a drop in the tricks available.'));
      for(const c of choices) {
        const line=element('div','','play-row');
        const status=c.forced?'Forced':c.before!==c.after?c.before+' → '+c.after:
          c.tied===1?'Only best card':c.tied===c.options?'All '+c.options+' tied':c.tied?c.tied+' tied for best':'No loss';
        line.append(element('span',c.trick+' · '+(c.seat===g.dummy?'Dummy':'Declarer')+' '+face(c.card)),
          element('span',status,c.before>c.after?'loss':''));
        all.append(line);
      }
      panel.append(all);
    }
    if (defense.length) {
      const details=document.createElement('details');
      details.append(element('summary','Defense gave back '+count(total(defense))),...defense.map(row));
      panel.append(details);
    }
    if (losses.length) panel.append(element('small','This review sees all four hands. A different card can lead to the same result.'));
  }

  // Only information available when choosing the contract: HCP and shape.
  function contractCheck(g) {
    const {declarer,contract,revealed_hands:hands}=g;
    const dummy=g.dummy || seats[(seats.indexOf(declarer)+2)%4];
    const pair=[declarer,dummy];
    const pts=pair.map(s=>g.hcp?.[s] ?? hands?.[s]?.reduce((n,c)=>n+({A:4,K:3,Q:2,J:1}[c[1]]||0),0));
    const total=Number(pts[0])+Number(pts[1]);
    const level=Number(contract.level), suit=contract.strain;
    const label=level+symbols[suit];
    if(!Number.isFinite(total))return {title:label,lines:['Partnership points unavailable.'],short:label};
    const lengths=s=>pair.map(seat=>hands?.[seat]?.filter(c=>c[0]===s).length||0);
    const count=s=>lengths(s).reduce((a,b)=>a+b,0);
    const majors=['S','H'].filter(s=>count(s)>=8).sort((a,b)=>count(b)-count(a));
    const minors=['C','D'].filter(s=>count(s)>=8).sort((a,b)=>count(b)-count(a));
    const fit=majors[0]||minors[0];
    const game=suit==='NT'?3:['S','H'].includes(suit)?4:5;
    const suggested=total>=37?7:total>=33?6:total>=25?game:1;
    const lines=[pts[0]+' + '+pts[1]+' = '+total+' HCP.'];
    let title;
    if(total<25) {
      title=level===1?'Good partscore':level<game?'A lower level is safer':'Ambitious on points';
      lines.push('Below 25 points, aim for a partscore.'+(level>1?' Staying at the one level lets you score extra tricks without committing to them.':''));
    } else if (suggested>=6) {
      title=level===suggested?'A reasonable slam try':level>suggested?'Ambitious on points':'Consider a slam';
      lines.push('With '+total+' points, explore a '+(suggested===7?'grand slam (13 tricks)':'small slam (12 tricks)')+'. Check for missing aces and quick losers first.');
    } else {
      title=level===game?'Good game target':level<game?'Consider game':'Ambitious on points';
      lines.push('At 25 points or more, look for game.'+(level>game?' A higher level adds risk without a bigger bonus until slam.':''));
    }
    const shapes=pair.every(s=>hands?.[s]?.length===13);
    if(shapes && suit!=='NT' && count(suit)>=8){
      const names={S:'spade',H:'heart',C:'club',D:'diamond'};
      lines.push('You have '+lengths(suit)[0]+' '+names[suit]+(lengths(suit)[0]===1?'':'s')+' and dummy has '+lengths(suit)[1]+'. That '+count(suit)+'-card '+names[suit]+' fit '+(level===suggested?'supports '+label+'.':'makes '+suggested+symbols[suit]+' worth considering.'));
    }else if(shapes && (suit!=='NT'||majors.length)){
      title=suit==='NT'?'Compare the major fit':'Check your fit';
      const strain=fit||'NT';
      const bid=total>=25 && total<33 ? (strain==='NT'?3:majors.length?4:5) : suggested;
      if(suit!=='NT')lines.push('You have only '+count(suit)+' cards in '+symbols[suit]+'. Look for eight or more.');
      lines.push(fit?'Compare '+bid+symbols[fit]+' with your '+count(fit)+'-card fit.':'No suit has eight cards. Consider '+bid+'NT if you can stop the opponents’ long suits.');
    }else if(suit==='NT'){
      lines.push((shapes&&!fit?'No suit has an eight-card fit. ':'')+(level===suggested?'Check that you can stop the opponents’ long suits.':'Consider '+suggested+'NT if you have stoppers.'));
    }
    return {title,lines,short:total+' HCP · '+title};
  }
  function showContract(g) {
    const check=contractCheck(g);
    const title=document.createElement('strong');
    title.textContent=check.title;
    const status=document.getElementById('dds-status');
    status.replaceChildren();
    status.append(title,check.lines.join(' '));
    preview.textContent=check.short;
  }

  function showError(key) {
    if (key !== activeKey) return;
    stopWorker();
    if (!document.getElementById('dds-table').hidden) {
      showHighlights(latestData.game, null);
      return;
    }
    preview.textContent='Review unavailable · Retry';
    panel.hidden = true;
    document.getElementById('dds-retry').textContent='Play analysis unavailable · Retry';
    document.getElementById('dds-retry').hidden = false;
  }

  function showAnalysis(key, g, analysis) {
    if (key !== activeKey) return;
    const body = document.getElementById('dds-tricks');
    body.replaceChildren();
    seats.forEach(seat => {
      const row = document.createElement('tr');
      const label = document.createElement('th');
      label.scope = 'row';
      label.textContent = seat[0].toUpperCase();
      row.appendChild(label);
      strains.forEach(strain => {
        const cell = document.createElement('td');
        cell.textContent = analysis.tricks[seat][strain];
        if (seat === g.declarer && strain === g.contract.strain) cell.className = 'dds-current-contract';
        row.appendChild(cell);
      });
      body.appendChild(row);
    });
    document.getElementById('dds-table').hidden = false;
    document.getElementById('dds-more').hidden = false;
  }

  function startAnalysis(key, g) {
    stopWorker();
    describeRole(latestData);
    const settlement=document.getElementById('claim-result'),c=g.settled;
    settlement.hidden=!c;
    if(c)settlement.textContent='Claim accepted · '+seatName(c.seat)+' took '+c.amount+' of '+c.remaining+' remaining for '+c.side+'.';
    document.getElementById('dds-table').hidden = true;
    document.getElementById('dds-retry').hidden = true;
    document.getElementById('dds-retry').textContent='Retry play analysis';
    document.getElementById('dds-more').hidden=true;
    document.getElementById('dds-more').open=false;
    const review = {
      declarer:g.declarer, strain:g.contract.strain, record:g.play_record, claimed:!!g.settled, actual:g.tricks[g.declaring_side]
    };
    panel.hidden=false;
    if(g.settled&&!g.play_record.length){
      panel.textContent='The claim was accepted before the opening lead. No cards to review.';
      preview.textContent='Claim before opening lead';
      return;
    }
    panel.textContent='Checking each play…';
    try {
      worker = new Worker('minibridge-dds-worker.mjs?v=claim7', {type: 'module'});
      const currentWorker = worker;
      worker.onmessage = event => {
        if (worker !== currentWorker || event.data.request_id !== key || key !== activeKey) return;
        if (event.data.error) showError(key);
        else {
          try {
            if ('report' in event.data) {
              stopWorker();
              showHighlights(g, event.data.report);
            } else {
              showAnalysis(key, g, event.data.analysis);
              if (!review) stopWorker();
            }
          }
          catch (error) { showError(key); }
        }
      };
      worker.onerror = () => { if (worker === currentWorker) showError(key); };
      timeout = setTimeout(() => { if (worker === currentWorker) showError(key); }, 90000);
      worker.postMessage({request_id: key, hands: g.revealed_hands, board: g.board, vulnerability: g.vulnerability, review});
    } catch (error) { showError(key); }
  }

  function render(data) {
    latestData = data;
    const g = data.game;
    const complete = g?.phase === 'complete';
    document.getElementById('board-results').hidden = !complete;
    if (!complete) {
      dismissReview();
      activeKey = null;
      stopWorker();
      return;
    }
    const defending=roleFor(data)==='defender';
    const side=defending?defenseSide(g):g.declaring_side;
    document.getElementById('result-points').textContent=side+' score  '+signed(defending?-g.score.score:g.score.score);
    const key = JSON.stringify([data.room, g.board, g.tricks[g.declaring_side], g.vulnerability, g.declarer, g.contract, g.revealed_hands, data.your_seat, g.play_record]);
    if (key !== activeKey) {
      dismissReview();
      document.getElementById('table-complete-actions').scrollTop=0;
      activeKey = key;
      startAnalysis(key, g);
    }
  }

  document.getElementById('dds-retry').addEventListener('click', () => {
    if (latestData?.game?.phase === 'complete') startAnalysis(activeKey, latestData.game);
  });
  function resultDetail(data,standard){
    const g=data.game,role=roleFor(data);
    if(role==='observer')return standard;
    const prefix=seatName(data.your_seat)+' · '+seatName(role)+' · ';
    return prefix+(role==='defender'?g.tricks[defenseSide(g)]+' tricks won · '+goal(g)+' needed to beat the contract':standard);
  }
  return {render,resultDetail};
})();
