<?php
declare(strict_types=1);

const CHAT_MESSAGE_LIMIT = 100;
const CHAT_TEXT_LIMIT = 500;
const CHAT_TIMEZONE = 'America/Toronto';

function chatReset(array &$state,?float $now=null): void {
  $state['chat_messages']=[];$state['chat_revision']=0;
  $state['chat_session_id']=bin2hex(random_bytes(16));$state['chat_session_started_at']=$now??microtime(true);
}

function chatEnsureSession(array &$state): void {
  if(empty($state['chat_session_id'])){
    $state['chat_session_id']=bin2hex(random_bytes(16));
    $state['chat_session_started_at']=microtime(true);
  }
  $state['chat_revision']=(int)($state['chat_revision']??count($state['chat_messages']??[]));
}

function chatCanSend(array $state, string $id, ?string $seat): bool {
  $player=$seat===null?null:($state['seats'][$seat]??null);
  return $id!==''&&is_array($player)&&($player['id']??null)===$id&&empty($player['robot']);
}

function chatSingleLine(string $text): string {
  $text=preg_replace('/[\r\n\t\p{Zl}\p{Zp}]+/u',' ',$text);
  $text=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F]/u','',$text);
  $text=preg_replace('/[\s\p{Z}]+/u',' ',trim($text));
  return preg_replace('/^\s+|\s+$/u','',$text);
}

function chatDisplayName(string $name): string {
  if(preg_match('//u',$name)!==1)return 'Player';
  $name=chatSingleLine(strip_tags($name));
  if($name===''||preg_match('/^.{1,30}/us',$name,$match)!==1)return 'Player';
  return $match[0];
}

function chatNormalizeText(string $text): string {
  if(strlen($text)>10000||preg_match('//u',$text)!==1)throw new InvalidArgumentException('Enter a valid chat message (up to 500 characters)');
  $text=chatSingleLine($text);
  if($text===''||preg_match_all('/./us',$text)>CHAT_TEXT_LIMIT)throw new InvalidArgumentException('Enter a chat message of 1 to 500 characters');
  return $text;
}

function chatNormalizeNonce(string $nonce): string {
  if($nonce!==''&&!preg_match('/^[a-zA-Z0-9_-]{8,100}$/D',$nonce))throw new InvalidArgumentException('Invalid chat request identifier');
  return $nonce;
}

function chatFindRetry(array $state,string $id,string $nonce): ?array {
  if($nonce==='')return null;
  foreach(array_reverse($state['chat_messages']??[]) as $message){
    if(($message['player_id']??null)===$id&&($message['client_nonce']??null)===$nonce)return $message;
  }
  return null;
}

function chatMakeMessage(array $state,string $id,string $seat,string $text,string $nonce,int $now): array {
  if(!chatCanSend($state,$id,$seat))throw new InvalidArgumentException('Only seated human players can chat');
  $name=chatDisplayName((string)($state['seats'][$seat]['name']??'Player'));
  return ['id'=>bin2hex(random_bytes(16)),'seat'=>$seat,'name'=>$name,'text'=>chatNormalizeText($text),
    'created_at'=>$now,'player_id'=>$id,'client_nonce'=>chatNormalizeNonce($nonce)];
}

function chatRemember(array &$state,array $message): void {
  $state['chat_messages'][]=$message;
  $state['chat_messages']=array_slice($state['chat_messages'],-CHAT_MESSAGE_LIMIT);
  $state['chat_revision']=(int)($state['chat_revision']??0)+1;
}

function chatPublicState(array $state,string $id,?string $seat): array {
  $messages=[];
  foreach(array_slice($state['chat_messages']??[],-CHAT_MESSAGE_LIMIT) as $message){
    $messages[]=array_intersect_key($message,array_flip(['id','seat','name','text','created_at']));
  }
  return ['messages'=>$messages,'can_send'=>chatCanSend($state,$id,$seat),
    'session_id'=>$state['chat_session_id']??'','session_started_at'=>$state['chat_session_started_at']??0,
    'revision'=>(int)($state['chat_revision']??0)];
}

function chatLogFilename(DateTimeImmutable $timestamp,?bool $windows=null): string {
  // One file per table and local calendar day keeps the archive readable while
  // avoiding a separate file for every minute in which somebody sends a message.
  return $timestamp->setTimezone(new DateTimeZone(CHAT_TIMEZONE))->format('Y-m-d').'.txt';
}

function chatStartAppend(string $directory,string $room,array $message): array {
  if(!preg_match('/^TABLE-[1-4]$/D',$room))throw new InvalidArgumentException('Invalid chat table');
  if(!is_dir($directory)&&!@mkdir($directory,0750,true)&&!is_dir($directory))throw new RuntimeException('Cannot create chat storage');
  $protection=$directory.'/.htaccess';
  if(!is_file($protection)&&@file_put_contents($protection,"Require all denied\n",LOCK_EX)===false)throw new RuntimeException('Cannot protect chat storage');
  $tableDirectory=$directory.'/'.$room;
  if(!is_dir($tableDirectory)&&!@mkdir($tableDirectory,0750,true)&&!is_dir($tableDirectory))throw new RuntimeException('Cannot create table chat storage');
  $timestamp=new DateTimeImmutable('@'.(int)$message['created_at']);
  $filename=$tableDirectory.'/'.chatLogFilename($timestamp);
  $handle=@fopen($filename,'c+b');
  if(!$handle)throw new RuntimeException('Cannot open chat log');
  if(!flock($handle,LOCK_EX)){fclose($handle);throw new RuntimeException('Cannot lock chat log');}
  if(fseek($handle,0,SEEK_END)!==0){flock($handle,LOCK_UN);fclose($handle);throw new RuntimeException('Cannot seek chat log');}
  $start=ftell($handle);
  $line='['.$timestamp->setTimezone(new DateTimeZone(CHAT_TIMEZONE))->format('Y-m-d H:i:s P').'] '.strtoupper($message['seat']).' | '.$message['name'].': '.$message['text']."\n";
  $transaction=['handle'=>$handle,'path'=>$filename,'start'=>$start];
  $written=0;
  while($written<strlen($line)){
    $count=@fwrite($handle,substr($line,$written));
    if($count===false||$count===0){chatFinishAppend($transaction,false);throw new RuntimeException('Cannot write chat log');}
    $written+=$count;
  }
  if(!@fflush($handle)){chatFinishAppend($transaction,false);throw new RuntimeException('Cannot save chat log');}
  return $transaction;
}

function chatFinishAppend(array &$transaction,bool $commit): void {
  if(!isset($transaction['handle'])||!is_resource($transaction['handle']))return;
  $handle=$transaction['handle'];
  if(!$commit){ftruncate($handle,(int)$transaction['start']);fflush($handle);}
  flock($handle,LOCK_UN);fclose($handle);unset($transaction['handle']);
}
