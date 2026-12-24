// Concealed cards use only public remaining counts, never their ranks or suits.
const miniBridgeHiddenHands = (() => {
  const holder = document.getElementById('concealed-hands');
  const logo = document.querySelector('.game-header img').getAttribute('src');
  const seats = ['north', 'east', 'south', 'west'];
  function reset() {holder.replaceChildren(); holder.hidden = true;}
  function render(data, watching, faceUpSeat, faceUpHand, visualSeat) {
    reset();
    const game = data.game;
    if (!game || watching || !data.your_seat || game.phase === 'complete') return;
    const exposed = new Set([data.your_seat]);
    if (Array.isArray(faceUpHand)) exposed.add(faceUpSeat);
    for (const seat of seats) {
      const count = game.hand_counts?.[seat];
      if (exposed.has(seat) || !Number.isInteger(count) || count <= 0 || count > 13) continue;
      const position = visualSeat(seat, data.your_seat);
      const hand = document.createElement('div');
      hand.className = `concealed-hand concealed-${position}`;
      hand.dataset.seat = seat;
      hand.setAttribute('role', 'group');
      hand.setAttribute('aria-label', `${seat[0].toUpperCase() + seat.slice(1)}: ${count} face-down cards`);
      const label = document.createElement('div'); label.className = 'concealed-label';
      label.textContent = `${seat.toUpperCase()} · ${count} ${count === 1 ? 'card' : 'cards'}`;
      const cards = document.createElement('div'); cards.className = 'concealed-cards';
      for (let index = 0; index < count; index++) {
        const tile = document.createElement('div'); tile.className = 'concealed-card';
        tile.setAttribute('aria-hidden', 'true');
        const image = document.createElement('img'); image.src = logo; image.alt = ''; image.draggable = false;
        tile.appendChild(image); cards.appendChild(tile);
      }
      hand.append(label, cards); holder.appendChild(hand);
    }
    holder.hidden = !holder.childElementCount;
  }
  return {render, reset};
})();
