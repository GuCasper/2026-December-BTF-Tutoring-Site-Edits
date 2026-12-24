(() => {
  'use strict';
  const rooms = ['TABLE-1', 'TABLE-2', 'TABLE-3', 'TABLE-4', 'TABLE-5'];
  const seats = ['north', 'east', 'south', 'west'];
  const cards = rooms.map(room => document.querySelector(`.practice-table[data-room="${room}"]`));
  if (cards.some(card => !card)) return;
  let pending = false;

  function showUnavailable() {
    for (const card of cards) {
      card.querySelector('.practice-table-status').textContent = 'Table status unavailable. Trying again…';
    }
  }

  function renderTable(card, table) {
    for (const seat of seats) {
      const player = table.seats?.[seat];
      const name = player && typeof player.name === 'string' && player.name.trim() ? player.name : 'Open';
      const label = card.querySelector(`[data-seat="${seat}"]`);
      if (label.textContent !== name) label.textContent = name;
      label.title = name;
    }
    const watching = table.in_progress === true;
    const link = card.querySelector('a');
    link.href = `mini-bridge-robots.html?room=${encodeURIComponent(table.room)}${watching ? '&watch=1' : ''}`;
    link.title = watching ? `Watch ${link.textContent.trim()}` : `Join ${link.textContent.trim()}`;
    card.dataset.inProgress = String(watching);
    const countdown = Math.max(0, Math.ceil(Number(table.countdown) || 0));
    let status;
    if (watching) status = table.phase === 'complete' ? 'Board complete · Watch all four hands' : 'In progress · Watch all four hands';
    else if (table.phase === 'countdown' && countdown > 0) status = `Starting in ${countdown}…`;
    else status = 'Waiting for players · Join table';
    const label = card.querySelector('.practice-table-status');
    if (label.textContent !== status) label.textContent = status;
  }

  async function refreshTables() {
    if (pending || document.hidden) return;
    pending = true;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 8000);
    try {
      const response = await fetch('minibridge-room-api.php?action=lobby', {
        method: 'GET', credentials: 'same-origin', cache: 'no-store', signal: controller.signal
      });
      if(response.status===401){practiceSession.refresh();return}
      if (!response.ok) throw new Error('Lobby unavailable');
      const data = await response.json();
      if (!Array.isArray(data.tables) || data.tables.length !== rooms.length) throw new Error('Invalid lobby response');
      const tables = rooms.map(room => data.tables.find(table => table?.room === room));
      if (tables.some(table => !table || !table.seats || typeof table.seats !== 'object')) throw new Error('Invalid table response');
      tables.forEach((table, index) => renderTable(cards[index], table));
    } catch {
      showUnavailable();
    } finally {
      clearTimeout(timeout);
      pending = false;
    }
  }

  refreshTables();
  setInterval(refreshTables, 3000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) refreshTables();
  });
})();
