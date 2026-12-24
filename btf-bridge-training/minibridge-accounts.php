<?php
declare(strict_types=1);

// Original codes remain the permanent keys for PBN files and table leases.
function accountFind(array $players,string $name): ?array {
  foreach($players as $p) {
    if(strcasecmp($p['username']??$p['code'],$name)===0)return $p;
  }
  return null;
}
function accountCheckName(array $players,string $name,?string $own=null): void {
  if($own!==null && strcasecmp($own,$name)===0)return;
  if(!preg_match('/^[a-zA-Z0-9_-]{3,20}$/D',$name))
    throw new InvalidArgumentException('Use 3–20 letters, numbers, underscores or hyphens.');
  if(isset($players[minibridgeNormalizeCode($name)]) || accountFind($players,$name) ||
     in_array(strtolower($name),['admin','administrator','guest','robot','coach','system'],true))
    throw new InvalidArgumentException('That username is unavailable. Please choose another.');
}
function accountNewCode(array $players): string {
  do {$id='U'.strtoupper(bin2hex(random_bytes(8)));} while(isset($players[$id])||accountFind($players,$id));
  return $id;
}
function accountLimit(string $kind,string $key,int $max,int $interval): void {
  minibridgeEnsurePlayerStorage();
  $path=minibridgePlayerDirectory().'/account-limits.json';
  $file=fopen($path,'c+');
  if(!$file||!flock($file,LOCK_EX))throw new RuntimeException('Account limits unavailable');
  try {
    $raw=stream_get_contents($file);
    $limits=$raw===''?[]:json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $now=time();
    foreach($limits as $k=>$row)if($row['until']<=$now)unset($limits[$k]);
    $index=hash('sha256',$kind.strtolower($key));
    $limits[$index]??=['count'=>0,'until'=>$now+$interval];
    if(++$limits[$index]['count']>$max)
      throw new InvalidArgumentException('Please wait '.($limits[$index]['until']-$now).' seconds before trying again.');
    $bytes=json_encode($limits,JSON_THROW_ON_ERROR);
    if(!rewind($file)||!ftruncate($file,0)||fwrite($file,$bytes)!==strlen($bytes))throw new RuntimeException('Cannot save limits');
  } finally {fclose($file);}
}
function accountCredentials(string $name,string $password): array {
  accountLimit('login',$_SERVER['REMOTE_ADDR']??'local',60,300);
  $p=minibridgeWithPlayers(fn($data)=>accountFind($data['players'],$name));
  if(!$p||empty($p['active'])||!password_verify($password,$p['password_hash']))
    playerFail('Incorrect username or password.',401);
  return $p;
}
// Resolve legacy accounts under their existing IDs. No profile is replaced.
function accountNeedsSetup(array $p): bool {
  if(minibridgePlayerRole($p)==='admin')return empty($p['password_changed_at']);
  if(in_array($p['code'],['001','002','003','004'],true)&&empty($p['password_changed_at']))
    playerFail('Ask the administrator to assign a private password to this starter account.',403);
  return empty($p['username']);
}

function accountCreate(bool $upgrade): never {
  $name=trim((string)($_POST['username']??''));
  $password=(string)($_POST['password']??'');
  $old=null;
  $hash=null;
  if($upgrade){
    $old=accountCredentials(trim((string)($_POST['previous']??'')),$password);
    if(!accountNeedsSetup($old))playerFail('Already set up. Log in with your username.');
    if(minibridgePlayerRole($old)==='admin'){
      $name=$old['username']??$old['code'];
      $key=trim((string)($_POST['setup_key']??''));
      if(!hash_equals('38c9bbf8e66942d472dddf71e614d4446cd4354dc3978dce270ba8fec49de949',hash('sha256',$key)))playerFail('Check the private key in ADMIN-SETUP.txt.',403);
      $new=(string)($_POST['new_password']??'');
      if(strlen($new)<12||strlen($new)>72||str_contains($new,"\0")||password_verify($new,$old['password_hash']))
        playerFail('Choose a different administrator password of 12–72 bytes.');
      $hash=password_hash($new,PASSWORD_DEFAULT);
    }
  }else{
    accountLimit('signup',$_SERVER['REMOTE_ADDR']??'local',40,3600);
    accountCheckName([],$name);
    if(strlen($password)<10||strlen($password)>72||str_contains($password,"\0"))playerFail('Use a password of 10–72 bytes.');
    $hash=password_hash($password,PASSWORD_DEFAULT);
  }
  minibridgeWithPlayers(function(&$data)use($name,$old,$hash){
    $players=&$data['players'];
    if($old){
      $id=$old['code'];
      if(($players[$id]??null)!=$old)throw new InvalidArgumentException('Account changed. Log in again.');
      if($hash!==null){
        $players[$id]['password_hash']=$hash;
        $players[$id]['password_changed_at']=gmdate('c');
      }else accountCheckName($players,$name,$id);
    }else{
      accountCheckName($players,$name);
      $id=accountNewCode($players);
      $players[$id]=['code'=>$id,'role'=>'player','active'=>true,'created_at'=>gmdate('c'),'password_hash'=>$hash];
    }
    $players[$id]['username']=$name;
  },true);
  playerResponse(['username'=>$name]);
}
