(()=>{
  'use strict';
  const el=id=>document.getElementById(id),list=el('history-records'),message=el('history-status'),replay=el('history-replay');
  const quick=document.createElement('div');quick.className='history-quick';
  for(const [range,label] of [['today','今天'],['week','本周']]){const button=document.createElement('button');button.type='button';button.id=`history-${range}`;button.textContent=label;quick.appendChild(button)}
  el('history-filters').insertBefore(quick,document.querySelector('.history-times'));
  let page=0,total=0,request=0,loaded=false,busy=false,filters=new URLSearchParams();
  const entryId=(()=>{try{const k='btf-seat-TABLE-9',id=sessionStorage.getItem(k)||crypto.randomUUID();sessionStorage.setItem(k,id);return id}catch{return 'p-'+Date.now()}})(),entryRoom='TABLE-9';let tableToken='',leaving=false;
  async function get(params){params.set('practice_mode','player');params.set('player_id',entryId);const response=await fetch(`minibridge-history-api.php?${params}`,{cache:'no-store',headers:tableToken?{'X-MiniBridge-Table-Token':tableToken}:{}});let data;try{data=await response.json()}catch{throw new Error('History is unavailable. Please check the server files.')}if(!response.ok){if(response.status===401&&tableToken){practiceSession.refresh()}throw new Error(data.error||'History request failed.')}if(params.has('range')&&data.from&&data.to){el('history-from').value=data.from;el('history-to').value=data.to}return data}
  function paging(){el('history-previous').disabled=busy||page===0;el('history-next').disabled=busy||(page+1)*10>=total;replay.disabled=busy||!list.value}
  async function search(nextPage=0){
    const current=++request;busy=true;page=nextPage;list.replaceChildren();message.textContent='Loading completed boards…';paging();
    const params=new URLSearchParams(filters);params.set('page',page);
    try{const data=await get(params);if(current!==request)return;total=data.total;for(const row of data.records){const option=document.createElement('option');option.value=row.id;option.textContent=`${practiceClock(row.time)} · T${row.table} · Board ${row.board} · ${row.contract}`;option.title=row.filename;list.appendChild(option)}if(list.options.length)list.selectedIndex=0;el('history-count').textContent=total?`${page*10+1}–${Math.min((page+1)*10,total)} / ${total}`:'0 records';message.textContent=total?'Select a board to replay.':'No completed boards match these filters.';loaded=true}catch(error){if(current!==request)return;total=0;el('history-count').textContent='Unavailable';message.textContent=error.message}finally{if(current===request){busy=false;paging()}}
  }
  el('source-history').onclick=()=>{el('history-panel').hidden=false;el('import-panel').hidden=true;el('source-history').setAttribute('aria-pressed','true');el('source-import').setAttribute('aria-pressed','false');if(!loaded)search()};
  el('source-import').onclick=()=>{el('history-panel').hidden=true;el('import-panel').hidden=false;el('source-import').setAttribute('aria-pressed','true');el('source-history').setAttribute('aria-pressed','false')};
  function readFilters(){filters=new URLSearchParams();for(const key of ['table','from','to']){const value=el(`history-${key}`).value;if(value)filters.set(key,value)}}
  el('history-filters').onsubmit=event=>{event.preventDefault();readFilters();search()};
  el('history-table').onchange=()=>{const range=filters.get('range');readFilters();if(range)filters.set('range',range);search()};
  for(const range of ['today','week'])el(`history-${range}`).onclick=()=>{filters=new URLSearchParams({range});if(el('history-table').value)filters.set('table',el('history-table').value);search()};
  el('history-previous').onclick=()=>search(Math.max(0,page-1));el('history-next').onclick=()=>search(page+1);list.onchange=paging;
  replay.onclick=async()=>{if(!list.value||busy)return;const current=request;busy=true;paging();message.textContent='Loading PBN record…';try{const data=await get(new URLSearchParams({id:list.value}));if(current!==request)return;loadReplayPbn(data.pbn);message.textContent=`Loaded ${data.filename}`}catch(error){if(current===request)message.textContent=error.message}finally{if(current===request){busy=false;paging()}}};

  const fields=()=>({room:entryRoom,player_id:entryId,table_token:tableToken});
  const release=()=>{if(tableToken)navigator.sendBeacon('minibridge-player-api.php',new URLSearchParams({action:'release_table',...fields()}))};
  const exit=document.querySelector('.back-link');
  exit.onclick=async e=>{
    if(e.ctrlKey||e.metaKey||e.shiftKey||!tableToken)return;
    e.preventDefault();if(leaving)return;leaving=true;
    try{await practiceSession.send('release_table',fields())}catch{release()}
    location.assign(exit.href);
  };
  addEventListener('pagehide',()=>{if(!leaving)release();leaving=true});
  document.querySelector('main').inert=true;
  practiceSession.claim(entryRoom,entryId).then(({player,table_token})=>{
    tableToken=table_token;
    if(leaving){release();return}
    document.querySelector('main').inert=false;
    el('history-account').textContent=player.display_name+' · '+(player.role==='player'?'My records':'All records');
    el('source-history').click();
    setInterval(async()=>{
      if(leaving)return;
      try{await practiceSession.send('table_heartbeat',fields())}
      catch(err){if(!leaving&&err.status===401)practiceSession.refresh()}
    },30000);
  }).catch(practiceSession.problem);
})();
