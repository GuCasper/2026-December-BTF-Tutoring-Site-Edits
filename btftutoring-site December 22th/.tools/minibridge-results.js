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
  function showHighlights(g, report) {
    panel.replaceChildren();
    if (!report) {
      panel.textContent = 'Play highlights unavailable for this board.';
      return;
    }
    const {losses, defense} = report;
    const total = plays => plays.reduce((sum, p) => sum + Math.abs(p.after - p.before), 0);
    const count = n => n + (n === 1 ? ' trick' : ' tricks');
    const element = (tag, text, cls = '') => {
      const node = document.createElement(tag);
      node.textContent = text;
      node.className = cls;
      return node;
    };
    const heading = document.createElement('header');
    heading.append(element('strong', 'Declarer highlights'), element('b', count(total(losses)) + ' lost', losses.length ? 'loss' : ''));
    panel.append(heading);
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
        step(question, situation + (trump==='NT' ? ' This is no-trump.' : ' The trump suit is '+suits[trump]+'.'));
        step('Try '+alt, why);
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
      line.append(element('span', 'Why?'));
      summary.append(line);
      details.append(summary, explain(entry));
      return details;
    };
    if (!losses.length) panel.append('No declarer or dummy play cost a trick.');
    panel.append(...losses.slice(0, 3).map(row));
    function expand(label, plays) {
      if (!plays.length) return;
      const details = document.createElement('details');
      details.append(element('summary', label), ...plays.map(row));
      panel.append(details);
    }
    expand('Show ' + (losses.length - 3) + ' more', losses.slice(3));
    expand('Defense gave back ' + count(total(defense)), defense);
    if (losses.length || defense.length) panel.append(element('small', 'DDS sees all four hands. Example lines assume best play after each choice.'));
  }

  function showError(key) {
    if (key !== activeKey) return;
    stopWorker();
    if (!document.getElementById('dds-table').hidden) {
      showHighlights(latestData.game, null);
      return;
    }
    panel.hidden = true;
    document.getElementById('dds-status').textContent = 'DDS analysis is unavailable. Please retry.';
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
    const optimal = analysis.tricks[g.declarer][g.contract.strain];
    const actual = g.tricks[g.declaring_side];
    const difference = actual - optimal;
    const comparison = difference === 0 ? 'Matched DDS' : `${Math.abs(difference)} ${difference > 0 ? 'above' : 'below'} DDS`;
    document.getElementById('dds-status').textContent = `${g.contract.level}${symbols[g.contract.strain]} by ${g.declarer.toUpperCase()}: actual ${actual} · DDS ${optimal}. ${comparison}.`;
    document.getElementById('dds-table').hidden = false;
    const par = document.getElementById('dds-par');
    par.replaceChildren();
    const score = document.createElement('strong');
    score.textContent = `Par: NS ${signed(analysis.par.score_ns)} · EW ${signed(analysis.par.score_ew)}`;
    const contracts = document.createElement('span');
    contracts.textContent = analysis.par.contracts.length ? analysis.par.contracts.join(' / ') : 'Passed out';
    const note = document.createElement('small');
    note.textContent = 'Par assumes optimal competitive bidding and play, including doubles and sacrifices.';
    par.append(score, contracts, note);
  }

  function startAnalysis(key, g) {
    stopWorker();
    document.getElementById('dds-status').textContent = 'Calculating DDS optimal analysis…';
    document.getElementById('dds-table').hidden = true;
    document.getElementById('dds-retry').hidden = true;
    document.getElementById('dds-par').replaceChildren();
    const review = latestData.room === 'TABLE-5' ? {
      declarer: g.declarer, strain: g.contract.strain, record: g.play_record, actual: g.tricks[g.declaring_side]
    } : null;
    panel.hidden = !review;
    panel.textContent = review ? 'Checking each play…' : '';
    try {
      worker = new Worker('minibridge-dds-worker.mjs?v=coach2', {type: 'module'});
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
      activeKey = null;
      stopWorker();
      return;
    }
    const score = g.score;
    const ns = score.ns_score ?? (g.declaring_side === 'NS' ? score.score : -score.score);
    const ew = score.ew_score ?? -ns;
    document.getElementById('result-score-ns').textContent = signed(ns);
    document.getElementById('result-score-ew').textContent = signed(ew);
    seats.forEach(seat => {
      document.getElementById(`result-tricks-${seat}`).textContent = g.seat_tricks?.[seat] ?? 0;
    });
    const key = JSON.stringify([data.room, g.board, g.vulnerability, g.declarer, g.contract, g.revealed_hands, data.room === 'TABLE-5' ? g.play_record : null]);
    if (key !== activeKey) {
      activeKey = key;
      startAnalysis(key, g);
    }
  }

  document.getElementById('dds-retry').addEventListener('click', () => {
    if (latestData?.game?.phase === 'complete') startAnalysis(activeKey, latestData.game);
  });
  return {render};
})();
