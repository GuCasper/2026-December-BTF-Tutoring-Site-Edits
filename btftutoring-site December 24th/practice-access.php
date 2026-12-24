<?php
declare(strict_types=1);
require_once __DIR__.'/minibridge-player-store.php';
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
try{$btfUser=minibridgeCurrentPlayer();session_write_close();}
catch(Throwable $e){http_response_code(503);exit('Practice accounts are temporarily unavailable. Please try again later.');}
if($btfUser)return;
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in to Bridge Practice | Bridge the Future</title>
<style>
*{box-sizing:border-box}body{margin:0;color:#0a2340;background:radial-gradient(ellipse at 65% 30%,#116449,#053e39 50%,#081c35);font:16px/1.45 system-ui,sans-serif}
main{display:grid;place-items:center;min-height:100vh;min-height:100dvh;padding:24px 14px}
section{width:min(100%,440px);padding:clamp(22px,5vw,36px);border-radius:21px;background:#fff;box-shadow:0 22px 70px #00172f55;border-top:5px solid #ffcc32}
.brand{display:flex;align-items:center;justify-content:space-between;color:#065848;font-weight:800;font-size:14px}
.suits{font-size:23px;color:#092342;letter-spacing:3px}.suits b{color:#ba203c}
h1{margin:17px 0 6px;font:700 clamp(30px,7vw,38px)/1.1 Georgia,serif}
p{margin:8px 0 18px;color:#526572;font-size:15px}label{display:block;font-size:14px;font-weight:700;margin-top:16px}
input,button{width:100%;padding:12px 14px;border:1px solid #a7b9b6;border-radius:9px;font:inherit;color:inherit;margin-top:6px;min-height:48px}
button{cursor:pointer;font-weight:800;background:#ffce35;border-color:#e3ac0d;margin-top:20px}
button:disabled{opacity:.6}#create{background:#edf7f2;color:#075945;border-color:#badccc;margin-top:10px}
:focus-visible{outline:3px solid #19886d;outline-offset:2px}#error{color:#9b1b30;margin:10px 0 0}#error:empty{display:none}a{color:#185248;font-size:14px;font-weight:700;display:block;text-align:center;margin-top:20px}
</style><script src="minibridge-accounts.js?v=2"></script></head>
<body><main><section>
<div class="brand">Bridge the Future <span class="suits" aria-hidden="true">♠<b>♥</b>♣<b>♦</b></span></div>
<h1>Bridge Practice</h1><p>Sign in once to play, replay boards and review your mistakes.</p>
<form id="signin" method="post">
<label>Username<input placeholder="Username or existing player code" id="user" autocomplete="username" autocapitalize="none" spellcheck="false" required></label>
<label>Password<input id="pass" type="password" autocomplete="current-password" required></label>
<div id="error" role="alert"></div>
<button id="enter" type="submit">Sign in &amp; continue</button>
<button id="create" type="button">Create account</button>
</form><a href="index.html">← Back to BTF Tutoring</a>
</section></main>
<script>
const byId=id=>document.getElementById(id),user=byId('user'),pass=byId('pass');
async function accountApi(action,fields){
 const res=await fetch('minibridge-player-api.php',{method:'POST',body:new URLSearchParams({action,...fields})});
 const data=await res.json();
 if(!res.ok||data.error)throw Error(data.error||'Please try again.');
 return data;
}
byId('create').onclick=()=>openBridgeAccount(accountApi,user,pass);
byId('signin').onsubmit=async e=>{
 e.preventDefault();byId('error').textContent='';
 byId('enter').disabled=byId('create').disabled=true;
 try{
  const out=await accountApi('login',{username:user.value.trim(),password:pass.value});
  if(out.setup_required)return openBridgeAccount(accountApi,user,pass,out);
  if(!out.player)throw Error('Please sign in again.');
  pass.value='';location.reload();
 }catch(err){byId('error').textContent=err.message}
 finally{byId('enter').disabled=byId('create').disabled=false}
};
addEventListener('pageshow',e=>{if(e.persisted)location.reload()});
</script></body></html>
<?php exit;
