const seats = ['north', 'east', 'south', 'west'];
const letters = 'NESW';
let worker, sequence = 0;
const pending = new Map(), results = new Map();

export function matchesBestContract(best, contract, declarer) {
  const seat = seats.includes(declarer) ? letters[seats.indexOf(declarer)] : String(declarer).toUpperCase();
  if (!letters.includes(seat) || seat.length !== 1) return false;
  const normalize = value => value.toUpperCase().replace(/NT/g, 'N').replace(/\s/g, '');
  return best.split('/').some(option => {
    const match = option.trim().match(/^([1-7])\s*(NT|[NSHDC])(X{0,2})\s*(?:-|by\s+)(NS|EW|[NESW])(?:[+-]\d+)?$/i);
    return match && normalize(contract) === normalize(match[1] + match[2] + match[3]) && match[4].toUpperCase().includes(seat);
  });
}

function analyze(record) {
  const match = record.deal?.match(/^([NESW]):(.+)$/);
  if (!match) return Promise.reject(new Error('Missing deal'));
  const hands = {}, start = letters.indexOf(match[1]);
  match[2].trim().split(/\s+/).forEach((hand, offset) => {
    hands[seats[(start + offset) % 4]] = hand.split('.').flatMap((ranks, suit) => [...ranks.replace(/-/g, '')].map(rank => 'SHDC'[suit] + rank));
  });
  worker ??= new Worker(new URL('./minibridge-dds-worker.mjs', import.meta.url), {type: 'module'});
  worker.onmessage = ({data}) => {
    const task = pending.get(data.request_id); if (!task) return;
    pending.delete(data.request_id);
    data.error ? task.reject(new Error(data.error)) : task.resolve(data.analysis.par.contracts.join(' / ') || 'Passed out');
  };
  worker.onerror = () => { for (const task of pending.values()) task.reject(new Error('DDS unavailable')); pending.clear(); worker.terminate(); worker = null; results.clear(); };
  const request_id = ++sequence;
  return new Promise((resolve, reject) => {
    pending.set(request_id, {resolve, reject});
    worker.postMessage({request_id, hands, dealer: seats[letters.indexOf(record.dealer)] || 'north', vulnerability: {None:'none', Both:'both', NS:'NS', EW:'EW'}[record.vulnerability] || 'none', board: Number(record.practice_board) || 1});
  });
}

export async function fillBestContract(record, bestCell, contractCell) {
  let best = record.best_contract;
  if (!best || best === '—') {
    bestCell.textContent = 'Calculating…';
    const key = JSON.stringify([record.deal, record.dealer, record.vulnerability]);
    if (!results.has(key)) results.set(key, analyze(record));
    try { best = await results.get(key); }
    catch { results.delete(key); bestCell.textContent = 'Unavailable'; bestCell.title = 'DDS analysis unavailable'; return; }
  }
  bestCell.textContent = best.replace(/([1-7])N(?=-|\s|$)/g, '$1NT');
  bestCell.title = 'DDS best contract; N = North, E = East, S = South, W = West';
  if (matchesBestContract(best, record.contract, record.declarer)) {
    const star = document.createElement('span');
    star.textContent = ' ★'; star.style.color = '#9b7100';
    star.title = 'Matches DDS best contract and declarer direction';
    star.setAttribute('aria-label', star.title); contractCell.appendChild(star);
  }
}
