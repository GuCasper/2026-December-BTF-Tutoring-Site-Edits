<?php
declare(strict_types=1);
// Run: php -n tests/minibridge-chat.test.php. No HTTP handler or private config is loaded.
require_once __DIR__.'/../minibridge-chat-store.php';
require_once __DIR__.'/../minibridge-championship.php';
$source=file_get_contents(__DIR__.'/../minibridge-room-api.php');
$boundary=strpos($source,"\n\$room=strtoupper");
if($boundary===false)throw new RuntimeException('Cannot locate the room helper boundary');
eval(substr($source,5,$boundary-5));

function chatCheck(bool $condition,string $message): void {
  if(!$condition)throw new RuntimeException($message);
}
function chatReject(callable $operation,string $message): void {
  try{$operation();}catch(InvalidArgumentException $error){return;}
  throw new RuntimeException($message);
}

$now=(new DateTimeImmutable('2026-10-02T18:35:06Z'))->getTimestamp();
$state=['room'=>'TABLE-1','created_at'=>$now,'host_id'=>'human-n','host_seen_at'=>$now,
  'game'=>null,'start_at'=>null,'seats'=>array_fill_keys(SEATS,null)];
$state['seats']['north']=['id'=>'human-n','name'=>"Alice\r\nPretend message",'seen_at'=>$now];
$state['seats']['east']=['id'=>'robot-east','name'=>'Robot','robot'=>true,'seen_at'=>$now];
chatEnsureSession($state);$session=$state['chat_session_id'];
chatCheck(chatCanSend($state,'human-n','north'),'A seated human can chat');
foreach([['visitor',null],['human-n','east'],['robot-east','east'],['',null]] as [$id,$seat])
  chatCheck(!chatCanSend($state,$id,$seat),'Visitors, wrong identifiers, and robots cannot chat');
chatReject(fn()=>chatMakeMessage($state,'robot-east','east','Hello','request-1',$now),'Robot identifiers must be rejected by message creation');

foreach([str_repeat('桥',30),str_repeat('😀',30),str_repeat('桥',29).'😀'] as $name){
  chatCheck(chatDisplayName($name)===$name&&preg_match('//u',chatDisplayName($name))===1,'Chinese and emoji names retain 30 complete Unicode characters');
  chatCheck(json_encode(['name'=>chatDisplayName($name)])!==false,'Unicode names remain valid JSON');
}
chatCheck(chatDisplayName(str_repeat('桥',30).'😀')===str_repeat('桥',30),'Names longer than 30 characters truncate at a Unicode boundary');
chatCheck(chatDisplayName(" <b>张三</b>\r\n\t😀\u{2028} ")==='张三 😀','Display names strip HTML and flatten ordinary and Unicode whitespace');
foreach([''," \r\n\0",'<b></b>',"bad\xFF"] as $name)
  chatCheck(chatDisplayName($name)==='Player','Empty and invalid UTF-8 names fall back to Player');
$unicodeState=$state;$unicodeState['seats']['north']['name']=str_repeat('桥',30).'😀';
chatCheck(chatMakeMessage($unicodeState,'human-n','north','Hello','unicode-name',$now)['name']===str_repeat('桥',30),'Chat reuses the same Unicode-safe display name helper');

chatCheck(chatNormalizeText("  Hello\r\n\tthere\0!  ")==='Hello there!','Whitespace and control characters cannot forge extra log lines');
chatCheck(chatNormalizeText("Hello\u{2028}\u{2029}world\u{00A0}")==='Hello world','Unicode line and paragraph separators cannot forge visual log lines');
chatCheck(chatNormalizeText('<script>alert(1)</script>')==='<script>alert(1)</script>','Message text remains literal data for the textContent UI');
chatCheck(chatNormalizeText(str_repeat('桥',500))===str_repeat('桥',500),'The limit counts Unicode characters rather than bytes');
chatCheck(chatNormalizeText(str_repeat('😀',500))===str_repeat('😀',500),'Four-byte characters obey the same limit');
foreach([''," \r\n\t\0",str_repeat('a',501),str_repeat('桥',501),"invalid\xFF"] as $bad)
  chatReject(fn()=>chatNormalizeText($bad),'Invalid or oversized chat text must be rejected');
foreach(['../path','request with space',str_repeat('a',101),'short'] as $bad)
  chatReject(fn()=>chatNormalizeNonce($bad),'Invalid retry identifiers must be rejected');

$message=chatMakeMessage($state,'human-n','north',"Hello\r\nworld",'request-1',$now);
chatCheck($message['created_at']===$now,'API message timestamps are Unix seconds');
chatCheck($message['name']==='Alice Pretend message'&&$message['text']==='Hello world','Names and text have no embedded line breaks');
chatRemember($state,$message);$public=chatPublicState($state,'human-n','north');
chatCheck($public['can_send']&&$public['revision']===1&&$public['session_id']===$session,'The first message increments a stable chat revision');
chatCheck(array_keys($public['messages'][0])===['id','seat','name','text','created_at'],'Public messages contain only display fields');
chatCheck(chatFindRetry($state,'human-n','request-1')['id']===$message['id'],'A retry reuses the existing message');
chatCheck(chatFindRetry($state,'another-human','request-1')===null,'Retry identifiers are scoped to the sending human');
chatCheck(!chatPublicState($state,'visitor',null)['can_send'],'Spectators have a read-only conversation');
for($i=2;$i<=105;$i++)chatRemember($state,chatMakeMessage($state,'human-n','north','Message '.$i,'request-'.$i,$now+$i));
chatCheck(count($state['chat_messages'])===100&&$state['chat_revision']===105,'The display stays bounded while its revision remains monotonic');
chatCheck($state['chat_messages'][0]['text']==='Message 6','Only the most recent 100 messages remain in the response');
$before=$state['chat_messages'];newDeal($state);
chatCheck($state['chat_messages']===$before&&$state['chat_session_id']===$session,'Changing boards preserves the conversation');
$state['host_seen_at']=$now;$state['seats']['north']['seen_at']=$now;
releaseInactiveTable($state,$now+301);
chatCheck($state['chat_messages']===[]&&$state['chat_revision']===0&&$state['chat_session_id']!==$session,'Idle release starts a new empty chat lifecycle');

$summer=new DateTimeImmutable('2026-10-02T18:35:06Z');
$winter=new DateTimeImmutable('2026-12-02T18:35:06Z');
chatCheck(chatLogFilename($summer,false)==='2026-10-02.txt','Chat logs use the Toronto calendar date in summer');
chatCheck(chatLogFilename($winter,false)==='2026-12-02.txt','Chat logs use the Toronto calendar date in winter');
chatCheck(chatLogFilename($summer,true)==='2026-10-02.txt','Daily filenames are portable across Linux and Windows');

$temporary=rtrim(sys_get_temp_dir(),'/\\').DIRECTORY_SEPARATOR.'minibridge-chat-test-'.bin2hex(random_bytes(8));
try{
  $transaction=chatStartAppend($temporary,'TABLE-1',$message);$filename=$transaction['path'];
  $competing=fopen($filename,'c+b');
  chatCheck(!flock($competing,LOCK_EX|LOCK_NB),'The archive stays locked until the room save is committed');fclose($competing);
  chatFinishAppend($transaction,true);
  $saved=file_get_contents($filename);
  chatCheck($saved==="[2026-10-02 14:35:06 -04:00] NORTH | Alice Pretend message: Hello world\n",'TXT logs are human-readable, timestamped, and contain exactly one line per message');
  chatCheck(trim(file_get_contents($temporary.'/.htaccess'))==='Require all denied','New chat storage denies direct Apache access');
  $transaction=chatStartAppend($temporary,'TABLE-1',array_replace($message,['text'=>'A failed room save']));
  chatFinishAppend($transaction,false);
  chatCheck(file_get_contents($filename)===$saved,'A failed room save rolls the TXT append back');
  $transaction=chatStartAppend($temporary,'TABLE-1',array_replace($message,['text'=>'Second line']));chatFinishAppend($transaction,true);
  chatCheck(substr_count(file_get_contents($filename),"\n")===2,'Messages append to the same day without replacing earlier lines');
  $transaction=chatStartAppend($temporary,'TABLE-2',array_replace($message,['text'=>'Other table']));$other=$transaction['path'];chatFinishAppend($transaction,true);
  chatCheck(dirname($other)!==dirname($filename)&&strpos(file_get_contents($filename),'Other table')===false,'Each table has a separate log folder and conversation');
  $transaction=chatStartAppend($temporary,'TABLE-1',array_replace($message,['created_at'=>$now+60,'text'=>'Next minute']));$next=$transaction['path'];chatFinishAppend($transaction,true);
  chatCheck($next===$filename&&substr_count(file_get_contents($filename),"\n")===3,'Messages from a later minute append to the same daily TXT file');
  $transaction=chatStartAppend($temporary,'TABLE-1',array_replace($message,['created_at'=>$now+86400,'text'=>'Next day']));$nextDay=$transaction['path'];chatFinishAppend($transaction,true);
  chatCheck($nextDay!==$filename,'A new Toronto calendar day creates the next daily TXT file');
  foreach(['TABLE-5','../TABLE-1','TABLE-1/../../etc'] as $bad)
    chatReject(fn()=>chatStartAppend($temporary,$bad,$message),'Log paths cannot escape the four table folders');
}finally{
  // Only remove the absolute directory this test created under the system temp directory.
  $resolved=realpath($temporary);$tempRoot=realpath(sys_get_temp_dir());
  if($resolved!==false&&$tempRoot!==false&&strpos($resolved,$tempRoot.DIRECTORY_SEPARATOR.'minibridge-chat-test-')===0){
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $entry){if($entry->isDir())rmdir($entry->getPathname());else unlink($entry->getPathname());}
    rmdir($resolved);
  }
}
echo "MiniBridge chat helpers passed: permissions, Unicode text, retry identity, lifecycle, timezone, TXT append/rollback, locks, and table isolation.\n";
