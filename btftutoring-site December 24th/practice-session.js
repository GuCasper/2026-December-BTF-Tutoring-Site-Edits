(()=>{
 'use strict';
 const send=async(action,fields={})=>{
  const res=await fetch('minibridge-player-api.php',{method:'POST',body:new URLSearchParams({action,...fields}),cache:'no-store'});
  const data=await res.json();
  if(!res.ok||data.error)throw Object.assign(Error(data.error||'Practice unavailable'),{status:res.status});
  return data;
 };
 let closed=false;
 function refresh(){
  if(closed)return;
  closed=true;document.documentElement.hidden=true;location.reload();
 }
 function changed(e){if(e.key==='btf-signed-out')refresh()}
 addEventListener('storage',changed);
 addEventListener('pageshow',e=>{if(e.persisted)refresh()});
 async function logout(){
  await send('logout');
  try{localStorage.setItem('btf-signed-out',String(Date.now()))}catch{}
  location.replace('bridge-practice.php');
 }
 async function claim(room,player_id){
  const key='btf-practice-token-'+room;
  let previous='';
  try{previous=sessionStorage.getItem(key)||''}catch{}
  const out=await send('enter_table',{room,player_id,table_token:previous});
  try{sessionStorage.setItem(key,out.table_token)}catch{}
  return out;
 }
 function problem(e){
  if(e.status===401){refresh();return}
  const box=document.createElement('section'),p=document.createElement('p'),a=document.createElement('a'),retry=document.createElement('button');
  box.style.cssText='margin:12vh auto;padding:28px;border-radius:16px;background:white;max-width:430px;color:#092342;font:16px/1.6 system-ui';
  p.textContent=e.message;a.href='bridge-practice.php#practice-options';a.textContent='Back to practice';
  retry.textContent='Retry';retry.onclick=refresh;retry.style.cssText='padding:12px 18px;background:#ffce35;border:0;border-radius:8px;margin-right:16px;cursor:pointer';
  box.append(p,retry,a);document.body.replaceChildren(box);
 }
 window.practiceSession={send,claim,logout,refresh,problem};
 document.addEventListener('DOMContentLoaded',()=>{
  document.querySelectorAll('[data-practice-logout]').forEach(btn=>btn.onclick=()=>logout().catch(problem));
 });
})();
