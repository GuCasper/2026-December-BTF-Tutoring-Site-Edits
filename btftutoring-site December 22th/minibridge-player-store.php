<?php
declare(strict_types=1);

function minibridgePlayerDirectory(): string { return __DIR__.'/minibridge-player-data'; }
function minibridgePlayerFile(): string { return minibridgePlayerDirectory().'/players.json'; }

function minibridgeStartSession(): void {
  if(session_status()===PHP_SESSION_ACTIVE)return;
  session_name('btf_minibridge_player');
  session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'),'httponly'=>true,'samesite'=>'Lax']);
  session_start();
}

function minibridgeEnsurePlayerStorage(): void {
  $dir=minibridgePlayerDirectory();
  // Upgrade only. Never recreate missing data with default credentials.
  if(!is_file(minibridgePlayerFile()))throw new RuntimeException('Missing player storage');
  if(!is_file($dir.'/.htaccess') && file_put_contents($dir.'/.htaccess',"Require all denied\n",LOCK_EX)===false)
    throw new RuntimeException('Cannot protect player storage');
}

function minibridgeWithPlayers(callable $callback,bool $write=false): mixed {
  minibridgeEnsurePlayerStorage();
  $path=minibridgePlayerFile();
  $lock=fopen($path.'.lock','c+');
  if(!$lock||!flock($lock,$write?LOCK_EX:LOCK_SH))throw new RuntimeException('Cannot lock player storage');
  $tmp=null;
  try{
    $root=json_decode(file_get_contents($path),false,512,JSON_THROW_ON_ERROR);
    if(!is_object($root)||!(is_object($root->players??null)||is_array($root->players??null)))
      throw new RuntimeException('Invalid player storage');
    $data=(array)$root;
    $data['players']=(array)$root->players;
    foreach($data['players'] as $key=>$entry){
      if(!is_object($entry)||($entry->code??null)!==(string)$key)throw new RuntimeException('Invalid player record');
      $data['players'][$key]=(array)$entry;
    }
    $result=$callback($data);
    if($write){
      $data['players']=(object)$data['players'];
      $json=json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
      $tmp=$path.'.'.bin2hex(random_bytes(8)).'.tmp';
      if(file_put_contents($tmp,$json)!==strlen($json)||!rename($tmp,$path))throw new RuntimeException('Cannot save players');
      $tmp=null;
    }
    return $result;
  } finally {if($tmp && is_file($tmp))@unlink($tmp);fclose($lock);}
}

function minibridgeNormalizeCode(string $code): string {
  $code=trim($code);
  return strcasecmp($code,'admin')===0?'Admin':strtoupper($code);
}

function minibridgePlayerRole(array $player): string {
  if(!empty($player['admin'])||($player['code']??'')==='Admin')return 'admin';$role=strtolower((string)($player['role']??'player'));return in_array($role,['coach','player'],true)?$role:'player';
}
function minibridgePublicPlayer(array $player): array {
  $role=minibridgePlayerRole($player);return ['code'=>$player['code'],'username'=>$player['username']??$player['code'],'display_name'=>$player['username']??$player['code'],'active'=>!empty($player['active']),'role'=>$role,'admin'=>$role==='admin','created_at'=>$player['created_at']??null];
}

function minibridgeCurrentPlayer(): ?array {
  minibridgeStartSession();$code=$_SESSION['minibridge_player_code']??null;if(!is_string($code)||$code==='')return null;
  return minibridgeWithPlayers(function(array $data)use($code){$player=$data['players'][$code]??null;return $player&&!empty($player['active'])&&isset($_SESSION['btf_auth'])&&hash_equals($player['password_hash'],$_SESSION['btf_auth'])?minibridgePublicPlayer($player):null;});
}

const MINIBRIDGE_TABLE_LOGIN_TIMEOUT = 300;
class MiniBridgeTableLoginException extends RuntimeException {}

// An account lock serializes its admissions and moves across tables and browsers.
function minibridgeOpenTableLogins(string $code): array {
  if(!preg_match('/^(?:[A-Z0-9_-]{1,20}|Admin)$/D',$code))throw new InvalidArgumentException('Invalid player code.');
  minibridgeEnsurePlayerStorage();$directory=minibridgePlayerDirectory().'/table-logins';
  if(!is_dir($directory)&&!mkdir($directory,0750,true)&&!is_dir($directory))throw new RuntimeException('Cannot create table logins');
  $handle=fopen($directory.'/'.$code.'.json','c+');
  if(!$handle||!flock($handle,LOCK_EX))throw new RuntimeException('Cannot open table logins');
  $raw=stream_get_contents($handle);$entries=$raw?json_decode($raw,true):[];
  if(!is_array($entries)){fclose($handle);throw new RuntimeException('Invalid table logins');}
  return ['handle'=>$handle,'entries'=>$entries];
}
function minibridgeCloseTableLogins(array $lock): void {
  $handle=$lock['handle'];
  try{$content=json_encode((object)$lock['entries']);if($content===false||!rewind($handle)||!ftruncate($handle,0)||fwrite($handle,$content)!==strlen($content)||!fflush($handle))throw new RuntimeException('Cannot save table logins');}
  finally{flock($handle,LOCK_UN);fclose($handle);}
}
function minibridgeValidTableLogin(array $entry,string $room,string $id,string $token): bool {
  return ($entry['room']??'')===$room&&($entry['player_id']??'')===$id&&preg_match('/^[a-f0-9]{64}$/D',$token)&&hash_equals((string)($entry['token_hash']??''),hash('sha256',$token));
}
function minibridgeClaimTableLogin(string $code,string $room,string $id,string $previousToken=''): string {
  if(!preg_match('/^TABLE-(?:[1-5]|9)$/D',$room)||!preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$id))throw new InvalidArgumentException('Invalid table login.');
  $lock=minibridgeOpenTableLogins($code);
  try{
    $entry=$lock['entries'][$code]??[];
    if(($entry['seen_at']??0)>time()-MINIBRIDGE_TABLE_LOGIN_TIMEOUT&&!minibridgeValidTableLogin($entry,$room,$id,$previousToken))throw new MiniBridgeTableLoginException('This account is already using '.str_replace('TABLE-','Table ',$entry['room']).'. Exit that table before logging in here.',409);
    $token=bin2hex(random_bytes(32));$lock['entries'][$code]=['room'=>$room,'player_id'=>$id,'token_hash'=>hash('sha256',$token),'seen_at'=>time()];
    minibridgeCloseTableLogins($lock);return $token;
  }catch(Throwable $error){if(is_resource($lock['handle']))fclose($lock['handle']);throw $error;}
}
function minibridgeCheckTableLogin(array &$lock,string $code,string $room,string $id,string $token): void {
  $entry=$lock['entries'][$code]??[];
  if(($entry['seen_at']??0)<=time()-MINIBRIDGE_TABLE_LOGIN_TIMEOUT||!minibridgeValidTableLogin($entry,$room,$id,$token))throw new MiniBridgeTableLoginException('Please enter your username and password to log in to this table again.',401);
  $lock['entries'][$code]['seen_at']=time();
}
