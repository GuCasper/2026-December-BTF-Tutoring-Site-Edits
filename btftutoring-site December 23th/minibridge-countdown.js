(() => {
  const panel = document.getElementById('table-start-countdown');
  const value = panel.querySelector('[data-countdown-value]');
  const caption = panel.querySelector('[data-countdown-caption]');
  const heading = panel.querySelector('[data-countdown-heading]');
  let startKey = null, deadline = 0, timer = null;

  function tick() {
    const seconds = Math.max(0, Math.min(5, Math.ceil((deadline - performance.now()) / 1000)));
    const next = seconds ? String(seconds) : 'Starting…';
    if (value.textContent !== next) value.textContent = next;
    caption.textContent = seconds ? 'All four seats are ready' : 'Dealing the cards';
    heading.textContent = seconds ? 'Starting in' : 'Please wait';
    panel.classList.toggle('starting', seconds === 0);
  }

  function reset() {
    clearInterval(timer);
    timer = null;
    startKey = null;
    panel.hidden = true;
  }

  window.miniBridgeCountdown = {
    render(data) {
      if (data.game || data.player_count !== 4) { reset(); return; }
      const target = Number(data.start_at), serverTime = Number(data.server_time);
      const hasServerTime = target > 0 && Number.isFinite(serverTime) && serverTime > 0;
      const remaining = hasServerTime ? Math.max(0, target - serverTime) : Number(data.countdown);
      if (!Number.isFinite(remaining) || (!hasServerTime && remaining <= 0)) { reset(); return; }
      const key = hasServerTime ? target : 'legacy-countdown';
      if (key !== startKey) {
        startKey = key;
        deadline = performance.now() + remaining * 1000;
      }
      // An unchanged server deadline keeps the clock running across polling responses.
      panel.hidden = false;
      tick();
      if (timer === null) timer = setInterval(tick, 100);
    }
  };
})();
