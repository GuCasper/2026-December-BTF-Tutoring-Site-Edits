// Chat is independent of card controls; normal room polling supplies its history.
const miniBridgeChat = (() => {
  const panel = document.getElementById('chat-panel');
  const list = document.getElementById('chat-messages');
  const form = document.getElementById('chat-form');
  const input = document.getElementById('chat-input');
  const button = document.getElementById('chat-send');
  const status = document.getElementById('chat-status');
  const help = document.getElementById('chat-help');
  const clock = new Intl.DateTimeFormat('en-CA', {timeZone: 'America/Toronto', hour: '2-digit', minute: '2-digit', hour12: false});
  let send = null, canSend = false, pending = false, composing = false;
  let lastAttempt = null, rendered = '', session = null, revision = -1, sessionStarted = -1;

  function updateControls() {
    input.disabled = !canSend;
    button.disabled = !canSend || pending || !input.value.trim();
    help.textContent = canSend ? 'Discuss the finished board.' : 'Spectators can read the discussion.';
    panel.classList.toggle('chat-read-only', !canSend);
  }

  function render(data) {
    if(data.game?.phase!=='complete'||data.room==='TABLE-5'){
      canSend=false;
      if(rendered){rendered='';list.replaceChildren();}
      input.value='';lastAttempt=null;status.textContent='';
      updateControls();
      return;
    }
    const chat = data.chat || {messages: [], can_send: false};
    const nextSession = chat.session_id ?? data.room;
    const nextRevision = Number.isFinite(chat.revision) ? chat.revision : null;
    const nextStarted = Number.isFinite(chat.session_started_at) ? chat.session_started_at : null;
    if (nextSession !== session && nextStarted !== null && nextStarted < sessionStarted) return;
    if (session === nextSession && nextRevision !== null && nextRevision < revision) return;
    if (session !== nextSession) {session = nextSession; revision = -1; rendered = ''; sessionStarted = nextStarted ?? -1;}
    if (nextRevision !== null) revision = nextRevision;
    canSend = chat.can_send === true && Boolean(data.your_seat) && !data.seats?.[data.your_seat]?.robot;
    updateControls();
    const messages = Array.isArray(chat.messages) ? chat.messages.slice(-100) : [];
    const signature = JSON.stringify([session, messages]);
    if (signature === rendered) return;
    rendered = signature;
    const atBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 32;
    const firstHistory = !list.querySelector('.chat-message');
    const scrollTop = list.scrollTop;
    const fragment = document.createDocumentFragment();
    if (!messages.length) {
      const empty = document.createElement('p'); empty.className = 'chat-empty';
      empty.textContent = 'No messages yet.'; fragment.appendChild(empty);
    }
    for (const item of messages) {
      const row = document.createElement('div'); row.className = 'chat-message';
      row.dataset.messageId = String(item.id);
      const header = document.createElement('div'); header.className = 'chat-message-header';
      const name = document.createElement('strong');
      name.textContent = `${String(item.seat || '').slice(0, 1).toUpperCase()} · ${item.name || 'Player'}`; name.title = name.textContent;
      const time = document.createElement('time');
      const date = new Date(typeof item.created_at === 'number' ? item.created_at * 1000 : item.created_at);
      if (!Number.isNaN(date.valueOf())) {time.dateTime = date.toISOString(); time.textContent = clock.format(date);}
      const text = document.createElement('p'); text.textContent = item.text || '';
      header.append(name, time); row.append(header, text); fragment.appendChild(row);
    }
    list.replaceChildren(fragment);
    list.scrollTop = atBottom || firstHistory ? list.scrollHeight : scrollTop;
  }

  async function submit(event) {
    event.preventDefault();
    const text = input.value.trim();
    if (!canSend || pending || composing || !text || !send) return;
    if ([...text].length > 500) {status.textContent = 'Please keep your message within 500 characters.'; return;}
    if (!lastAttempt || lastAttempt.text !== text) lastAttempt = {text, nonce: self.crypto?.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`};
    const attempt = lastAttempt;
    pending = true; status.textContent = 'Sending…'; updateControls();
    try {
      await send(text, attempt.nonce);
      if (input.value.trim() === text) input.value = '';
      lastAttempt = null; status.textContent = '';
    } catch (error) {
      status.textContent = error.message || 'Message was not sent. Please try again.';
    } finally {pending = false; updateControls();}
  }
  form.addEventListener('submit', submit);
  input.addEventListener('input', updateControls);
  input.addEventListener('compositionstart', () => {composing = true;});
  input.addEventListener('compositionend', () => {composing = false;});
  input.addEventListener('keydown', event => {if (event.key === 'Enter' && (event.isComposing || composing || event.keyCode === 229)) event.preventDefault();});
  updateControls();
  return {render, configure: callback => {send = callback;}};
})();
