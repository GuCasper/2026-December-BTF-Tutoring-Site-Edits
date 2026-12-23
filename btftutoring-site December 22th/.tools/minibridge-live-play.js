// Keep the same pile nodes through chat, polling and timer updates.
const miniBridgeLivePlay = (() => {
  const pile = document.getElementById('played-cards');
  const goal = document.getElementById('trick-goal');
  const reduced = matchMedia('(prefers-reduced-motion: reduce)');
  const counters = ['NS','EW'].map(side => ({
    side, number: document.getElementById('table-tricks-' + side.toLowerCase())
  }));
  let board = null, totals = null;
  const active = new Map();
  const center = rect => [rect.left + rect.width/2, rect.top + rect.height/2];
  function origin(play) {
    // Only face-up cards carry a source ID. Take the last back for a concealed hand.
    const visible = document.querySelector('[data-play-source="' + play.seat + '-' + play.card + '"]');
    const back = !visible && document.querySelector('.concealed-hand[data-seat="' + play.seat + '"] .concealed-card:last-child');
    const seat = document.getElementById('seat-' + play.seat);
    for (const source of [visible,back,seat]) {
      const box = source?.getBoundingClientRect();
      if (box?.width && box.height) return center(box);
    }
  }
  function update(data, visualSeat, cardMarkup, contractLevel) {
    const g = data.game;
    const key = g && JSON.stringify([data.room,g.board,g.board_code,data.your_seat,g.declarer]);
    const scores = g?.tricks || {NS:0, EW:0};
    const moving = !reduced.matches && !document.hidden;
    const continuous = key && board === key && totals && scores.NS>=totals.NS && scores.EW>=totals.EW;
    const plays = g?.phase === 'play' || g?.phase === 'opening_lead' ? g.current_trick || [] : [];
    // The fourth card increments the score while the completed pile is still visible.
    const index = scores.NS + scores.EW - Number(plays.length===4);
    const ids = plays.map(p => index + ':' + p.seat + ':' + p.card);
    for (const [id,node] of active) {
      if (!continuous || !ids.includes(id)) { node.remove(); active.delete(id); }
    }
    const fresh = [];
    plays.forEach((play,i) => {
      if (active.has(ids[i])) return;
      const node = document.createElement('div');
      const pos = visualSeat(play.seat,data.your_seat);
      node.className = 'played-card card-' + pos[0] + ('HD'.includes(play.card[0])?' red':'');
      node.innerHTML = cardMarkup(play.card);
      node.style.pointerEvents = 'none';
      active.set(ids[i],node);
      fresh.push({node,from:continuous && moving && node.animate ? origin(play) : null});
    });
    // Measure all old sources before the hands are redrawn, then the final pile slots.
    fresh.forEach(({node}) => pile.appendChild(node));
    let arrival = 0;
    fresh.forEach(({node,from},i) => {
      if (!from) return;
      const [x,y] = center(node.getBoundingClientRect());
      const dx = from[0]-x, dy = from[1]-y;
      const delay = i*70;
      node.animate([
        {transform:'translate('+dx+'px,'+dy+'px) rotate('+(dx>0?5:-5)+'deg)',boxShadow:'0 10px 18px #001e2866',zIndex:15},
        {transform:'translate(0,0) rotate(0deg)',boxShadow:'0 2px 4px #001e2833',zIndex:15}
      ],{duration:320,delay,easing:'cubic-bezier(.22,.7,.32,1)',fill:'backwards'});
      arrival = delay + 320;
    });

    const side = g?.contract && g.declaring_side;
    const target = side ? g.contract.target ?? (6 + Number(contractLevel(g.contract))) : null;
    const label = side ? side + ' goal ' + target : 'NS / EW';
    if (goal.textContent !== label) goal.textContent = label;
    counters.forEach(({side,number}) => {
      const tile = number.parentElement;
      if (!continuous || !moving) tile.getAnimations?.().forEach(a=>a.cancel());
      if (number.textContent !== String(scores[side])) number.textContent = String(scores[side]);
      if (continuous && moving && scores[side] > totals[side] && tile.animate) {
        tile.animate([
          {transform:'scale(1)',boxShadow:'0 0 0 transparent'},
          {transform:'scale(1.07)',boxShadow:'0 0 15px #ffda68ba',backgroundColor:'#ffe28a',color:'#071a3c',offset:.24},
          {transform:'scale(1)',boxShadow:'0 0 0 transparent'}
        ],{duration:650,delay:arrival,easing:'ease-out'});
      }
    });
    board = key;
    totals = g && g.phase !== 'complete' ? {...scores} : null;
  }
  return {update};
})();
