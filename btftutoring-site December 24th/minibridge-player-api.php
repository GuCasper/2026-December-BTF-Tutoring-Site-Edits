<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__.'/minibridge-player-store.php';
require_once __DIR__.'/minibridge-play-store.php';
require_once __DIR__.'/minibridge-accounts.php';
minibridgeStartSession();

function playerResponse(array $data,int $code=200): never { http_response_code($code);echo json_encode($data,JSON_UNESCAPED_UNICODE);exit; }
function playerFail(string $message,int $code=400): never { playerResponse(['error'=>$message],$code); }
function requireAdmin(): array { $player=minibridgeCurrentPlayer();if(!$player||empty($player['admin']))playerFail('Admin login required.',403);return $player; }
function requireStaff(): array { $player=minibridgeCurrentPlayer();if(!$player||!in_array($player['role']??'player',['admin','coach'],true))playerFail('Coach or Admin login required.',403);return $player; }
function championshipRecordIndex(): array { static $index=null;if($index!==null)return $index;$raw=@file_get_contents(__DIR__.'/minibridge-championship-record-index.json');$decoded=is_string($raw)?json_decode($raw,true):null;return $index=is_array($decoded)?$decoded:[]; }
function recentTrainingRecords(array $records,int $days): array { $cutoff=(new DateTimeImmutable('now',new DateTimeZone('America/Toronto')))->modify('-'.$days.' days');return array_values(array_filter($records,function(array $record)use($cutoff){$date=DateTimeImmutable::createFromFormat('Y.m.d H:i:s',(string)$record['date'],new DateTimeZone('America/Toronto'));return $date!==false&&$date>=$cutoff;})); }
function trainingMetrics(array $records,int $days): array {
  $completed=array_values(array_filter($records,fn($record)=>!empty($record['completed'])));$made=array_values(array_filter($completed,fn($record)=>is_int($record['tricks'])&&is_int($record['target'])&&$record['tricks']>=$record['target']));$resultTotal=0;$resultCount=0;$bestMatches=0;$bestKnown=0;$strains=[];
  foreach($completed as $record){if(is_int($record['tricks'])&&is_int($record['target'])){$resultTotal+=$record['tricks']-$record['target'];$resultCount++;}if(preg_match('/^[1-7](NT|[SHDC])$/D',$record['contract'],$strain))$strains[$strain[1]]=($strains[$strain[1]]??0)+1;if(($record['best_contract']??'—')!=='—'){$bestKnown++;if(preg_match('/^[1-7](?:NT|[SHDC])/',$record['best_contract'],$best)&&str_starts_with($record['contract'],$best[0]))$bestMatches++;}}
  arsort($strains);$half=(int)ceil(count($completed)/2);$newer=array_slice($completed,0,$half);$older=array_slice($completed,$half);$rate=fn($set)=>count($set)?round(count(array_filter($set,fn($record)=>is_int($record['tricks'])&&is_int($record['target'])&&$record['tricks']>=$record['target']))/count($set)*100):null;
  return ['period_days'=>$days,'boards'=>count($records),'completed'=>count($completed),'made'=>count($made),'make_rate'=>count($completed)?round(count($made)/count($completed)*100):0,'average_result'=>$resultCount?round($resultTotal/$resultCount,1):0,'best_contract_known'=>$bestKnown,'best_contract_match_rate'=>$bestKnown?round($bestMatches/$bestKnown*100):null,'recent_half_make_rate'=>$rate($newer),'earlier_half_make_rate'=>$rate($older),'contracts_by_strain'=>$strains];
}
function fallbackTrainingAnalysis(array $metrics): array {
  if(!$metrics['boards'])return ['summary'=>'No Table 5 boards were found in this period. Play several boards before generating a training analysis.','strengths'=>[],'focus_areas'=>['There is not enough recent evidence to identify a reliable pattern.'],'recommendations'=>['Complete at least 5 Table 5 boards, then run the analysis again.']];
  $strengths=[];$focus=[];$recommendations=[];$rate=$metrics['make_rate'];$average=$metrics['average_result'];$match=$metrics['best_contract_match_rate'];
  if($rate>=70)$strengths[]="You made {$rate}% of completed contracts, showing consistent declarer control.";elseif($rate>=50)$strengths[]="You made {$rate}% of completed contracts and have a workable base to build on.";
  if($average>=0)$strengths[]='Your average result was '.$average.' tricks relative to contract.';if($match!==null&&$match>=60)$strengths[]="Your chosen contract matched the DDS level and strain on {$match}% of boards with available analysis.";
  if($rate<60)$focus[]='Contract completion is the main opportunity: plan losers and entries before playing to trick one.';if($average<0)$focus[]='The average contract finished '.abs($average).' tricks short, suggesting a need for safer line selection and timing.';if($match!==null&&$match<50)$focus[]='Your contract often differed from the DDS optimum; review combined fit, notrump stoppers and game-level requirements.';if(!$focus)$focus[]='The results are solid; focus next on choosing the highest-percentage line rather than relying on successful outcomes alone.';
  $recommendations[]='Before the opening lead, write a one-sentence plan: target tricks, immediate winners, losers and the dangerous opponent.';$recommendations[]='After every missed contract, replay the board and identify the first irreversible decision rather than only the final losing trick.';if($match!==null&&$match<70)$recommendations[]='Compare your contract with the DDS best contract and record whether the difference came from level, strain or declarer direction.';if($metrics['boards']<10)$recommendations[]='Build a sample of at least 10 recent boards before treating percentage changes as a trend.';
  $trend=$metrics['earlier_half_make_rate']!==null&&$metrics['recent_half_make_rate']!==null?' The newer half made '.$metrics['recent_half_make_rate'].'% versus '.$metrics['earlier_half_make_rate'].'% in the earlier half.':'';
  return ['summary'=>"Across {$metrics['boards']} boards in the last {$metrics['period_days']} days, you completed {$metrics['completed']} and made {$rate}% of completed contracts.".$trend,'strengths'=>$strengths,'focus_areas'=>$focus,'recommendations'=>$recommendations];
}
function openAiTrainingAnalysis(array $metrics,array $records): ?array {
  $local=[];$configFile=__DIR__.'/minibridge-config.php';if(is_file($configFile)){$loaded=require $configFile;if(is_array($loaded))$local=$loaded;}$key=trim((string)(getenv('OPENAI_API_KEY')?:($local['openai_api_key']??'')));if($key==='')return null;$model=trim((string)(getenv('OPENAI_ANALYSIS_MODEL')?:($local['openai_model']??'gpt-5-mini')));
  $boards=array_map(fn($record)=>['time'=>$record['date'],'board'=>$record['board'],'dds_best'=>$record['best_contract'],'contract'=>$record['contract'],'tricks'=>$record['tricks'],'target'=>$record['target'],'result'=>$record['outcome']],array_slice($records,0,30));
  $schema=['type'=>'object','additionalProperties'=>false,'properties'=>['summary'=>['type'=>'string'],'strengths'=>['type'=>'array','items'=>['type'=>'string']],'focus_areas'=>['type'=>'array','items'=>['type'=>'string']],'recommendations'=>['type'=>'array','items'=>['type'=>'string']]],'required'=>['summary','strengths','focus_areas','recommendations']];
  $payload=json_encode(['model'=>$model,'store'=>false,'instructions'=>'You are a MiniBridge declarer-play coach. Analyze only the supplied evidence. Be concise, specific, encouraging, and never invent card-play details that are not present. Focus on contract choice, completion, trick results, trend, and practical next training steps. Write in English.','input'=>json_encode(['metrics'=>$metrics,'recent_boards'=>$boards],JSON_UNESCAPED_SLASHES),'text'=>['format'=>['type'=>'json_schema','name'=>'declarer_training_analysis','strict'=>true,'schema'=>$schema]]],JSON_UNESCAPED_SLASHES);if($payload===false)return null;
  $headers=['Content-Type: application/json','Authorization: Bearer '.$key];$raw=false;$status=0;if(function_exists('curl_init')){$ch=curl_init('https://api.openai.com/v1/responses');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>35,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);$raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);}else{$context=stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",$headers),'content'=>$payload,'timeout'=>35,'ignore_errors'=>true]]);$raw=@file_get_contents('https://api.openai.com/v1/responses',false,$context);if(isset($http_response_header[0])&&preg_match('/\s(\d{3})\s/',$http_response_header[0],$match))$status=(int)$match[1];}
  if($status!==200||!is_string($raw))return null;$response=json_decode($raw,true);$text='';foreach(($response['output']??[]) as $item)foreach(($item['content']??[]) as $content)if(($content['type']??'')==='output_text')$text.=(string)($content['text']??'');$analysis=json_decode($text,true);return is_array($analysis)&&isset($analysis['summary'],$analysis['strengths'],$analysis['focus_areas'],$analysis['recommendations'])?$analysis:null;
}
function playerStats(): array {
  $stats=[];$root=__DIR__.'/minibridge-play-records';
  $iterator=minibridgePlayRecordFiles($root);
  foreach($iterator as $file){if(!$file->isFile()||strtolower($file->getExtension())!=='pbn')continue;$content=@file_get_contents($file->getPathname());if(!is_string($content))continue;
    foreach(minibridgeRecordPlayerCodes(minibridgeRecordTags($content)) as $code){
    $stats[$code]=$stats[$code]??['boards'=>0,'completed'=>0,'made'=>0,'last_played'=>null];$stats[$code]['boards']++;
    if(preg_match('/^\[MiniBridgePhase "complete"\]/m',$content)){$stats[$code]['completed']++;if(preg_match('/^\[Result "(\d+)"\]/m',$content,$result)&&preg_match('/^\[Contract "(\d)[A-Z]+"\]/m',$content,$contract)&&((int)$result[1]>=((int)$contract[1]+6)))$stats[$code]['made']++;}
    if(preg_match('/^\[Date "([^"]+)"\]/m',$content,$date)&&preg_match('/^\[Time "([^" ]+)/m',$content,$time)){$played=$date[1].' '.$time[1];if(!$stats[$code]['last_played']||$played>$stats[$code]['last_played'])$stats[$code]['last_played']=$played;}
    }
  }
  return $stats;
}
function playerRecords(string $playerCode): array {
  $records=[];$root=__DIR__.'/minibridge-play-records';
  $iterator=minibridgePlayRecordFiles($root);
  foreach($iterator as $file){if(!$file->isFile()||strtolower($file->getExtension())!=='pbn'||$file->getSize()>1000000)continue;$content=@file_get_contents($file->getPathname());if(!is_string($content))continue;
    $tags=[];preg_match_all('/^\[([A-Za-z][A-Za-z0-9_]*)\s+"((?:\\\\.|[^"\\\\])*)"\]\s*$/m',$content,$matches,PREG_SET_ORDER);foreach($matches as $match)$tags[$match[1]]=str_replace(['\\"','\\\\'],['"','\\'],$match[2]);
    if(!in_array($playerCode,minibridgeRecordPlayerCodes($tags),true))continue;$contract=$tags['Contract']??'';$level=preg_match('/^([1-7])(?:NT|[SHDC])$/D',$contract,$levelMatch)?(int)$levelMatch[1]:0;$result=preg_match('/^(?:[0-9]|1[0-3])$/D',$tags['Result']??'')?(int)$tags['Result']:null;$completed=($tags['MiniBridgePhase']??'')==='complete';$target=$level?$level+6:null;$made=$completed&&$result!==null&&$target!==null?$result-$target:null;$source=championshipRecordIndex()[hash('sha256',(string)($tags['Deal']??''))]??[];$championshipBoard=trim($tags['MiniBridgeChampionshipBoard']??'')?:($source['board']??'');$bestContract=trim($tags['MiniBridgeBestContract']??'')?:($source['best_contract']??'');
    preg_match_all('/\b[SHDC][2-9TJQKA]\b/',$tags['MiniBridgeCards']??'',$played);$time=trim(($tags['Date']??'').' '.substr($tags['Time']??'',0,8));
    $records[]=['id'=>hash('sha256',$file->getPathname()),'date'=>$time?:'—','board'=>$championshipBoard?:($tags['Board']??'—'),'table'=>$tags['MiniBridgeTable']??'—','practice_board'=>$tags['Board']??'—','deal'=>$tags['Deal']??'','dealer'=>$tags['Dealer']??'N','vulnerability'=>$tags['Vulnerable']??'None','declarer'=>$tags['Declarer']??'—','best_contract'=>$bestContract?:'—','contract'=>$contract?:'—','tricks'=>$result,'target'=>$target,'outcome'=>$made===null?($completed?'No result':'Incomplete'):($made===0?'Made':($made>0?'Made +'.$made:'Down '.abs($made))),'completed'=>$completed,'cards_played'=>count($played[0]),'opening_lead'=>$played[0][0]??'—'];
  }
  usort($records,fn($a,$b)=>strcmp($b['date'],$a['date']));$completed=array_values(array_filter($records,fn($record)=>$record['completed']));$made=count(array_filter($completed,fn($record)=>is_int($record['tricks'])&&is_int($record['target'])&&$record['tricks']>=$record['target']));$strains=[];$trickTotal=0;$trickCount=0;
  foreach($completed as $record){if(preg_match('/^[1-7](NT|[SHDC])$/D',$record['contract'],$strain))$strains[$strain[1]]=($strains[$strain[1]]??0)+1;if(is_int($record['tricks'])){$trickTotal+=$record['tricks'];$trickCount++;}}
  arsort($strains);$report=['boards'=>count($records),'completed'=>count($completed),'made'=>$made,'incomplete'=>count($records)-count($completed),'make_rate'=>count($completed)?round($made/count($completed)*100):0,'average_tricks'=>$trickCount?round($trickTotal/$trickCount,1):0,'contracts_by_strain'=>$strains];return ['records'=>array_slice($records,0,200),'report'=>$report];
}

$action=(string)($_POST['action']??$_GET['action']??'me');
// These routes also serve older quiz links. All quiz logic lives in the shared files.
if($action==='daily_quiz'){
  header('Content-Type: text/html; charset=utf-8');
  require __DIR__.'/mistakes-quiz.php';exit;
}
if($action==='daily_state'){require __DIR__.'/quiz-state.php';exit;}
if($action==='daily_worker'){
  if(!minibridgeCurrentPlayer())playerFail('Sign in to start the quiz.',401);
  session_write_close();
  header('Content-Type: text/javascript; charset=utf-8');
  readfile(__DIR__.'/quiz-worker.mjs');exit;
}
try{
  if($action==='practice_page')practicePage();
  if($action!=='me' && (($_SERVER['REQUEST_METHOD']??'')!=='POST'||($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')==='cross-site'))playerFail('Please reload the practice page.',403);
  if($action==='signup'||$action==='setup')accountCreate($action==='setup');
  if($action==='login'){
    $player=accountCredentials(trim((string)($_POST['username']??$_POST['code']??'')),(string)($_POST['password']??''));
    $code=$player['code'];
    if(accountNeedsSetup($player))playerResponse(['setup_required'=>true,'admin_setup'=>minibridgePlayerRole($player)==='admin','username'=>$player['username']??$code]);
    $tableToken=null;$room=(string)($_POST['room']??'');
    if($room!==''&&(minibridgePlayerRole($player)!=='admin'||$room==='TABLE-9'))$tableToken=minibridgeClaimTableLogin($code,$room,(string)($_POST['player_id']??''),(string)($_POST['table_token']??''));
    session_regenerate_id(true);$_SESSION['btf_auth']=$player['password_hash'];$_SESSION['minibridge_player_code']=$code;playerResponse(['player'=>minibridgePublicPlayer($player),'table_token'=>$tableToken]);
  }
  if($action==='enter_table'||$action==='release_table'){
    $viewer=minibridgeCurrentPlayer();
    if(!$viewer)playerFail('Please sign in to Bridge Practice.',401);
    $room=(string)($_POST['room']??'');$id=(string)($_POST['player_id']??'');
    $token=(string)($_POST['table_token']??'');$code=$viewer['code'];
    if($action==='enter_table'){
      if($viewer['role']==='admin'&&$room!=='TABLE-9')playerFail('Use a player or coach account to play at this table.',403);
      $token=minibridgeClaimTableLogin($code,$room,$id,$token);
      playerResponse(['player'=>$viewer,'table_token'=>$token]);
    }
    if($room!=='TABLE-9')playerFail('Exit using the table controls.',400);
    $lock=minibridgeOpenTableLogins($code);
    if(minibridgeValidTableLogin($lock['entries'][$code]??[],$room,$id,$token))unset($lock['entries'][$code]);
    minibridgeCloseTableLogins($lock);playerResponse(['ok'=>true]);
  }
  if($action==='logout'){
    $code=$_SESSION['minibridge_player_code']??'';
    if($code){$lock=minibridgeOpenTableLogins($code);$entry=$lock['entries'][$code]??[];
      if(isset($_POST['room']))minibridgeCheckTableLogin($lock,$code,(string)$_POST['room'],(string)($_POST['player_id']??''),(string)($_POST['table_token']??''));
      unset($lock['entries'][$code]);minibridgeCloseTableLogins($lock);
    }
    unset($_SESSION['btf_auth'],$_SESSION['minibridge_player_code']);session_regenerate_id(true);playerResponse(['ok'=>true]);
  }
  if($action==='table_heartbeat'){
    $player=minibridgeCurrentPlayer();if(!$player)playerFail('Please log in to this table again.',401);
    $lock=minibridgeOpenTableLogins($player['code']);minibridgeCheckTableLogin($lock,$player['code'],(string)($_POST['room']??''),(string)($_POST['player_id']??''),(string)($_POST['table_token']??''));minibridgeCloseTableLogins($lock);playerResponse(['ok'=>true]);
  }
  if($action==='me')playerResponse(['player'=>minibridgeCurrentPlayer()]);
  if($action==='profile'){
    $player=minibridgeCurrentPlayer();if(!$player)playerFail('Player login required.',403);$stats=playerStats();$player['stats']=$stats[$player['code']]??['boards'=>0,'completed'=>0,'made'=>0,'last_played'=>null];$history=playerRecords($player['code']);$player['recent_boards']=array_slice($history['records'],0,10);
    $base=minibridgePlayerDirectory().'/retry-'.hash('sha256',$player['code']);
    foreach($player['recent_boards'] as &$item){
      $path=$base.'-'.$item['id'].'.json';
      if(is_file($path))$item['retry']=json_decode((string)file_get_contents($path),true);
    }
    unset($item);playerResponse(['player'=>$player]);
  }
  if($action==='change_password'){
    $player=minibridgeCurrentPlayer();if(!$player)playerFail('Player login required.',403);$current=(string)($_POST['current_password']??'');$new=(string)($_POST['new_password']??'');$confirm=(string)($_POST['confirm_password']??'');
    if(strlen($new)<10||strlen($new)>72)playerFail('New password must be 10–72 bytes.');if($new!==$confirm)playerFail('New passwords do not match.');
    $changedHash=minibridgeWithPlayers(function(array &$data)use($player,$current,$new){$stored=$data['players'][$player['code']]??null;if(!$stored||!password_verify($current,(string)$stored['password_hash']))throw new InvalidArgumentException('Current password is incorrect.');$data['players'][$player['code']]['password_hash']=password_hash($new,PASSWORD_DEFAULT);$data['players'][$player['code']]['password_changed_at']=gmdate('c');return $data['players'][$player['code']]['password_hash'];},true);
    $_SESSION['btf_auth']=$changedHash;
    session_regenerate_id(true);playerResponse(['ok'=>true]);
  }
  if($action==='list'){
    requireStaff();$stats=playerStats();$players=minibridgeWithPlayers(function(array $data)use($stats){$out=[];foreach($data['players'] as $player)if(minibridgePlayerRole($player)!=='admin'){$public=minibridgePublicPlayer($player);$public['stats']=$stats[$player['code']]??['boards'=>0,'completed'=>0,'made'=>0,'last_played'=>null];$out[]=$public;}usort($out,fn($a,$b)=>strcmp($a['code'],$b['code']));return $out;});playerResponse(['players'=>$players]);
  }
  if($action==='records'){
    requireStaff();$code=minibridgeNormalizeCode((string)($_POST['code']??''));if(!preg_match('/^[A-Z0-9_-]{1,20}$/D',$code)||$code==='Admin')playerFail('Choose a valid player.');$payload=playerRecords($code);playerResponse(['code'=>$code,'records'=>$payload['records'],'report'=>$payload['report']]);
  }
  if($action==='analysis'){
    $viewer=minibridgeCurrentPlayer();if(!$viewer)playerFail('Player login required.',403);$days=(int)($_POST['days']??30);if(!in_array($days,[7,30,90],true))playerFail('Choose 7, 30 or 90 days.');$role=$viewer['role']??'player';$code=$role==='player'?$viewer['code']:minibridgeNormalizeCode((string)($_POST['code']??$viewer['code']));if(!preg_match('/^[A-Z0-9_-]{1,20}$/D',$code)||$code==='Admin')playerFail('Choose a valid player.');$all=array_values(array_filter(playerRecords($code)['records'],fn($record)=>($record['table']??'')==='TABLE-5'));$records=recentTrainingRecords($all,$days);$metrics=trainingMetrics($records,$days);$analysis=openAiTrainingAnalysis($metrics,$records);$engine=$analysis?'ai':'statistical';$analysis=$analysis??fallbackTrainingAnalysis($metrics);playerResponse(['code'=>$code,'days'=>$days,'engine'=>$engine,'metrics'=>$metrics,'analysis'=>$analysis]);
  }
  if(in_array($action,['save','create'],true)){
    requireAdmin();
    $creating=$action==='create';
    $input=trim((string)($_POST['code']??''));
    $role=(string)($_POST['role']??'player');
    $password=(string)($_POST['password']??'');
    if(!in_array($role,['coach','player'],true))playerFail('Choose Coach or Player.');
    if(($creating||$password!=='')&&(strlen($password)<10||strlen($password)>72))playerFail('Use a password of 10–72 bytes.');
    minibridgeWithPlayers(function(&$data)use($input,$password,$role,$creating){
      $players=&$data['players'];
      if($creating){
        accountCheckName($players,$input);
        $code=accountNewCode($players);
        $players[$code]=['code'=>$code,'username'=>$input,'created_at'=>gmdate('c')];
      }else{
        $code=minibridgeNormalizeCode($input);
        if(!isset($players[$code])||minibridgePlayerRole($players[$code])==='admin')throw new InvalidArgumentException('Choose a player or coach.');
      }
      $players[$code]['role']=$role;
      $players[$code]['active']=($_POST['active']??'1')==='1';
      if($password!==''){
        $players[$code]['password_hash']=password_hash($password,PASSWORD_DEFAULT);
        $players[$code]['password_changed_at']=gmdate('c');
      }
    },true);
    playerResponse(['ok'=>true]);
  }
  playerFail('Unsupported action.',404);
}catch(MiniBridgeTableLoginException $error){playerFail($error->getMessage(),$error->getCode());}catch(InvalidArgumentException $error){playerFail($error->getMessage());}catch(Throwable $error){playerFail('Player service is unavailable. Please try again.',500);}

function practicePage(): never {
 header('Content-Type: text/html; charset=utf-8');
 header('Cache-Control: private, no-store, max-age=0');
 header('X-Robots-Tag: noindex, nofollow');
 $btfUser=minibridgeCurrentPlayer();
 session_write_close();
 if(!$btfUser){?><!doctype html><!--BTF-HTML-v2-->
<html lang="en"><head><script>
function practiceClock(value,split=false){
 const match=/^(\d{4})[.-](\d\d)[.-](\d\d)[ T](\d{1,2}):(\d\d)/.exec(value||'');
 if(!match)return value||'—';
 const [,y,m,d,h,min]=match;
 return (+h%12||12)+':'+min+(+h<12?' AM':' PM')+(split?'\n':' · ')+y+'-'+m+'-'+d;
}
</script><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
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
<?php exit;}
 switch($_GET['page']??''){
case 'minibridge-replay':?><!doctype html><!--BTF-HTML-v2-->
<html lang="en">
<head><script>
function practiceClock(value,split=false){
 const match=/^(\d{4})[.-](\d\d)[.-](\d\d)[ T](\d{1,2}):(\d\d)/.exec(value||'');
 if(!match)return value||'—';
 const [,y,m,d,h,min]=match;
 return (+h%12||12)+':'+min+(+h<12?' AM':' PM')+(split?'\n':' · ')+y+'-'+m+'-'+d;
}
</script>
<script>(()=>{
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
  location.replace('bridge-practice.html');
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
  p.textContent=e.message;a.href='bridge-practice.html#practice-options';a.textContent='Back to practice';
  retry.textContent='Retry';retry.onclick=refresh;retry.style.cssText='padding:12px 18px;background:#ffce35;border:0;border-radius:8px;margin-right:16px;cursor:pointer';
  box.append(p,retry,a);document.body.replaceChildren(box);
 }
 window.practiceSession={send,claim,logout,refresh,problem};
 document.addEventListener('DOMContentLoaded',()=>{
  document.querySelectorAll('[data-practice-logout]').forEach(btn=>btn.onclick=()=>logout().catch(problem));
 });
})();
</script>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Table 9 · PBN Play Replay | Bridge the Future Tutoring</title>
  <meta name="description" content="Import a completed MiniBridge PBN file at Table 9 and replay all 52 cards one step at a time.">
  <meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1">
  <link rel="canonical" href="https://btftutoring.ca/minibridge-replay.html"><link rel="sitemap" type="application/xml" href="https://btftutoring.ca/sitemap.xml">
  <link rel="alternate" type="text/plain" href="https://btftutoring.ca/llms.txt" title="Site facts and public page directory"><link rel="alternate" type="text/plain" href="https://btftutoring.ca/llms-full.txt" title="Detailed site reference">
  <meta property="og:title" content="Table 9 · PBN Play Replay | Bridge the Future Tutoring"><meta property="og:description" content="Import a completed MiniBridge PBN file and replay every card step by step."><meta property="og:type" content="website"><meta property="og:site_name" content="Bridge the Future Tutoring"><meta property="og:url" content="https://btftutoring.ca/minibridge-replay.html"><meta property="og:locale" content="en_CA"><meta property="og:image" content="https://btftutoring.ca/bridge-the-future-logo.jpg"><meta property="og:image:alt" content="Bridge the Future Tutoring logo">
  <meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="Table 9 · PBN Play Replay | Bridge the Future Tutoring"><meta name="twitter:description" content="Import a completed MiniBridge PBN file and replay every card step by step."><meta name="twitter:image" content="https://btftutoring.ca/bridge-the-future-logo.jpg"><meta name="twitter:image:alt" content="Bridge the Future Tutoring logo">
  <script type="application/ld+json">{"@context":"https://schema.org","@type":"WebApplication","name":"Table 9 PBN Play Replay","url":"https://btftutoring.ca/minibridge-replay.html","applicationCategory":"GameApplication","operatingSystem":"Web browser","description":"Import a completed MiniBridge PBN file and replay all 52 cards one step at a time."}</script>
  <link rel="stylesheet" href="styles-nabc-layout-fix.css?v=20260929-practice-table">
  <style>
    body{margin:0;background:#dbe1dc;color:#071a3c}.replay-header{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:12px 24px;color:#fff;background:#071a3c}.replay-header img{width:130px;filter:brightness(0) invert(1)}.replay-header h1{margin:0;font:800 1.1rem/1.2 sans-serif}.replay-header span{color:#b9c6d9;font-size:.8rem}.replay-layout{display:grid;grid-template-columns:minmax(650px,1fr) 300px;gap:16px;padding:16px}.replay-table{position:relative;min-height:720px;overflow:hidden;border-radius:18px;background:radial-gradient(circle at center,#168351 0,#09613d 58%,#06452f 100%);box-shadow:0 18px 55px rgba(5,27,22,.28)}.replay-table:before{content:"";position:absolute;inset:19% 21%;border:2px solid rgba(255,255,255,.18);border-radius:45%/34%;background:rgba(4,62,39,.35)}.replay-hand{position:absolute;z-index:2;padding:10px;border-radius:10px;color:#fff;background:rgba(3,32,27,.8)}.replay-hand h2{margin:0 0 6px;text-align:center;font-size:.78rem}.replay-hand ul{display:flex;gap:5px;min-height:28px;margin:0;padding:0;list-style:none;flex-wrap:wrap;justify-content:center}.replay-hand li,.trick-card{min-width:27px;padding:5px 4px;border-radius:5px;color:#111;background:#fff;text-align:center;font:700 .8rem Georgia,serif;box-shadow:0 2px 5px rgba(0,0,0,.25)}.replay-hand li.red,.trick-card.red{color:#bd1f2d}.replay-north{top:18px;left:18%;right:18%}.replay-south{bottom:18px;left:18%;right:18%}.replay-west{top:25%;bottom:25%;left:18px;width:145px}.replay-east{top:25%;right:18px;bottom:25%;width:145px}.replay-west ul,.replay-east ul{display:grid;grid-template-columns:repeat(4,1fr)}.trick-card{position:absolute;z-index:4;width:43px;height:60px;display:grid;place-items:center;font-size:1rem}.trick-north{top:38%;left:48%}.trick-east{top:47%;left:55%}.trick-south{top:56%;left:48%}.trick-west{top:47%;left:41%}.empty-note{position:absolute;inset:0;display:grid;place-items:center;padding:30px;color:#fff;text-align:center;font-size:1.1rem;font-weight:750}.side{display:flex;flex-direction:column;gap:14px}.panel{padding:18px;border:1px solid #c9d1cc;border-radius:14px;background:#fff}.panel h2{margin:0 0 12px}.file-label{display:block;padding:13px;border:2px dashed #8ca198;border-radius:9px;text-align:center;font-weight:800;cursor:pointer}.file-label input{display:block;width:100%;margin-top:10px}.upload-button{width:100%;min-height:46px;margin-top:10px}.meta{display:grid;grid-template-columns:1fr 1fr;gap:8px}.meta div{padding:9px;border-radius:8px;background:#eef2ef}.meta span{display:block;color:#65716d;font-size:.7rem;text-transform:uppercase}.controls{display:grid;grid-template-columns:1fr 1fr;gap:8px}.controls button{min-height:46px}.controls .wide{grid-column:1/-1}.status{min-height:44px;margin:10px 0 0;color:#376b59;font-weight:700}.back-link{padding:10px 13px;border:1px solid #8695aa;border-radius:8px;color:#fff;font-weight:800}@media(max-width:950px){.replay-layout{grid-template-columns:1fr}.replay-table{min-height:680px}}@media(max-width:700px){.replay-layout{padding:8px}.replay-table{min-height:600px}.replay-west,.replay-east{width:105px}.replay-hand li{font-size:.7rem;min-width:23px}.replay-north,.replay-south{left:20%;right:20%}}
  </style>
  <style>
    .empty-note[hidden]{display:none}
    .replay-hand{padding:30px 8px 8px 38px;background:rgba(3,32,27,.78);box-shadow:0 8px 22px rgba(0,0,0,.22)}
    .replay-hand h2{position:absolute;top:7px;left:0;width:100%;color:#fff;font-size:.74rem;letter-spacing:.02em;text-transform:uppercase}
    .replay-hand ul{display:flex;min-height:82px;flex-wrap:nowrap;gap:0;justify-content:center}
    .replay-hand li{position:relative;flex:0 0 58px;width:58px;height:82px;margin-left:-28px;padding:0;border-radius:7px;font-size:1rem;box-shadow:0 3px 8px rgba(0,0,0,.3)}
    .replay-hand li:first-child{margin-left:0}
    .replay-north{top:96px;left:50%;right:auto;width:min(690px,70%);transform:translateX(-50%)}
    .replay-south{right:50%;bottom:10px;left:auto;width:min(690px,70%);transform:translateX(50%)}
    .replay-west,.replay-east{top:145px;bottom:105px;width:78px;padding:42px 7px 7px}
    .replay-west{left:205px}.replay-east{right:205px}
    .replay-west ul,.replay-east ul{display:flex;min-height:0;flex-direction:column;align-items:center;justify-content:flex-start}
    .replay-west li,.replay-east li{flex:0 0 82px;min-height:82px;width:58px;height:82px;margin:-58px 0 0}
    .replay-west li:first-child,.replay-east li:first-child{margin-top:0}
    .card-corner{position:absolute;display:flex;flex-direction:column;align-items:center;line-height:.9;font-family:Georgia,serif;font-size:.95rem;font-weight:700}.card-corner.top{top:6px;left:6px}.card-corner.bottom{right:6px;bottom:6px;transform:rotate(180deg)}.card-suit{font-size:.9em}
    .trick-card{width:56px;height:76px;padding:0;border-radius:7px;font-size:1rem;box-shadow:0 5px 12px rgba(0,0,0,.3)}
    .trick-north{top:34%;left:48%;transform:rotate(-3deg)}.trick-east{top:43%;left:54%;transform:rotate(4deg)}.trick-south{top:51%;left:48%;transform:rotate(2deg)}.trick-west{top:43%;left:42%;transform:rotate(-5deg)}
    @media(max-width:1100px){.replay-west{left:150px}.replay-east{right:150px}.replay-north,.replay-south{width:min(610px,72%)}}
  </style>
  <style>
    @media(min-width:951px){html,body{height:100%;overflow:hidden}.replay-layout{height:calc(100dvh - 84px);min-height:0;box-sizing:border-box}.replay-table{height:100%;min-height:0}.side{min-height:0;gap:10px}.panel{padding:12px}.panel h2{margin:0 0 8px;font-family:inherit;font-size:1.15rem;line-height:1.2}.file-label{padding:9px}.file-label input{margin-top:7px}.upload-button{min-height:40px;margin-top:7px}.status{min-height:32px;margin:7px 0 0;font-size:.82rem}.controls button{min-height:40px}.replay-header{height:84px;box-sizing:border-box}}
    .replay-score{position:absolute;top:16px;left:16px;z-index:6;min-width:190px;padding:11px 13px;border-radius:10px;color:#fff;background:rgba(3,32,27,.9);box-shadow:0 8px 20px rgba(0,0,0,.2)}.replay-score strong{display:block;margin-bottom:8px}.replay-score-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:5px}.replay-score-grid span{padding:5px 8px;border-radius:5px;background:rgba(255,255,255,.1);text-align:center;font-size:.76rem}.replay-score-grid b{display:block;font-size:1rem}
    .replay-hand li{flex-basis:64px;width:64px;height:90px;margin-left:-32px}.replay-hand ul{min-height:90px}.replay-west li,.replay-east li{flex-basis:90px;min-height:90px;width:64px;height:90px;margin:-58px 0 0}.replay-west,.replay-east{width:84px}.card-corner{font-size:1.05rem}
    .replay-west,.replay-east{top:230px;bottom:130px;width:30%;padding:28px 8px 8px;box-sizing:border-box;background:transparent;box-shadow:none}.replay-west{left:10px}.replay-east{right:10px}
    .replay-west ul,.replay-east ul{display:flex;flex-direction:column;gap:4px;align-items:stretch;justify-content:flex-start;width:100%}
    .replay-west li.side-suit-column,.replay-east li.side-suit-column{display:flex;position:relative;flex:none;width:100%;height:90px;min-height:90px;margin:0;padding:0;border-radius:0;background:transparent;box-shadow:none;flex-direction:row;align-items:center;justify-content:flex-start}
    .replay-east li.side-suit-column{justify-content:flex-start}
    .side-suit-label{position:absolute;top:2px;left:0;width:100%;color:#fff;text-align:center;font:bold .8rem/1 Georgia,serif}.side-suit-label.red{color:#ff9ca6}
    .replay-side-card{display:block;position:relative;flex:0 0 70.4px;width:70.4px;height:99px;margin:0 0 0 -39.6px;border-radius:7px;color:#111;background:#fff;box-shadow:0 3px 8px rgba(0,0,0,.3)}.side-suit-label+.replay-side-card{margin-left:0}.replay-side-card.red{color:#bd1f2d}.side-suit-label{display:none}
    .replay-north,.replay-south{width:calc(100% - 36px);box-sizing:border-box;background:transparent;box-shadow:none}.replay-north{top:130px}.replay-south{bottom:10px}
    .replay-hand li:not(.side-suit-column),.trick-card{box-sizing:border-box;width:70.4px;height:99px;flex-basis:70.4px}.replay-hand li:not(.side-suit-column){margin-left:-35.2px}.replay-hand li:not(.side-suit-column):first-child{margin-left:0}.replay-hand ul{min-height:99px}
    .replay-west li.side-suit-column,.replay-east li.side-suit-column{height:99px;min-height:99px}
    .replay-north{top:12px;padding-top:26px}.replay-north h2,.replay-south h2{left:0;text-align:center}.replay-north ul,.replay-south ul{margin-left:0;justify-content:center}
    .replay-table:before{inset:var(--oval-top,160px) 32% var(--oval-bottom,145px)}.replay-west,.replay-east{top:160px;bottom:125px;padding-top:26px}.card-corner{font-size:1.2705rem}.replay-west{transform:translateX(var(--west-offset,0px))}.replay-east{transform:translateX(var(--east-offset,0px))}
  </style>
  <style>
    .source-tabs{display:flex;gap:6px;margin-bottom:10px}.source-tabs button{flex:1;padding:7px;border:1px solid #b9c7c0;border-radius:6px;background:#eef2ef;color:#071a3c;font-weight:800}.source-tabs button[aria-pressed=true]{background:#ffcc16}.history-times{display:grid;grid-template-columns:1fr;gap:4px;margin-top:5px}#history-filters label{display:block;font-size:.72rem;color:#52675e}#history-filters input,#history-filters select{display:block;box-sizing:border-box;width:100%;min-width:0;padding:4px;border:1px solid #bacac1;border-radius:4px;font:inherit;color:#071a3c}.history-search,.history-pagination{display:flex;align-items:center;justify-content:space-between;gap:6px;margin:5px 0}.history-search small{font-size:.67rem}.history-search button,.history-pagination button{padding:3px 9px;border:1px solid #b9c7c0;border-radius:4px;background:#eef2ef}#history-records{display:block;width:100%;height:66px;font-size:.72rem;border:1px solid #bacac1;border-radius:4px}#history-count{font-size:.7rem}#history-replay{width:100%;min-height:32px;padding:5px;font-size:.8rem}#history-status{margin:4px 0 0;font-size:.75rem;color:#376b59}.source-panel [hidden]{display:none}#history-panel h2{margin-bottom:4px}@media(min-width:951px){.side{gap:8px}.source-panel{flex-shrink:0}.meta div{padding:6px}.controls button{min-height:34px}.side>.panel{padding:10px}}@media(min-width:951px) and (max-height:800px){.source-tabs{margin-bottom:5px}.history-times{grid-template-columns:1fr 1fr}#history-records{height:52px}.meta div{padding:4px}.side .status{min-height:16px;margin-top:4px}.controls{gap:5px}}
  </style>
  <style>
    @media(min-width:951px){.controls button{height:38px;min-height:38px;padding:4px 8px;font-size:.82rem;line-height:1.2}.side .status{min-height:0}.history-times{grid-template-columns:1fr 1fr}#history-filters input{font-size:.66rem}#history-status{overflow-wrap:anywhere}.history-pagination{margin:4px 0}}
    @media(min-width:951px) and (max-height:800px){.side{gap:6px}.side>.panel{padding:8px}.controls button{height:32px;min-height:32px}.meta span{font-size:.62rem}.meta b{font-size:.82rem}.source-tabs button{padding:4px}#history-status{font-size:.65rem}.history-search{margin:3px 0}#history-panel h2{font-size:1rem}.side .status{font-size:.72rem}.meta{gap:5px}}
  </style>
  <style>.history-times{grid-template-columns:repeat(2,minmax(0,1fr))}.history-times label{min-width:0}.history-times input{max-width:100%}@media(max-width:950px){.history-times{grid-template-columns:1fr}}</style>
  <style>.history-quick{display:flex;gap:6px;margin:4px 0}.history-quick button{flex:1;border:1px solid #b9c7c0;border-radius:4px;background:#eef2ef;padding:3px 8px;font-size:.72rem;color:#071a3c;font-weight:700}@media(min-width:951px) and (max-height:800px){.history-quick{margin:2px 0}.history-quick button{padding:1px 6px}}</style>
  <style>.header-actions{display:flex;align-items:center;justify-content:flex-end;gap:9px}.header-actions strong{max-width:220px;color:#fff;font-size:.78rem;text-align:right}.header-actions button{min-height:38px;padding:6px 11px;border:1px solid rgba(255,255,255,.55);border-radius:7px;background:transparent;color:#fff;font-weight:800;cursor:pointer}.replay-login-dialog{width:min(430px,calc(100vw - 32px));box-sizing:border-box;padding:24px;border:1px solid #b9c7c0;border-radius:14px;color:#071a3c;box-shadow:0 24px 70px rgba(7,26,60,.35)}.replay-login-dialog::backdrop{background:rgba(7,26,60,.6)}.replay-login-dialog h2{margin:0 0 8px}.replay-login{display:grid;gap:10px}.replay-login label{display:grid;gap:5px;font-weight:800}.replay-login input{box-sizing:border-box;width:100%;min-height:42px;padding:7px 9px;border:1px solid #aab8b1;border-radius:6px;font:inherit}.replay-login-actions{display:flex;gap:8px}.replay-login-actions button{flex:1;min-height:40px;padding:6px 10px;border:0;border-radius:6px;background:#ffcc16;color:#071a3c;font-weight:800}.replay-login-actions .secondary{background:#eef2ef}.replay-login-status{min-height:20px;margin:0;color:#9e2020;font-size:.78rem;font-weight:700}@media(max-width:650px){.header-actions strong{display:none}.header-actions{gap:5px}.header-actions button,.back-link{font-size:.72rem}}</style>
  <style>.replay-login-dialog{width:min(460px,calc(100vw - 32px));padding:28px;border:0;border-radius:18px}.replay-login-dialog::backdrop{background:rgba(4,18,38,.84);backdrop-filter:blur(7px)}.replay-login-dialog .eyebrow{color:#60706a}.replay-login-dialog h2{font-size:clamp(2rem,4vw,3.25rem);line-height:1.08;letter-spacing:-.02em}.replay-login-dialog>p{color:#60706a}.replay-login{gap:12px}.replay-login input{min-height:48px;border:2px solid #b9c4bf;border-radius:9px;padding:11px 13px}.replay-login-actions button{min-height:48px}.replay-login-status{min-height:16px}</style>
</head>
<body>
  <header class="replay-header"><a href="index.html"><img src="bridge-the-future-logo-transparent.png" alt="Bridge the Future"></a><div><h1>Table 9 · Play Replay</h1><span>Import a PBN record and review every card</span></div><div class="header-actions"><strong id="history-account">Loading…</strong><a class="back-link" href="bridge-practice.html">Exit table</a></div></header>
  <main class="replay-layout">
    <section class="replay-table" aria-label="Table 9 replay table"><div class="replay-score"><strong id="replay-board-label">Waiting for PBN file</strong><div class="replay-score-grid"><span>NS<b id="replay-tricks-ns">0</b></span><span>EW<b id="replay-tricks-ew">0</b></span></div></div><p class="empty-note" id="empty-note">Import a completed MiniBridge PBN file to begin.</p><div id="hands"></div><div id="trick"></div></section>
    <aside class="side">
      <section class="panel source-panel"><div class="source-tabs" role="group" aria-label="Replay source"><button id="source-import" type="button" aria-pressed="true">Import PBN</button><button id="source-history" type="button" aria-pressed="false">History</button></div><div id="import-panel"><h2>Import play record</h2><label class="file-label">Choose PBN file<input id="pbn-file" type="file" accept=".pbn,.txt,application/x-pbn,text/plain"></label><button class="button primary upload-button" id="upload-pbn" disabled>Upload PBN file</button></div><div id="history-panel" hidden><h2>History</h2><form id="history-filters"><label>Table<select id="history-table"><option value="">All tables</option><option value="1">Table 1</option><option value="2">Table 2</option><option value="3">Table 3</option><option value="4">Table 4</option><option value="5">Table 5</option></select></label><div class="history-times"><label>From<input id="history-from" type="datetime-local" step="60"></label><label>To<input id="history-to" type="datetime-local" step="60"></label></div><div class="history-search"><small>Toronto time</small><button type="submit" id="history-search">Search</button></div></form><select id="history-records" size="3" aria-label="Completed play records"></select><div class="history-pagination"><button id="history-previous" disabled aria-label="Previous history page">‹</button><span id="history-count">No records loaded.</span><button id="history-next" disabled aria-label="Next history page">›</button></div><button class="button primary" id="history-replay" disabled>Replay selected board</button><p id="history-status" role="status"></p></div><p class="status" id="status" role="status">No file selected.</p></section>
      <section class="panel"><h2>Board</h2><div class="meta"><div><span>Board</span><b id="board">—</b></div><div><span>Contract</span><b id="contract">—</b></div><div><span>Declarer</span><b id="declarer">—</b></div><div><span>Progress</span><b id="progress">0 / 0</b></div></div></section>
      <section class="panel controls"><button class="button" id="start" disabled>Start</button><button class="button" id="previous" disabled>Previous card</button><button class="button primary wide" id="next" disabled>Next card</button><button class="button wide" id="end" disabled>End</button></section>
    </aside>
  </main>
  <script src="minibridge-records.js?v=claim7"></script>
  <script>
    const symbols={S:'♠',H:'♥',D:'♦',C:'♣'},seatNames={north:'North',east:'East',south:'South',west:'West'};let record=null,step=0;
    const status=document.getElementById('status'),controls=['start','previous','next','end'].map(id=>document.getElementById(id));
    function cardText(card){return `${card.slice(1)==='T'?'10':card.slice(1)}${symbols[card[0]]}`}
    function cardMarkup(card){const rank=card.slice(1)==='T'?'10':card.slice(1),suit=symbols[card[0]],corner=`<span class="card-corner"><span>${rank}</span><span class="card-suit">${suit}</span></span>`;return `<span class="card-corner top"><span>${rank}</span><span class="card-suit">${suit}</span></span><span class="card-corner bottom"><span>${rank}</span><span class="card-suit">${suit}</span></span>`}
    function trickWinner(trick){const order='23456789TJQKA',trump=(record.contract||'').endsWith('NT')?null:(record.contract||'').slice(-1),lead=trick[0].card[0];let winner=trick[0];for(const play of trick.slice(1)){const winnerSuit=winner.card[0],suit=play.card[0],beats=(trump&&suit===trump&&winnerSuit!==trump)||(suit===winnerSuit&&order.indexOf(play.card.slice(1))>order.indexOf(winner.card.slice(1)));if(beats)winner=play}return winner.seat}
    function replayScore(played){const tricks={NS:0,EW:0};for(let index=0;index+3<played.length;index+=4){const winner=trickWinner(played.slice(index,index+4));tricks[['north','south'].includes(winner)?'NS':'EW']++}document.getElementById('replay-tricks-ns').textContent=tricks.NS;document.getElementById('replay-tricks-ew').textContent=tricks.EW}
    let layoutRecord=null;
    function setInitialLayout(){
      const table=document.querySelector('.replay-table'),bounds=table.getBoundingClientRect(),gap=24;
      const north=document.querySelector('.replay-north ul').getBoundingClientRect(),south=document.querySelector('.replay-south ul').getBoundingClientRect();
      table.style.setProperty('--oval-top',`${north.bottom-bounds.top+gap}px`);
      table.style.setProperty('--oval-bottom',`${bounds.bottom-south.top+gap}px`);
      for(const seat of ['west','east']){
        table.style.setProperty(`--${seat}-offset`,'0px');
        const cards=[...document.querySelectorAll(`.replay-${seat} .replay-side-card`)].map(card=>card.getBoundingClientRect());
        if(!cards.length)continue;
        const shift=seat==='west'?bounds.left+bounds.width*.32-gap-Math.max(...cards.map(card=>card.right)):bounds.left+bounds.width*.68+gap-Math.min(...cards.map(card=>card.left));
        table.style.setProperty(`--${seat}-offset`,`${shift}px`);
      }
    }
    function render(){if(!record)return;document.getElementById('empty-note').hidden=true;const played=record.plays.slice(0,step),hands=document.getElementById('hands');hands.replaceChildren();
      for(const seat of ['north','east','south','west']){const panel=document.createElement('section');panel.className=`replay-hand replay-${seat}`;const title=document.createElement('h2'),player=record.tags[seat[0].toUpperCase()+seat.slice(1)];title.textContent=`${seatNames[seat]}${player?` · ${player}`:''}`;const list=document.createElement('ul'),gone=new Set(played.filter(play=>play.seat===seat).map(play=>play.card)),remaining=record.hands[seat].filter(card=>!gone.has(card)).sort((a,b)=>['S','H','C','D'].indexOf(a[0])-['S','H','C','D'].indexOf(b[0])||'AKQJT98765432'.indexOf(a.slice(1))-'AKQJT98765432'.indexOf(b.slice(1)));
        if(['east','west'].includes(seat)){for(const suit of ['S','H','C','D']){const column=document.createElement('li'),label=document.createElement('span');column.className='side-suit-column';label.className=`side-suit-label ${['H','D'].includes(suit)?'red':''}`;label.textContent=symbols[suit];column.appendChild(label);for(const card of remaining.filter(item=>item[0]===suit)){const tile=document.createElement('span');tile.className=`replay-side-card ${['H','D'].includes(card[0])?'red':''}`;tile.innerHTML=cardMarkup(card);tile.setAttribute('aria-label',cardText(card));column.appendChild(tile)}list.appendChild(column)}}else for(const card of remaining){const item=document.createElement('li');item.className=['H','D'].includes(card[0])?'red':'';item.innerHTML=cardMarkup(card);item.setAttribute('aria-label',cardText(card));list.appendChild(item)}panel.append(title,list);hands.appendChild(panel)}
      const trick=document.getElementById('trick');trick.replaceChildren();const trickStart=step===0?0:Math.floor((step-1)/4)*4,inTrick=played.slice(trickStart);for(const play of inTrick){const card=document.createElement('div');card.className=`trick-card trick-${play.seat} ${['H','D'].includes(play.card[0])?'red':''}`;card.innerHTML=cardMarkup(play.card);card.setAttribute('aria-label',`${seatNames[play.seat]} played ${cardText(play.card)}`);trick.appendChild(card)}
      replayScore(played);
      if(record.tags.MiniBridgeClaim&&step===record.plays.length){
        const ns='NS'.includes(record.tags.Declarer)?Number(record.tags.Result):13-Number(record.tags.Result);
        document.getElementById('replay-tricks-ns').textContent=ns;
        document.getElementById('replay-tricks-ew').textContent=13-ns;
      }
      document.getElementById('replay-board-label').textContent=`Board ${record.board} · ${record.contract||'No contract'}`;document.getElementById('progress').textContent=`${step} / ${record.plays.length}`;document.getElementById('previous').disabled=step===0;document.getElementById('start').disabled=step===0;document.getElementById('next').disabled=step===record.plays.length;document.getElementById('end').disabled=step===record.plays.length;
      if(layoutRecord!==record){setInitialLayout();layoutRecord=record}
      status.textContent=record.tags.MiniBridgeClaim&&step===record.plays.length?'Claim accepted · '+record.tags.MiniBridgeClaim:step===0?'Ready. Select Next card to begin.':step===record.plays.length?'Replay complete.':`Card ${step}: ${seatNames[played.at(-1).seat]} played ${cardText(played.at(-1).card)}.`}
    const fileInput=document.getElementById('pbn-file'),uploadButton=document.getElementById('upload-pbn');
    function resetReplayPbn(){record=null;step=0;document.getElementById('hands').replaceChildren();document.getElementById('trick').replaceChildren();document.getElementById('empty-note').hidden=false;document.getElementById('replay-board-label').textContent='Waiting for PBN file';for(const side of ['ns','ew'])document.getElementById(`replay-tricks-${side}`).textContent='0';for(const id of ['board','contract','declarer'])document.getElementById(id).textContent='—';document.getElementById('progress').textContent='0 / 0';controls.forEach(button=>button.disabled=true);status.textContent='No file selected.';document.getElementById('pbn-file').value='';document.getElementById('upload-pbn').disabled=true}
    function loadReplayPbn(text){const parsed=miniBridgeRecords.parsePbn(text);record=parsed;step=0;document.getElementById('board').textContent=record.board;document.getElementById('contract').textContent=record.contract||'—';document.getElementById('declarer').textContent=record.declarer?seatNames[record.declarer]:'—';controls.forEach(button=>button.disabled=false);render()}
    fileInput.addEventListener('change',()=>{const file=fileInput.files[0];uploadButton.disabled=!file;status.textContent=file?`Selected ${file.name}. Click Upload PBN file.`:'No file selected.'});
    uploadButton.addEventListener('click',async()=>{const file=fileInput.files[0];if(!file)return;uploadButton.disabled=true;status.textContent='Uploading and reading PBN file…';try{record=miniBridgeRecords.parsePbn(await file.text());step=0;document.getElementById('board').textContent=record.board;document.getElementById('contract').textContent=record.contract||'—';document.getElementById('declarer').textContent=record.declarer?seatNames[record.declarer]:'—';controls.forEach(button=>button.disabled=false);render()}catch(error){record=null;controls.forEach(button=>button.disabled=true);status.textContent=error.message}finally{uploadButton.disabled=!fileInput.files[0]}});
    document.getElementById('start').onclick=()=>{step=0;render()};document.getElementById('previous').onclick=()=>{if(step)step--;render()};document.getElementById('next').onclick=()=>{if(record&&step<record.plays.length)step++;render()};document.getElementById('end').onclick=()=>{if(record){step=record.plays.length;render()}};
  </script>
  <script src="minibridge-history.js?v=clock4"></script>
  <script data-goatcounter="https://caspergu.goatcounter.com/count" data-goatcounter-settings='{"path":"/minibridge-replay.html"}' async src="https://gc.zgo.at/count.js"></script>
</body>
</html>
<?php exit;
case 'minibridge-players':?><!doctype html><!--BTF-HTML-v2-->
<html lang="en">
<head><script>
function practiceClock(value,split=false){
 const match=/^(\d{4})[.-](\d\d)[.-](\d\d)[ T](\d{1,2}):(\d\d)/.exec(value||'');
 if(!match)return value||'—';
 const [,y,m,d,h,min]=match;
 return (+h%12||12)+':'+min+(+h<12?' AM':' PM')+(split?'\n':' · ')+y+'-'+m+'-'+d;
}
</script>
<script>(()=>{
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
  location.replace('bridge-practice.html');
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
  p.textContent=e.message;a.href='bridge-practice.html#practice-options';a.textContent='Back to practice';
  retry.textContent='Retry';retry.onclick=refresh;retry.style.cssText='padding:12px 18px;background:#ffce35;border:0;border-radius:8px;margin-right:16px;cursor:pointer';
  box.append(p,retry,a);document.body.replaceChildren(box);
 }
 window.practiceSession={send,claim,logout,refresh,problem};
 document.addEventListener('DOMContentLoaded',()=>{
  document.querySelectorAll('[data-practice-logout]').forEach(btn=>btn.onclick=()=>logout().catch(problem));
 });
})();
</script>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>My Profile | Bridge the Future Tutoring</title>
  <meta name="description" content="Sign in to manage your MiniBridge player profile, practice history and account settings.">
  <meta name="robots" content="noindex, follow">
  <meta name="googlebot" content="noindex, follow">
  <meta name="bingbot" content="noindex, follow">
  <link rel="canonical" href="https://btftutoring.ca/minibridge-players.html">
  <link rel="stylesheet" href="styles-nabc-layout-fix.css">
  <style>
    body{margin:0;background:#e6ebe7;color:#071a3c}.manager-header{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px 5vw;background:#071a3c;color:#fff}.manager-header h1{margin:0;font:800 clamp(1.35rem,3vw,2rem)/1.1 Georgia,serif}.manager-header a{color:#fff;font-weight:800}.manager-shell{width:min(1180px,92vw);margin:32px auto}.card{padding:24px;border:1px solid #c8d1cc;border-radius:16px;background:#fff;box-shadow:0 12px 32px rgba(7,26,60,.1)}.login-card{width:min(430px,100%);margin:8vh auto}.card h2,.card h3{margin-top:0}.card p{color:#52635d}.field-grid{display:grid;grid-template-columns:1fr 1.35fr .85fr 1fr auto auto;gap:10px;align-items:end}.password-grid{display:grid;gap:12px}label{display:grid;gap:6px;font-weight:800}input,select{min-height:44px;padding:8px 11px;border:2px solid #b7c2bd;border-radius:8px;background:#fff;font:inherit}button{min-height:44px;padding:8px 16px;border:0;border-radius:8px;background:#ffc20e;color:#071a3c;font-weight:850;cursor:pointer}.secondary{background:#e8eeea}.status{min-height:24px;color:#9e2020;font-weight:700}.success{color:#27654f}.toolbar{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px}.profile-grid,.stats-grid,.report-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px}.profile-grid{margin-bottom:14px}.profile-item,.stat{padding:16px;border-radius:10px;background:#eef2ef}.profile-item span,.stat span{display:block;margin-bottom:5px;color:#63716c;font-size:.78rem;font-weight:800;text-transform:uppercase}.profile-item strong,.stat strong{font-size:1.15rem}.profile-actions{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 24px}.profile-actions .status{flex-basis:100%;margin:0}.stats-grid{margin:18px 0 26px}.stat strong{font-size:1.65rem}.table-wrap{overflow:auto;margin-top:18px}table{width:100%;border-collapse:collapse}th,td{padding:12px 10px;border-bottom:1px solid #dce3df;text-align:left}th{font-size:.8rem;text-transform:uppercase;color:#5b6b65}.recent-boards{margin-top:28px;padding-top:22px;border-top:1px solid #dce3df}.empty-row{text-align:center;color:#63716c}.row-actions{display:flex;gap:6px}.row-actions button{min-height:36px;padding:6px 10px}.records-panel{margin-top:28px;padding-top:26px;border-top:2px solid #dce3df}.strain-summary{margin:12px 0 0;color:#52635d;font-weight:700}dialog{width:min(520px,calc(100vw - 32px));box-sizing:border-box;padding:24px;border:1px solid #b7c2bd;border-radius:16px;color:#071a3c;box-shadow:0 24px 70px rgba(7,26,60,.3)}dialog::backdrop{background:rgba(7,26,60,.58)}dialog h2{margin:0 0 8px;font:800 1.65rem/1.1 Georgia,serif}.dialog-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:8px}.dialog-actions button{flex:1}[hidden]{display:none!important}@media(max-width:800px){.field-grid,.profile-grid,.stats-grid,.report-grid{grid-template-columns:1fr}.toolbar{align-items:flex-start;flex-direction:column}.recent-boards table{min-width:720px}}
    #player-dashboard:not([hidden])+#admin-dashboard:not([hidden]){margin-top:24px}
  </style>
  <style>.toolbar-actions{display:flex;gap:6px}.analysis-dialog{width:min(760px,calc(100vw - 32px));max-height:88vh;overflow:auto}.analysis-controls{display:flex;align-items:end;gap:10px;margin:18px 0}.analysis-controls label{flex:1}.analysis-metrics{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:16px 0}.analysis-metrics div{padding:12px;border-radius:9px;background:#eef2ef}.analysis-metrics span{display:block;color:#63716c;font-size:.72rem;font-weight:800;text-transform:uppercase}.analysis-metrics strong{display:block;margin-top:4px;font-size:1.25rem}.analysis-section{margin-top:18px}.analysis-section h3{margin-bottom:6px}.analysis-section ul{margin:0;padding-left:20px}.analysis-section li{margin:6px 0;line-height:1.45}.analysis-engine{font-size:.78rem;font-weight:800;color:#63716c}@media(max-width:800px){.analysis-metrics{grid-template-columns:1fr}.analysis-controls{align-items:stretch;flex-direction:column}.toolbar-actions{flex-wrap:wrap}}</style>
  <style>#player-editor{padding:18px;border:1px solid #ccd7d0;border-radius:12px;background:#f7f9f7}#player-editor h3{margin-bottom:16px;font-size:1.2rem}.editor-actions{margin-top:12px}.field-grid{grid-template-columns:minmax(100px,1fr) minmax(120px,1.2fr) minmax(90px,.75fr) minmax(140px,1fr) 60px auto}.field-grid label{min-width:0}.field-grid input,.field-grid select{box-sizing:border-box;width:100%}.field-grid input[type=checkbox]{width:24px;height:24px;min-height:24px;margin:10px 0;accent-color:#071a3c}button:disabled{opacity:.6;cursor:wait}@media(max-width:1000px){.field-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:600px){.field-grid{grid-template-columns:1fr}.manager-shell{width:94vw}.card{padding:18px}.toolbar-actions{flex-wrap:wrap}}</style>
<style>
.profile-mark{display:block;flex:none;background:#aff4d6;color:#064b42;border-radius:50%}
.profile-band,.manager-header{background:linear-gradient(110deg,#092342,#07594e);color:white}
.profile-band{display:flex;align-items:center;gap:18px;position:relative;isolation:isolate;overflow:hidden;padding:24px 30px;border-radius:18px;text-decoration:none;box-shadow:0 6px 16px #06243918}
.profile-band:focus-visible{outline:4px solid #087461;outline-offset:4px}
.profile-band strong{display:block;font:700 clamp(1.55rem,3vw,2rem)/1.2 Georgia,serif;margin-bottom:4px}
.profile-band .blurb{color:#d5eee8;font:500 1rem/1.45 system-ui}
.profile-band .open-profile{margin-left:auto;display:flex;align-items:center;justify-content:center;gap:14px;background:white;color:#073a37;border-radius:40px;font-weight:800;padding:12px 22px;white-space:nowrap;min-height:46px}
.profile-band:hover .open-profile,.profile-band:focus-visible .open-profile{background:#aff4d6}
.profile-fan{position:absolute;right:24%;bottom:-30px;z-index:-1;color:#93f1d0;opacity:.22}
.manager-header{flex-wrap:wrap;gap:12px}
.manager-header h1{display:flex;gap:14px;align-items:center;color:white}
.manager-header .profile-mark{width:44px;height:44px}
.manager-shell #manager-login,.manager-shell #player-dashboard{border-top:5px solid #087562}
.manager-shell #analyze-my-training{background:#086451;color:white}
.manager-shell #profile-name{overflow-wrap:anywhere}
@media(max-width:980px){.profile-fan{display:none}}
@media(max-width:680px){
.profile-band{display:grid;grid-template-columns:auto 1fr;gap:14px;padding:18px}
.profile-band .profile-mark{width:44px;height:44px}
.profile-band .open-profile{grid-column:1/-1;margin:0}
.profile-band .blurb{font-size:.9rem}
#practice-options .practice-option{padding:16px}
.manager-header a{font-size:.88rem}
}
</style><style>
#recent-boards td:first-child,#records td:first-child{white-space:pre;line-height:1.45;font-variant-numeric:tabular-nums}
#recent-boards .retry-cell{text-align:right}
.retry-link{display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:7px 14px;background:#075d50;color:white;border-radius:9px;text-decoration:none;font-weight:750;white-space:nowrap}

.rec-game:has(.mistake-action),.mistake-action{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px}
.mistake-action{margin-left:auto;justify-content:flex-end}
.mistake-action small{font-weight:500;color:#425d57}
.mistake-action a.mistake-again{color:white;font-size:.94rem;line-height:1.25}
.retry-link:hover{background:#093d36}.retry-link:focus-visible{outline:3px solid #bf8000;outline-offset:3px}
.retry-cell small{display:block;color:#075d50;margin-top:5px;font-size:.8rem;line-height:1.4;white-space:pre-line}
@media(max-width:760px){
.recent-boards table{min-width:0!important;display:block}.recent-boards thead{position:absolute;clip-path:inset(100%);width:1px;height:1px;overflow:hidden}
#recent-boards{display:grid;gap:12px}#recent-boards tr{display:grid;grid-template-columns:1fr 1fr;border:1px solid #cfddd8;border-radius:12px;padding:6px}
#recent-boards td{border:none;padding:6px;overflow-wrap:anywhere;white-space:normal}
#recent-boards td[data-label]:before{content:attr(data-label);display:block;color:#576761;font-size:.75rem}
#recent-boards .retry-cell,#recent-boards .empty-row{grid-column:1/-1}
#recent-boards .retry-link{display:flex;min-height:44px}
}
</style><link rel="stylesheet" href="mistakes.css?v=replay3"><style>
#notebook .nb-actions{display:flex;align-items:stretch;gap:9px;flex-wrap:wrap}
#notebook #daily-quiz,#notebook #nb-open{width:auto;flex:auto;border-radius:32px;padding:10px 16px;font:700 14px/1.4 system-ui;display:inline-flex;align-items:center;justify-content:center}
#notebook #daily-quiz{background:#fff;color:#075649;text-decoration:none}
#daily-quiz:focus-visible,#daily-quiz:hover{outline:3px solid #ffd360;outline-offset:2px}
</style><script src="mistakes.js?v=coach2" defer></script></head>
<body>
  <header class="manager-header"><h1><svg class="profile-mark" aria-hidden="true" viewBox="0 0 48 48" width="56" height="56" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><circle cx="24" cy="17" r="6.5"/><path d="M11 37c1-13 25-13 26 0"/></svg>My Profile</h1><a href="bridge-practice.html#practice-options">← Back to tables</a></header>
  <main class="manager-shell">
    <section class="card" id="player-dashboard" hidden>
      <div class="toolbar"><div><h2>Player details</h2><p>Your account details and Tables 1–5 practice totals.</p></div><button class="secondary logout" type="button">Log out</button></div>
      <div class="profile-grid"><div hidden><span>Record ID</span><strong id="profile-code">—</strong></div><div class="profile-item"><span>Username</span><strong id="profile-name">—</strong></div><div class="profile-item"><span>Account status</span><strong id="profile-status">—</strong></div><div class="profile-item"><span>Member since</span><strong id="profile-created">—</strong></div></div>
      <div class="profile-actions"><button id="analyze-my-training" type="button">Analyze my training</button><button class="secondary" id="open-password" type="button">Change password</button><p class="status" id="profile-action-status" role="status"></p></div>
      <h3>Practice summary</h3><div class="stats-grid"><div class="stat"><span>Boards</span><strong id="stat-boards">0</strong></div><div class="stat"><span>Completed</span><strong id="stat-completed">0</strong></div><div class="stat"><span>Contracts made</span><strong id="stat-made">0</strong></div><div class="stat"><span>Last played</span><strong id="stat-last">—</strong></div></div>
      <section id="notebook" aria-labelledby="nb-title">
  <div class="nb-top"><div><h3 id="nb-title">My Mistakes</h3><p>Find the plays that cost tricks and see what to try next.</p></div>
  <div class="nb-actions"><a id="daily-quiz" href="minibridge-player-api.php?action=daily_quiz">Mistakes quiz</a><button id="nb-open" type="button" aria-expanded="false" aria-controls="nb-body">Review mistakes</button></div></div>
  <div id="demo-box" hidden style="padding:12px 18px;background:#fff4cc"><a id="sample-link" style="color:#074b44;font-weight:bold" target="_blank" rel="noopener">Open sample dashboard ↗</a> · Separate from your practice history</div><div id="nb-body" hidden>
    <p id="nb-status" role="status"></p>
    <div id="nb-content" hidden>
      <div class="nb-filters">
        <label>Problem type<select id="nb-type"><option value="">All plays</option><option>Opening lead</option><option>Later lead</option><option>Following suit</option><option>Ruff</option><option>Discard</option></select></label>
        <label>Hand played<select id="nb-role"><option value="">All hands</option><option>Declarer</option><option>Dummy</option><option>Defence</option></select></label>
        <label>Contract<select id="nb-strain"><option value="">All contracts</option><option value="NT">No-trump</option><option value="S">Spades</option><option value="H">Hearts</option><option value="D">Diamonds</option><option value="C">Clubs</option></select></label>
        <button type="button" id="nb-reset">Clear filters</button>
      </div>
      <div id="nb-period" role="group" aria-label="Mistakes by period">
        <button type="button" data-days="7">Last 7 days<b>…</b></button>
        <button type="button" data-days="30">Last 30 days<b>…</b></button>
        <button type="button" data-days="0">Overall<b>…</b></button>
      </div>
      <strong id="nb-total"></strong>
      <div id="nb-chart" role="group" aria-label="Mistake histogram"></div>
      <div id="nb-axis"></div>
      <p id="nb-caption" aria-live="polite"></p>
      <div id="nb-list"></div>
      <button type="button" id="nb-more" hidden>Show more plays</button>
      <details id="nb-bids"><summary></summary><div></div></details>
      <p class="nb-foot">DDS sees all four hands. Its best line may be hard to find in real play. Each play counts once, even if it cost several tricks. Periods include today in Toronto.</p>
    </div>
  </div>
</section>
<section class="recent-boards" aria-labelledby="recent-heading"><h3 id="recent-heading">Recent boards</h3><p>Your last 10 boards · Toronto time. Play again as declarer with three DDS robots in a new tab. Your latest retry stays separate from your totals.</p><div class="table-wrap"><table><thead><tr><th>Time</th><th>Board</th><th>Best contract</th><th>Your contract</th><th>Tricks</th><th>Result</th><th style="text-align:right">Practice</th></tr></thead><tbody id="recent-boards"></tbody></table></div></section>
    </section>
    <section class="card" id="admin-dashboard" hidden>
      <div class="toolbar"><div><h2 id="staff-heading">Players</h2><p id="staff-description">Create accounts, set access levels and review Tables 1–5 records.</p></div><div class="toolbar-actions"><button id="create-player" type="button" hidden>Create a new player</button><button class="secondary logout" type="button">Log out</button></div></div>
      <section id="player-editor" aria-labelledby="player-editor-heading" hidden><h3 id="player-editor-heading">Create a new player</h3><form class="field-grid" id="player-form" hidden><label>Username<input id="code" maxlength="20" autocomplete="off" required></label><label>Level<select id="role"><option value="player">Player</option><option value="coach">Coach</option></select></label><label>Password<input id="password" type="password" minlength="10" autocomplete="new-password" placeholder="At least 10 characters" required></label><label><span>Active</span><input id="active" type="checkbox" checked></label><button id="save-player" type="submit">Create player</button></form><div class="editor-actions"><button class="secondary" id="cancel-player" type="button">Cancel</button></div></section><p class="status" id="save-status" role="status"></p>
      <div class="table-wrap"><table><thead><tr><th>Record ID</th><th>Username</th><th>Level</th><th>Status</th><th>Boards</th><th>Completed</th><th>Made</th><th>Last played</th><th></th></tr></thead><tbody id="players"></tbody></table></div>
      <section class="records-panel" id="admin-records" hidden><div class="toolbar"><div><h3 id="records-heading">Player records</h3><p>Tables 1–5 play history and analysis report.</p></div><div class="toolbar-actions"><button id="analyze-selected-training" type="button">Analyze training</button><button class="secondary" id="close-records" type="button">Close report</button></div></div><div class="report-grid"><div class="stat"><span>Boards</span><strong id="report-boards">0</strong></div><div class="stat"><span>Completed</span><strong id="report-completed">0</strong></div><div class="stat"><span>Make rate</span><strong id="report-rate">0%</strong></div><div class="stat"><span>Average tricks</span><strong id="report-tricks">0</strong></div></div><p class="strain-summary" id="report-strains"></p><div class="table-wrap"><table><thead><tr><th>Date</th><th>Board</th><th>Declarer</th><th>Contract</th><th>Result</th><th>Tricks</th><th>Opening lead</th><th>Cards played</th></tr></thead><tbody id="records"></tbody></table></div><p class="status" id="records-status" role="status"></p></section>
    </section>
  </main>
  
  <dialog id="password-dialog"><h2>Change password</h2><p>Use at least 10 characters for the new password.</p><form class="password-grid" id="password-form"><label>Current password<input id="current-password" type="password" autocomplete="current-password" required></label><label>New password<input id="new-password" type="password" minlength="10" autocomplete="new-password" required></label><label>Confirm new password<input id="confirm-password" type="password" minlength="10" autocomplete="new-password" required></label><p class="status" id="password-status" role="status"></p><div class="dialog-actions"><button class="secondary close-dialog" type="button">Cancel</button><button type="submit">Update password</button></div></form></dialog>
  <dialog class="analysis-dialog" id="analysis-dialog"><h2 id="analysis-title">Declarer training analysis</h2><p>Review recent Table 5 results and get focused suggestions for your next practice session.</p><form class="analysis-controls" id="analysis-form"><label>Analysis period<select id="analysis-days"><option value="7">Last 7 days</option><option value="30" selected>Last 30 days</option><option value="90">Last 90 days</option></select></label><button type="submit">Generate analysis</button><button class="secondary" id="close-analysis" type="button">Close</button></form><p class="status" id="analysis-status" role="status"></p><div id="analysis-result" hidden><p class="analysis-engine" id="analysis-engine"></p><div class="analysis-metrics"><div><span>Boards</span><strong id="analysis-boards">0</strong></div><div><span>Make rate</span><strong id="analysis-rate">0%</strong></div><div><span>Average result</span><strong id="analysis-average">0</strong></div><div><span>DDS match</span><strong id="analysis-dds">—</strong></div></div><p id="analysis-summary"></p><section class="analysis-section"><h3>Strengths</h3><ul id="analysis-strengths"></ul></section><section class="analysis-section"><h3>Focus areas</h3><ul id="analysis-focus"></ul></section><section class="analysis-section"><h3>Next practice steps</h3><ul id="analysis-recommendations"></ul></section></div></dialog>
  <script>
    const api=async(action,fields={})=>{const response=await fetch('minibridge-player-api.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({action,...fields})});const data=await response.json();if(!response.ok||data.error)throw new Error(data.error||'Player service unavailable');return data};
    const playerDashboard=document.getElementById('player-dashboard'),adminDashboard=document.getElementById('admin-dashboard'),tbody=document.getElementById('players'),saveStatus=document.getElementById('save-status');let analysisPlayer=null,managerRole='player',playerFormMode='create',savingPlayer=false;
    function closePlayerEditor(){document.getElementById('player-form').reset();document.getElementById('code').readOnly=false;document.getElementById('player-editor').hidden=true;document.getElementById('player-form').hidden=true;}
    function openPlayerEditor(player=null){if(managerRole!=='admin'||savingPlayer)return;closePlayerEditor();playerFormMode=player?'edit':'create';saveStatus.textContent='';saveStatus.classList.remove('success');document.getElementById('player-editor-heading').textContent=player?`Edit player ${player.code}`:'Create a new player';document.getElementById('save-player').textContent=player?'Save account':'Create player';document.getElementById('code').dataset.id=player?.code||'';document.getElementById('code').value=player?.username||'';document.getElementById('code').readOnly=Boolean(player);document.getElementById('role').value=player?.role==='coach'?'coach':'player';document.getElementById('active').checked=player?player.active:true;document.getElementById('password').required=!player;document.getElementById('password').placeholder=player?'Keep current if blank':'At least 10 characters';document.getElementById('player-editor').hidden=false;document.getElementById('player-form').hidden=false;(player?document.getElementById('role'):document.getElementById('code')).focus();}
    document.getElementById('create-player').onclick=()=>openPlayerEditor();document.getElementById('cancel-player').onclick=()=>{if(savingPlayer)return;closePlayerEditor();saveStatus.textContent='';document.getElementById('create-player').focus()};
    const formatDate=value=>{if(!value)return '—';const date=new Date(value);return Number.isNaN(date.getTime())?value:date.toLocaleDateString('en-CA',{timeZone:'America/Toronto',year:'numeric',month:'short',day:'numeric'})};
    async function showRecords(player){const panel=document.getElementById('admin-records'),out=document.getElementById('records-status');panel.hidden=false;out.textContent='Loading records…';try{const data=await api('records',{code:player.code}),report=data.report,records=document.getElementById('records');document.getElementById('records-heading').textContent=`${player.display_name} (${player.code}) · Analysis report`;document.getElementById('report-boards').textContent=report.boards;document.getElementById('report-completed').textContent=`${report.completed} · ${report.incomplete} incomplete`;document.getElementById('report-rate').textContent=`${report.make_rate}%`;document.getElementById('report-tricks').textContent=report.average_tricks;const labels={S:'Spades',H:'Hearts',D:'Diamonds',C:'Clubs',NT:'No Trump'};document.getElementById('report-strains').textContent=Object.entries(report.contracts_by_strain).length?`Contracts by strain: ${Object.entries(report.contracts_by_strain).map(([strain,count])=>`${labels[strain]||strain} ${count}`).join(' · ')}`:'No completed contract analysis yet.';records.replaceChildren();data.records.forEach(record=>{const row=document.createElement('tr');for(const value of [practiceClock(record.date,true),record.board,record.declarer,record.contract,record.outcome,record.tricks??'—',record.opening_lead,`${record.cards_played} / 52`]){const cell=document.createElement('td');cell.textContent=value;row.appendChild(cell)}records.appendChild(row)});out.textContent=data.records.length?`Showing ${data.records.length} most recent records.`:'No saved records for this player.';panel.scrollIntoView({behavior:'smooth',block:'start'})}catch(error){out.textContent=error.message}}
    async function loadStaff(canEdit){const {players}=await api('list');tbody.replaceChildren();players.forEach(player=>{const row=document.createElement('tr');row.innerHTML=`<td><strong></strong></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td><div class="row-actions"><button type="button" class="secondary edit-player">Edit</button><button type="button" class="view-records">Records</button></div></td>`;row.children[0].firstChild.textContent=player.code;row.children[1].textContent=player.display_name;row.children[2].textContent=player.role==='coach'?'Coach':'Player';row.children[3].textContent=player.active?'Active':'Inactive';row.children[4].textContent=player.stats.boards;row.children[5].textContent=player.stats.completed;row.children[6].textContent=player.stats.made;row.children[7].textContent=practiceClock(player.stats.last_played);const edit=row.querySelector('.edit-player');edit.hidden=!canEdit;edit.onclick=()=>openPlayerEditor(player);row.querySelector('.view-records').onclick=()=>showRecords(player);tbody.appendChild(row)})}
    function showRetry(cell,r){
      if(!r)return;
      const result=cell.querySelector('small')||document.createElement('small');
      result.textContent='Latest · '+r.contract+' · '+r.outcome+'\n'+r.tricks+' tricks · '+(r.score>0?'+':'')+r.score;
      result.title=practiceClock(r.date);cell.append(result);
    }
    let needsRetryRefresh=false;
    addEventListener('storage',e=>{
      if(e.key==='btf-retry-saved'){needsRetryRefresh=true;if(!document.hidden)refreshRetries()}
    });
    async function refreshRetries(){
      if(!needsRetryRefresh)return;
      try{
        const {player}=await api('profile');
        for(const record of player.recent_boards){
          const cell=document.querySelector('[data-record="'+record.id+'"]');
          if(cell)showRetry(cell,record.retry);
        }
        needsRetryRefresh=false;
      }catch{}
    }
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)refreshRetries()});
    document.addEventListener('click',event=>{if(event.target.closest('.retry-link'))needsRetryRefresh=true});
    async function showDashboard(player){const role=player.role||(player.admin?'admin':'player');managerRole=role;closePlayerEditor();document.getElementById('create-player').hidden=role!=='admin';if(role==='admin'){adminDashboard.hidden=false;playerDashboard.hidden=true;document.getElementById('staff-heading').textContent='Account administration';document.getElementById('staff-description').textContent='Create accounts, set Coach / Player levels and review every record.';await loadStaff(true);return}const data=await api('profile'),profile=data.player;playerDashboard.hidden=false;
if(String(profile.username||profile.display_name).toLowerCase()==='caspergu'){
 const link=document.getElementById('sample-link');
 if(!link.hasAttribute('href'))link.href=URL.createObjectURL(new Blob([Uint8Array.from(atob('PCFkb2N0eXBlIGh0bWw+PGh0bWwgbGFuZz0iZW4iPjxtZXRhIGNoYXJzZXQ9InV0Zi04Ij48c2NyaXB0PgpmdW5jdGlvbiBwcmFjdGljZUNsb2NrKHZhbHVlLHNwbGl0PWZhbHNlKXsKIGNvbnN0IG1hdGNoPS9eKFxkezR9KVsuLV0oXGRcZClbLi1dKFxkXGQpWyBUXShcZHsxLDJ9KTooXGRcZCkvLmV4ZWModmFsdWV8fCcnKTsKIGlmKCFtYXRjaClyZXR1cm4gdmFsdWV8fCfigJQnOwogY29uc3QgWyx5LG0sZCxoLG1pbl09bWF0Y2g7CiByZXR1cm4gKCtoJTEyfHwxMikrJzonK21pbisoK2g8MTI/JyBBTSc6JyBQTScpKyhzcGxpdD8nXG4nOicgwrcgJykreSsnLScrbSsnLScrZDsKfQo8L3NjcmlwdD48bWV0YSBuYW1lPSJ2aWV3cG9ydCIgY29udGVudD0id2lkdGg9ZGV2aWNlLXdpZHRoLGluaXRpYWwtc2NhbGU9MSI+PHRpdGxlPkNhc3Blckd1IMK3IE15IE1pc3Rha2VzIGRlbW88L3RpdGxlPgo8c3R5bGU+Kntib3gtc2l6aW5nOmJvcmRlci1ib3h9Ym9keXttYXJnaW46MCBhdXRvO2JhY2tncm91bmQ6I2U2ZWJlNztmb250OjE2cHgvMS40IHN5c3RlbS11aTtjb2xvcjojMDcxYTNjO21heC13aWR0aDoxMDUwcHg7cGFkZGluZzpjbGFtcCgxMHB4LDN2dywzNHB4KX1oZWFkZXJ7ZGlzcGxheTpmbGV4O2FsaWduLWl0ZW1zOmNlbnRlcjtqdXN0aWZ5LWNvbnRlbnQ6c3BhY2UtYmV0d2VlbjtnYXA6MTBweDtmbGV4LXdyYXA6d3JhcH1oZWFkZXIgc3Ryb25ne2ZvbnQ6NzAwIDEuN3JlbSBHZW9yZ2lhfWhlYWRlciBzcGFue2ZvbnQtd2VpZ2h0Ojc1MDtiYWNrZ3JvdW5kOiNmZmRhNjk7cGFkZGluZzo2cHggMTRweDtib3JkZXItcmFkaXVzOjIwcHg7Zm9udC1zaXplOjE0cHh9YnV0dG9uLHN1bW1hcnl7Y3Vyc29yOnBvaW50ZXJ9YnV0dG9ue2JvcmRlcjowO2JvcmRlci1yYWRpdXM6OHB4O2ZvbnQtd2VpZ2h0OmJvbGR9I25vdGVib29re21hcmdpbjoyNnB4IDA7Ym9yZGVyOjFweCBzb2xpZCAjYmZkOGNlO2JvcmRlci1yYWRpdXM6MTZweDtvdmVyZmxvdzpoaWRkZW47Y29sb3I6IzBiMjM0MDtiYWNrZ3JvdW5kOiNmNmZhZjh9CiNub3RlYm9vayBbaGlkZGVuXXtkaXNwbGF5Om5vbmUhaW1wb3J0YW50fQojbm90ZWJvb2sgLm5iLXRvcHtkaXNwbGF5OmZsZXg7YWxpZ24taXRlbXM6Y2VudGVyO2p1c3RpZnktY29udGVudDpzcGFjZS1iZXR3ZWVuO2dhcDoxNHB4O2ZsZXgtd3JhcDp3cmFwO3BhZGRpbmc6MjBweDtiYWNrZ3JvdW5kOmxpbmVhci1ncmFkaWVudCgxMTBkZWcsIzA5MjM0MiwjMDc1OTRlKX0KI25vdGVib29rIGgze2NvbG9yOndoaXRlO2ZvbnQ6NzAwIDEuNjVyZW0gR2VvcmdpYSxzZXJpZjttYXJnaW46MH0KI25vdGVib29rIC5uYi10b3AgcHtjb2xvcjojZDFlZmU1O21hcmdpbjo1cHggMCAwfQojbmItb3Blbntib3JkZXItcmFkaXVzOjMwcHg7cGFkZGluZzoxMHB4IDIwcHg7YmFja2dyb3VuZDojZmZjZTQyfQojbmItYm9keXtwYWRkaW5nOmNsYW1wKDEwcHgsMnZ3LDIycHgpfQojbm90ZWJvb2sgcHtmb250LXNpemU6LjkycmVtO2xpbmUtaGVpZ2h0OjEuNTttYXJnaW46OHB4IDA7Y29sb3I6IzQzNTk2Nn0KI25vdGVib29rIC5uYi1maWx0ZXJze2Rpc3BsYXk6ZmxleDtmbGV4LXdyYXA6d3JhcDthbGlnbi1pdGVtczplbmQ7Z2FwOjEwcHg7bWFyZ2luOjE1cHggMH0KI25vdGVib29rIGxhYmVse2Rpc3BsYXk6Z3JpZDtnYXA6NXB4O2ZsZXg6MSAxIDE1MHB4O21hcmdpbjowO21pbi13aWR0aDowO2ZvbnQtd2VpZ2h0OjcwMH0KI25vdGVib29rIHNlbGVjdHttaW4td2lkdGg6MDt3aWR0aDoxMDAlO2JhY2tncm91bmQ6d2hpdGU7Ym9yZGVyOjFweCBzb2xpZCAjYWZjOWMwO2NvbG9yOiMwYjIzNDA7bWluLWhlaWdodDo0NHB4O2JvcmRlci1yYWRpdXM6OHB4O2ZvbnQtc2l6ZToxNnB4O3BhZGRpbmc6NnB4fQojbmItcGVyaW9ke2Rpc3BsYXk6Z3JpZDtncmlkLXRlbXBsYXRlLWNvbHVtbnM6cmVwZWF0KDMsbWlubWF4KDAsMWZyKSk7Z2FwOjhweDttYXJnaW46MCAwIDIwcHh9CiNuYi1wZXJpb2QgYnV0dG9uLCNuYi1yZXNldCwjbmItbW9yZXtiYWNrZ3JvdW5kOndoaXRlO2JvcmRlcjoxcHggc29saWQgI2JhZDNjYTtjb2xvcjojMTA0ZTQ2O2xpbmUtaGVpZ2h0OjEuMztwYWRkaW5nOjEwcHggM3B4fQojbmItcmVzZXQsI25iLW1vcmV7cGFkZGluZzoxMHB4IDE0cHh9CiNuYi1wZXJpb2QgYntkaXNwbGF5OmJsb2NrO2ZvbnQtc2l6ZToxLjZyZW07Zm9udC12YXJpYW50LW51bWVyaWM6dGFidWxhci1udW1zfQojbmItcGVyaW9kIGJ1dHRvblthcmlhLXByZXNzZWQ9dHJ1ZV17YmFja2dyb3VuZDojMDc2MzUzO2NvbG9yOndoaXRlO2JvcmRlci1jb2xvcjojMDc2MzUzfQojbmItY2hhcnR7aGVpZ2h0OjEzNXB4O2Rpc3BsYXk6ZmxleDthbGlnbi1pdGVtczplbmQ7Z2FwOmNsYW1wKDFweCwuNHZ3LDZweCk7YmFja2dyb3VuZDpyZXBlYXRpbmctbGluZWFyLWdyYWRpZW50KHRvIHRvcCwjZGJlN2UyIDAgMXB4LHRyYW5zcGFyZW50IDFweCAzM3B4KTttYXJnaW4tdG9wOjE0cHg7Ym9yZGVyLWJvdHRvbToxcHggc29saWQgIzc4OTc4ZX0KI25iLWNoYXJ0IGJ1dHRvbntwb3NpdGlvbjpyZWxhdGl2ZTtmbGV4OjE7bWluLXdpZHRoOjA7bWluLWhlaWdodDowO3BhZGRpbmc6MDtoZWlnaHQ6MTAwJTtib3JkZXItcmFkaXVzOjA7YmFja2dyb3VuZDpub25lO2Rpc3BsYXk6ZmxleDthbGlnbi1pdGVtczplbmQ7anVzdGlmeS1jb250ZW50OmNlbnRlcn0KI25iLWNoYXJ0IGl7YmFja2dyb3VuZDojMTI4Mjc1O3dpZHRoOjEwMCU7bWF4LXdpZHRoOjcycHg7Ym9yZGVyLXJhZGl1czo0cHggNHB4IDAgMDtwb3NpdGlvbjpyZWxhdGl2ZX0KI25iLWNoYXJ0IGJ7cG9zaXRpb246YWJzb2x1dGU7Ym90dG9tOjEwMCU7bGVmdDo1MCU7dHJhbnNmb3JtOnRyYW5zbGF0ZVgoLTUwJSk7Zm9udDo3MDAgMTJweC8xOXB4IHN5c3RlbS11aTtjb2xvcjojMGMzODQzfQojbmItY2hhcnQgYnV0dG9uW2FyaWEtcHJlc3NlZD10cnVlXSBpLCNuYi1jaGFydCBidXR0b246aG92ZXIgaXtiYWNrZ3JvdW5kOiNkYjkwMTV9CiNuYi1jaGFydCBidXR0b246ZGlzYWJsZWR7Y3Vyc29yOmRlZmF1bHR9CiNuYi1heGlze2Rpc3BsYXk6ZmxleDtqdXN0aWZ5LWNvbnRlbnQ6c3BhY2UtYmV0d2VlbjtnYXA6NnB4O2ZvbnQtc2l6ZTouOHJlbTtwYWRkaW5nOjZweCAwfQojbm90ZWJvb2sgZGV0YWlsc3tiYWNrZ3JvdW5kOndoaXRlO2JvcmRlcjoxcHggc29saWQgI2QxZTJkYztib3JkZXItcmFkaXVzOjEwcHg7cGFkZGluZzoxMnB4O21hcmdpbjo4cHggMDtvdmVyZmxvdy13cmFwOmFueXdoZXJlfQojbm90ZWJvb2sgc3VtbWFyeXtjdXJzb3I6cG9pbnRlcjtsaW5lLWhlaWdodDoxLjU7Zm9udC1zaXplOi45NXJlbTtmb250LXdlaWdodDo3NTA7Y29sb3I6IzExMzU0Yn0KI25iLWxpc3Qgc3VtbWFyeSBzcGFue2Rpc3BsYXk6YmxvY2s7Y29sb3I6IzkwNTAxOTtmb250LXdlaWdodDo2NTB9CiNub3RlYm9vayAubmItZm9vdCwjbm90ZWJvb2sgI25iLXN0YXR1c3tmb250LXNpemU6LjgycmVtfQojbm90ZWJvb2sgYnV0dG9uOmZvY3VzLXZpc2libGUsI25vdGVib29rIHN1bW1hcnk6Zm9jdXMtdmlzaWJsZXtvdXRsaW5lOjNweCBzb2xpZCAjZGY5NjE1O291dGxpbmUtb2Zmc2V0OjJweH0KQG1lZGlhKG1heC13aWR0aDo2MDBweCl7I25vdGVib29rIC5uYi1maWx0ZXJze2Rpc3BsYXk6Z3JpZDtncmlkLXRlbXBsYXRlLWNvbHVtbnM6cmVwZWF0KDIsbWlubWF4KDAsMWZyKSl9I25iLXBlcmlvZCBidXR0b257Zm9udC1zaXplOi43NHJlbX0jbmItb3Blbnt3aWR0aDoxMDAlfSNwbGF5ZXItZGFzaGJvYXJke3BhZGRpbmc6MTJweH0jbm90ZWJvb2sgLm5iLXRvcHtwYWRkaW5nOjE1cHh9fQpAbWVkaWEobWF4LXdpZHRoOjQ0MHB4KXsjbm90ZWJvb2sgLm5iLWZpbHRlcnN7Z3JpZC10ZW1wbGF0ZS1jb2x1bW5zOjFmcn0jbm90ZWJvb2sgc2VsZWN0e3dpZHRoOjEwMCV9fQojbm90ZWJvb2sgZGV0YWlscy5yZWMtZm9sZHtwYWRkaW5nOjEwcHg7YmFja2dyb3VuZDojZjdmYWY5fQojbm90ZWJvb2sgLnJlYy1mb2xkPnN1bW1hcnl7Y29sb3I6IzA3NTc0OH0KI25vdGVib29rIC5yZWMtZm9sZFtvcGVuXT5zdW1tYXJ5e21hcmdpbi1ib3R0b206MTBweH0KLnJlYy1nYW1le21hcmdpbjoxMnB4IDA7Zm9udC13ZWlnaHQ6NzUwfQoucmVjLXRhYnN7ZGlzcGxheTpmbGV4O2dhcDo0cHg7ZmxleC13cmFwOndyYXB9CiNub3RlYm9vayAucmVjLXRhYnMgYnV0dG9ue2JhY2tncm91bmQ6I2RmZWJlNztjb2xvcjojMTc0NTM2O21pbi1oZWlnaHQ6MzhweDtwYWRkaW5nOjZweCAxMnB4fQojbm90ZWJvb2sgLnJlYy10YWJzIGJ1dHRvblthcmlhLXByZXNzZWQ9dHJ1ZV17YmFja2dyb3VuZDojMDg2NDRlO2NvbG9yOndoaXRlfQoucmVjLWZpZWxke2Rpc3BsYXk6Z3JpZDtncmlkLXRlbXBsYXRlLWNvbHVtbnM6cmVwZWF0KDMsbWlubWF4KDAsMWZyKSk7Z2FwOjhweDthbGlnbi1pdGVtczpjZW50ZXI7cGFkZGluZzoxNHB4O2JvcmRlci1yYWRpdXM6MTJweDtiYWNrZ3JvdW5kOnJhZGlhbC1ncmFkaWVudChlbGxpcHNlIGF0IGNlbnRlciwjMTQ3NTUxLCMwMjQ4M2IpfQoucmVjLWhhbmR7YmFja2dyb3VuZDojZmZmO3BhZGRpbmc6OXB4O2JvcmRlci1yYWRpdXM6OXB4O21pbi13aWR0aDowO2JveC1zaGFkb3c6MCAycHggNHB4ICMwMDFiMjAzMztjb2xvcjojMDkxZDM4fQoucmVjLU57Z3JpZC1hcmVhOjEvMn0ucmVjLVd7Z3JpZC1hcmVhOjIvMX0ucmVjLUV7Z3JpZC1hcmVhOjIvM30ucmVjLVN7Z3JpZC1hcmVhOjMvMn0KLnJlYy1uYW1le3BhZGRpbmctYm90dG9tOjVweDtib3JkZXItYm90dG9tOjFweCBzb2xpZCAjZGNlOGU0O2ZvbnQtd2VpZ2h0Ojg1MDttYXJnaW46MCAwIDVweH0KLnJlYy1uYW1lIHNtYWxse2Rpc3BsYXk6YmxvY2s7Y29sb3I6IzUxNjk3NTtmb250OjYwMCAxMnB4IHN5c3RlbS11aX0KLnJlYy1zdWl0e2Rpc3BsYXk6ZmxleDtmbGV4LXdyYXA6d3JhcDthbGlnbi1pdGVtczpjZW50ZXI7Zm9udDo3MDAgMTZweC8xLjQgc3lzdGVtLXVpO2dhcDoycHh9Ci5yZWMtc3VpdCBie3dpZHRoOjE4cHg7Zm9udC1zaXplOjE4cHh9Ci5yZWMtcmFuaywucmVjLWZhY2V7Ym9yZGVyLXJhZGl1czo0cHg7cGFkZGluZzowIDNweDt3aGl0ZS1zcGFjZTpub3dyYXB9Ci5yZWMtZmFjZXtmb250Ojc1MCAxNnB4LzEuNSBzeXN0ZW0tdWk7Y29sb3I6IzBiMjAzOX0KLnJlYy1yZWR7Y29sb3I6I2JjMjAzOX0KLnJlYy1iYWR7YmFja2dyb3VuZDojZmZkYmFjO2NvbG9yOiM3YTMwMDA7Ym94LXNoYWRvdzppbnNldCAwIDAgMCAxcHggI2RmODQzMH0KLnJlYy1nb29ke2JhY2tncm91bmQ6I2I3ZjFkMTtjb2xvcjojMDA1MjM0O2JveC1zaGFkb3c6aW5zZXQgMCAwIDAgMXB4ICMzMDk2NjR9CkBtZWRpYShtYXgtd2lkdGg6NzYwcHgpewoucmVjLWZpZWxke2dyaWQtdGVtcGxhdGUtY29sdW1uczpyZXBlYXQoMixtaW5tYXgoMCwxZnIpKTtwYWRkaW5nOjZweDtnYXA6NXB4fQoucmVjLU57Z3JpZC1hcmVhOjEvMX0ucmVjLUV7Z3JpZC1hcmVhOjEvMn0ucmVjLVN7Z3JpZC1hcmVhOjIvMn0ucmVjLVd7Z3JpZC1hcmVhOjIvMX0KLnJlYy1zdWl0e2ZvbnQtc2l6ZToxNHB4O2dhcDoxcHh9LnJlYy1yYW5re3BhZGRpbmc6MCAycHh9CiNub3RlYm9vayBkZXRhaWxzLnJlYy1mb2xke3BhZGRpbmc6NnB4fQoucmVjLWhhbmR7cGFkZGluZzo2cHh9LnJlYy1uYW1le2ZvbnQtc2l6ZToxNHB4fQp9Ci5ycC1waWxle3Bvc2l0aW9uOnJlbGF0aXZlO2dyaWQtYXJlYToyLzI7anVzdGlmeS1zZWxmOmNlbnRlcjt3aWR0aDoxNTRweDtoZWlnaHQ6MTYxcHg7ZGlzcGxheTpmbGV4O2FsaWduLWl0ZW1zOmNlbnRlcjtqdXN0aWZ5LWNvbnRlbnQ6Y2VudGVyO2NvbG9yOndoaXRlO2ZvbnQtd2VpZ2h0Ojc1MH0KLnJwLWNhcmR7cG9zaXRpb246YWJzb2x1dGU7ZGlzcGxheTpncmlkO3BsYWNlLWl0ZW1zOmNlbnRlcjtiYWNrZ3JvdW5kOndoaXRlO2JvcmRlci1yYWRpdXM6N3B4O2JveC1zaGFkb3c6MCAycHggNXB4ICMwMDFlMjU4MDt3aWR0aDo0OHB4O2hlaWdodDo1OXB4O3otaW5kZXg6Mjtjb2xvcjojNDU1OTVhO3BhZGRpbmc6MnB4fQoucnAtY2FyZCBzbWFsbHtmb250OjcwMCAxMnB4IHN5c3RlbS11aX0KLnJwLWNhcmQgLnJlYy1mYWNle2ZvbnQ6ODAwIDE5cHgvMSBzeXN0ZW0tdWk7cGFkZGluZzowfQoucnAtY2FyZC5yZWMtYmFke2JhY2tncm91bmQ6I2ZmZGJhY30ucnAtY2FyZC5yZWMtZ29vZHtiYWNrZ3JvdW5kOiNiN2YxZDF9Ci5ycC1jYXJkLnJwLXdvbntvdXRsaW5lOjNweCBzb2xpZCAjZmZjZjM4O3otaW5kZXg6M30KLnJwLU57dG9wOjA7bGVmdDo1M3B4fS5ycC1Te2JvdHRvbTowO2xlZnQ6NTNweH0ucnAtV3t0b3A6NTFweDtsZWZ0OjB9LnJwLUV7dG9wOjUxcHg7cmlnaHQ6MH0KLnJwLXR1cm57b3V0bGluZTozcHggc29saWQgI2ZmY2YzOH0KLnJwLXN0YXR1c3tkaXNwbGF5OmZsZXg7Z2FwOjRweCAxNHB4O2p1c3RpZnktY29udGVudDpzcGFjZS1iZXR3ZWVuO2ZsZXgtd3JhcDp3cmFwO3BhZGRpbmc6MTBweDtmb250LXNpemU6MTRweDtiYWNrZ3JvdW5kOiNlMWYyZWI7Ym9yZGVyLXJhZGl1czo4cHg7bWFyZ2luLXRvcDo4cHh9Ci5ycC1ub3Rle2NvbG9yOiMwNzU2NDY7Zm9udC13ZWlnaHQ6NzAwfQoucnAtdHJhY2ssLnJwLW1haW4sLnJwLWV4dHJhe2Rpc3BsYXk6ZmxleDtnYXA6N3B4O2p1c3RpZnktY29udGVudDpjZW50ZXI7YWxpZ24taXRlbXM6Y2VudGVyO21hcmdpbjo4cHggYXV0bzttYXgtd2lkdGg6NjYwcHh9CiNub3RlYm9vayAucnAtdHJhY2sgaW5wdXR7bWluLXdpZHRoOjA7ZmxleDoxO21hcmdpbjowO3BhZGRpbmc6MDthY2NlbnQtY29sb3I6IzA4NjQ0ZTtoZWlnaHQ6MjRweDttaW4taGVpZ2h0OjA7Ym9yZGVyOjA7YmFja2dyb3VuZDp0cmFuc3BhcmVudH0KLnJwLWNvdW50ZXJ7Zm9udDo3MDAgMTNweCBzeXN0ZW0tdWk7Zm9udC12YXJpYW50LW51bWVyaWM6dGFidWxhci1udW1zfQojbm90ZWJvb2sgLnJwLWNvbnRyb2xzIGJ1dHRvbiwjbm90ZWJvb2sgLnJwLXNwZWVke2JhY2tncm91bmQ6d2hpdGU7Y29sb3I6IzBjM2E0NDttaW4td2lkdGg6MDttaW4taGVpZ2h0OjQzcHg7cGFkZGluZzo1cHg7Ym9yZGVyOjFweCBzb2xpZCAjYTdjOWJmO2ZvbnQ6NzAwIDE0cHggc3lzdGVtLXVpO2JvcmRlci1yYWRpdXM6OXB4O2ZsZXg6MTtjdXJzb3I6cG9pbnRlcn0KI25vdGVib29rIC5ycC1jb250cm9scyAucnAtcGxheXtiYWNrZ3JvdW5kOiMwODY0NGU7Y29sb3I6d2hpdGU7ZmxleDoxLjR9CiNub3RlYm9vayAucnAtY29udHJvbHMgLnJwLWRlY2lzaW9ue2JhY2tncm91bmQ6I2ZmZGE3MjtmbGV4OjEuNjtib3JkZXItY29sb3I6I2U5YjczN30KI25vdGVib29rIC5ycC1jb250cm9scyBidXR0b246ZGlzYWJsZWR7b3BhY2l0eTouNDU7Y3Vyc29yOmRlZmF1bHR9CiNub3RlYm9vayAucnAtY29udHJvbHMgYnV0dG9uOmVuYWJsZWQ6aG92ZXJ7Ym94LXNoYWRvdzppbnNldCAwIDAgMCAycHggIzI4OWE4Mn0KI25vdGVib29rIC5ycC1zcGVlZHtmbGV4OjEuMjU7d2lkdGg6YXV0b30KLnJlYy1rZXl7dGV4dC1hbGlnbjpjZW50ZXI7Zm9udC1zaXplOjEzcHg7Y29sb3I6IzQzNTk2Nn0KLnJlYy1maWVsZHtncmlkLXRlbXBsYXRlLWNvbHVtbnM6bWlubWF4KDAsMWZyKSBtaW5tYXgoMTYycHgsMWZyKSBtaW5tYXgoMCwxZnIpfQoucmVjLWhhbmR7cG9zaXRpb246cmVsYXRpdmV9CkBtZWRpYShtYXgtd2lkdGg6NzYwcHgpewoucmVjLWZpZWxke2Rpc3BsYXk6Z3JpZDtncmlkLXRlbXBsYXRlLWNvbHVtbnM6cmVwZWF0KDIsbWlubWF4KDAsMWZyKSl9Ci5yZWMtTntncmlkLWFyZWE6MS8xfS5yZWMtRXtncmlkLWFyZWE6MS8yfS5yZWMtV3tncmlkLWFyZWE6My8xfS5yZWMtU3tncmlkLWFyZWE6My8yfQoucnAtcGlsZXtncmlkLWFyZWE6Mi8xLzMvM30KLnJlYy1zdWl0e2xpbmUtaGVpZ2h0OjEuMn0ucmVjLXN1aXQgYntmb250LXNpemU6MTVweH0KI25vdGVib29rIC5ycC1jb250cm9scyBidXR0b24sI25vdGVib29rIC5ycC1zcGVlZHtmb250LXNpemU6MTJweDtwYWRkaW5nOjNweCAxcHh9Ci5ycC1tYWluLC5ycC1leHRyYXtnYXA6M3B4fQoucnAtc3RhdHVze2p1c3RpZnktY29udGVudDpjZW50ZXI7Zm9udC1zaXplOjEzcHh9Cn0KQG1lZGlhKG1heC13aWR0aDo0MjBweCl7I25vdGVib29rIC5ycC1tYWluIC5ycC1wbGF5e2ZsZXg6MS42fS5ycC1leHRyYXtmbGV4LXdyYXA6d3JhcH0jbm90ZWJvb2sgLnJwLXNwZWVke2ZsZXgtYmFzaXM6NzRweH0ucmVjLW5hbWV7Zm9udC1zaXplOjEycHh9fQo8L3N0eWxlPgo8aGVhZGVyPjxzdHJvbmc+Q2FzcGVyR3UgwrcgTXkgUHJvZmlsZTwvc3Ryb25nPjxzcGFuPlNhbXBsZSBkYXRhIG9ubHk8L3NwYW4+PC9oZWFkZXI+CjxzZWN0aW9uIGlkPSJub3RlYm9vayIgYXJpYS1sYWJlbGxlZGJ5PSJuYi10aXRsZSI+CiAgPGRpdiBjbGFzcz0ibmItdG9wIj48ZGl2PjxoMyBpZD0ibmItdGl0bGUiPk15IE1pc3Rha2VzPC9oMz48cD5GaW5kIHRoZSBwbGF5cyB0aGF0IGNvc3QgdHJpY2tzIGFuZCBzZWUgd2hhdCB0byB0cnkgbmV4dC48L3A+PC9kaXY+CiAgPGJ1dHRvbiBpZD0ibmItb3BlbiIgdHlwZT0iYnV0dG9uIiBhcmlhLWV4cGFuZGVkPSJmYWxzZSIgYXJpYS1jb250cm9scz0ibmItYm9keSI+UmV2aWV3IG1pc3Rha2VzPC9idXR0b24+PC9kaXY+CiAgPGRpdiBpZD0ibmItYm9keSIgaGlkZGVuPgogICAgPHAgaWQ9Im5iLXN0YXR1cyIgcm9sZT0ic3RhdHVzIj48L3A+CiAgICA8ZGl2IGlkPSJuYi1jb250ZW50IiBoaWRkZW4+CiAgICAgIDxkaXYgY2xhc3M9Im5iLWZpbHRlcnMiPgogICAgICAgIDxsYWJlbD5Qcm9ibGVtIHR5cGU8c2VsZWN0IGlkPSJuYi10eXBlIj48b3B0aW9uIHZhbHVlPSIiPkFsbCBwbGF5czwvb3B0aW9uPjxvcHRpb24+T3BlbmluZyBsZWFkPC9vcHRpb24+PG9wdGlvbj5MYXRlciBsZWFkPC9vcHRpb24+PG9wdGlvbj5Gb2xsb3dpbmcgc3VpdDwvb3B0aW9uPjxvcHRpb24+UnVmZjwvb3B0aW9uPjxvcHRpb24+RGlzY2FyZDwvb3B0aW9uPjwvc2VsZWN0PjwvbGFiZWw+CiAgICAgICAgPGxhYmVsPkhhbmQgcGxheWVkPHNlbGVjdCBpZD0ibmItcm9sZSI+PG9wdGlvbiB2YWx1ZT0iIj5BbGwgaGFuZHM8L29wdGlvbj48b3B0aW9uPkRlY2xhcmVyPC9vcHRpb24+PG9wdGlvbj5EdW1teTwvb3B0aW9uPjxvcHRpb24+RGVmZW5jZTwvb3B0aW9uPjwvc2VsZWN0PjwvbGFiZWw+CiAgICAgICAgPGxhYmVsPkNvbnRyYWN0PHNlbGVjdCBpZD0ibmItc3RyYWluIj48b3B0aW9uIHZhbHVlPSIiPkFsbCBjb250cmFjdHM8L29wdGlvbj48b3B0aW9uIHZhbHVlPSJOVCI+Tm8tdHJ1bXA8L29wdGlvbj48b3B0aW9uIHZhbHVlPSJTIj5TcGFkZXM8L29wdGlvbj48b3B0aW9uIHZhbHVlPSJIIj5IZWFydHM8L29wdGlvbj48b3B0aW9uIHZhbHVlPSJEIj5EaWFtb25kczwvb3B0aW9uPjxvcHRpb24gdmFsdWU9IkMiPkNsdWJzPC9vcHRpb24+PC9zZWxlY3Q+PC9sYWJlbD4KICAgICAgICA8YnV0dG9uIHR5cGU9ImJ1dHRvbiIgaWQ9Im5iLXJlc2V0Ij5DbGVhciBmaWx0ZXJzPC9idXR0b24+CiAgICAgIDwvZGl2PgogICAgICA8ZGl2IGlkPSJuYi1wZXJpb2QiIHJvbGU9Imdyb3VwIiBhcmlhLWxhYmVsPSJNaXN0YWtlcyBieSBwZXJpb2QiPgogICAgICAgIDxidXR0b24gdHlwZT0iYnV0dG9uIiBkYXRhLWRheXM9IjciPkxhc3QgNyBkYXlzPGI+4oCmPC9iPjwvYnV0dG9uPgogICAgICAgIDxidXR0b24gdHlwZT0iYnV0dG9uIiBkYXRhLWRheXM9IjMwIj5MYXN0IDMwIGRheXM8Yj7igKY8L2I+PC9idXR0b24+CiAgICAgICAgPGJ1dHRvbiB0eXBlPSJidXR0b24iIGRhdGEtZGF5cz0iMCI+T3ZlcmFsbDxiPuKApjwvYj48L2J1dHRvbj4KICAgICAgPC9kaXY+CiAgICAgIDxzdHJvbmcgaWQ9Im5iLXRvdGFsIj48L3N0cm9uZz4KICAgICAgPGRpdiBpZD0ibmItY2hhcnQiIHJvbGU9Imdyb3VwIiBhcmlhLWxhYmVsPSJNaXN0YWtlIGhpc3RvZ3JhbSI+PC9kaXY+CiAgICAgIDxkaXYgaWQ9Im5iLWF4aXMiPjwvZGl2PgogICAgICA8cCBpZD0ibmItY2FwdGlvbiIgYXJpYS1saXZlPSJwb2xpdGUiPjwvcD4KICAgICAgPGRpdiBpZD0ibmItbGlzdCI+PC9kaXY+CiAgICAgIDxidXR0b24gdHlwZT0iYnV0dG9uIiBpZD0ibmItbW9yZSIgaGlkZGVuPlNob3cgbW9yZSBwbGF5czwvYnV0dG9uPgogICAgICA8ZGV0YWlscyBpZD0ibmItYmlkcyI+PHN1bW1hcnk+PC9zdW1tYXJ5PjxkaXY+PC9kaXY+PC9kZXRhaWxzPgogICAgICA8cCBjbGFzcz0ibmItZm9vdCI+RWFjaCBwbGF5IGNvdW50cyBvbmNlLCBldmVuIGlmIGl0IGNvc3Qgc2V2ZXJhbCB0cmlja3MuIERvdWJsZS1kdW1teSBhbmFseXNpcyBzZWVzIGFsbCBmb3VyIGhhbmRzLiBBIGxvc2luZyBjaG9pY2UgY2FuIHN0aWxsIGJlIHJlYXNvbmFibGUgd2l0aCBoaWRkZW4gY2FyZHMuIFBlcmlvZHMgaW5jbHVkZSB0b2RheSBpbiBUb3JvbnRvLjwvcD4KICAgIDwvZGl2PgogIDwvZGl2Pgo8L3NlY3Rpb24+CjxzY3JpcHQ+KCgpPT57Cid1c2Ugc3RyaWN0JzsKY29uc3QgZWw9aWQ9PmRvY3VtZW50LmdldEVsZW1lbnRCeUlkKCduYi0nK2lkKTsKY29uc3QgZGF5TXM9ODY0MDAwMDAsZGF5PXM9PkRhdGUucGFyc2UocysnVDAwOjAwOjAwWicpL2RheU1zOwpjb25zdCBmbXQ9bj0+bmV3IERhdGUobipkYXlNcykudG9Mb2NhbGVEYXRlU3RyaW5nKCdlbi1DQScse2RheTonbnVtZXJpYycsbW9udGg6J3Nob3J0Jyx5ZWFyOidudW1lcmljJyx0aW1lWm9uZTonVVRDJ30pOwpjb25zdCBjYXJkPWM9Pih7Uzon4pmgJyxDOifimaMnLEQ6J+KZpicsSDon4pmlJ30pW2NbMF1dKyhjWzFdPT09J1QnPycxMCc6Y1sxXSk7CmNvbnN0IGNvdW50PShuLHdvcmQpPT5uKycgJyt3b3JkKyhuPT09MT8nJzoncycpOwpjb25zdCBsYWJlbD1iPT5wcmFjdGljZUNsb2NrKGIuZGF5KycgJytiLnRpbWUpKycgwrcgQm9hcmQgJytiLmJvYXJkKycgwrcgJytiLmNvbnRyYWN0Owpjb25zdCBub2RlPSh0YWcsdmFsdWUpPT57Y29uc3QgZT1kb2N1bWVudC5jcmVhdGVFbGVtZW50KHRhZyk7ZS50ZXh0Q29udGVudD12YWx1ZTtyZXR1cm4gZX07CmNvbnN0IHNlYXRzPXtOOidOb3J0aCcsRTonRWFzdCcsUzonU291dGgnLFc6J1dlc3QnfTsKY29uc3QgdGlwcz17J09wZW5pbmcgbGVhZCc6J1doaWNoIHN1aXQgY2FuIHlvdSBzZXQgdXAgYmVmb3JlIGRlY2xhcmVyIHRha2VzIGVub3VnaCB0cmlja3M/JywgJ0xhdGVyIGxlYWQnOidXaG8gd2lsbCB3aW4gdGhpcyB0cmljayBhbmQgd2hhdCBjYW4gdGhleSBsZWFkIGJhY2s/JywgJ0ZvbGxvd2luZyBzdWl0JzonQ2FuIGEgc21hbGxlciBjYXJkIGRvIHRoZSBzYW1lIGpvYiwgb3IgZG8geW91IG5lZWQgdG8gd2luIG5vdz8nLFJ1ZmY6J0NhbiB5b3Ugc2F2ZSBhIHRydW1wIG9yIGF2b2lkIGJlaW5nIG92ZXJydWZmZWQ/JyxEaXNjYXJkOidXaGljaCBzdWl0IHN0aWxsIG5lZWRzIGEgZ3VhcmQgb3IgYW4gZW50cnk/J307CmxldCB0b2RheSxwZXJpb2Q9NyxyYW5nZT1udWxsLGxpbWl0PTgsc3RhcnRlZD1mYWxzZSxmaW5pc2hlZD1mYWxzZSxjaGVja2VkPTAsc2tpcHBlZD0wLHdvcmtlcix0aW1lcjsKY29uc3QgcGxheXM9W10sYmlkcz1bXTsKbGV0IGFjdGl2ZVJlcGxheT1udWxsOwpkb2N1bWVudC5hZGRFdmVudExpc3RlbmVyKCd2aXNpYmlsaXR5Y2hhbmdlJywoKT0+e2lmKGRvY3VtZW50LmhpZGRlbilhY3RpdmVSZXBsYXk/LigpfSk7CmNvbnN0IGNvbXBhc3M9J05FU1cnLHN1aXRzPSdTSERDJyxyYW5rPSdBS1FKVDk4NzY1NDMyJzsKZnVuY3Rpb24gcGFydCh0YWcsY2xzLHZhbHVlPScnKXtjb25zdCBuPW5vZGUodGFnLHZhbHVlKTtuLmNsYXNzTmFtZT1jbHM7cmV0dXJuIG59CmZ1bmN0aW9uIGZvbGQocGFyZW50LHRpdGxlLG9wZW49dHJ1ZSl7CiBjb25zdCBib3g9cGFydCgnZGV0YWlscycsJ3JlYy1mb2xkJyk7Ym94Lm9wZW49b3Blbjtib3guYXBwZW5kKG5vZGUoJ3N1bW1hcnknLHRpdGxlKSk7cGFyZW50LmFwcGVuZChib3gpO3JldHVybiBib3gKfQpmdW5jdGlvbiBmYWNlKGMpe3JldHVybiBwYXJ0KCdzcGFuJywncmVjLWZhY2UnKygnSEQnLmluY2x1ZGVzKGNbMF0pPycgcmVjLXJlZCc6JycpLGNhcmQoYykpfQpmdW5jdGlvbiByZWNvcmRQYW5lbChyb290LHgpewogY29uc3Qge2IsaT0tMSxiZXN0LGxpbmVzfT14LHNlcT1iLmNhcmRzLnRyaW0oKS5zcGxpdCgvXHMrLyksc3RyYWluPWIuY29udHJhY3Quc2xpY2UoMSk7CiBjb25zdCBzeW1ib2w9c3RyYWluPT09J05UJz8nTlQnOifimaDimaXimabimaMnW3N1aXRzLmluZGV4T2Yoc3RyYWluKV07CiBjb25zdCB0YXJnZXQ9NitOdW1iZXIoYi5jb250cmFjdFswXSksZGlmZj1OdW1iZXIoYi5yZXN1bHQpLXRhcmdldDsKIGNvbnN0IHJlc3VsdD1kaWZmPDA/J2Rvd24gJysoLWRpZmYpOmRpZmY/J21hZGUgKycrZGlmZjonbWFkZSc7CiBjb25zdCBnYW1lPXBhcnQoJ2RpdicsJ3JlYy1nYW1lJyxiLmNvbnRyYWN0WzBdK3N5bWJvbCsnIGJ5ICcrc2VhdHNbYi5kZWNdKycgwrcgJytyZXN1bHQrJyDCtyAnK2IucmVzdWx0Kycgb2YgMTMgdHJpY2tzJyk7CiByb290LmFwcGVuZChnYW1lKTsKIGNvbnN0IGdyb3VwPWZvbGQocm9vdCwnSGFuZCByZXBsYXknKTsKIGNvbnN0IGZpZWxkPXBhcnQoJ2RpdicsJ3JlYy1maWVsZCcpLGxlZ2VuZD1wYXJ0KCdkaXYnLCdyZWMta2V5JykscGlsZT1wYXJ0KCdkaXYnLCdycC1waWxlJyk7CiBjb25zdCBzdGF0dXM9cGFydCgnZGl2JywncnAtc3RhdHVzJyksc2NvcmU9cGFydCgnc3Ryb25nJywncnAtc2NvcmUnKSxub3RlPXBhcnQoJ3NwYW4nLCdycC1ub3RlJyk7CiBzdGF0dXMuc2V0QXR0cmlidXRlKCdhcmlhLWxpdmUnLCdwb2xpdGUnKTtzdGF0dXMuYXBwZW5kKHNjb3JlLG5vdGUpOwogY29uc3QgY29udHJvbHM9cGFydCgnZGl2JywncnAtY29udHJvbHMnKSxtYWluPXBhcnQoJ2RpdicsJ3JwLW1haW4nKSxleHRyYT1wYXJ0KCdkaXYnLCdycC1leHRyYScpOwogbGV0IGN1dG9mZj0wLG1vZGU9J2FjdHVhbCcsdGltZXI9bnVsbCxwbGF5aW5nPWZhbHNlLGNhcmRzPXNlcSxvcmRlcj1iLnNlYXRzOwogY29uc3QgcmVkdWNlZD1tYXRjaE1lZGlhKCcocHJlZmVycy1yZWR1Y2VkLW1vdGlvbjogcmVkdWNlKScpOwogZnVuY3Rpb24gYnV0dG9uKHBhcmVudCx0ZXh0LGNscyxmbil7CiAgY29uc3QgYnRuPXBhcnQoJ2J1dHRvbicsJ3JwLScrY2xzLHRleHQpO2J0bi50eXBlPSdidXR0b24nO2J0bi5vbmNsaWNrPWZuO3BhcmVudC5hcHBlbmQoYnRuKTtyZXR1cm4gYnRuOwogfQogZnVuY3Rpb24gc3RvcCgpewogIGNsZWFyVGltZW91dCh0aW1lcik7cGxheWluZz1mYWxzZTtwbGF5LnRleHRDb250ZW50PSfilrbvuI4gUGxheSc7CiAgaWYoYWN0aXZlUmVwbGF5PT09c3RvcClhY3RpdmVSZXBsYXk9bnVsbDsKIH0KIGZ1bmN0aW9uIHN0ZXAocG9zKXtzdG9wKCk7bW92ZShwb3MpfQogY29uc3QgcHJldlRyaWNrPWJ1dHRvbihtYWluLCfCqyBUcmljaycsJ3ByZXYtdHJpY2snLCgpPT5zdGVwKE1hdGgubWF4KDAsY3V0b2ZmLTQpKSk7CiBjb25zdCBiYWNrPWJ1dHRvbihtYWluLCfigLkgQ2FyZCcsJ2JhY2snLCgpPT5zdGVwKGN1dG9mZi0xKSk7CiBjb25zdCBwbGF5PWJ1dHRvbihtYWluLCfilrbvuI4gUGxheScsJ3BsYXknLCgpPT57CiAgaWYocGxheWluZyl7c3RvcCgpO3JldHVybn0KICBhY3RpdmVSZXBsYXk/LigpOwogIGlmKGN1dG9mZj09PWNhcmRzLmxlbmd0aCltb3ZlKG1vZGU9PT0nYWN0dWFsJz8wOmkpOwogIGFjdGl2ZVJlcGxheT1zdG9wO3BsYXlpbmc9dHJ1ZTtwbGF5LnRleHRDb250ZW50PSfihaEgUGF1c2UnO2FkdmFuY2UoKTsKIH0pOwogY29uc3QgbmV4dD1idXR0b24obWFpbiwnQ2FyZCDigLonLCduZXh0JywoKT0+c3RlcChjdXRvZmYrMSkpOwogY29uc3QgbmV4dFRyaWNrPWJ1dHRvbihtYWluLCdUcmljayDCuycsJ25leHQtdHJpY2snLCgpPT5zdGVwKE1hdGgubWluKGNhcmRzLmxlbmd0aCxjdXRvZmYrNCkpKTsKIFtwcmV2VHJpY2ssYmFjayxuZXh0LG5leHRUcmlja10uZm9yRWFjaCgoYnRuLGspPT5idG4uc2V0QXR0cmlidXRlKCdhcmlhLWxhYmVsJyxbJ0JhY2sgb25lIHRyaWNrJywnUHJldmlvdXMgY2FyZCcsJ05leHQgY2FyZCcsJ0ZvcndhcmQgb25lIHRyaWNrJ11ba10pKTsKIGNvbnN0IHByb2dyZXNzPXBhcnQoJ2lucHV0JywncnAtc2xpZGVyJyk7cHJvZ3Jlc3MudHlwZT0ncmFuZ2UnO3Byb2dyZXNzLm1pbj0wO3Byb2dyZXNzLnN0ZXA9MTsKIHByb2dyZXNzLnNldEF0dHJpYnV0ZSgnYXJpYS1sYWJlbCcsJ0NhcmRzIHBsYXllZCcpO3Byb2dyZXNzLm9uaW5wdXQ9KCk9PnN0ZXAoTnVtYmVyKHByb2dyZXNzLnZhbHVlKSk7CiBjb25zdCBjb3VudGVyPXBhcnQoJ3NwYW4nLCdycC1jb3VudGVyJyksdHJhY2s9cGFydCgnZGl2JywncnAtdHJhY2snKTt0cmFjay5hcHBlbmQocHJvZ3Jlc3MsY291bnRlcik7CiBidXR0b24oZXh0cmEsJ1N0YXJ0Jywnc3RhcnQnLCgpPT5zdGVwKDApKTsKIGlmKGk+PTApYnV0dG9uKGV4dHJhLCdNeSBkZWNpc2lvbicsJ2RlY2lzaW9uJywoKT0+c3RlcChpKSk7CiBidXR0b24oZXh0cmEsJ0VuZCcsJ2VuZCcsKCk9PnN0ZXAoY2FyZHMubGVuZ3RoKSk7CiBjb25zdCBzcGVlZD1wYXJ0KCdzZWxlY3QnLCdycC1zcGVlZCcpO3NwZWVkLnNldEF0dHJpYnV0ZSgnYXJpYS1sYWJlbCcsJ1JlcGxheSBzcGVlZCcpOwogZm9yKGNvbnN0IFtkZWxheSxsYWJlbF0gb2YgW1sxNTUwLCdTbG93J10sWzkwMCwnTm9ybWFsJ10sWzQ3MCwnRmFzdCddXSlzcGVlZC5hZGQobmV3IE9wdGlvbihsYWJlbCxkZWxheSxmYWxzZSxkZWxheT09PTkwMCkpOwogZXh0cmEuYXBwZW5kKHNwZWVkKTsKIGNvbnRyb2xzLmFwcGVuZCh0cmFjayxtYWluLGV4dHJhKTsKIGdyb3VwLmFwcGVuZChmaWVsZCxzdGF0dXMsY29udHJvbHMsbGVnZW5kKTsKIGlmKGxpbmVzKXsKICBjb25zdCBjb21wYXJlPWZvbGQoZ3JvdXAsJ0NvbXBhcmUgd2l0aCBiZXN0IHBsYXknLGZhbHNlKTsKICBjb21wYXJlLmFwcGVuZChub2RlKCdwJywnQ2hvb3NlIGEgbGluZSwgdGhlbiBwcmVzcyBQbGF5LiBUaGUgZXhhbXBsZXMgc3RhcnQgYXQgeW91ciBkZWNpc2lvbiBhbmQgc3RvcCB3aGVuIHRoZSB0cmljayBkaWZmZXJlbmNlIGFwcGVhcnMuJykpOwogIGNvbnN0IG1vZGVzPXBhcnQoJ2RpdicsJ3JlYy10YWJzJyk7Y29tcGFyZS5hcHBlbmQobW9kZXMpOwogIGZvcihjb25zdCBba2V5LHRpdGxlXSBvZiBbWydhY3R1YWwnLCdBY3R1YWwgaGFuZCddLFsncGxheWVkJywnRERTIGFmdGVyICcrY2FyZChzZXFbaV0pXSxbJ2JldHRlcicsJ0REUyBhZnRlciAnK2NhcmQoYmVzdCldXSl7CiAgIGNvbnN0IGJ0bj1idXR0b24obW9kZXMsdGl0bGUsa2V5LCgpPT57CiAgICBtb2RlPWtleTtjYXJkcz1zZXE7b3JkZXI9Yi5zZWF0czsKICAgIGlmKGtleSE9PSdhY3R1YWwnKXsKICAgICBjb25zdCBzdGFydD1pLWklNDsKICAgICBjYXJkcz1zZXEuc2xpY2UoMCxzdGFydCkuY29uY2F0KGxpbmVzW2tleV0uZmxhdE1hcCh0PT50LmNhcmRzKSk7CiAgICAgb3JkZXI9Yi5zZWF0cy5zbGljZSgwLHN0YXJ0KStsaW5lc1trZXldLm1hcCh0PT50LmNhcmRzLm1hcCgoXyxrKT0+Y29tcGFzc1sodC5sZWFkZXIrayklNF0pLmpvaW4oJycpKS5qb2luKCcnKTsKICAgIH0KICAgIGZvcihjb25zdCBvdGhlciBvZiBtb2Rlcy5jaGlsZHJlbilvdGhlci5zZXRBdHRyaWJ1dGUoJ2FyaWEtcHJlc3NlZCcsb3RoZXI9PT1idG4pOwogICAgc3RlcChpKTsKICAgfSk7CiAgIGJ0bi5zZXRBdHRyaWJ1dGUoJ2FyaWEtcHJlc3NlZCcsa2V5PT09J2FjdHVhbCcpOwogIH0KIH0KIGNvbnN0IHBhbmVscz1bXTsKIGIuZGVhbC5zbGljZSgyKS50cmltKCkuc3BsaXQoL1xzKy8pLmZvckVhY2goKGhhbmQsbik9PnsKICBjb25zdCBzPWNvbXBhc3Nbbl0scGFuZWw9cGFydCgnZGl2JywncmVjLWhhbmQgcmVjLScrcyk7CiAgY29uc3QgbmFtZT1wYXJ0KCdkaXYnLCdyZWMtbmFtZScsc2VhdHNbc10rKHM9PT1iLm1lPycgwrcgWW91JzonJykpOwogIGNvbnN0IHBvaW50cz1bLi4uaGFuZF0ucmVkdWNlKChwLHIpPT5wKyh7QTo0LEs6MyxROjIsSjoxfVtyXXx8MCksMCk7CiAgbmFtZS5hcHBlbmQobm9kZSgnc21hbGwnLChzPT09Yi5kZWM/J0RlY2xhcmVyJzpjb21wYXNzWyhuKzIpJTRdPT09Yi5kZWM/J0R1bW15JzonRGVmZW5jZScpKycgwrcgJytwb2ludHMrJyBIQ1AnKSk7CiAgcGFuZWwuYXBwZW5kKG5hbWUpOwogIGhhbmQuc3BsaXQoJy4nKS5mb3JFYWNoKChoLGopPT57CiAgIGNvbnN0IHN1aXQ9cGFydCgnZGl2JywncmVjLXN1aXQnKTtzdWl0LmFwcGVuZChwYXJ0KCdiJyxqPT09MXx8aj09PTI/J3JlYy1yZWQnOicnLCfimaDimaXimabimaMnW2pdKSk7CiAgIGZvcihjb25zdCByIG9mIHJhbmspewogICAgaWYoIWguaW5jbHVkZXMocikpY29udGludWU7CiAgICBjb25zdCBjPXN1aXRzW2pdK3IsdGlsZT1wYXJ0KCdzcGFuJywncmVjLXJhbmsnLHI9PT0nVCc/JzEwJzpyKTsKICAgIHRpbGUuZGF0YXNldC5jYXJkPWM7CiAgICBpZihjPT09c2VxW2ldKXRpbGUuY2xhc3NMaXN0LmFkZCgncmVjLWJhZCcpOwogICAgaWYoYz09PWJlc3QpdGlsZS5jbGFzc0xpc3QuYWRkKCdyZWMtZ29vZCcpOwogICAgc3VpdC5hcHBlbmQodGlsZSk7CiAgIH0KICAgc3VpdC5hcHBlbmQocGFydCgnc3BhbicsJ3JwLXZvaWQnLCfigJMnKSk7cGFuZWwuYXBwZW5kKHN1aXQpOwogIH0pOwogIHBhbmVscy5wdXNoKHBhbmVsKTtmaWVsZC5hcHBlbmQocGFuZWwpOwogfSk7CiBmaWVsZC5hcHBlbmQocGlsZSk7CiBjb25zdCByYW5rcz1bLi4uZmllbGQucXVlcnlTZWxlY3RvckFsbCgnLnJlYy1yYW5rJyldOwogZnVuY3Rpb24gd2lubmVyKHQpewogIGNvbnN0IHN0YXJ0PXQqNDsKICBjb25zdCB2YWx1ZXM9Y2FyZHMuc2xpY2Uoc3RhcnQsc3RhcnQrNCkubWFwKGM9PihjWzBdPT09c3RyYWluPzI2OmNbMF09PT1jYXJkc1tzdGFydF1bMF0/MTM6MCktcmFuay5pbmRleE9mKGNbMV0pKTsKICByZXR1cm4gc3RhcnQrdmFsdWVzLmluZGV4T2YoTWF0aC5tYXgoLi4udmFsdWVzKSk7CiB9CiBmdW5jdGlvbiBtb3ZlKHRvKXsKICBjb25zdCBwb3M9TWF0aC5taW4oY2FyZHMubGVuZ3RoLE1hdGgubWF4KDAsdG8pKSxmb3J3YXJkPXBvcz09PWN1dG9mZisxLHJldmVyc2U9cG9zPT09Y3V0b2ZmLTE7CiAgY29uc3QgYz1jYXJkc1tNYXRoLm1pbihwb3MsY3V0b2ZmKV0sc291cmNlPXJhbmtzLmZpbmQobj0+bi5kYXRhc2V0LmNhcmQ9PT1jKTsKICBjb25zdCBvbGQ9KGZvcndhcmQ/c291cmNlOnJldmVyc2U/cGlsZS5xdWVyeVNlbGVjdG9yKCdbZGF0YS1pbmRleD0iJytwb3MrJyJdJyk6bnVsbCk/LmdldEJvdW5kaW5nQ2xpZW50UmVjdCgpOwogIGN1dG9mZj1wb3M7CiAgY29uc3QgdXNlZD1uZXcgU2V0KGNhcmRzLnNsaWNlKDAscG9zKSk7CiAgZm9yKGNvbnN0IHRpbGUgb2YgcmFua3MpdGlsZS5oaWRkZW49dXNlZC5oYXModGlsZS5kYXRhc2V0LmNhcmQpOwogIGZvcihjb25zdCBzdWl0IG9mIGZpZWxkLnF1ZXJ5U2VsZWN0b3JBbGwoJy5yZWMtc3VpdCcpKXN1aXQubGFzdENoaWxkLmhpZGRlbj0hIXN1aXQucXVlcnlTZWxlY3RvcignLnJlYy1yYW5rOm5vdChbaGlkZGVuXSknKTsKICBjb25zdCBlbmRlZD1wb3M9PT1jYXJkcy5sZW5ndGgsY29tcGxldGU9cG9zPjAmJnBvcyU0PT09MCxkZWNpc2lvbj1wb3M9PT1pOwogIGNvbnN0IHNob3dMYXN0PWNvbXBsZXRlOwogIGNvbnN0IHN0YXJ0PXNob3dMYXN0P3Bvcy00OnBvcy1wb3MlNDsKICBjb25zdCB3aW49c2hvd0xhc3Q/d2lubmVyKHN0YXJ0LzQpOi0xOwogIGxldCBucz0wOwogIGZvcihsZXQgaj0wO2o8TWF0aC5mbG9vcihwb3MvNCk7aisrKWlmKCdOUycuaW5jbHVkZXMob3JkZXJbd2lubmVyKGopXSkpbnMrKzsKICBwaWxlLnJlcGxhY2VDaGlsZHJlbigpOwogIGZvcihsZXQgaj1zdGFydDtqPHBvcztqKyspewogICBjb25zdCBzPW9yZGVyW2pdLHRpbGU9cGFydCgnZGl2JywncnAtY2FyZCBycC0nK3MpOwogICB0aWxlLmRhdGFzZXQuaW5kZXg9ajt0aWxlLmFwcGVuZChub2RlKCdzbWFsbCcscyksZmFjZShjYXJkc1tqXSkpOwogICBpZihqPT09d2luKXRpbGUuY2xhc3NMaXN0LmFkZCgncnAtd29uJyk7CiAgIGlmKGo9PT1pKXRpbGUuY2xhc3NMaXN0LmFkZChtb2RlPT09J2JldHRlcic/J3JlYy1nb29kJzoncmVjLWJhZCcpOwogICBwaWxlLmFwcGVuZCh0aWxlKTsKICB9CiAgaWYoIXBpbGUuY2hpbGRFbGVtZW50Q291bnQpcGlsZS5hcHBlbmQocGFydCgnc3BhbicsJ3JwLWxlYWQnLHNlYXRzW29yZGVyW3Bvc11dKycgbGVhZHMnKSk7CiAgY29uc3QgdGFyZ2V0PWZvcndhcmQ/cGlsZS5sYXN0Q2hpbGQ6c291cmNlOwogIGlmKG9sZD8ud2lkdGgmJnRhcmdldD8uYW5pbWF0ZSYmIXJlZHVjZWQubWF0Y2hlcyl7CiAgIGNvbnN0IGVuZD10YXJnZXQuZ2V0Qm91bmRpbmdDbGllbnRSZWN0KCk7CiAgIGNvbnN0IGR4PW9sZC54K29sZC53aWR0aC8yLWVuZC54LWVuZC53aWR0aC8yLGR5PW9sZC55K29sZC5oZWlnaHQvMi1lbmQueS1lbmQuaGVpZ2h0LzI7CiAgIHRhcmdldC5hbmltYXRlKFt7dHJhbnNmb3JtOid0cmFuc2xhdGUoJytkeCsncHgsJytkeSsncHgpIHNjYWxlKC43NSknfSx7dHJhbnNmb3JtOidub25lJ31dLHtkdXJhdGlvbjozMjAsZWFzaW5nOidlYXNlLW91dCd9KTsKICB9CiAgcGFuZWxzLmZvckVhY2goKHBhbmVsLG4pPT5wYW5lbC5jbGFzc0xpc3QudG9nZ2xlKCdycC10dXJuJywhZW5kZWQmJmNvbXBhc3Nbbl09PT1vcmRlcltwb3NdKSk7CiAgc2NvcmUudGV4dENvbnRlbnQ9J1RyaWNrICcrKDErc3RhcnQvNCkrJyAvIDEzICDCtyAgTlMgJytucysnICDCtyAgRVcgJysoTWF0aC5mbG9vcihwb3MvNCktbnMpOwogIG5vdGUudGV4dENvbnRlbnQ9ZGVjaXNpb24/J1lvdXIgZGVjaXNpb24gwrcgJytzZWF0c1tvcmRlcltwb3NdXSsnIHRvIHBsYXknOnNob3dMYXN0P3NlYXRzW29yZGVyW3dpbl1dKycgd2lucyB3aXRoICcrY2FyZChjYXJkc1t3aW5dKSsoZW5kZWQ/KG1vZGU9PT0nYWN0dWFsJz8nIMK3IEJvYXJkIGNvbXBsZXRlJzonIMK3IEV4YW1wbGUgZW5kcycpOicnKTpzZWF0c1tvcmRlcltwb3NdXSsnIHRvIHBsYXknOwogIHByb2dyZXNzLm1heD1jYXJkcy5sZW5ndGg7cHJvZ3Jlc3MudmFsdWU9cG9zO2NvdW50ZXIudGV4dENvbnRlbnQ9cG9zKycgLyAnK2NhcmRzLmxlbmd0aDsKICBiYWNrLmRpc2FibGVkPXByZXZUcmljay5kaXNhYmxlZD0hcG9zO25leHQuZGlzYWJsZWQ9bmV4dFRyaWNrLmRpc2FibGVkPWVuZGVkOwogIGxlZ2VuZC50ZXh0Q29udGVudD0obW9kZT09PSdhY3R1YWwnPydBY3R1YWwgcGxheSc6J0REUyBleGFtcGxlIGFmdGVyICcrY2FyZChjYXJkc1tpXSkpKyhpPDA/Jyc6JyDCtyBQbGF5ZWQgJytjYXJkKHNlcVtpXSkrJyAob3JhbmdlKScrKGJlc3Q/JyDCtyBUcnkgJytjYXJkKGJlc3QpKycgKGdyZWVuKSc6JycpKTsKICBpZihlbmRlZHx8KGRlY2lzaW9uJiZmb3J3YXJkKSlzdG9wKCk7CiB9CiBmdW5jdGlvbiBhZHZhbmNlKCl7CiAgaWYoIXBsYXlpbmd8fCFyb290LmlzQ29ubmVjdGVkfHxncm91cC5jbG9zZXN0KCdkZXRhaWxzOm5vdChbb3Blbl0pLFtoaWRkZW5dJyl8fGRvY3VtZW50LmhpZGRlbil7c3RvcCgpO3JldHVybn0KICBtb3ZlKGN1dG9mZisxKTsKICBpZihwbGF5aW5nKXRpbWVyPXNldFRpbWVvdXQoYWR2YW5jZSxOdW1iZXIoc3BlZWQudmFsdWUpKihjdXRvZmYlND09PTA/MS43NToxKSk7CiB9CiBmb3IobGV0IGJveD1ncm91cDtib3g7Ym94PWJveC5wYXJlbnRFbGVtZW50Py5jbG9zZXN0KCdkZXRhaWxzJykpYm94LmFkZEV2ZW50TGlzdGVuZXIoJ3RvZ2dsZScsKCk9PntpZighYm94Lm9wZW4pc3RvcCgpfSk7CiBtb3ZlKDApOwp9CmZ1bmN0aW9uIGF0dGFjaChpdGVtLHgpewogZnVuY3Rpb24gYnVpbGQoKXtpZihpdGVtLm9wZW4mJiFpdGVtLnF1ZXJ5U2VsZWN0b3IoJy5yZWMtZ2FtZScpKXJlY29yZFBhbmVsKGl0ZW0seCl9CiBpdGVtLmFkZEV2ZW50TGlzdGVuZXIoJ3RvZ2dsZScsYnVpbGQpOwogcmV0dXJuIGl0ZW07Cn0KCmZ1bmN0aW9uIHJvdyh4KXsKIGNvbnN0IHtiLGkscm9sZSx0eXBlLGJlZm9yZSxhZnRlcixiZXN0fT14LHNlcT1iLmNhcmRzLnRyaW0oKS5zcGxpdCgvXHMrLyksc3RhcnQ9aS1pJTQ7CiBjb25zdCBpdGVtPWRvY3VtZW50LmNyZWF0ZUVsZW1lbnQoJ2RldGFpbHMnKSxzdW1tYXJ5PW5vZGUoJ3N1bW1hcnknLGxhYmVsKGIpKycgwrcgVHJpY2sgJysoMStzdGFydC80KSk7CiBzdW1tYXJ5LmFwcGVuZChub2RlKCdzcGFuJyxyb2xlKycgwrcgJyt0eXBlKycgwrcgJytjYXJkKHNlcVtpXSkrJyDCtyAnK2NvdW50KGJlZm9yZS1hZnRlciwndHJpY2snKSsnIGxvc3QnKSk7CiBpdGVtLmFwcGVuZChzdW1tYXJ5KTsKIGNvbnN0IHByaW9yPXNlcS5zbGljZShzdGFydCxpKS5tYXAoKGMsaik9PnNlYXRzW2Iuc2VhdHNbc3RhcnQral1dKycgJytjYXJkKGMpKTsKIGl0ZW0uYXBwZW5kKG5vZGUoJ3AnLGIudGFibGUucmVwbGFjZSgnVEFCTEUtJywnVGFibGUgJykrJyDCtyAnK3NlYXRzW2IuZGVjXSsnIGRlY2xhcmVkLiAnKyhwcmlvci5sZW5ndGg/J0JlZm9yZSB5b3UgcGxheWVkLCB0aGUgY2FyZHMgd2VyZSAnK3ByaW9yLmpvaW4oJyDihpIgJykrJy4nOidZb3UgbGVkIHRoaXMgdHJpY2suJykpKTsKIGl0ZW0uYXBwZW5kKG5vZGUoJ3N0cm9uZycsJ1lvdSBwbGF5ZWQgJytjYXJkKHNlcVtpXSkrJyBmcm9tICcrc2VhdHNbYi5zZWF0c1tpXV0rJy4gJysoYmVzdD8nVHJ5ICcrY2FyZChiZXN0KSsnIGluc3RlYWQuJzonJykpKTsKIGl0ZW0uYXBwZW5kKG5vZGUoJ3AnLCdXaXRoIGJlc3QgcGxheSBmcm9tIGhlcmUsIHlvdXIgc2lkZeKAmXMgdG90YWwgZmVsbCBmcm9tICcrYmVmb3JlKycgdG8gJythZnRlcisnIHRyaWNrcy4gJyt0aXBzW3R5cGVdKSk7CiBpZih0eXBlPT09J1J1ZmYnJiZpJTQ+PTImJmJlc3QmJmJlc3RbMF0hPT1zZXFbaV1bMF0pewogICBjb25zdCB0dXJuPXNlcS5zbGljZShzdGFydCxpKSx0cnVtcD1iLmNvbnRyYWN0LnNsaWNlKDEpOwogICBjb25zdCBzdHJlbmd0aD1jPT4oY1swXT09PXRydW1wPzI2OmNbMF09PT10dXJuWzBdWzBdPzEzOjApLSdBS1FKVDk4NzY1NDMyJy5pbmRleE9mKGNbMV0pOwogICBpZih0dXJuLmV2ZXJ5KGM9PnN0cmVuZ3RoKGMpPD1zdHJlbmd0aChzZXFbaS0yXSkpKWl0ZW0uYXBwZW5kKG5vZGUoJ3AnLCdUaGUgb3RoZXIgaGFuZOKAmXMgJytjYXJkKHNlcVtpLTJdKSsnIHdhcyBhbHJlYWR5IHdpbm5pbmcgd2hlbiB5b3UgcGxheWVkLiBEaXNjYXJkaW5nICcrY2FyZChiZXN0KSsnIHNhdmVzIHlvdXIgdHJ1bXAgZm9yIGFub3RoZXIgdHJpY2suJykpOwogfQogY29uc3QgdXNlZD1uZXcgU2V0KHNlcS5zbGljZSgwLGkpKTsKIGNvbnN0IGhvbGRpbmc9Yi5kZWFsLnNsaWNlKDIpLnNwbGl0KC9ccysvKVsnTkVTVycuaW5kZXhPZihiLnNlYXRzW2ldKV0uc3BsaXQoJy4nKS5tYXAoKHIsaik9PifimaDimaXimabimaMnW2pdKyhbLi4ucl0uZmlsdGVyKHY9PiF1c2VkLmhhcygnU0hEQydbal0rdikpLmpvaW4oJycpLnJlcGxhY2UoJ1QnLCcxMCcpfHwn4oCTJykpOwogaXRlbS5hcHBlbmQobm9kZSgncCcsJ0NhcmRzIGxlZnQgYmVmb3JlIHRoaXMgcGxheSDCtyAnK2hvbGRpbmcuam9pbignICAgJykpKTsKIHJldHVybiBhdHRhY2goaXRlbSx4KTsKfQpmdW5jdGlvbiByZW5kZXIoKXsKIGNvbnN0IHN0cmFpbj1lbCgnc3RyYWluJykudmFsdWU7CiBjb25zdCBtYXRjaGluZz1wbGF5cy5maWx0ZXIoeD0+KCFlbCgndHlwZScpLnZhbHVlfHx4LnR5cGU9PT1lbCgndHlwZScpLnZhbHVlKSYmKCFlbCgncm9sZScpLnZhbHVlfHx4LnJvbGU9PT1lbCgncm9sZScpLnZhbHVlKSYmKCFzdHJhaW58fHguYi5jb250cmFjdC5zbGljZSgxKT09PXN0cmFpbikpOwogY29uc3QgcmVjZW50PSh4LG4pPT4hbnx8eC5iLmFnZTxuOwogZm9yKGNvbnN0IGJ1dHRvbiBvZiBlbCgncGVyaW9kJykuY2hpbGRyZW4pewogIGNvbnN0IG49TnVtYmVyKGJ1dHRvbi5kYXRhc2V0LmRheXMpOwogIGJ1dHRvbi5zZXRBdHRyaWJ1dGUoJ2FyaWEtcHJlc3NlZCcsbj09PXBlcmlvZCk7CiAgYnV0dG9uLnF1ZXJ5U2VsZWN0b3IoJ2InKS50ZXh0Q29udGVudD1tYXRjaGluZy5maWx0ZXIoeD0+cmVjZW50KHgsbikpLmxlbmd0aDsKIH0KIGNvbnN0IGl0ZW1zPW1hdGNoaW5nLmZpbHRlcih4PT5yZWNlbnQoeCxwZXJpb2QpKTsKIGNvbnN0IHNwYW49cGVyaW9kfHxNYXRoLm1heCgxLG9sZGVzdCsxKSxzdGVwPU1hdGguY2VpbChzcGFuLzMwKSxmaXJzdD10b2RheS1zcGFuKzE7CiBjb25zdCBiaW5zPUFycmF5LmZyb20oe2xlbmd0aDpNYXRoLmNlaWwoc3Bhbi9zdGVwKX0sKF8saSk9Pih7ZnJvbTpmaXJzdCtpKnN0ZXAsdG86TWF0aC5taW4odG9kYXksZmlyc3QrKGkrMSkqc3RlcC0xKSxuOjB9KSk7CiBmb3IoY29uc3QgeCBvZiBpdGVtcyliaW5zW01hdGguZmxvb3IoKHRvZGF5LXguYi5hZ2UtZmlyc3QpL3N0ZXApXS5uKys7CiBjb25zdCBwZWFrPU1hdGgubWF4KDEsLi4uYmlucy5tYXAoeD0+eC5uKSk7CiBlbCgnY2hhcnQnKS5yZXBsYWNlQ2hpbGRyZW4oKTsKIGZvcihjb25zdCBiaW4gb2YgYmlucyl7CiAgY29uc3QgYnRuPW5vZGUoJ2J1dHRvbicsJycpLGJhcj1ub2RlKCdpJywnJyk7CiAgYnRuLnR5cGU9J2J1dHRvbic7YnRuLmRpc2FibGVkPSFiaW4ubjsKICBjb25zdCB0aXRsZT1mbXQoYmluLmZyb20pKyhiaW4udG89PT1iaW4uZnJvbT8nJzonIOKAkyAnK2ZtdChiaW4udG8pKTsKICBidG4udGl0bGU9dGl0bGUrJyDCtyAnK2NvdW50KGJpbi5uLCdtaXN0YWtlJyk7YnRuLnNldEF0dHJpYnV0ZSgnYXJpYS1sYWJlbCcsYnRuLnRpdGxlKTsKICBidG4uc2V0QXR0cmlidXRlKCdhcmlhLXByZXNzZWQnLHJhbmdlPy5mcm9tPT09YmluLmZyb20pOwogIGJhci5zdHlsZS5oZWlnaHQ9KGJpbi5uL3BlYWsqODApKyclJzsKICBpZihiaW4ubiYmKGJpbnMubGVuZ3RoPD0xMHx8ZWwoJ2NoYXJ0JykuY2xpZW50V2lkdGgvYmlucy5sZW5ndGg+U3RyaW5nKHBlYWspLmxlbmd0aCo4KzUpKWJhci5hcHBlbmQobm9kZSgnYicsYmluLm4pKTsKICBidG4uYXBwZW5kKGJhcik7ZWwoJ2NoYXJ0JykuYXBwZW5kKGJ0bik7CiAgYnRuLm9uY2xpY2s9KCk9PntyYW5nZT1yYW5nZT8uZnJvbT09PWJpbi5mcm9tP251bGw6ey4uLmJpbix0aXRsZX07bGltaXQ9ODtyZW5kZXIoKTtlbCgnY2hhcnQnKS5jaGlsZHJlbltiaW5zLmluZGV4T2YoYmluKV0uZm9jdXMoe3ByZXZlbnRTY3JvbGw6dHJ1ZX0pfTsKIH0KIGVsKCdheGlzJykucmVwbGFjZUNoaWxkcmVuKG5vZGUoJ3NwYW4nLGZtdChmaXJzdCkpLG5vZGUoJ3NwYW4nLHN0ZXA9PT0xPydEYWlseSc6c3RlcCsnLWRheSBncm91cHMnKSxub2RlKCdzcGFuJyxmbXQodG9kYXkpKSk7CiBlbCgndG90YWwnKS50ZXh0Q29udGVudD0oZmluaXNoZWQ/Jyc6J1NvIGZhciDCtyAnKStjb3VudChpdGVtcy5sZW5ndGgsJ21pc3Rha2UnKSsnIMK3ICcrY291bnQoaXRlbXMucmVkdWNlKChuLHgpPT5uK3guYmVmb3JlLXguYWZ0ZXIsMCksJ3RyaWNrJykrJyBsb3N0JzsKIGNvbnN0IG9wZW5lZD1uZXcgTWFwKFsuLi5lbCgnbGlzdCcpLmNoaWxkcmVuXS5tYXAoZT0+W2UuX3BsYXksZV0pKTsKIGNvbnN0IHZpc2libGU9eD0+IXJhbmdlfHwodG9kYXkteC5iLmFnZT49cmFuZ2UuZnJvbSYmdG9kYXkteC5iLmFnZTw9cmFuZ2UudG8pOwogY29uc3QgbGlzdD1pdGVtcy5maWx0ZXIodmlzaWJsZSk7CiBlbCgnY2FwdGlvbicpLnRleHRDb250ZW50PXJhbmdlP3JhbmdlLnRpdGxlKycgwrcgJytjb3VudChsaXN0Lmxlbmd0aCwncGxheScpKycuIFNlbGVjdCB0aGUgYmFyIGFnYWluIHRvIGNsZWFyLic6bGlzdC5sZW5ndGg/J1NlbGVjdCBhIGJhciB0byBuYXJyb3cgdGhlIGxpc3QuIE9wZW4gYSBwbGF5IHRvIHNlZSB0aGUgY2FyZHMuJzohZmluaXNoZWQ/J0NoZWNraW5nIHlvdXIgYm9hcmRz4oCmJzohY2hlY2tlZD8nTm8gdmVyaWZpZWQgcGxheXMgdG8gcmV2aWV3Lic6IW1hdGNoaW5nLmxlbmd0aCYmcGxheXMubGVuZ3RoPydObyBwbGF5cyBtYXRjaCB0aGVzZSBmaWx0ZXJzLic6J05vIG1pc3Rha2VzIGZvdW5kIGZvciB0aGlzIHNlbGVjdGlvbi4nOwogZWwoJ2xpc3QnKS5yZXBsYWNlQ2hpbGRyZW4oLi4ubGlzdC5zbGljZSgwLGxpbWl0KS5tYXAoeD0+e2NvbnN0IGU9b3BlbmVkLmdldCh4KXx8cm93KHgpO2UuX3BsYXk9eDtyZXR1cm4gZX0pKTtlbCgnbW9yZScpLmhpZGRlbj1saXN0Lmxlbmd0aDw9bGltaXQ7CiBjb25zdCBhZHZpY2U9Ymlkcy5maWx0ZXIoeD0+cmVjZW50KHgscGVyaW9kKSYmdmlzaWJsZSh4KSYmKCFzdHJhaW58fHguYi5jb250cmFjdC5zbGljZSgxKT09PXN0cmFpbikpOwogZWwoJ2JpZHMnKS5oaWRkZW49IWFkdmljZS5sZW5ndGh8fCEhZWwoJ3R5cGUnKS52YWx1ZXx8ISFlbCgncm9sZScpLnZhbHVlOwogZWwoJ2JpZHMnKS5xdWVyeVNlbGVjdG9yKCdzdW1tYXJ5JykudGV4dENvbnRlbnQ9J0JpZGRpbmcgc3VnZ2VzdGlvbnMgKCcrYWR2aWNlLmxlbmd0aCsnKSDCtyBFeGNsdWRlZCBmcm9tIHRvdGFscyc7CiBjb25zdCBiaWRCb3g9ZWwoJ2JpZHMnKS5xdWVyeVNlbGVjdG9yKCdkaXYnKTsKIGJpZEJveC5yZXBsYWNlQ2hpbGRyZW4oKTsKIGNvbnN0IGZpbGw9KCk9PntpZihlbCgnYmlkcycpLm9wZW4mJiFiaWRCb3guY2hpbGRFbGVtZW50Q291bnQpZm9yKGNvbnN0IHggb2YgYWR2aWNlKXtjb25zdCBpdGVtPWZvbGQoYmlkQm94LGxhYmVsKHguYiksZmFsc2UpO2l0ZW0uYXBwZW5kKG5vZGUoJ3AnLHguYWR2aWNlLmpvaW4oJyAnKSkpO2F0dGFjaChpdGVtLHgpfX07CiBlbCgnYmlkcycpLm9udG9nZ2xlPWZpbGw7ZmlsbCgpOwp9CmxldCBvbGRlc3Q9MDsKZnVuY3Rpb24gcmVzZXQoKXtyYW5nZT1udWxsO2xpbWl0PTg7cmVuZGVyKCl9CmZvcihjb25zdCBidXR0b24gb2YgZWwoJ3BlcmlvZCcpLmNoaWxkcmVuKWJ1dHRvbi5vbmNsaWNrPSgpPT57cGVyaW9kPU51bWJlcihidXR0b24uZGF0YXNldC5kYXlzKTtyZXNldCgpfTsKZm9yKGNvbnN0IGtleSBvZiBbJ3JvbGUnLCd0eXBlJywnc3RyYWluJ10pZWwoa2V5KS5vbmNoYW5nZT1yZXNldDsKZWwoJ3Jlc2V0Jykub25jbGljaz0oKT0+e2Zvcihjb25zdCBrZXkgb2YgWydyb2xlJywndHlwZScsJ3N0cmFpbiddKWVsKGtleSkudmFsdWU9Jyc7cmVzZXQoKX07CmVsKCdtb3JlJykub25jbGljaz0oKT0+e2xpbWl0Kz04O3JlbmRlcigpfTsKCnRvZGF5PWRheSgiMjAyNi0xMi0yMiIpO2ZpbmlzaGVkPXRydWU7CmNvbnN0IHNhbXBsZT1beyJiIjp7ImRlYWwiOiJOOlQ5ODc2LkE4LktKNi5BVDIgQUsuUUpUMi5UOTcuSjk4NCBRNTQzLjY0LlE4LktRNzUzIEoyLks5NzUzLkE1NDMyLjYiLCJkYXkiOiIyMDI2LTEyLTIyIiwidGltZSI6IjE3OjMwIiwiYm9hcmQiOjEsInRhYmxlIjoiVEFCTEUtNSIsImNvbnRyYWN0IjoiMU5UIiwibWUiOiJOIiwiZGVjIjoiTiIsInJlc3VsdCI6IjYiLCJzZWF0cyI6IkVTV05TV05FU1dORVdORVNORVNXTkVTV1NXTkVORVNXRVNXTldORVNFU1dORVNXTkVTV04iLCJjYXJkcyI6IkRUIERRIEQ1IEQ2IENLIEM2IEMyIEM0IEQ4IERBIERLIEQ3IEgzIEhBIEgyIEg2IERKIEQ5IFM1IEQzIENUIENKIENRIEQyIEM3IFMyIENBIEM5IFNUIFNBIFM0IFNKIEhRIEg0IEhLIEg4IEg3IFM5IEhKIFMzIFNLIFNRIEg5IFM4IEhUIEM1IEg1IFM3IEM4IEMzIEQ0IFM2IiwiYWdlIjowfSwibG9zc2VzIjpbXSwiYWR2aWNlIjpbIllvdSBoYXZlIDkgc3BhZGVzIHRvZ2V0aGVyLiBDb3VsZCB0aGF0IGZpdCBoZWxwIHlvdSB3aW4gYSB0cmljayBieSBydWZmaW5nPyJdfSx7ImIiOnsiZGVhbCI6Ik46NzYyLko3LlFUNS5ROTc1MiBRVDkuUTg0LkFLNjMuSzYzIEFKODQzLkFUMy43Mi5KODQgSzUuSzk2NTIuSjk4NC5BVCIsImRheSI6IjIwMjYtMTItMjEiLCJ0aW1lIjoiMTc6MzAiLCJib2FyZCI6MiwidGFibGUiOiJUQUJMRS0zIiwiY29udHJhY3QiOiI0UyIsIm1lIjoiUyIsImRlYyI6IkUiLCJyZXN1bHQiOiI2Iiwic2VhdHMiOiJTV05FRVNXTlNXTkVXTkVTU1dORU5FU1dXTkVTRVNXTldORVNTV05FU1dORU5FU1dFU1dOIiwiY2FyZHMiOiJTOCBTNSBTMiBTVCBIOCBIQSBIMiBINyBIMyBISyBISiBIUSBINiBDMiBINCBIVCBEMiBEOSBEVCBENiBTNiBTOSBTSiBTSyBENCBEUSBESyBENyBDMyBDNCBDQSBDNSBESiBENSBEMyBTNCBTQSBEOCBTNyBTUSBDOCBDVCBDUSBDNiBDOSBDSyBDSiBIOSBEQSBTMyBINSBDNyIsImFnZSI6MX0sImxvc3NlcyI6W3sidHlwZSI6Ik9wZW5pbmcgbGVhZCIsInJvbGUiOiJEZWZlbmNlIiwiaSI6MCwiYmVzdCI6IkgzIiwibGluZXMiOnsiYmVzdCI6IkgzIiwicGxheWVkIjpbeyJsZWFkZXIiOjIsImNhcmRzIjpbIlM4IiwiUzUiLCJTMiIsIlNUIl0sIndpbm5lciI6MSwiaGlnaCI6IlNUIiwid29uIjoxfSx7ImxlYWRlciI6MSwiY2FyZHMiOlsiREEiLCJEMiIsIkQ0IiwiRDUiXSwid2lubmVyIjoxLCJoaWdoIjoiREEiLCJ3b24iOjJ9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjIsImNhcmRzIjpbIkgzIiwiSDIiLCJISiIsIkhRIl0sIndpbm5lciI6MSwiaGlnaCI6IkhRIiwid29uIjoxfSx7ImxlYWRlciI6MSwiY2FyZHMiOlsiSDQiLCJIQSIsIkg2IiwiSDciXSwid2lubmVyIjoyLCJoaWdoIjoiSEEiLCJ3b24iOjF9XSwib2Zmc2V0IjowfSwiYmVmb3JlIjo2LCJhZnRlciI6NX0seyJ0eXBlIjoiTGF0ZXIgbGVhZCIsInJvbGUiOiJEZWZlbmNlIiwiaSI6MTYsImJlc3QiOiJTQSIsImxpbmVzIjp7ImJlc3QiOiJTQSIsInBsYXllZCI6W3sibGVhZGVyIjoyLCJjYXJkcyI6WyJEMiIsIkQ5IiwiRFQiLCJEQSJdLCJ3aW5uZXIiOjEsImhpZ2giOiJEQSIsIndvbiI6M31dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MiwiY2FyZHMiOlsiU0EiLCJTSyIsIlM3IiwiUzkiXSwid2lubmVyIjoyLCJoaWdoIjoiU0EiLCJ3b24iOjJ9XSwib2Zmc2V0IjowfSwiYmVmb3JlIjo2LCJhZnRlciI6NX1dLCJhZHZpY2UiOltdfSx7ImIiOnsiZGVhbCI6Ik46QUtRNjMyLko4NC5RVDc0LiBUOTg0LjkuSjk4NjMyLks4IEouS1Q2LkFLNS5RSjc2MzIgNzUuQVE3NTMyLi5BVDk1NCIsImRheSI6IjIwMjYtMTItMjAiLCJ0aW1lIjoiMTc6MzAiLCJib2FyZCI6MywidGFibGUiOiJUQUJMRS01IiwiY29udHJhY3QiOiI0SCIsIm1lIjoiUyIsImRlYyI6IlMiLCJyZXN1bHQiOiI2Iiwic2VhdHMiOiJXTkVTV05FU1NXTkVORVNXU1dORVNXTkVFU1dOV05FU05FU1dORVNXV05FU1dORVNXTkVTIiwiY2FyZHMiOiJIQSBIOCBIOSBINiBIMiBINCBEMyBIVCBDMyBDNSBISiBDOCBTMyBTOSBTSiBTNSBISyBIUSBENyBEMiBDMiBDNCBTMiBDSyBEOSBESyBINyBENCBTNyBTQSBTNCBDUSBTSyBTVCBDNiBDVCBTUSBTOCBENSBINSBIMyBTNiBENiBDNyBDQSBEVCBEOCBDSiBDOSBEUSBESiBEQSIsImFnZSI6Mn0sImxvc3NlcyI6W3sidHlwZSI6IkRpc2NhcmQiLCJyb2xlIjoiRGVjbGFyZXIiLCJpIjozMSwiYmVzdCI6IkM3IiwibGluZXMiOnsiYmVzdCI6IkM3IiwicGxheWVkIjpbeyJsZWFkZXIiOjMsImNhcmRzIjpbIlM3IiwiU0EiLCJTNCIsIkNRIl0sIndpbm5lciI6MCwiaGlnaCI6IlNBIiwid29uIjo1fSx7ImxlYWRlciI6MCwiY2FyZHMiOlsiU0siLCJTVCIsIkQ1IiwiSDUiXSwid2lubmVyIjozLCJoaWdoIjoiSDUiLCJ3b24iOjV9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDQSIsIlM2IiwiRDgiLCJDNyJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDQSIsIndvbiI6NX0seyJsZWFkZXIiOjMsImNhcmRzIjpbIkNUIiwiRFQiLCJENiIsIkNKIl0sIndpbm5lciI6MiwiaGlnaCI6IkNKIiwid29uIjo2fSx7ImxlYWRlciI6MiwiY2FyZHMiOlsiREEiLCJIMyIsIkRRIiwiREoiXSwid2lubmVyIjozLCJoaWdoIjoiSDMiLCJ3b24iOjZ9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDOSIsIlNRIiwiUzgiLCJDNiJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDOSIsIndvbiI6Nn1dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MywiY2FyZHMiOlsiUzciLCJTQSIsIlM0IiwiQzciXSwid2lubmVyIjowLCJoaWdoIjoiU0EiLCJ3b24iOjV9LHsibGVhZGVyIjowLCJjYXJkcyI6WyJTSyIsIlNUIiwiRDUiLCJINSJdLCJ3aW5uZXIiOjMsImhpZ2giOiJINSIsIndvbiI6NX0seyJsZWFkZXIiOjMsImNhcmRzIjpbIkgzIiwiUzYiLCJEOCIsIkM2Il0sIndpbm5lciI6MywiaGlnaCI6IkgzIiwid29uIjo1fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiQ0EiLCJEVCIsIkQ2IiwiQ1EiXSwid2lubmVyIjozLCJoaWdoIjoiQ0EiLCJ3b24iOjV9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDVCIsIkRRIiwiUzgiLCJDSiJdLCJ3aW5uZXIiOjIsImhpZ2giOiJDSiIsIndvbiI6Nn0seyJsZWFkZXIiOjIsImNhcmRzIjpbIkRBIiwiQzkiLCJTUSIsIkRKIl0sIndpbm5lciI6MiwiaGlnaCI6IkRBIiwid29uIjo3fV0sIm9mZnNldCI6M30sImJlZm9yZSI6NywiYWZ0ZXIiOjZ9LHsidHlwZSI6IkRpc2NhcmQiLCJyb2xlIjoiRGVjbGFyZXIiLCJpIjo0MywiYmVzdCI6IkRBIiwibGluZXMiOnsiYmVzdCI6IkRBIiwicGxheWVkIjpbeyJsZWFkZXIiOjMsImNhcmRzIjpbIkgzIiwiUzYiLCJENiIsIkM3Il0sIndpbm5lciI6MywiaGlnaCI6IkgzIiwid29uIjo2fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiQ0EiLCJEVCIsIkQ4IiwiQ0oiXSwid2lubmVyIjozLCJoaWdoIjoiQ0EiLCJ3b24iOjZ9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDOSIsIkRRIiwiREoiLCJEQSJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDOSIsIndvbiI6Nn1dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MywiY2FyZHMiOlsiSDMiLCJTNiIsIkQ2IiwiREEiXSwid2lubmVyIjozLCJoaWdoIjoiSDMiLCJ3b24iOjZ9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDQSIsIkRUIiwiRDgiLCJDNyJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDQSIsIndvbiI6Nn0seyJsZWFkZXIiOjMsImNhcmRzIjpbIkM5IiwiRFEiLCJESiIsIkNKIl0sIndpbm5lciI6MiwiaGlnaCI6IkNKIiwid29uIjo3fV0sIm9mZnNldCI6M30sImJlZm9yZSI6NywiYWZ0ZXIiOjZ9XSwiYWR2aWNlIjpbIk9ubHkgNiB0cnVtcHMgdG9nZXRoZXIuIExvb2sgZm9yIGFuIGVpZ2h0LWNhcmQgZml0IG9yIGNvbnNpZGVyIG5vLXRydW1wLiJdfSx7ImIiOnsiZGVhbCI6Ik46SjMuMy5BS0pUNzIuQTg3MiBUOS5BS1E4NS5ROTY1LlEzIEFRNzQuSjc2Mi40LktKNTQgSzg2NTIuVDk0LjgzLlQ5NiIsImRheSI6IjIwMjYtMTItMTgiLCJ0aW1lIjoiMTc6MzAiLCJib2FyZCI6NCwidGFibGUiOiJUQUJMRS01IiwiY29udHJhY3QiOiIxQyIsIm1lIjoiTiIsImRlYyI6Ik4iLCJyZXN1bHQiOiI4Iiwic2VhdHMiOiJFU1dORVNXTk5FU1dORVNXU1dORUVTV05FU1dOTkVTV1NXTkVTV05FU1dORUVTV05FU1dOIiwiY2FyZHMiOiJIQSBISiBINCBIMyBINSBIMiBIVCBDMiBDOCBDMyBDNSBDNiBDNyBDUSBDSyBDVCBENCBEOCBEVCBEUSBISyBINyBIOSBENyBIUSBINiBTMiBDQSBEQSBENiBDNCBEMyBTQSBTNiBTMyBTVCBDSiBDOSBTSiBEOSBTNCBTNSBEMiBTOSBIOCBTNyBTOCBESyBENSBTUSBTSyBESiIsImFnZSI6NH0sImxvc3NlcyI6W3sidHlwZSI6IkZvbGxvd2luZyBzdWl0Iiwicm9sZSI6IkR1bW15IiwiaSI6MTAsImJlc3QiOiJDSiIsImxpbmVzIjp7ImJlc3QiOiJDSiIsInBsYXllZCI6W3sibGVhZGVyIjowLCJjYXJkcyI6WyJDOCIsIkMzIiwiQzUiLCJDVCJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDVCIsIndvbiI6MX1dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MCwiY2FyZHMiOlsiQzgiLCJDMyIsIkNKIiwiQzYiXSwid2lubmVyIjoyLCJoaWdoIjoiQ0oiLCJ3b24iOjJ9XSwib2Zmc2V0IjoyfSwiYmVmb3JlIjoxMSwiYWZ0ZXIiOjEwfSx7InR5cGUiOiJGb2xsb3dpbmcgc3VpdCIsInJvbGUiOiJEZWNsYXJlciIsImkiOjE4LCJiZXN0IjoiREEiLCJsaW5lcyI6eyJiZXN0IjoiREEiLCJwbGF5ZWQiOlt7ImxlYWRlciI6MiwiY2FyZHMiOlsiRDQiLCJEOCIsIkRUIiwiRFEiXSwid2lubmVyIjoxLCJoaWdoIjoiRFEiLCJ3b24iOjN9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjIsImNhcmRzIjpbIkQ0IiwiRDgiLCJEQSIsIkQ2Il0sIndpbm5lciI6MCwiaGlnaCI6IkRBIiwid29uIjo0fV0sIm9mZnNldCI6Mn0sImJlZm9yZSI6MTEsImFmdGVyIjoxMH0seyJ0eXBlIjoiRGlzY2FyZCIsInJvbGUiOiJEZWNsYXJlciIsImkiOjIzLCJiZXN0IjoiQ0EiLCJsaW5lcyI6eyJiZXN0IjoiQ0EiLCJwbGF5ZWQiOlt7ImxlYWRlciI6MSwiY2FyZHMiOlsiSEsiLCJINyIsIkg5IiwiRDciXSwid2lubmVyIjoxLCJoaWdoIjoiSEsiLCJ3b24iOjN9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjEsImNhcmRzIjpbIkhLIiwiSDciLCJIOSIsIkNBIl0sIndpbm5lciI6MCwiaGlnaCI6IkNBIiwid29uIjo0fV0sIm9mZnNldCI6M30sImJlZm9yZSI6MTAsImFmdGVyIjo5fSx7InR5cGUiOiJEaXNjYXJkIiwicm9sZSI6IkRlY2xhcmVyIiwiaSI6MzgsImJlc3QiOiJEMiIsImxpbmVzIjp7ImJlc3QiOiJEMiIsInBsYXllZCI6W3sibGVhZGVyIjoyLCJjYXJkcyI6WyJDSiIsIkM5IiwiU0oiLCJEOSJdLCJ3aW5uZXIiOjIsImhpZ2giOiJDSiIsIndvbiI6N30seyJsZWFkZXIiOjIsImNhcmRzIjpbIlM0IiwiUzUiLCJEMiIsIlM5Il0sIndpbm5lciI6MSwiaGlnaCI6IlM5Iiwid29uIjo3fSx7ImxlYWRlciI6MSwiY2FyZHMiOlsiSDgiLCJTNyIsIlM4IiwiREsiXSwid2lubmVyIjoxLCJoaWdoIjoiSDgiLCJ3b24iOjd9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjIsImNhcmRzIjpbIkNKIiwiQzkiLCJEMiIsIkQ5Il0sIndpbm5lciI6MiwiaGlnaCI6IkNKIiwid29uIjo3fSx7ImxlYWRlciI6MiwiY2FyZHMiOlsiUzQiLCJTSyIsIlNKIiwiUzkiXSwid2lubmVyIjozLCJoaWdoIjoiU0siLCJ3b24iOjd9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJTNSIsIkRLIiwiRDUiLCJTNyJdLCJ3aW5uZXIiOjIsImhpZ2giOiJTNyIsIndvbiI6OH1dLCJvZmZzZXQiOjJ9LCJiZWZvcmUiOjksImFmdGVyIjo4fV0sImFkdmljZSI6W119LHsiYiI6eyJkZWFsIjoiTjpBODMuUTY0LlE4Mi5KNjU0IEtUOTYyLkFLSjkuQTcuOTggUTc1NC44MzIuVDQzLkFRMyBKLlQ3NS5LSjk2NS5LVDcyIiwiZGF5IjoiMjAyNi0xMi0xOCIsInRpbWUiOiIxNzozMCIsImJvYXJkIjo1LCJ0YWJsZSI6IlRBQkxFLTMiLCJjb250cmFjdCI6IjFEIiwibWUiOiJTIiwiZGVjIjoiRSIsInJlc3VsdCI6IjYiLCJzZWF0cyI6IlNXTkVFU1dOTkVTV05FU1dXTkVTRVNXTlNXTkVORVNXU1dORVNXTkVXTkVTV05FU1dORVMiLCJjYXJkcyI6IkQzIEQ5IERRIERBIEg5IEgzIEg1IEhRIFNBIFNUIFM1IFNKIEM2IEM5IEMzIENLIEg3IEg2IEhBIEgyIFM5IFNRIEhUIFMzIEQ0IEQ2IEQ4IEQ3IEM1IEM4IENBIEMyIENRIENUIEM0IFMyIEg4IEQ1IEg0IEhKIERLIEQyIFM2IERUIERKIFM4IFNLIFM3IEM3IENKIEhLIFM0IiwiYWdlIjo0fSwibG9zc2VzIjpbeyJ0eXBlIjoiT3BlbmluZyBsZWFkIiwicm9sZSI6IkRlZmVuY2UiLCJpIjowLCJiZXN0IjoiQ0EiLCJsaW5lcyI6eyJiZXN0IjoiQ0EiLCJwbGF5ZWQiOlt7ImxlYWRlciI6MiwiY2FyZHMiOlsiRDMiLCJEOSIsIkRRIiwiREEiXSwid2lubmVyIjoxLCJoaWdoIjoiREEiLCJ3b24iOjF9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjIsImNhcmRzIjpbIkNBIiwiQzIiLCJDNiIsIkM5Il0sIndpbm5lciI6MiwiaGlnaCI6IkNBIiwid29uIjowfV0sIm9mZnNldCI6MH0sImJlZm9yZSI6MywiYWZ0ZXIiOjJ9LHsidHlwZSI6IkZvbGxvd2luZyBzdWl0Iiwicm9sZSI6IkRlZmVuY2UiLCJpIjoxNCwiYmVzdCI6IkNBIiwibGluZXMiOnsiYmVzdCI6IkNBIiwicGxheWVkIjpbeyJsZWFkZXIiOjAsImNhcmRzIjpbIkM2IiwiQzkiLCJDMyIsIkMyIl0sIndpbm5lciI6MSwiaGlnaCI6IkM5Iiwid29uIjoyfV0sImJldHRlciI6W3sibGVhZGVyIjowLCJjYXJkcyI6WyJDNiIsIkM5IiwiQ0EiLCJDMiJdLCJ3aW5uZXIiOjIsImhpZ2giOiJDQSIsIndvbiI6MX1dLCJvZmZzZXQiOjJ9LCJiZWZvcmUiOjMsImFmdGVyIjoyfSx7InR5cGUiOiJMYXRlciBsZWFkIiwicm9sZSI6IkRlZmVuY2UiLCJpIjozNiwiYmVzdCI6IkRUIiwibGluZXMiOnsiYmVzdCI6IkRUIiwicGxheWVkIjpbeyJsZWFkZXIiOjIsImNhcmRzIjpbIkg4IiwiQzciLCJINCIsIkhLIl0sIndpbm5lciI6MSwiaGlnaCI6IkhLIiwid29uIjo0fSx7ImxlYWRlciI6MSwiY2FyZHMiOlsiU0siLCJTNCIsIkQ1IiwiUzgiXSwid2lubmVyIjozLCJoaWdoIjoiRDUiLCJ3b24iOjV9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJESyIsIkQyIiwiUzYiLCJEVCJdLCJ3aW5uZXIiOjMsImhpZ2giOiJESyIsIndvbiI6Nn0seyJsZWFkZXIiOjMsImNhcmRzIjpbIkRKIiwiQ0oiLCJISiIsIlM3Il0sIndpbm5lciI6MywiaGlnaCI6IkRKIiwid29uIjo3fV0sImJldHRlciI6W3sibGVhZGVyIjoyLCJjYXJkcyI6WyJEVCIsIkRLIiwiRDIiLCJTNiJdLCJ3aW5uZXIiOjMsImhpZ2giOiJESyIsIndvbiI6NH0seyJsZWFkZXIiOjMsImNhcmRzIjpbIkRKIiwiSDQiLCJISyIsIlM3Il0sIndpbm5lciI6MywiaGlnaCI6IkRKIiwid29uIjo1fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiRDUiLCJTOCIsIkhKIiwiUzQiXSwid2lubmVyIjozLCJoaWdoIjoiRDUiLCJ3b24iOjZ9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDNyIsIkNKIiwiU0siLCJIOCJdLCJ3aW5uZXIiOjAsImhpZ2giOiJDSiIsIndvbiI6Nn1dLCJvZmZzZXQiOjB9LCJiZWZvcmUiOjcsImFmdGVyIjo2fV0sImFkdmljZSI6W119LHsiYiI6eyJkZWFsIjoiTjpBSlQ5Ljk3LlFKVC5RODcyIDQzLkFRNDIuQUsuS0pUNjMgS1E3NjUuVDgzLjc1NC41NCA4Mi5LSjY1Ljk4NjMyLkE5IiwiZGF5IjoiMjAyNi0xMi0xNiIsInRpbWUiOiIxNzozMCIsImJvYXJkIjo2LCJ0YWJsZSI6IlRBQkxFLTUiLCJjb250cmFjdCI6IjNOVCIsIm1lIjoiRSIsImRlYyI6IkUiLCJyZXN1bHQiOiI5Iiwic2VhdHMiOiJTV05FTkVTV1dORVNXTkVTV05FU0VTV05XTkVTRVNXTkVTV05ORVNXTkVTV05FU1dFU1dOIiwiY2FyZHMiOiJTNyBTMiBTQSBTNCBDOCBDMyBDNCBDOSBISyBIOSBIMiBIMyBISiBINyBINCBIVCBEOCBEUSBEQSBENyBDNiBDNSBDQSBDMiBINiBTOSBIQSBIOCBESyBENSBEMyBESiBDSiBTNiBENiBDUSBTSiBTMyBTNSBTOCBEVCBDSyBENCBEOSBDNyBDVCBTSyBINSBIUSBTUSBEMiBTVCIsImFnZSI6Nn0sImxvc3NlcyI6W3sidHlwZSI6IkxhdGVyIGxlYWQiLCJyb2xlIjoiRGVjbGFyZXIiLCJpIjozMiwiYmVzdCI6IkhRIiwibGluZXMiOnsiYmVzdCI6IkhRIiwicGxheWVkIjpbeyJsZWFkZXIiOjEsImNhcmRzIjpbIkNKIiwiUzYiLCJEMiIsIkNRIl0sIndpbm5lciI6MCwiaGlnaCI6IkNRIiwid29uIjo3fSx7ImxlYWRlciI6MCwiY2FyZHMiOlsiU0oiLCJTMyIsIlM1IiwiUzgiXSwid2lubmVyIjowLCJoaWdoIjoiU0oiLCJ3b24iOjd9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjEsImNhcmRzIjpbIkhRIiwiUzYiLCJINSIsIlNKIl0sIndpbm5lciI6MSwiaGlnaCI6IkhRIiwid29uIjo4fSx7ImxlYWRlciI6MSwiY2FyZHMiOlsiQ0siLCJTNSIsIkQyIiwiQzciXSwid2lubmVyIjoxLCJoaWdoIjoiQ0siLCJ3b24iOjl9XSwib2Zmc2V0IjowfSwiYmVmb3JlIjo5LCJhZnRlciI6N31dLCJhZHZpY2UiOlsiWW91IGhhdmUgOCBoZWFydHMgdG9nZXRoZXIuIENvdWxkIHRoYXQgZml0IGhlbHAgeW91IHdpbiBhIHRyaWNrIGJ5IHJ1ZmZpbmc/Il19LHsiYiI6eyJkZWFsIjoiTjpLODUzMi5BODUuSjcyLko4IDk2LktUOTIuOTY1NC45NTIgUUouSjc0LkFUOC5RVDY0MyBBVDc0LlE2My5LUTMuQUs3IiwiZGF5IjoiMjAyNi0xMi0xNCIsInRpbWUiOiIxNzozMCIsImJvYXJkIjo3LCJ0YWJsZSI6IlRBQkxFLTUiLCJjb250cmFjdCI6IjFTIiwibWUiOiJXIiwiZGVjIjoiVyIsInJlc3VsdCI6IjgiLCJzZWF0cyI6Ik5FU1dORVNXRVNXTlNXTkVORVNXV05FU1dORVNFU1dOV05FU1dORVNXTkVTV05FU05FU1ciLCJjYXJkcyI6IkhBIEgyIEg0IEgzIEM4IEM5IEM0IEM3IEQ2IERBIEQzIEQyIFNRIFM3IFNLIFM2IFM4IFM5IFNKIFNBIFNUIFMzIEMyIEg3IEg2IEg1IEhLIEhKIEQ5IEQ4IERLIEQ3IERRIERKIEQ1IERUIEhRIEg4IEhUIEMzIENBIENKIEM1IENRIENLIFMyIEQ0IENUIFM1IEg5IEM2IFM0IiwiYWdlIjo4fSwibG9zc2VzIjpbeyJ0eXBlIjoiTGF0ZXIgbGVhZCIsInJvbGUiOiJEZWNsYXJlciIsImkiOjIwLCJiZXN0IjoiSDYiLCJsaW5lcyI6eyJiZXN0IjoiSDYiLCJwbGF5ZWQiOlt7ImxlYWRlciI6MywiY2FyZHMiOlsiU1QiLCJTMyIsIkMyIiwiQzMiXSwid2lubmVyIjozLCJoaWdoIjoiU1QiLCJ3b24iOjN9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJINiIsIkg1IiwiSEsiLCJINyJdLCJ3aW5uZXIiOjEsImhpZ2giOiJISyIsIndvbiI6NH0seyJsZWFkZXIiOjEsImNhcmRzIjpbIkhUIiwiSEoiLCJIUSIsIkg4Il0sIndpbm5lciI6MywiaGlnaCI6IkhRIiwid29uIjo1fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiREsiLCJENyIsIkQ1IiwiRDgiXSwid2lubmVyIjozLCJoaWdoIjoiREsiLCJ3b24iOjZ9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJEUSIsIkRKIiwiRDkiLCJEVCJdLCJ3aW5uZXIiOjMsImhpZ2giOiJEUSIsIndvbiI6N30seyJsZWFkZXIiOjMsImNhcmRzIjpbIkNBIiwiQ0oiLCJDNSIsIkNUIl0sIndpbm5lciI6MywiaGlnaCI6IkNBIiwid29uIjo4fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiQ0siLCJTMiIsIkQ0IiwiQ1EiXSwid2lubmVyIjowLCJoaWdoIjoiUzIiLCJ3b24iOjh9LHsibGVhZGVyIjowLCJjYXJkcyI6WyJTNSIsIkg5IiwiQzYiLCJTNCJdLCJ3aW5uZXIiOjAsImhpZ2giOiJTNSIsIndvbiI6OH1dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MywiY2FyZHMiOlsiSDYiLCJINSIsIkhLIiwiSDciXSwid2lubmVyIjoxLCJoaWdoIjoiSEsiLCJ3b24iOjN9LHsibGVhZGVyIjoxLCJjYXJkcyI6WyJIVCIsIkhKIiwiSFEiLCJIOCJdLCJ3aW5uZXIiOjMsImhpZ2giOiJIUSIsIndvbiI6NH0seyJsZWFkZXIiOjMsImNhcmRzIjpbIkRLIiwiRDciLCJENSIsIkQ4Il0sIndpbm5lciI6MywiaGlnaCI6IkRLIiwid29uIjo1fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiRFEiLCJESiIsIkQ5IiwiRFQiXSwid2lubmVyIjozLCJoaWdoIjoiRFEiLCJ3b24iOjZ9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDQSIsIkNKIiwiQzIiLCJDMyJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDQSIsIndvbiI6N30seyJsZWFkZXIiOjMsImNhcmRzIjpbIkNLIiwiUzMiLCJDNSIsIkNRIl0sIndpbm5lciI6MCwiaGlnaCI6IlMzIiwid29uIjo3fSx7ImxlYWRlciI6MCwiY2FyZHMiOlsiUzIiLCJENCIsIkNUIiwiUzQiXSwid2lubmVyIjozLCJoaWdoIjoiUzQiLCJ3b24iOjh9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJTVCIsIlM1IiwiSDkiLCJDNiJdLCJ3aW5uZXIiOjMsImhpZ2giOiJTVCIsIndvbiI6OX1dLCJvZmZzZXQiOjB9LCJiZWZvcmUiOjksImFmdGVyIjo4fV0sImFkdmljZSI6WyJPbmx5IDYgdHJ1bXBzIHRvZ2V0aGVyLiBMb29rIGZvciBhbiBlaWdodC1jYXJkIGZpdCBvciBjb25zaWRlciBuby10cnVtcC4iXX0seyJiIjp7ImRlYWwiOiJOOjcyLkFLSjgyLks5LktUNTMgQTguOTY1My5BVDUzLkE5MiBLUVQ1LjcuODY0Mi5KODc2IEo5NjQzLlFUNC5RSjcuUTQiLCJkYXkiOiIyMDI2LTEyLTExIiwidGltZSI6IjE3OjMwIiwiYm9hcmQiOjgsInRhYmxlIjoiVEFCTEUtMyIsImNvbnRyYWN0IjoiMUgiLCJtZSI6IkUiLCJkZWMiOiJOIiwicmVzdWx0IjoiOCIsInNlYXRzIjoiRVNXTkVTV05ORVNXU1dORVdORVNFU1dOTkVTV05FU1dORVNXRVNXTk5FU1dTV05FRVNXTiIsImNhcmRzIjoiU0EgU1EgUzQgUzIgQzIgQzggQ1EgQ0sgUzcgUzggU0sgUzMgSDcgSFEgSEogSDUgRFEgREsgREEgRDIgRDMgRDQgRDcgRDkgSEEgSDYgQzYgSDQgSEsgSDMgUzUgSFQgQzMgQ0EgQzcgQzQgRDUgRDggREogSDggQzUgQzkgQ0ogUzkgU1QgU0ogQ1QgSDkgRFQgRDYgUzYgSDIiLCJhZ2UiOjExfSwibG9zc2VzIjpbeyJ0eXBlIjoiTGF0ZXIgbGVhZCIsInJvbGUiOiJEZWZlbmNlIiwiaSI6NCwiYmVzdCI6IlM4IiwibGluZXMiOnsiYmVzdCI6IlM4IiwicGxheWVkIjpbeyJsZWFkZXIiOjEsImNhcmRzIjpbIkMyIiwiQzgiLCJDUSIsIkNLIl0sIndpbm5lciI6MCwiaGlnaCI6IkNLIiwid29uIjoxfSx7ImxlYWRlciI6MCwiY2FyZHMiOlsiUzciLCJTOCIsIlNLIiwiUzMiXSwid2lubmVyIjoyLCJoaWdoIjoiU0siLCJ3b24iOjJ9LHsibGVhZGVyIjoyLCJjYXJkcyI6WyJINyIsIkhUIiwiSEoiLCJIMyJdLCJ3aW5uZXIiOjAsImhpZ2giOiJISiIsIndvbiI6M30seyJsZWFkZXIiOjAsImNhcmRzIjpbIkhBIiwiSDYiLCJEMiIsIkg0Il0sIndpbm5lciI6MCwiaGlnaCI6IkhBIiwid29uIjo0fSx7ImxlYWRlciI6MCwiY2FyZHMiOlsiSEsiLCJINSIsIkQ0IiwiSFEiXSwid2lubmVyIjowLCJoaWdoIjoiSEsiLCJ3b24iOjV9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjEsImNhcmRzIjpbIlM4IiwiU0siLCJTMyIsIlM3Il0sIndpbm5lciI6MiwiaGlnaCI6IlNLIiwid29uIjoxfSx7ImxlYWRlciI6MiwiY2FyZHMiOlsiSDciLCJIVCIsIkhKIiwiSDMiXSwid2lubmVyIjowLCJoaWdoIjoiSEoiLCJ3b24iOjJ9LHsibGVhZGVyIjowLCJjYXJkcyI6WyJIQSIsIkg2IiwiRDIiLCJINCJdLCJ3aW5uZXIiOjAsImhpZ2giOiJIQSIsIndvbiI6M30seyJsZWFkZXIiOjAsImNhcmRzIjpbIkhLIiwiSDUiLCJENCIsIkhRIl0sIndpbm5lciI6MCwiaGlnaCI6IkhLIiwid29uIjo0fSx7ImxlYWRlciI6MCwiY2FyZHMiOlsiSDgiLCJIOSIsIkM4IiwiRDciXSwid2lubmVyIjoxLCJoaWdoIjoiSDkiLCJ3b24iOjR9XSwib2Zmc2V0IjowfSwiYmVmb3JlIjo2LCJhZnRlciI6NX0seyJ0eXBlIjoiUnVmZiIsInJvbGUiOiJEZWZlbmNlIiwiaSI6NDcsImJlc3QiOiJEVCIsImxpbmVzIjp7ImJlc3QiOiJEVCIsInBsYXllZCI6W3sibGVhZGVyIjoyLCJjYXJkcyI6WyJTVCIsIlNKIiwiQ1QiLCJIOSJdLCJ3aW5uZXIiOjEsImhpZ2giOiJIOSIsIndvbiI6N30seyJsZWFkZXIiOjEsImNhcmRzIjpbIkRUIiwiRDYiLCJTNiIsIkgyIl0sIndpbm5lciI6MCwiaGlnaCI6IkgyIiwid29uIjo4fV0sImJldHRlciI6W3sibGVhZGVyIjoyLCJjYXJkcyI6WyJTVCIsIlNKIiwiQ1QiLCJEVCJdLCJ3aW5uZXIiOjMsImhpZ2giOiJTSiIsIndvbiI6N30seyJsZWFkZXIiOjMsImNhcmRzIjpbIlM2IiwiSDIiLCJIOSIsIkQ2Il0sIndpbm5lciI6MSwiaGlnaCI6Ikg5Iiwid29uIjo3fV0sIm9mZnNldCI6M30sImJlZm9yZSI6NiwiYWZ0ZXIiOjV9XSwiYWR2aWNlIjpbXX0seyJiIjp7ImRlYWwiOiJOOkFRVDk4Ni5BODQyLks4LjggSzUuSy5KOTY1My5BUUpUOSA3MzIuUVQ3NTMuVDIuNzYzIEo0Lko5Ni5BUTc0Lks1NDIiLCJkYXkiOiIyMDI2LTEyLTEwIiwidGltZSI6IjE3OjMwIiwiYm9hcmQiOjksInRhYmxlIjoiVEFCTEUtNSIsImNvbnRyYWN0IjoiNUMiLCJtZSI6IkUiLCJkZWMiOiJFIiwicmVzdWx0IjoiNyIsInNlYXRzIjoiU1dORU5FU1dFU1dOTkVTV05FU1dXTkVTRVNXTldORVNORVNXRVNXTlNXTkVTV05FRVNXTiIsImNhcmRzIjoiSDMgSEogSEEgSEsgSDIgQ1EgSDUgSDYgU0sgUzMgUzQgU0EgU1EgUzUgUzIgU0ogUzkgRDMgUzcgQzIgQzUgQzggQ0ogQzMgREogRDIgREEgRDggRDQgREsgRDYgRFQgUzYgQ1QgSDcgRFEgRDkgQzcgRDcgSDggSFEgSDkgSDQgRDUgSFQgQzQgUzggQzkgQ0EgQzYgQ0sgU1QiLCJhZ2UiOjEyfSwibG9zc2VzIjpbeyJ0eXBlIjoiTGF0ZXIgbGVhZCIsInJvbGUiOiJEZWNsYXJlciIsImkiOjgsImJlc3QiOiJDSiIsImxpbmVzIjp7ImJlc3QiOiJDSiIsInBsYXllZCI6W3sibGVhZGVyIjoxLCJjYXJkcyI6WyJTSyIsIlMzIiwiUzQiLCJTQSJdLCJ3aW5uZXIiOjAsImhpZ2giOiJTQSIsIndvbiI6MX1dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MSwiY2FyZHMiOlsiQ0oiLCJDMyIsIkMyIiwiQzgiXSwid2lubmVyIjoxLCJoaWdoIjoiQ0oiLCJ3b24iOjJ9XSwib2Zmc2V0IjowfSwiYmVmb3JlIjoxMCwiYWZ0ZXIiOjl9LHsidHlwZSI6IkxhdGVyIGxlYWQiLCJyb2xlIjoiRGVjbGFyZXIiLCJpIjozNiwiYmVzdCI6IkM5IiwibGluZXMiOnsiYmVzdCI6IkM5IiwicGxheWVkIjpbeyJsZWFkZXIiOjEsImNhcmRzIjpbIkQ5IiwiQzciLCJENyIsIkg4Il0sIndpbm5lciI6MiwiaGlnaCI6IkM3Iiwid29uIjo1fV0sImJldHRlciI6W3sibGVhZGVyIjoxLCJjYXJkcyI6WyJDOSIsIkM3IiwiQzQiLCJIOCJdLCJ3aW5uZXIiOjEsImhpZ2giOiJDOSIsIndvbiI6Nn1dLCJvZmZzZXQiOjB9LCJiZWZvcmUiOjksImFmdGVyIjo4fSx7InR5cGUiOiJEaXNjYXJkIiwicm9sZSI6IkRlY2xhcmVyIiwiaSI6NDMsImJlc3QiOiJDOSIsImxpbmVzIjp7ImJlc3QiOiJDOSIsInBsYXllZCI6W3sibGVhZGVyIjoyLCJjYXJkcyI6WyJIUSIsIkg5IiwiSDQiLCJENSJdLCJ3aW5uZXIiOjIsImhpZ2giOiJIUSIsIndvbiI6NX1dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MiwiY2FyZHMiOlsiSFEiLCJIOSIsIkg0IiwiQzkiXSwid2lubmVyIjoxLCJoaWdoIjoiQzkiLCJ3b24iOjZ9XSwib2Zmc2V0IjozfSwiYmVmb3JlIjo4LCJhZnRlciI6N31dLCJhZHZpY2UiOltdfSx7ImIiOnsiZGVhbCI6Ik46S1E1NDMuVDUuODYuQUs1MyA4NzYyLkoyLkEuVDg3NjQyIEo5Ljg3NC5LSlQ5NDMyLjkgQVQuQUtROTYzLlE3NS5RSiIsImRheSI6IjIwMjYtMTItMDYiLCJ0aW1lIjoiMTc6MzAiLCJib2FyZCI6MTAsInRhYmxlIjoiVEFCTEUtNSIsImNvbnRyYWN0IjoiMUQiLCJtZSI6IlciLCJkZWMiOiJXIiwicmVzdWx0IjoiNyIsInNlYXRzIjoiTkVTV0VTV05XTkVTV05FU1dORVNORVNXV05FU1dORVNTV05FV05FU1NXTkVTV05FU1dORSIsImNhcmRzIjoiRDYgREEgRDIgRDUgSDIgSDggSEEgSDUgSEsgSFQgSEogSDQgU0EgU0sgUzcgUzkgU1QgU1EgUzIgU0ogQzUgQzIgQzkgQ1EgSDkgQ0sgQ1QgSDcgQ0ogQzMgQzggREsgRDMgRFEgRDggQzcgSFEgUzUgQzYgRDQgREogRDcgUzQgQzQgRFQgSDYgUzMgUzggRDkgSDMgQ0EgUzYiLCJhZ2UiOjE2fSwibG9zc2VzIjpbXSwiYWR2aWNlIjpbIk9ubHkgNCB0cnVtcHMgdG9nZXRoZXIuIExvb2sgZm9yIGFuIGVpZ2h0LWNhcmQgZml0IG9yIGNvbnNpZGVyIG5vLXRydW1wLiJdfSx7ImIiOnsiZGVhbCI6Ik46UTUzMi5RLkFLUS5LOTc2MyBLVC5BNzMyLko5NDMuVDg1IEo5Ni5LSlQ5NC43LkFRSjQgQTg3NC44NjUuVDg2NTIuMiIsImRheSI6IjIwMjYtMTItMDIiLCJ0aW1lIjoiMTc6MzAiLCJib2FyZCI6MTEsInRhYmxlIjoiVEFCTEUtMyIsImNvbnRyYWN0IjoiM05UIiwibWUiOiJFIiwiZGVjIjoiTiIsInJlc3VsdCI6IjkiLCJzZWF0cyI6IkVTV05TV05FTkVTV0VTV05FU1dOTkVTV1NXTkVTV05FV05FU1dORVNORVNXU1dORVNXTkUiLCJjYXJkcyI6IlNUIFNKIFM4IFMzIEM0IEMyIENLIEM1IEhRIEhBIEg0IEg2IFNLIFM2IFM0IFMyIEQ5IEQ3IEQyIERBIEMzIENUIENBIEQ1IENRIEg1IEM3IEM4IFM5IFNBIFNRIEgyIFM3IFM1IEQ0IEhLIERUIERLIERKIEhKIEM5IEg3IENKIEg4IEhUIEQ4IEM2IEgzIEg5IEQ2IERRIEQzIiwiYWdlIjoyMH0sImxvc3NlcyI6W10sImFkdmljZSI6W119LHsiYiI6eyJkZWFsIjoiTjpBS1QuOTUuQVQ1LktRSlQyIFFKNzMyLkE2NC45NzYzMi4gNC5LNzIuUUo4LkE5ODc2NCA5ODY1LlFKVDgzLks0LjUzIiwiZGF5IjoiMjAyNi0xMS0yOSIsInRpbWUiOiIxNzozMCIsImJvYXJkIjoxMiwidGFibGUiOiJUQUJMRS01IiwiY29udHJhY3QiOiI0UyIsIm1lIjoiTiIsImRlYyI6Ik4iLCJyZXN1bHQiOiI2Iiwic2VhdHMiOiJFU1dOTkVTV1dORVNFU1dOU1dORVNXTkVORVNXTkVTV0VTV05ORVNXRVNXTkVTV05XTkVTIiwiY2FyZHMiOiJTNyBTNCBTOSBTVCBEVCBENiBEOCBESyBIMyBINSBIQSBIMiBINiBISyBIOCBIOSBEUSBENCBENSBEMyBINyBIUSBTQSBINCBTSyBTMyBDNCBTOCBDUSBTMiBDNiBDNSBEOSBESiBIVCBEQSBDVCBTUSBDOSBDMyBEMiBDOCBISiBDMiBENyBDNyBTNiBDSiBTNSBDSyBTSiBDQSIsImFnZSI6MjN9LCJsb3NzZXMiOlt7InR5cGUiOiJMYXRlciBsZWFkIiwicm9sZSI6IkRlY2xhcmVyIiwiaSI6NCwiYmVzdCI6IlNBIiwibGluZXMiOnsiYmVzdCI6IlNBIiwicGxheWVkIjpbeyJsZWFkZXIiOjAsImNhcmRzIjpbIkRUIiwiRDMiLCJEOCIsIkRLIl0sIndpbm5lciI6MywiaGlnaCI6IkRLIiwid29uIjoxfV0sImJldHRlciI6W3sibGVhZGVyIjowLCJjYXJkcyI6WyJTQSIsIlMzIiwiQzQiLCJTOCJdLCJ3aW5uZXIiOjAsImhpZ2giOiJTQSIsIndvbiI6Mn1dLCJvZmZzZXQiOjB9LCJiZWZvcmUiOjYsImFmdGVyIjo1fV0sImFkdmljZSI6WyJPbmx5IDQgdHJ1bXBzIHRvZ2V0aGVyLiBMb29rIGZvciBhbiBlaWdodC1jYXJkIGZpdCBvciBjb25zaWRlciBuby10cnVtcC4iXX0seyJiIjp7ImRlYWwiOiJOOksyLkFLSlQ2LkpUOTgzLjMgQTk1NC45ODc0LkE3NS5BNyBRSlQ4My41Lks0Mi5ROTg0IDc2LlEzMi5RNi5LSlQ2NTIiLCJkYXkiOiIyMDI2LTExLTI0IiwidGltZSI6IjE3OjMwIiwiYm9hcmQiOjEzLCJ0YWJsZSI6IlRBQkxFLTUiLCJjb250cmFjdCI6IjFIIiwibWUiOiJOIiwiZGVjIjoiTiIsInJlc3VsdCI6IjExIiwic2VhdHMiOiJFU1dOTkVTV0VTV05TV05FU1dORU5FU1dORVNXTkVTV0VTV05ORVNXTkVTV05FU1dORVNXIiwiY2FyZHMiOiJTNSBTMyBTNyBTSyBEMyBEQSBENCBENiBDNyBDOSBDMiBDMyBESyBEUSBESiBENSBINSBIMyBISiBINCBIQSBIOSBDOCBIMiBISyBIOCBDNCBIUSBTMiBTQSBTUSBTNiBDQSBDUSBDSiBINiBIVCBINyBEMiBDSyBEVCBENyBTSiBDVCBEOSBTOSBTOCBDNiBEOCBTNCBTVCBDNSIsImFnZSI6Mjh9LCJsb3NzZXMiOltdLCJhZHZpY2UiOlsiT25seSA2IHRydW1wcyB0b2dldGhlci4gTG9vayBmb3IgYW4gZWlnaHQtY2FyZCBmaXQgb3IgY29uc2lkZXIgbm8tdHJ1bXAuIl19LHsiYiI6eyJkZWFsIjoiTjpBMi5RODY1LlE3NS5LSjg1IDkzLktUNC5LOTMuUVQ3NjMgSjc1NC5KOTczMi5BVDYuNCBLUVQ4Ni5BLko4NDIuQTkyIiwiZGF5IjoiMjAyNi0xMS0yMCIsInRpbWUiOiIxNzozMCIsImJvYXJkIjoxNCwidGFibGUiOiJUQUJMRS0zIiwiY29udHJhY3QiOiIxQyIsIm1lIjoiTiIsImRlYyI6IlciLCJyZXN1bHQiOiI4Iiwic2VhdHMiOiJORVNXV05FU1dORVNORVNXV05FU05FU1dXTkVTRVNXTldORVNORVNXRVNXTkVTV05TV05FIiwiY2FyZHMiOiJTMiBTMyBTNCBTNiBDQSBDNSBDMyBDNCBTOCBTQSBTOSBTNyBENyBEMyBENiBEOCBDMiBDSyBDNyBIMyBINiBIVCBISiBIQSBTSyBDOCBDVCBTNSBINCBINyBDOSBINSBTUSBDSiBDNiBTSiBIOCBISyBIMiBENCBDUSBEVCBEMiBENSBEOSBEQSBESiBEUSBIOSBTVCBIUSBESyIsImFnZSI6MzJ9LCJsb3NzZXMiOltdLCJhZHZpY2UiOltdfSx7ImIiOnsiZGVhbCI6Ik46S1FUNy5KNy43Ni43NjU0MiBBSjYuQVE5LktRSlQyLlQzIDk4NC5UMi5BODU0LkFRSjggNTMyLks4NjU0My45My5LOSIsImRheSI6IjIwMjYtMTEtMTYiLCJ0aW1lIjoiMTc6MzAiLCJib2FyZCI6MTUsInRhYmxlIjoiVEFCTEUtNSIsImNvbnRyYWN0IjoiMUQiLCJtZSI6IkUiLCJkZWMiOiJFIiwicmVzdWx0IjoiNyIsInNlYXRzIjoiU1dORVNXTkVORVNXRVNXTk5FU1dTV05FV05FU1dORVNTV05FV05FU1NXTkVFU1dORVNXTiIsImNhcmRzIjoiQ0EgQzkgQzUgQzMgUzQgUzMgU0sgU0ogU1EgU0EgUzkgUzUgSDkgSDIgSDQgSEogUzcgUzYgUzggUzIgQzggQ0sgQzcgQ1QgSEsgSDcgSFEgSFQgRDMgRDYgRFQgREEgRDUgRDkgRDcgRDIgSDggQzYgSEEgRDggQ1EgSDYgQzQgREsgREogRDQgSDUgQzIgRFEgQ0ogSDMgU1QiLCJhZ2UiOjM2fSwibG9zc2VzIjpbeyJ0eXBlIjoiRm9sbG93aW5nIHN1aXQiLCJyb2xlIjoiRGVjbGFyZXIiLCJpIjo3LCJiZXN0IjoiU0EiLCJsaW5lcyI6eyJiZXN0IjoiU0EiLCJwbGF5ZWQiOlt7ImxlYWRlciI6MiwiY2FyZHMiOlsiUzQiLCJTMyIsIlNLIiwiU0oiXSwid2lubmVyIjowLCJoaWdoIjoiU0siLCJ3b24iOjB9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjIsImNhcmRzIjpbIlM0IiwiUzMiLCJTSyIsIlNBIl0sIndpbm5lciI6MSwiaGlnaCI6IlNBIiwid29uIjoxfV0sIm9mZnNldCI6M30sImJlZm9yZSI6MTAsImFmdGVyIjo5fSx7InR5cGUiOiJGb2xsb3dpbmcgc3VpdCIsInJvbGUiOiJEdW1teSIsImkiOjE0LCJiZXN0IjoiSEsiLCJsaW5lcyI6eyJiZXN0IjoiSEsiLCJwbGF5ZWQiOlt7ImxlYWRlciI6MSwiY2FyZHMiOlsiSDkiLCJIMiIsIkg0IiwiSEoiXSwid2lubmVyIjowLCJoaWdoIjoiSEoiLCJ3b24iOjF9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjEsImNhcmRzIjpbIkg5IiwiSDIiLCJISyIsIkg3Il0sIndpbm5lciI6MywiaGlnaCI6IkhLIiwid29uIjoyfV0sIm9mZnNldCI6Mn0sImJlZm9yZSI6OSwiYWZ0ZXIiOjh9LHsidHlwZSI6IkZvbGxvd2luZyBzdWl0Iiwicm9sZSI6IkRlY2xhcmVyIiwiaSI6MzUsImJlc3QiOiJESyIsImxpbmVzIjp7ImJlc3QiOiJESyIsInBsYXllZCI6W3sibGVhZGVyIjoyLCJjYXJkcyI6WyJENSIsIkQ5IiwiRDciLCJEMiJdLCJ3aW5uZXIiOjMsImhpZ2giOiJEOSIsIndvbiI6NH0seyJsZWFkZXIiOjMsImNhcmRzIjpbIkg4IiwiQzYiLCJIQSIsIkQ4Il0sIndpbm5lciI6MiwiaGlnaCI6IkQ4Iiwid29uIjo0fV0sImJldHRlciI6W3sibGVhZGVyIjoyLCJjYXJkcyI6WyJENSIsIkQ5IiwiRDciLCJESyJdLCJ3aW5uZXIiOjEsImhpZ2giOiJESyIsIndvbiI6NH0seyJsZWFkZXIiOjEsImNhcmRzIjpbIkRRIiwiRDgiLCJIOCIsIkM2Il0sIndpbm5lciI6MSwiaGlnaCI6IkRRIiwid29uIjo1fV0sIm9mZnNldCI6M30sImJlZm9yZSI6OCwiYWZ0ZXIiOjd9XSwiYWR2aWNlIjpbIk9ubHkgNyB0cnVtcHMgdG9nZXRoZXIuIExvb2sgZm9yIGFuIGVpZ2h0LWNhcmQgZml0IG9yIGNvbnNpZGVyIG5vLXRydW1wLiJdfSx7ImIiOnsiZGVhbCI6Ik46Sjg3My5LSjY0Mi5UNDIuUSBLVDkuODczLktROTYuNzUyIDY1Mi5RVDUuQUo3Lko5NDMgQVE0LkE5Ljg1My5BS1Q4NiIsImRheSI6IjIwMjYtMTEtMDgiLCJ0aW1lIjoiMTc6MzAiLCJib2FyZCI6MTYsInRhYmxlIjoiVEFCTEUtNSIsImNvbnRyYWN0IjoiM05UIiwibWUiOiJXIiwiZGVjIjoiVyIsInJlc3VsdCI6IjciLCJzZWF0cyI6Ik5FU1dFU1dOV05FU0VTV05XTkVTU1dORVdORVNXTkVTU1dORVNXTkVORVNXTkVTV1NXTkUiLCJjYXJkcyI6IkRUIERLIEQ3IEQ1IEMyIEM0IENBIENRIFM0IFNKIFNLIFM1IFNUIFMyIFNBIFMzIEM4IEgyIEM1IEM5IEg1IEhBIEg0IEgzIFNRIFM4IFM5IFM2IEQ4IEQyIERRIERBIEhRIEg5IEg2IEg3IEhUIENLIEhLIEg4IEhKIEQ5IENKIEQzIEQ0IEQ2IERKIEM2IEMzIENUIFM3IEM3IiwiYWdlIjo0NH0sImxvc3NlcyI6W3sidHlwZSI6IkxhdGVyIGxlYWQiLCJyb2xlIjoiRHVtbXkiLCJpIjoxMiwiYmVzdCI6IkM1IiwibGluZXMiOnsiYmVzdCI6IkM1IiwicGxheWVkIjpbeyJsZWFkZXIiOjEsImNhcmRzIjpbIlNUIiwiUzIiLCJTQSIsIlMzIl0sIndpbm5lciI6MywiaGlnaCI6IlNBIiwid29uIjo0fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiU1EiLCJTOCIsIlM5IiwiUzYiXSwid2lubmVyIjozLCJoaWdoIjoiU1EiLCJ3b24iOjV9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJIQSIsIkgyIiwiSDMiLCJINSJdLCJ3aW5uZXIiOjMsImhpZ2giOiJIQSIsIndvbiI6Nn0seyJsZWFkZXIiOjMsImNhcmRzIjpbIkNLIiwiSDYiLCJDNSIsIkMzIl0sIndpbm5lciI6MywiaGlnaCI6IkNLIiwid29uIjo3fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiRDMiLCJEMiIsIkRRIiwiREEiXSwid2lubmVyIjoyLCJoaWdoIjoiREEiLCJ3b24iOjd9LHsibGVhZGVyIjoyLCJjYXJkcyI6WyJIVCIsIkg5IiwiSDQiLCJIOCJdLCJ3aW5uZXIiOjIsImhpZ2giOiJIVCIsIndvbiI6N30seyJsZWFkZXIiOjIsImNhcmRzIjpbIkhRIiwiQzYiLCJISyIsIkg3Il0sIndpbm5lciI6MCwiaGlnaCI6IkhLIiwid29uIjo3fV0sImJldHRlciI6W3sibGVhZGVyIjoxLCJjYXJkcyI6WyJDNSIsIkMzIiwiQzYiLCJIMiJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDNiIsIndvbiI6NH0seyJsZWFkZXIiOjMsImNhcmRzIjpbIlNBIiwiUzMiLCJTVCIsIlMyIl0sIndpbm5lciI6MywiaGlnaCI6IlNBIiwid29uIjo1fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiU1EiLCJTOCIsIlM5IiwiUzYiXSwid2lubmVyIjozLCJoaWdoIjoiU1EiLCJ3b24iOjZ9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDSyIsIkg0IiwiQzciLCJDOSJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDSyIsIndvbiI6N30seyJsZWFkZXIiOjMsImNhcmRzIjpbIkNUIiwiRDIiLCJIMyIsIkNKIl0sIndpbm5lciI6MiwiaGlnaCI6IkNKIiwid29uIjo3fSx7ImxlYWRlciI6MiwiY2FyZHMiOlsiSDUiLCJIQSIsIkg2IiwiSDgiXSwid2lubmVyIjozLCJoaWdoIjoiSEEiLCJ3b24iOjh9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDOCIsIkQ0IiwiRDYiLCJESiJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDOCIsIndvbiI6OX1dLCJvZmZzZXQiOjB9LCJiZWZvcmUiOjksImFmdGVyIjo3fSx7InR5cGUiOiJMYXRlciBsZWFkIiwicm9sZSI6IkRlY2xhcmVyIiwiaSI6MjgsImJlc3QiOiJDSyIsImxpbmVzIjp7ImJlc3QiOiJDSyIsInBsYXllZCI6W3sibGVhZGVyIjozLCJjYXJkcyI6WyJEOCIsIkQyIiwiRFEiLCJEQSJdLCJ3aW5uZXIiOjIsImhpZ2giOiJEQSIsIndvbiI6Nn1dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MywiY2FyZHMiOlsiQ0siLCJEMiIsIkM3IiwiQzMiXSwid2lubmVyIjozLCJoaWdoIjoiQ0siLCJ3b24iOjd9XSwib2Zmc2V0IjowfSwiYmVmb3JlIjo3LCJhZnRlciI6Nn1dLCJhZHZpY2UiOltdfSx7ImIiOnsiZGVhbCI6Ik46NjQyLlFKVDY0LlQ2LkE5NyBKOTMuODUyLktRSjk1LktUIEFLODc1Lks5Ny43LlE4NTMgUVQuQTMuQTg0MzIuSjY0MiIsImRheSI6IjIwMjYtMTEtMDEiLCJ0aW1lIjoiMTc6MzAiLCJib2FyZCI6MTcsInRhYmxlIjoiVEFCTEUtMyIsImNvbnRyYWN0IjoiMVMiLCJtZSI6Ik4iLCJkZWMiOiJXIiwicmVzdWx0IjoiNSIsInNlYXRzIjoiTkVTV1NXTkVTV05FV05FU0VTV05XTkVTU1dORU5FU1dTV05FTkVTV0VTV05FU1dOU1dORSIsImNhcmRzIjoiUzIgUzMgU0EgU1QgU0sgU1EgUzQgU0ogSDkgSEEgSDQgSDIgQzIgQzcgQ0sgQzUgRDUgRDcgREEgRDYgRDggRFQgREsgUzUgSDcgSDMgSFEgSDggQzkgQ1QgQ1EgQzYgQzMgQ0ogQ0EgREogUzYgUzkgUzggRDMgRFEgSEsgRDQgSEogRDkgUzcgRDIgSFQgQzggQzQgSDYgSDUiLCJhZ2UiOjUxfSwibG9zc2VzIjpbeyJ0eXBlIjoiRm9sbG93aW5nIHN1aXQiLCJyb2xlIjoiRGVmZW5jZSIsImkiOjEzLCJiZXN0IjoiQ0EiLCJsaW5lcyI6eyJiZXN0IjoiQ0EiLCJwbGF5ZWQiOlt7ImxlYWRlciI6MywiY2FyZHMiOlsiQzIiLCJDNyIsIkNLIiwiQzMiXSwid2lubmVyIjoxLCJoaWdoIjoiQ0siLCJ3b24iOjJ9XSwiYmV0dGVyIjpbeyJsZWFkZXIiOjMsImNhcmRzIjpbIkMyIiwiQ0EiLCJDVCIsIkMzIl0sIndpbm5lciI6MCwiaGlnaCI6IkNBIiwid29uIjoxfV0sIm9mZnNldCI6MX0sImJlZm9yZSI6MTAsImFmdGVyIjo5fV0sImFkdmljZSI6W119LHsiYiI6eyJkZWFsIjoiTjpKOTgyLko5Mi5LOS45NzUyIEs1My5LNy5KVDc2NTQuSjggQVFUNi5BNjU0LlE4Mi5BSyA3NC5RVDgzLkEzLlFUNjQzIiwiZGF5IjoiMjAyNi0xMC0yNyIsInRpbWUiOiIxNzozMCIsImJvYXJkIjoxOCwidGFibGUiOiJUQUJMRS01IiwiY29udHJhY3QiOiIxSCIsIm1lIjoiUyIsImRlYyI6IlMiLCJyZXN1bHQiOiI4Iiwic2VhdHMiOiJXTkVTV05FU05FU1dTV05FU1dORVNXTkVTV05FRVNXTlNXTkVORVNXU1dORVdORVNXTkVTIiwiY2FyZHMiOiJEQSBEOSBENyBEMiBEMyBESyBENiBEUSBTMiBTMyBTUSBTNCBDQSBDNCBDMiBDOCBDSyBDMyBDNSBDSiBIQSBIMyBIOSBINyBINiBIVCBIMiBISyBTSyBTQSBTNyBTOSBEOCBDNiBISiBENSBDOSBTNSBINSBDVCBTNiBIOCBTOCBEVCBIUSBDNyBESiBINCBDUSBTSiBENCBTVCIsImFnZSI6NTZ9LCJsb3NzZXMiOlt7InR5cGUiOiJMYXRlciBsZWFkIiwicm9sZSI6IkR1bW15IiwiaSI6MzYsImJlc3QiOiJTOCIsImxpbmVzIjp7ImJlc3QiOiJTOCIsInBsYXllZCI6W3sibGVhZGVyIjowLCJjYXJkcyI6WyJDOSIsIlM1IiwiSDUiLCJDUSJdLCJ3aW5uZXIiOjIsImhpZ2giOiJINSIsIndvbiI6OH0seyJsZWFkZXIiOjIsImNhcmRzIjpbIlM2IiwiSFEiLCJTOCIsIkRKIl0sIndpbm5lciI6MywiaGlnaCI6IkhRIiwid29uIjo4fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiSDgiLCJDNyIsIkRUIiwiSDQiXSwid2lubmVyIjozLCJoaWdoIjoiSDgiLCJ3b24iOjh9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDVCIsIlNKIiwiRDQiLCJTVCJdLCJ3aW5uZXIiOjMsImhpZ2giOiJDVCIsIndvbiI6OH1dLCJiZXR0ZXIiOlt7ImxlYWRlciI6MCwiY2FyZHMiOlsiUzgiLCJTNSIsIlM2IiwiSFEiXSwid2lubmVyIjozLCJoaWdoIjoiSFEiLCJ3b24iOjd9LHsibGVhZGVyIjozLCJjYXJkcyI6WyJDUSIsIkM5IiwiREoiLCJINSJdLCJ3aW5uZXIiOjIsImhpZ2giOiJINSIsIndvbiI6OH0seyJsZWFkZXIiOjIsImNhcmRzIjpbIlNUIiwiSDgiLCJTSiIsIkRUIl0sIndpbm5lciI6MywiaGlnaCI6Ikg4Iiwid29uIjo4fSx7ImxlYWRlciI6MywiY2FyZHMiOlsiQ1QiLCJDNyIsIkQ0IiwiSDQiXSwid2lubmVyIjoyLCJoaWdoIjoiSDQiLCJ3b24iOjl9XSwib2Zmc2V0IjowfSwiYmVmb3JlIjo5LCJhZnRlciI6OH1dLCJhZHZpY2UiOlsiT25seSA3IHRydW1wcyB0b2dldGhlci4gTG9vayBmb3IgYW4gZWlnaHQtY2FyZCBmaXQgb3IgY29uc2lkZXIgbm8tdHJ1bXAuIl19XTsKZm9yKGNvbnN0IHtiLGxvc3NlcyxhZHZpY2V9IG9mIHNhbXBsZSl7CiBvbGRlc3Q9TWF0aC5tYXgob2xkZXN0LGIuYWdlKTsgY2hlY2tlZCsrOwogZm9yKGNvbnN0IHggb2YgbG9zc2VzKXBsYXlzLnB1c2goey4uLngsYn0pOwogaWYoYWR2aWNlLmxlbmd0aCliaWRzLnB1c2goe2IsYWR2aWNlfSk7Cn0KZWwoJ3N0YXR1cycpLnRleHRDb250ZW50PWNoZWNrZWQrJyBzaW11bGF0ZWQgYm9hcmRzIMK3IERvdWJsZS1kdW1teSBhbmFseXNpcyDCtyBBcyBvZiBEZWMgMjIsIDIwMjYnOwplbCgnYm9keScpLmhpZGRlbj1lbCgnY29udGVudCcpLmhpZGRlbj1mYWxzZTsKZWwoJ29wZW4nKS5yZW1vdmUoKTsKcmVuZGVyKCk7CmVsKCdsaXN0JykucXVlcnlTZWxlY3RvcignZGV0YWlscycpLm9wZW49dHJ1ZTsKfSkoKTs8L3NjcmlwdD48L2h0bWw+'),c=>c.charCodeAt(0))],{type:'text/html;charset=utf-8'}));
 document.getElementById('demo-box').hidden=false;
}
document.getElementById('profile-code').textContent=profile.code;document.getElementById('profile-name').textContent=profile.display_name;document.getElementById('profile-status').textContent=`${role==='coach'?'Coach':'Player'} · ${profile.active?'Active':'Inactive'}`;document.getElementById('profile-created').textContent=formatDate(profile.created_at);document.getElementById('stat-boards').textContent=profile.stats.boards;document.getElementById('stat-completed').textContent=profile.stats.completed;document.getElementById('stat-made').textContent=profile.stats.made;document.getElementById('stat-last').textContent=practiceClock(profile.stats.last_played);const recent=document.getElementById('recent-boards');recent.replaceChildren();const boards=(profile.recent_boards||[]).slice(0,10);if(!boards.length){const row=document.createElement('tr'),cell=document.createElement('td');cell.colSpan=7;cell.className='empty-row';cell.textContent='No saved boards yet.';row.appendChild(cell);recent.appendChild(row)}else boards.forEach(record=>{const row=document.createElement('tr');for(const value of [practiceClock(record.date,true),record.board,record.best_contract||'—',record.contract+' · '+record.declarer,record.tricks??'—',record.outcome]){const cell=document.createElement('td');cell.textContent=value;row.appendChild(cell)}Array.from(row.children).forEach((td,i)=>td.dataset.label=['Time','Board','Best contract','Your contract','Tricks','Result'][i]);
const action=row.insertCell();action.className='retry-cell';
const link=document.createElement('a');link.className='retry-link';link.textContent='Play again ↗';
link.href='mini-bridge-robots.html?room=TABLE-5&retry='+encodeURIComponent(record.id);
link.target='_blank';link.rel='noopener noreferrer';link.setAttribute('aria-label','Play board '+record.board+' again with three DDS robots in a new tab');
action.append(link);action.dataset.record=record.id;showRetry(action,record.retry);
recent.appendChild(row);import('./minibridge-profile-dds.mjs').then(module=>module.fillBestContract(record,row.children[2],row.children[3])).catch(()=>{row.children[2].title='DDS analysis unavailable';})});if(role==='coach'){adminDashboard.hidden=false;document.getElementById('player-form').hidden=true;document.getElementById('staff-heading').textContent='Coach records';document.getElementById('staff-description').textContent='Review every Player’s Tables 1–5 records and analysis reports.';await loadStaff(false)}else adminDashboard.hidden=true}
    const passwordDialog=document.getElementById('password-dialog'),actionStatus=document.getElementById('profile-action-status');document.getElementById('open-password').onclick=()=>passwordDialog.showModal();document.querySelectorAll('.close-dialog').forEach(button=>button.onclick=()=>button.closest('dialog').close());
    document.getElementById('password-form').onsubmit=async event=>{event.preventDefault();const out=document.getElementById('password-status');out.classList.remove('success');out.textContent='';try{await api('change_password',{current_password:document.getElementById('current-password').value,new_password:document.getElementById('new-password').value,confirm_password:document.getElementById('confirm-password').value});event.target.reset();passwordDialog.close();actionStatus.classList.add('success');actionStatus.textContent='Password updated.'}catch(error){out.textContent=error.message}};
    document.getElementById('player-form').onsubmit=async event=>{event.preventDefault();if(managerRole!=='admin'||savingPlayer)return;const creating=playerFormMode==='create';savingPlayer=true;document.getElementById('save-player').disabled=true;saveStatus.classList.remove('success');saveStatus.textContent='';try{await api(creating?'create':'save',{code:creating?document.getElementById('code').value:document.getElementById('code').dataset.id,role:document.getElementById('role').value,password:document.getElementById('password').value,active:document.getElementById('active').checked?'1':'0'});closePlayerEditor();saveStatus.classList.add('success');saveStatus.textContent=creating?'New player created.':'Account saved.';await loadStaff(true);document.getElementById('create-player').focus()}catch(error){saveStatus.textContent=error.message}finally{savingPlayer=false;document.getElementById('save-player').disabled=false}};
    const analysisDialog=document.getElementById('analysis-dialog'),analysisResult=document.getElementById('analysis-result'),analysisStatus=document.getElementById('analysis-status');
    const fillList=(id,items)=>{const list=document.getElementById(id);list.replaceChildren();for(const item of items||[]){const row=document.createElement('li');row.textContent=item;list.appendChild(row)}if(!list.children.length){const row=document.createElement('li');row.textContent='Not enough evidence yet.';list.appendChild(row)}};
    function openAnalysis(player){analysisPlayer=player;document.getElementById('analysis-title').textContent=`${player.name} · Declarer training analysis`;analysisStatus.textContent='';analysisResult.hidden=true;analysisDialog.showModal()}
    document.getElementById('analyze-my-training').onclick=()=>openAnalysis({code:document.getElementById('profile-code').textContent,name:document.getElementById('profile-name').textContent});
    tbody.addEventListener('click',event=>{if(event.target.closest('.view-records')){const row=event.target.closest('tr');analysisPlayer={code:row.children[0].textContent.trim(),name:row.children[1].textContent.trim()}}},true);
    document.getElementById('analyze-selected-training').onclick=()=>{if(analysisPlayer)openAnalysis(analysisPlayer)};document.getElementById('close-analysis').onclick=()=>analysisDialog.close();
    document.getElementById('analysis-form').onsubmit=async event=>{event.preventDefault();if(!analysisPlayer)return;analysisStatus.classList.remove('success');analysisStatus.textContent='Analyzing recent boards…';analysisResult.hidden=true;try{const data=await api('analysis',{code:analysisPlayer.code,days:document.getElementById('analysis-days').value}),metrics=data.metrics,report=data.analysis;document.getElementById('analysis-engine').textContent=data.engine==='ai'?'AI coaching analysis':'Statistical coaching analysis';document.getElementById('analysis-boards').textContent=metrics.boards;document.getElementById('analysis-rate').textContent=`${metrics.make_rate}%`;document.getElementById('analysis-average').textContent=metrics.average_result>0?`+${metrics.average_result}`:metrics.average_result;document.getElementById('analysis-dds').textContent=metrics.best_contract_match_rate===null?'—':`${metrics.best_contract_match_rate}%`;document.getElementById('analysis-summary').textContent=report.summary;fillList('analysis-strengths',report.strengths);fillList('analysis-focus',report.focus_areas);fillList('analysis-recommendations',report.recommendations);analysisStatus.textContent='';analysisResult.hidden=false}catch(error){analysisStatus.textContent=error.message}};
    document.getElementById('close-records').onclick=()=>{document.getElementById('admin-records').hidden=true};
    document.querySelectorAll('.logout').forEach(button=>button.onclick=async()=>{await practiceSession.logout().catch(practiceSession.problem)});api('me').then(data=>{if(data.player)return showDashboard(data.player);practiceSession.refresh()}).catch(practiceSession.problem);
  </script>
</body>
</html>
<?php exit;
case 'mini-bridge-robots':?><!doctype html><!--BTF-HTML-v2-->
<html lang="en">
<head><script>
function practiceClock(value,split=false){
 const match=/^(\d{4})[.-](\d\d)[.-](\d\d)[ T](\d{1,2}):(\d\d)/.exec(value||'');
 if(!match)return value||'—';
 const [,y,m,d,h,min]=match;
 return (+h%12||12)+':'+min+(+h<12?' AM':' PM')+(split?'\n':' · ')+y+'-'+m+'-'+d;
}
</script>
<script>(()=>{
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
  location.replace('bridge-practice.html');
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
  p.textContent=e.message;a.href='bridge-practice.html#practice-options';a.textContent='Back to practice';
  retry.textContent='Retry';retry.onclick=refresh;retry.style.cssText='padding:12px 18px;background:#ffce35;border:0;border-radius:8px;margin-right:16px;cursor:pointer';
  box.append(p,retry,a);document.body.replaceChildren(box);
 }
 window.practiceSession={send,claim,logout,refresh,problem};
 document.addEventListener('DOMContentLoaded',()=>{
  document.querySelectorAll('[data-practice-logout]').forEach(btn=>btn.onclick=()=>logout().catch(problem));
 });
})();
</script>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>MiniBridge Live Table &amp; Spectator Mode | Bridge the Future Tutoring</title>
  <script>
    const miniBridgeRooms=['TABLE-1','TABLE-2','TABLE-3','TABLE-4','TABLE-5'];
    const miniBridgeParams=new URLSearchParams(location.search);
    const miniBridgeRoom=(miniBridgeParams.get('room')||'').trim().toUpperCase();
    if(!miniBridgeRooms.includes(miniBridgeRoom))location.replace('bridge-practice.html#practice-options');
  </script>
  <link rel="stylesheet" href="styles-nabc-layout-fix.css?v=20260929-practice-table">
  <style>
    body{background:#dbe1dc;padding-bottom:env(safe-area-inset-bottom)}button,a,input{touch-action:manipulation}.game-header{display:flex;align-items:center;justify-content:space-between;gap:18px;min-height:64px;padding:calc(9px + env(safe-area-inset-top)) max(24px,env(safe-area-inset-right)) 9px max(24px,env(safe-area-inset-left));color:#fff;background:#071a3c}.game-header img{width:130px;filter:brightness(0) invert(1)}.game-title{text-align:center}.game-title h1{margin:0;color:inherit;font-family:inherit;font-weight:800;letter-spacing:normal;line-height:inherit;display:block;font-size:1.05rem}.game-title span{color:#b9c6d9;font-size:.8rem}.back-link{padding:11px 14px;border:1px solid #8695aa;border-radius:8px;font-weight:800}.game-layout{display:grid;grid-template-columns:minmax(680px,1fr) 280px;gap:16px;min-height:calc(100vh - 64px);min-height:calc(100dvh - 64px);padding:16px}.table-room{position:relative;min-height:720px;overflow:hidden;border-radius:18px;background:radial-gradient(circle at center,#168351 0,#09613d 58%,#06452f 100%);box-shadow:0 18px 55px rgba(5,27,22,.28)}.table-room:before{content:"";position:absolute;inset:17% 18% 23%;border:2px solid rgba(255,255,255,.18);border-radius:44%/32%;background:rgba(4,62,39,.45);box-shadow:inset 0 0 60px rgba(0,0,0,.18)}.seat{position:absolute;z-index:2;width:180px;padding:11px 14px;color:#fff;border:1px solid rgba(255,255,255,.25);border-radius:12px;background:rgba(3,32,27,.82);box-shadow:0 8px 20px rgba(0,0,0,.22)}.seat strong{display:block}.seat small{color:#b8d8cd}.north{top:18px;left:50%;transform:translateX(-50%);text-align:center}.west{top:42%;left:18px;transform:translateY(-50%)}.east{top:42%;right:18px;transform:translateY(-50%);text-align:right}.south{bottom:154px;left:50%;transform:translateX(-50%);text-align:center;border-color:#ffd04c}.played-card{position:absolute;z-index:4;width:56px;height:76px;border-radius:7px;color:#111;background:#fff;box-shadow:0 5px 12px rgba(0,0,0,.3);font-family:Georgia,serif;font-weight:700}.card-n{top:34%;left:48%;transform:rotate(-3deg)}.card-e{top:43%;left:54%;transform:rotate(4deg)}.card-s{top:51%;left:48%;transform:rotate(2deg)}.card-w{top:43%;left:42%;transform:rotate(-5deg)}.card-corner{position:absolute;display:flex;flex-direction:column;align-items:center;line-height:.9;font-size:1rem}.card-corner.top{top:6px;left:6px}.card-corner.bottom{right:6px;bottom:6px;transform:rotate(180deg)}.card-corner .card-suit{font-size:.9em}.contract-badge{position:absolute;top:18px;left:18px;z-index:2;padding:9px 12px;color:#fff;border-radius:9px;background:rgba(3,32,27,.78);font-weight:800}.hand{position:absolute;bottom:20px;left:50%;z-index:4;display:flex;transform:translateX(-50%);padding-left:34px}.playing-card{position:relative;width:72px;height:108px;margin-left:-34px;padding:0;border:0;border-radius:8px;color:#111;background:#fff;box-shadow:0 3px 9px rgba(0,0,0,.35);font-family:Georgia,serif;font-weight:700;cursor:pointer}.playing-card .card-corner{font-size:1.05rem}.playing-card:hover,.playing-card:focus{outline:3px solid #ffd04c}.red{color:#bd1f2d}.side-panel{display:flex;flex-direction:column;gap:14px}.panel-card{padding:18px;border:1px solid #c9d1cc;border-radius:14px;background:#fff;box-shadow:0 10px 25px rgba(15,36,31,.1)}.panel-card h2,.panel-card h3{margin:0 0 10px;color:#071a3c}.board-meta{display:grid;grid-template-columns:1fr 1fr;gap:8px}.board-meta div{padding:9px;border-radius:8px;background:#eef2ef}.board-meta span{display:block;color:#65716d;font-size:.72rem;text-transform:uppercase}.auction{width:100%;border-collapse:collapse;text-align:center}.auction th,.auction td{padding:7px 4px;border-bottom:1px solid #e1e5e2}.auction th{color:#66716d;font-size:.72rem}.turn-message{padding:12px;border-left:4px solid #f4b800;background:#fff7d9;font-weight:750}.game-actions{display:grid;gap:8px}.game-actions button{width:100%;min-height:44px}.share-status{min-height:20px;margin:8px 0 0;color:#376b59;font-size:.82rem;font-weight:700}#message-panel{margin-top:auto}.login-overlay{position:fixed;inset:0;z-index:100;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(4,18,38,.84);backdrop-filter:blur(7px)}.login-overlay[hidden]{display:none}.login-card{width:min(460px,100%);padding:28px;border-radius:18px;background:#fff;box-shadow:0 24px 80px rgba(0,0,0,.35)}.login-card h2{margin:0 0 8px;color:#071a3c}.login-card p{color:#60706a}.login-card label{display:block;margin:18px 0 7px;font-weight:800}.login-card input,.login-card select{width:100%;min-height:48px;padding:11px 13px;border:2px solid #b9c4bf;border-radius:9px;background:#fff;font:inherit;font-size:16px}.login-card button{width:100%;min-height:48px;margin-top:12px}.login-error{min-height:20px;color:#a82020;font-weight:700}.practice-login-tabs{display:grid;grid-template-columns:1fr 1fr;gap:6px;margin:20px 0 4px;padding:5px;border-radius:10px;background:#e9eeeb}.practice-login-tabs button{margin:0;min-height:42px;border:0;border-radius:7px;background:transparent;color:#32463f;font-weight:800}.practice-login-tabs button.active{background:#fff;color:#071a3c;box-shadow:0 2px 8px rgba(7,26,60,.12)}.login-panel[hidden],.table5-only[hidden]{display:none}.login-secondary{background:#edf1ef!important;color:#071a3c!important}.admin-login-link{display:block;margin-top:18px;text-align:center;font-size:.9rem;font-weight:800}
    .seat.available{cursor:pointer;border-color:#ffd04c;background:rgba(8,67,51,.92)}.seat.available:hover,.seat.available:focus-within{box-shadow:0 0 0 3px rgba(255,208,76,.35),0 8px 20px rgba(0,0,0,.22)}.bidding-box{display:grid;grid-template-columns:repeat(5,1fr);gap:5px;margin:8px 0 14px}.contract-option{min-height:40px;padding:4px 2px;border:2px solid #c9d1cc;border-radius:8px;background:#fff;color:#071a3c;font-size:1rem;font-weight:850;cursor:pointer}.contract-option.selected{border-color:#f4b800;background:#fff2b8;box-shadow:0 0 0 2px rgba(244,184,0,.18)}.contract-option.red-suit,.red-suit-value{color:#bd1f2d}.robot-row{display:grid;grid-template-columns:58px 1fr 1fr;gap:5px;align-items:center;margin-top:7px}.robot-row strong{font-size:.78rem}.robot-toggle{min-height:36px;border:1px solid #bac5c0;border-radius:7px;background:#f2f5f3;font-weight:750;cursor:pointer}.robot-toggle.active{color:#071a3c;border-color:#f4b800;background:#fff2b8}.table-room{height:calc(100dvh - 96px);min-height:620px}.hand{bottom:10px}.playing-card{height:96px}.playing-card.view-only{cursor:default}.playing-card.view-only:hover,.playing-card.view-only:focus{outline:none}.south{bottom:122px}.table-summary{position:absolute;top:16px;left:16px;z-index:5;min-width:190px;padding:11px 13px;border-radius:10px;color:#fff;background:rgba(3,32,27,.9);box-shadow:0 8px 20px rgba(0,0,0,.2)}.table-summary strong{display:block;margin-bottom:8px}.direction-tricks{display:grid;grid-template-columns:repeat(2,1fr);gap:5px}.direction-tricks span{padding:5px 8px;border-radius:5px;background:rgba(255,255,255,.1);text-align:center;font-size:.76rem}.direction-tricks b{display:block;font-size:1rem}.viewer-position{position:absolute;left:18px;bottom:18px;z-index:5;padding:8px 11px;border:1px solid rgba(255,255,255,.24);border-radius:8px;color:#d7ece4;background:rgba(3,32,27,.82);font-size:.78rem;font-weight:750}.viewer-position[hidden]{display:none}.table-complete-actions{position:absolute;top:54%;left:50%;z-index:6;display:grid;width:min(300px,32%);gap:12px;transform:translate(-50%,-50%);text-align:center}.table-complete-actions[hidden]{display:none}.table-result{padding:13px 16px;border:1px solid rgba(255,255,255,.35);border-radius:10px;color:#fff;background:rgba(3,32,27,.9);box-shadow:0 8px 20px rgba(0,0,0,.22)}.table-result strong{display:block;font-size:1.15rem}.table-result span{display:block;margin-top:4px;color:#d7ece4;font-size:.8rem}.table-next-button{position:static;min-width:210px;width:100%;transform:none}.table-replay-button{margin-top:8px}.dummy-table-hand{position:absolute;z-index:4;display:flex;width:min(680px,72%);justify-content:center;padding:31px 9px 8px 41px;border-radius:10px;background:rgba(3,32,27,.5);box-shadow:0 8px 22px rgba(0,0,0,.18)}.dummy-table-hand.table-hand-north{top:96px;left:50%;transform:translateX(-50%)}.dummy-table-hand.table-hand-west,.dummy-table-hand.table-hand-east{top:104px;bottom:96px;width:92px;padding:34px 8px 8px;flex-direction:column;align-items:center;justify-content:flex-start}.dummy-table-hand.table-hand-west{left:210px}.dummy-table-hand.table-hand-east{right:210px}.dummy-table-hand.table-hand-south{right:50%;bottom:112px;transform:translateX(50%)}.dummy-table-hand[hidden]{display:none}.dummy-table-label{position:absolute;top:7px;left:0;width:100%;color:#fff;text-align:center;font-size:.76rem;font-weight:800;text-transform:uppercase}.dummy-distribution{display:grid;grid-template-columns:repeat(4,minmax(44px,1fr));gap:8px;width:100%;padding:5px}.dummy-distribution span{padding:9px 7px;border-radius:7px;color:#071a3c;background:#fff;text-align:center;font-size:1rem;font-weight:850}.dummy-distribution .red{color:#bd1f2d}.dummy-table-card{position:relative;flex:0 0 64px;width:64px;height:90px;margin-left:-32px;padding:0;border:0;border-radius:7px;color:#111;background:#fff;box-shadow:0 3px 9px rgba(0,0,0,.32);font-family:Georgia,serif;font-weight:700}.table-hand-west .dummy-table-card,.table-hand-east .dummy-table-card{flex:0 0 90px;min-height:90px;width:64px;height:90px;margin:clamp(-66px,calc((100dvh - 1340px)/10),-48px) 0 0;overflow:visible}.table-hand-west .dummy-table-label+.dummy-table-card,.table-hand-east .dummy-table-label+.dummy-table-card{margin-top:0}.table-hand-west .dummy-table-card:not(:last-child) .card-corner.bottom,.table-hand-east .dummy-table-card:not(:last-child) .card-corner.bottom{display:none}.dummy-table-card.red{color:#bd1f2d}.dummy-table-card.playable{cursor:pointer;outline:2px solid #ffd04c}.dummy-table-card.playable:hover,.dummy-table-card.playable:focus{z-index:2;outline:3px solid #ffd04c}
    @media(max-width:1000px){.game-layout{grid-template-columns:1fr}.table-room{min-height:680px}.side-panel{display:grid;grid-template-columns:1fr 1fr}#message-panel{margin-top:0}.playing-card{width:62px}.dummy-table-hand.table-hand-north,.dummy-table-hand.table-hand-south{width:min(650px,82%)}.dummy-table-hand.table-hand-west{left:205px;width:86px}.dummy-table-hand.table-hand-east{right:205px;width:86px}}
      #dds-highlights{margin-top:10px;padding:8px 10px;background:#f3f8f5;border-left:3px solid #177457;border-radius:5px;font-size:.75rem;line-height:1.45;color:#102641}
    #dds-highlights header,#dds-highlights .play-row{display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:2px 8px}
    #dds-highlights .play-row{margin-top:4px;border-top:1px solid #dce7e1;padding-top:3px;font-variant-numeric:tabular-nums}
    #dds-highlights .loss{color:#9b3419;font-weight:750}
    #dds-highlights summary{cursor:pointer;color:#145941;font-weight:650;margin-top:5px}
    #dds-highlights .why-play{display:block;color:#102641}
    #dds-highlights .why-play .play-row>span:last-child{color:#14614b;text-decoration:underline}
    #dds-highlights .play-note{background:white;padding:8px 10px;border-radius:6px;margin:5px 0 10px;font-size:.84rem;line-height:1.5;overflow-wrap:anywhere}
    #dds-highlights .play-note p{font:inherit;color:inherit;margin:3px 0 6px}
    #dds-highlights .play-note strong{display:block;margin-top:9px;color:#104e40}
    #dds-highlights .play-note strong:first-child{margin-top:0}
    #dds-highlights .play-note details{border-top:1px solid #dce7e1;margin-top:8px}
    #dds-highlights .play-note summary{padding:4px 0}
    #dds-highlights .why-play:focus-visible{outline:2px solid #14614b}
    #dds-highlights .red-card{color:#b31c32}
  </style>
  <style>#chat-panel[hidden],#board-loader-panel[hidden]{display:none!important}.board-loader-panel label{display:block;margin:12px 0 6px;font-weight:800}.board-loader-panel input{box-sizing:border-box;width:100%;min-height:46px;padding:9px 11px;border:2px solid #b9c4bf;border-radius:8px;background:#fff;font:inherit;font-size:16px;letter-spacing:.08em}.board-loader-panel button{width:100%;min-height:44px;margin-top:10px}.board-loader-panel p{color:#52635d;line-height:1.45}.board-load-status{min-height:20px;margin-bottom:0!important;color:#9e2020!important;font-size:.82rem;font-weight:700}</style>
  <style>
    .phone-block{position:fixed;inset:0;z-index:200;display:flex;align-items:center;justify-content:center;padding:28px;background:#071a3c}.phone-block[hidden]{display:none}.phone-block-card{width:min(520px,100%);padding:32px;border-radius:18px;background:#fff;box-shadow:0 24px 80px rgba(0,0,0,.4);text-align:center}.phone-block-card h2{margin:0 0 12px;color:#071a3c}.phone-block-card p{margin:0;color:#52635d;line-height:1.6}.phone-block-card .button{display:inline-block;margin-top:22px}
    .review-hands[hidden]{display:none}.review-hand{position:absolute;z-index:5;display:flex;padding:28px 7px 7px 35px;border-radius:10px;background:rgba(3,32,27,.78);box-shadow:0 8px 22px rgba(0,0,0,.22)}.review-label{position:absolute;top:6px;left:0;width:100%;color:#fff;text-align:center;font-size:.72rem;font-weight:800;text-transform:uppercase}.review-card{position:relative;flex:0 0 58px;width:58px;height:82px;margin-left:-28px;border-radius:7px;color:#111;background:#fff;box-shadow:0 3px 8px rgba(0,0,0,.3);font-family:Georgia,serif;font-weight:700}.review-card.red{color:#bd1f2d}.review-north{top:105px;left:50%;transform:translateX(-50%)}.review-south{right:50%;bottom:10px;transform:translateX(50%)}.table-room.reviewing .south{bottom:142px}.review-west,.review-east{top:145px;bottom:105px;width:78px;padding:43px 7px 7px;flex-direction:column;align-items:center}.review-west{left:205px}.review-east{right:205px}.review-west .review-card,.review-east .review-card{flex:0 0 82px;min-height:82px;width:58px;height:82px;margin:clamp(-62px,calc((100dvh - 1320px)/10),-47px) 0 0;overflow:visible}.review-west .review-label+.review-card,.review-east .review-label+.review-card{margin-top:0}.review-west .review-card:not(:last-child) .card-corner.bottom,.review-east .review-card:not(:last-child) .card-corner.bottom{display:none}
    #board-results[hidden],#dds-table[hidden],#dds-retry[hidden],#replay-board-table[hidden]{display:none}.dds-heading{padding-top:12px;border-top:1px solid #e1e5e2}.dds-status{margin:8px 0;font-size:.82rem;line-height:1.5;color:#376b59}.dds-table{width:100%;border-collapse:collapse;text-align:center;font-size:.82rem}.dds-table caption{margin-bottom:7px;text-align:left;color:#65716d;font-size:.72rem}.dds-table th,.dds-table td{padding:6px 3px;border-bottom:1px solid #e1e5e2}.dds-current-contract{background:#fff2b8;font-weight:850}.dds-par strong,.dds-par span,.dds-par small{display:block;margin-top:8px;line-height:1.45}.dds-par{font-size:.82rem}.dds-par small{color:#65716d;font-size:.72rem}.dds-retry{width:100%;min-height:40px;margin-top:8px}#replay-board-table{margin-top:20px}#download-pbn-table{margin-top:8px}
  </style>
  <style>
    @media(max-width:1100px){
      .game-layout{grid-template-columns:1fr}.side-panel{display:grid;grid-template-columns:1fr 1fr}#message-panel{margin-top:0}
      .table-room.reviewing{min-height:820px}
      .table-room.reviewing .west,.table-room.reviewing .east{width:140px}
      .table-room.reviewing .table-summary{max-width:calc(50% - 112px)}
      .table-room.reviewing .table-summary strong{font-size:.82rem;line-height:1.35}
      .review-west,.review-east{top:230px;bottom:130px}
      .review-west{left:170px}.review-east{right:170px}
    }
  </style>
  <link rel="stylesheet" href="minibridge-cards.css?v=20261002-board-code">
  <style>
    /* The scoreboard has its own slot, so no hand or seat is covered. */
    .game-header{position:sticky;top:0;z-index:30;display:grid;grid-template-columns:1fr auto 1fr;gap:12px}
    .game-header .table-brand{display:flex;align-items:center;gap:12px;min-width:0}
    .game-header .game-title{text-align:left}
    .game-header .back-link{justify-self:end;white-space:nowrap}
    .live-tricks{display:flex;align-items:center;gap:10px;font-variant-numeric:tabular-nums}
    .live-tricks .score-team{display:flex;align-items:center;justify-content:space-between;gap:8px;min-width:94px;height:46px;padding:0 12px;border-radius:9px;font-size:16px;font-weight:800}
    .live-tricks .score-team b{font-size:31px;line-height:1}
    .live-tricks .score-ns{background:#b4f3d8;color:#073e32}
    .live-tricks .score-ew{background:#cde1ff;color:#082f5e}
    .live-tricks .score-label{display:grid;text-align:center;min-width:78px;gap:2px;font-size:13px;line-height:1.2;font-weight:800;letter-spacing:1.5px}
    #trick-goal{font-size:13px;color:#ffe195;letter-spacing:0}
    @media(max-width:960px){
      .game-header .game-title h1{font-size:.85rem}
      .game-header .table-brand img{display:none}
      .game-header .table-brand{gap:0}
      .live-tricks .score-team{min-width:78px;padding:0 8px}
    }
    @media(max-width:740px){
      .game-header{padding-inline:6px;gap:4px}
      .game-header .game-title h1{display:none}
      .game-header .back-link{font-size:12px;padding:8px 5px}
      .live-tricks{gap:4px}
      .live-tricks .score-team{min-width:60px;font-size:13px;gap:3px;padding:0 5px;height:40px}
      .live-tricks .score-team b{font-size:24px}
      .live-tricks .score-label,#trick-goal{font-size:11px;min-width:64px}
    }
    .table-start-countdown{position:absolute;top:50%;left:50%;z-index:20;display:flex;flex-direction:column;align-items:center;width:min(300px,85%);padding:25px 30px;transform:translate(-50%,-50%);border:1px solid rgba(255,255,255,.4);border-radius:14px;background:rgba(3,32,27,.96);color:#fff;text-align:center;box-shadow:0 12px 35px rgba(0,0,0,.3);pointer-events:none}
    .table-start-countdown[hidden]{display:none}.table-start-countdown p{margin:0 0 14px;color:#d7ece4;font-size:.95rem}.table-start-countdown strong{font-size:1.15rem}.table-start-countdown b{display:block;margin-top:6px;color:#ffd04c;font:800 5.5rem/1.15 Arial,sans-serif}.table-start-countdown.starting b{margin-top:20px;font-size:2rem}
  </style>

  <meta name="description" content="Play BTF MiniBridge or watch all four hands at a live table. Review tricks, NS/EW scores and DDS optimal analysis when the board finishes.">
  <meta name="robots" content="noindex, follow">
  <meta name="googlebot" content="noindex, follow">
  <meta name="bingbot" content="noindex, follow">
  <meta name="author" content="Bridge the Future Tutoring">
  <link rel="canonical" href="https://btftutoring.ca/bridge-practice.html">
  <link rel="sitemap" type="application/xml" href="https://btftutoring.ca/sitemap.xml">
  <meta property="og:title" content="MiniBridge Live Table &amp; Spectator Mode | Bridge the Future Tutoring">
  <meta property="og:description" content="Play BTF MiniBridge or watch all four hands at a live table. Review tricks, NS/EW scores and DDS optimal analysis when the board finishes.">
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="Bridge the Future Tutoring">
  <meta property="og:url" content="https://btftutoring.ca/bridge-practice.html">
  <meta property="og:locale" content="en_CA">
  <meta property="og:image" content="https://btftutoring.ca/bridge-the-future-logo.jpg">
  <meta property="og:image:alt" content="Bridge the Future Tutoring logo">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="MiniBridge Live Table &amp; Spectator Mode | Bridge the Future Tutoring">
  <meta name="twitter:description" content="Play BTF MiniBridge or watch all four hands at a live table. Review tricks, NS/EW scores and DDS optimal analysis when the board finishes.">
  <meta name="twitter:image" content="https://btftutoring.ca/bridge-the-future-logo.jpg">
  <meta name="twitter:image:alt" content="Bridge the Future Tutoring logo">
  
  
  <script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "WebPage",
  "@id": "https://btftutoring.ca/mini-bridge-robots.html#webpage",
  "url": "https://btftutoring.ca/bridge-practice.html",
  "name": "MiniBridge Live Table & Spectator Mode | Bridge the Future Tutoring",
  "description": "Play BTF MiniBridge or watch all four hands at a live table. Review tricks, NS/EW scores and DDS optimal analysis when the board finishes.",
  "inLanguage": "en-CA",
  "isPartOf": {
    "@id": "https://btftutoring.ca/#website"
  },
  "publisher": {
    "@id": "https://btftutoring.ca/#organization"
  }
}
  </script>

  <link rel="alternate" type="text/plain" href="https://btftutoring.ca/llms.txt" title="Site facts and public page directory">
  <link rel="alternate" type="text/plain" href="https://btftutoring.ca/llms-full.txt" title="Detailed site reference">
<style>.login-overlay .login-card{max-height:92dvh;overflow:auto}#btf-create{background:#edf3ef;color:#071a3c;border:1px solid #bacac1}</style><style>
.table-room.reviewing #board-results .table-result strong{font-size:1.45rem}
.table-room.reviewing #board-results .table-result span{font-size:.9rem}
#result-points{color:#135944;font-size:1rem;font-weight:750;margin:8px 0 14px}
.table-room.reviewing #board-results .table-next-button{margin:6px 0 0;width:100%}
.table-room.reviewing #board-results #download-pbn-table{background:none;border:0;box-shadow:none;color:#185b4b;text-decoration:underline;min-height:32px}
.table-room.reviewing #board-results #replay-board-table{background:#edf6ef;border:1px solid #a6caba;box-shadow:none;color:#10553e}
#board-results #dds-status,#board-results #dds-highlights{font-size:.85rem;line-height:1.45;color:#1c3644}
#dds-status strong{display:block;color:#10553e;margin-bottom:3px}
#dds-highlights p{font:inherit;color:inherit;margin:5px 0 9px}
#dds-highlights small{display:block;margin-top:8px;color:#50645d;font-size:.76rem}
#dds-more{margin-top:10px;font-size:.82rem}
#dds-more summary{cursor:pointer;color:#10553e;font-weight:bold;padding:5px 0}
#dds-highlights .play-row{padding:6px 0}
#dds-highlights details[open]>.why-play{background:#e3efe8}
#board-results [hidden]{display:none!important}
</style><style>
#open-review{display:block;width:100%;border:0;border-radius:9px;background:#075a48;color:white;padding:10px 8px;font:700 .92rem/1.25 system-ui;cursor:pointer;touch-action:manipulation;min-height:44px}
#open-review small{display:none;font-weight:500;color:#e3fff6;margin-top:3px;font-size:.78rem}
#open-review span:after{content:"  ›"}
#board-review-dialog{box-sizing:border-box;margin:auto;padding:0;width:min(640px,94vw);max-height:88vh;max-height:88dvh;overflow:auto;overscroll-behavior:contain;background:white;color:#071a3c;border:none;border-radius:16px;text-align:left}
#board-review-dialog::backdrop{background:rgba(3,18,36,.67)}
.review-toolbar{display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:1;background:#071a3c;color:white;padding:8px 18px;font-size:1rem}
#close-review{border:1px solid #a7b7cf;color:white;background:transparent;border-radius:8px;padding:8px 18px;min-height:44px;font:700 1rem system-ui;cursor:pointer}
#review-content{padding:18px 20px 24px}
#review-content .dds-heading{margin:0 0 6px;border:0;padding:0;font-size:1.15rem}
#review-content :is(#dds-status,#dds-highlights,.play-note,#dds-more){font-size:1rem;line-height:1.5}
#review-content #dds-highlights{padding:12px 14px}
#review-content summary{padding-block:7px}
#review-content .play-row{margin:0;padding:4px 0}
#board-review-dialog [hidden]{display:none!important}
@container (max-width:450px) {
 .table-room.reviewing #board-results{display:block;align-self:start;padding:10px 12px}
 #board-results #review-analysis,#board-results #board-results-heading{display:none}
 .table-room.reviewing #board-results .result-overview{display:grid;grid-template-columns:1fr 1fr;gap:7px}
 .result-overview #table-result,.result-overview #open-review,.result-overview #download-pbn-table{grid-column:1/-1}
 .result-overview #table-result{grid-row:1}
 .result-overview #result-points{grid-column:2;grid-row:1;align-self:start;justify-self:end;margin:3px 0 0;font-size:.86rem}
 .table-room.reviewing #board-results .table-result strong{font-size:1.1rem}
 .table-room.reviewing #board-results .table-result span{font-size:.8rem;margin-top:2px}
 #open-review small:not(:empty){display:block}
 .table-room.reviewing #board-results .table-next-button{margin:0;padding:6px 2px;min-height:42px}
 #next-board-table:has(+ #replay-board-table[hidden]){grid-column:1/-1}
 .table-room.reviewing #board-results #download-pbn-table{min-height:26px;padding:2px}
}
@container (max-width:255px) {
 .result-overview #result-points{grid-column:1/-1;grid-row:2;justify-self:start;margin:0}
 .table-room.reviewing #board-results .table-next-button{grid-column:1/-1}
}
</style><style>
/* Full-width table and compact board controls */
.game-layout{display:block;height:auto;padding:8px;min-height:0}
.game-header{grid-template-columns:minmax(0,1fr) auto minmax(0,1fr);padding:6px 16px;gap:10px}
.game-header .table-brand img{width:68px}
.game-header .game-title h1{margin:0;font-size:1.05rem}
.game-header [hidden],.table-room [hidden],.table-tools #share-status:empty{display:none!important}
.deal-id,.table-tools,.deal-call{display:flex;align-items:center;gap:10px}
.deal-id{white-space:nowrap;font-size:1rem;font-variant-numeric:tabular-nums}
.deal-id strong{color:#ffda66;border-right:1px solid #52647c;padding-right:12px}
.deal-id small{color:#bdd0e8;font-size:.8rem}
.table-tools{justify-self:end;position:relative;gap:7px}
.table-tools button,.table-tools .back-link,.table-dialog .dismiss{background:#142e50;border:1px solid #7187a3;border-radius:8px;color:white;white-space:nowrap;font:700 .86rem/1.2 system-ui;padding:10px 13px;display:inline-flex;align-items:center;min-height:44px;cursor:pointer}
.table-tools #open-load,.table-tools #open-chat{color:#081f38;background:#ffcf47;border-color:#ffcf47}
.table-tools #share-status{position:absolute;top:100%;right:0;width:250px;background:white;color:#102641;border-radius:8px;box-shadow:0 6px 20px #0003;font-size:.85rem;padding:10px;overflow-wrap:anywhere}
#share-status a{color:#10553e}
.table-room,.table-room.reviewing{height:calc(100dvh - 80px);min-height:570px}
#deal-corner,#points-corner{position:absolute;top:10px;z-index:5;display:grid;align-content:center;gap:5px;min-height:86px;border-radius:12px;color:white;background:#032e28ed;border:1px solid #ffffff38;box-shadow:0 3px 12px #032e2826;padding:8px 10px;text-align:center;pointer-events:none;font-variant-numeric:tabular-nums}
#deal-corner{left:10px;width:232px}
#points-corner{right:10px;width:196px}
.deal-call{justify-content:center;font-size:.86rem;gap:6px}
.deal-call strong{font-size:1.12rem;color:#ffdb68}
.deal-call .red-suit-value{color:#ffb6b0}
#deal-corner .live-tricks{justify-content:center;gap:6px}
#deal-corner .score-team{flex:1;min-width:0;font-size:.83rem;gap:3px;padding:0 6px;height:36px;border-radius:6px}
#deal-corner .score-team b{font-size:1.45rem}
#deal-corner .score-label{min-width:56px;font-size:.65rem;letter-spacing:.06em}
#deal-corner #trick-goal{font-size:.7rem}
#points-corner strong{font-size:.84rem}
#points-corner div{display:grid;grid-template-columns:repeat(4,1fr)}
#points-corner span{font-size:.73rem;color:#bde0d3;line-height:1.15}
#points-corner span+span{border-left:1px solid #ffffff29}
#points-corner b{display:block;color:white;font-size:1.2rem}
.table-dialog{margin:auto;width:min(430px,94vw);max-height:88dvh;padding:20px;border:none;border-radius:16px;background:#fff;color:#071a3c;overflow:auto;box-shadow:0 16px 70px #0004}
.table-dialog::backdrop{background:rgba(5,19,40,.68)}
.table-dialog .panel-card{background:none;padding:0;border:0;box-shadow:none}
.table-dialog .dismiss{float:right;position:relative;z-index:2;padding:8px 14px}
.table-dialog h3{line-height:44px;margin:0 0 10px}
#chat-dialog #chat-panel{height:min(500px,68dvh);min-height:240px;display:flex;flex-direction:column}
#chat-dialog #chat-messages{flex:1;min-height:90px;overflow-y:auto}
#contract-panel,#robot-setup{position:absolute;z-index:8;left:50%;top:50%;transform:translate(-50%,-50%);width:min(440px,52%);max-height:calc(100% - 220px);overflow:auto;text-align:center;padding:12px;background:white;color:#071a3c;border-radius:14px}
#robot-setup{width:min(390px,46%);font-size:.85rem}
#contract-panel h3{font:800 .95rem system-ui;margin:0}
#contract-panel .bidding-box{grid-template-columns:repeat(7,minmax(0,1fr));grid-template-rows:repeat(5,auto);grid-auto-flow:column;gap:4px;margin:7px 0}
#contract-panel .contract-option{min-height:clamp(34px,5.25dvh,46px);font-size:.96rem}
#contract-panel #set-contract{min-height:40px;padding:7px}
#message-panel.table-step-hint{position:absolute;bottom:8px;left:8px;max-width:none;width:clamp(125px,calc(50% - 335px),300px);max-height:116px;overflow:auto}
#message-panel.table-step-hint .turn-message{padding:8px 10px;font-size:.77rem}
.table-room.reviewing :is(.review-west,.review-east),.table-room :is(.table-hand-west,.table-hand-east){--side-card-height:88px;--side-card-width:65px;padding-bottom:34px}
.table-room .card-suit-row{grid-auto-rows:54px}
.table-room .card-suit-row:has(>:nth-child(6)){grid-template-columns:repeat(5,minmax(0,1fr)) var(--side-card-width)}
.table-room .card-suit-row:has(>:nth-child(7)){grid-template-columns:repeat(6,minmax(0,1fr)) var(--side-card-width)}
.table-room .card-suit-row:has(>:nth-child(7)) .card-corner{font-size:22px}
@media(max-width:1170px){
 #deal-corner{width:192px;left:6px;padding:6px}
 #points-corner{width:158px;right:6px;padding:6px}
 .table-room .live-tricks .score-team{gap:1px}
 #deal-corner .score-team{font-size:.74rem;padding:0 4px}
 #deal-corner .score-team b{font-size:1.22rem}
 #deal-corner .score-label{min-width:50px}
 .table-room :is(.review-north,.table-hand-north,.concealed-north){max-width:calc(100% - 410px)}
 .table-room :is(.review-north,.table-hand-north) :is(.review-card,.dummy-table-card){flex-shrink:1;min-width:0}
 .table-room :is(.review-north,.table-hand-north) .card-corner{font-size:clamp(21px,2.7vw,30px)}
 .table-room .concealed-north .concealed-card{flex-shrink:1}
 .table-room,.table-room.reviewing{--review-side-width:min(225px,24%)}
 .table-room :is(.east,.west,.table-hand-west,.table-hand-east,.concealed-east,.concealed-west){width:var(--review-side-width)}
}
@media(max-width:960px){
 .game-header{padding:5px 8px;grid-template-columns:auto 1fr auto}
 .deal-id{justify-content:center;font-size:.9rem;gap:7px}
 .table-tools button,.table-tools .back-link{font-size:.76rem;padding:7px 9px}
 .table-room,.table-room.reviewing{--table-card-width:68px;--table-card-height:100px}
 .table-room :is(.review-north,.table-hand-north,.concealed-north){max-width:calc(100% - 346px)}
 #deal-corner{width:162px;padding:4px}
 #deal-corner .live-tricks{gap:3px}
 #deal-corner .score-label{font-size:.58rem;min-width:42px}
 #deal-corner #trick-goal{font-size:.6rem}
 #deal-corner .score-team{font-size:.66rem;padding:0 3px}
 #deal-corner .score-team b{font-size:1.05rem}
 .table-room :is(.review-north,.table-hand-north) :is(.review-card,.dummy-table-card):not(:first-of-type){margin-left:-26px}
 .table-room .playing-card .card-corner{font-size:30px}
 #message-panel.table-step-hint{width:calc(50% - 265px)}
 .table-room .card-suit-row .card-corner{font-size:19px}
 .table-room .card-suit-row{--side-card-width:48px}
}
@media(max-width:800px){
 .game-header .table-brand{display:none}
 .game-header{grid-template-columns:1fr auto}
 .deal-id{justify-content:start}
 .table-room :is(.review-north,.table-hand-north,.concealed-north){top:104px;max-width:98%}
 .table-room :is(.review-north,.table-hand-north,.concealed-north){--table-card-height:80px}
 .table-room .table-complete-actions{top:212px}
 .table-room,.table-room.reviewing{min-height:700px}
}
/* Keep the long hands and controls clear of the four corners. */
.table-room:has(#contract-panel:not([hidden])) .concealed-north{display:none}
#contract-panel{top:calc(50% - 26px);max-height:calc(100% - 286px)}
#contract-preview{margin-left:5px}
#deal-corner.bidding .live-tricks{display:none}
#deal-corner.bidding{min-height:48px}
#deal-corner.bidding .deal-call strong{font-size:0}
#deal-corner.bidding .deal-call strong:before{content:"Bid";font-size:.9rem}
.table-room .card-suit-row:has(>:nth-child(8)){grid-template-columns:repeat(7,minmax(0,1fr)) var(--side-card-width)}
.table-room .card-suit-row:has(>:nth-child(8)) .card-corner{font-size:18px}
@media(max-height:800px){
 .table-room.reviewing #board-results{padding:10px 12px;gap:12px}
 .table-room.reviewing #board-results .result-overview{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));align-content:start;gap:6px}
 .table-room.reviewing #board-results #board-results-heading{display:none}
 #board-results #table-result,#board-results #open-review,#board-results #download-pbn-table{grid-column:1/-1}
 #board-results #table-result{grid-row:1}
 #board-results #result-points{grid-column:2;grid-row:1;justify-self:end;align-self:start;font-size:.8rem;margin:4px 0 0}
 .table-room.reviewing #board-results .table-result strong{font-size:1.06rem}
 .table-room.reviewing #board-results .table-result span{font-size:.82rem}
 .table-room.reviewing #board-results .table-next-button{margin:0;min-height:42px;padding:4px 0;font-size:.8rem}
 .table-room.reviewing #board-results #download-pbn-table{min-height:24px;padding:0}
 #next-board-table:has(+ #replay-board-table[hidden]){grid-column:1/-1}
 .table-room.reviewing .table-complete-actions{top:174px;bottom:182px}
}
@media(max-height:700px){
 .table-room :is(.review-west,.review-east,.table-hand-west,.table-hand-east) .card-suit-row{grid-auto-rows:48px;--side-card-height:76px}
 .table-room .card-suit-row .card-corner{font-size:23px}
 .table-room :is(.concealed-east,.concealed-west) .concealed-cards{grid-auto-rows:62px}
 .table-room :is(.concealed-east,.concealed-west) .concealed-card{height:85px}
 #contract-panel{padding:8px}
 #contract-panel h3{display:none}
 #contract-panel .bidding-box{margin:0 0 6px}
}
@media(max-width:920px){
 .table-room :is(.review-north,.table-hand-north,.concealed-north){max-width:calc(100% - 348px)}
 .table-room :is(.review-north,.table-hand-north) :is(.review-card,.dummy-table-card){flex:0 0 clamp(41px,calc((100vw - 392px) / 13 + 18px),58px);margin-left:-20px!important}
 .table-room :is(.review-north,.table-hand-north) :is(.review-label,.dummy-table-label)+div{margin-left:0!important}
 .table-room .concealed-north{overflow:hidden}
 .table-room .card-suit-row .card-corner{font-size:18px}
}
@media(max-width:800px){
 .table-room :is(.review-north,.table-hand-north,.concealed-north){top:104px;max-width:98%}

 .table-room.reviewing .table-complete-actions{top:212px}
 .table-room.reviewing :is(.west,.east),.table-room :is(.west,.east){top:210px}
 .table-room.reviewing :is(.review-west,.review-east),.table-room :is(.table-hand-west,.table-hand-east,.concealed-east,.concealed-west){top:242px}
}
.table-room :is(.concealed-west,.concealed-east){padding-bottom:24px}
.table-room :is(.concealed-west,.concealed-east) .concealed-cards{grid-auto-rows:clamp(50px,calc((100dvh - 500px)/3),75px)}
.table-room :is(.concealed-west,.concealed-east) .concealed-card{height:clamp(70px,calc(100dvh - 590px),100px)}
@media(max-width:960px){
 .table-room :is(.concealed-west,.concealed-east){--side-card-width:52px}
}
@media(orientation:portrait) and (min-height:900px){
 .table-room.reviewing .table-complete-actions{top:32%}
 .table-room.reviewing :is(.west,.east),.table-room :is(.west,.east){top:32%}
 .table-room.reviewing :is(.review-west,.review-east),.table-room :is(.table-hand-west,.table-hand-east,.concealed-east,.concealed-west){top:calc(32% + 32px)}
}

</style><style>
.table-room.reviewing #board-results{align-self:start;margin-block:auto}
@media(min-height:701px){#dummy-table-hand:has(.dummy-shape){top:36px}}
/* A review is either inline or available in a dialog. */
@container (min-width:451px) {
  #board-results #open-review{display:none}
}
@media(max-width:1100px) {
  .table-room.reviewing #board-results{display:block;align-self:start;max-width:430px;justify-self:center}
  #board-results #review-analysis{display:none}
  #board-results #open-review{display:block}
  #board-results #open-review small:not(:empty){display:block}
}
#dummy-table-hand:has(.dummy-shape){
  top:38px;left:50%;transform:translateX(-50%);padding:19px 12px 5px;
  width:min(clamp(232px,calc(55dvh - 132px),336px),calc(100% - 360px));max-width:100%;background:#00362c80;
  border:1px solid #ffffff26;border-radius:10px;box-shadow:none
}
.dummy-shape{display:grid;width:100%;grid-template-columns:repeat(4,1fr);gap:9px;height:clamp(64px,calc(36dvh - 190px),148px)}
.shape-stack{position:relative;min-width:0}
.shape-stack.suit-S{--face:#2865e8}
.shape-stack.suit-H{--face:#e0323c}
.shape-stack.suit-C{--face:#517b0d}
.shape-stack.suit-D{--face:#ffbd14}
.shape-stack .shape-card{position:absolute;left:0;width:100%;height:43%;display:flex;align-items:center;justify-content:center;font:800 1.08rem/1 system-ui;color:white;background:var(--face);border:1.5px solid #091c29;border-radius:7px;box-shadow:inset 0 1px 0 #ffffff47,0 1px 2px #0003}
.shape-stack.suit-D .shape-card{color:#281b01}
.shape-stack .shape-card.void{background:#ffffff12;border:1px dashed #c9e7dc;color:#fff}
@media(max-width:800px){#dummy-table-hand:has(.dummy-shape){width:min(310px,calc(100% - 350px))}.dummy-shape{gap:5px}}
</style><style>/* The discussion and confirmations live only in the completed-board view. */
.table-room.reviewing #board-results.discuss{
  display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.1fr);
  grid-template-rows:auto 1fr;gap:12px 16px;width:100%;max-width:100%;
  padding:14px;align-items:start
}
#board-results.discuss #chat-panel{
  grid-area:1/1/3/2;display:flex;flex-direction:column;gap:8px;align-self:stretch;
  height:auto;min-height:204px;min-width:0;border:0;border-radius:0;border-right:1px solid #d9e7df;
  padding:0 14px 0 0;margin:0;box-shadow:none;background:white
}
.table-room.reviewing #board-results.discuss #chat-heading{margin:0;font-size:1rem;color:#0d5643}
#board-results.discuss #chat-messages{min-height:94px;flex:1 1 0;max-height:320px;border-color:#d5e5dd;background:#f4f9f6}
#chat-panel .chat-input-label,#chat-panel #chat-help{display:none}
#chat-panel.chat-read-only #chat-help{display:block}
#chat-panel.chat-read-only #chat-form{display:none}
#chat-panel .chat-compose input{width:0;padding:7px;min-height:42px}
#chat-panel #chat-send{min-height:42px;padding:6px 11px}
.table-room.reviewing #board-results.discuss .result-overview{grid-column:2;display:flex;flex-direction:column;gap:5px}
#board-results.discuss #review-analysis{grid-column:2;border:0;border-top:1px solid #dae5df;padding:10px 0 0}
#board-results.discuss #result-points{margin:0;font-size:.93rem}
#board-results.discuss #table-result span{margin-top:2px}
.table-room.reviewing #board-results #next-board-table{
  background:#087c43;color:white;min-height:56px;border:1px solid #046636;
  box-shadow:0 3px 0 #035831;font:800 1.04rem/1.2 system-ui;
  padding:10px 6px;border-radius:10px;white-space:normal;cursor:pointer
}
.table-room.reviewing #board-results #next-board-table:focus-visible{outline:3px solid #e6ad00;outline-offset:3px}
.table-room.reviewing #board-results #next-board-table:disabled{background:#def5e7;color:#075f36;opacity:1;border-color:#94ceb0;box-shadow:none;cursor:default}
#ready-progress{font:650 .82rem/1.35 system-ui;color:#205641;text-align:center;margin:4px 0;overflow-wrap:anywhere;grid-column:1/-1}
#board-results.discuss #board-results-heading{display:none}
#board-results.discuss #download-pbn-table{margin:0;padding:2px;min-height:24px}
#board-results.discuss #open-review{order:2}
#board-results.discuss #download-pbn-table{order:3}
@media(max-height:800px),(max-width:1100px){
 .table-room.reviewing #board-results.discuss{padding:10px;gap:0 10px;grid-template-rows:auto}
 #board-results.discuss #chat-panel{padding-right:10px;min-height:188px;max-height:max(188px,30dvh)}
 #board-results.discuss #review-analysis{display:none}
 #board-results.discuss #open-review{display:block;min-height:36px;padding:5px}
 #board-results.discuss #open-review small{display:none}
 .table-room.reviewing #board-results.discuss #next-board-table{margin:0;min-height:48px;font-size:.94rem}
 #board-results.discuss #ready-progress{margin:2px 0;font-size:.77rem}
 .table-room.reviewing #board-results.discuss .result-overview{gap:3px}
}
@container(max-width:460px){
 #board-results.discuss #chat-panel .chat-compose{display:grid;gap:4px}
 #board-results.discuss #chat-panel .chat-compose input{width:100%}
 #board-results.discuss #chat-panel #chat-send{min-height:36px}
 #board-results.discuss #open-review{display:block}
 #board-results.discuss #review-analysis{display:none}
 #board-results.discuss #chat-heading{overflow-wrap:anywhere}
}
</style><style>
/* Fit the table to the available space. Keep the deal readable at browser zoom. */
html,body{min-width:0;overflow-y:auto}
.game-header{height:auto;min-height:64px;flex-wrap:wrap}
.game-header .table-tools{flex-wrap:wrap}
.login-overlay .login-card,.table-dialog,#board-review-dialog{max-height:90vh;max-height:90dvh;overflow:auto}
#chat-input{font-size:16px}
#message-panel.table-step-hint{overflow-wrap:anywhere}
#board-results .result-overview{min-width:0}
.table-room.reviewing #board-results .result-overview{display:flex;flex-direction:column;gap:6px}
.table-room.reviewing #board-results .result-overview #result-points{align-self:start}
.table-room .card-suit-row{grid-template-columns:repeat(var(--count,5),minmax(0,1fr))!important}
.table-room .card-suit-row .card-corner.top{left:1px}
@media(min-width:961px) and (min-height:651px){
 .table-room .card-suit-row{padding-right:24px}
 .table-room .card-suit-row .card-corner.top{font-size:min(24px,calc(166px / var(--count,5)))}
 .table-room :is(.review-north,.table-hand-north):not(.shape-view) :is(.review-card,.dummy-table-card){flex:0 0 min(70px,calc((100vw - 500px) / 13 + 22px));margin-left:-26px}
 .table-room :is(.review-north,.table-hand-north) :is(.review-label,.dummy-table-label)+div{margin-left:0}
 .table-room .table-hand-north .card-corner,.table-room .review-north .card-corner{font-size:clamp(22px,2.5vw,31px)}
 #message-panel.table-step-hint{width:clamp(100px,calc(50% - 342px),300px)}
}
@media(max-width:960px),(max-height:650px){
 .game-layout{padding:4px;height:auto}
 .game-header{display:flex;justify-content:space-evenly;gap:4px 12px;padding:5px;min-height:0}
 .game-header .table-brand{display:none}
 .deal-id{gap:6px;font-size:14px}
 .deal-id strong{padding-right:6px}
 .deal-id small{font-size:11px}
 .game-header .table-tools{justify-content:center}
 .table-tools button,.table-tools .back-link{min-height:38px;padding:6px 10px}
 .login-overlay{padding:10px}
 .login-overlay .login-card{padding:16px}
 .login-card h2{font-size:1.75rem}
 .game-layout .table-room{
  --tile:clamp(22px,calc((100vw - 42px) / 13),46px);
  --face:clamp(52px,9vh,88px);
  --index:clamp(15px,5vw,26px);
  display:grid;grid-template-columns:minmax(0,1fr) minmax(120px,40%) minmax(0,1fr);
  grid-template-rows:auto auto auto 1fr auto auto auto;
  height:auto;min-height:calc(100vh - 75px);min-height:calc(100dvh - 75px);
  align-items:center;gap:5px 2px;padding:5px;border-radius:10px
 }
 .table-room #deal-corner,.table-room #points-corner{position:relative;inset:auto;grid-area:1/1/2/4;width:49%;max-width:220px;min-height:65px;padding:4px;gap:3px}
 .table-room #points-corner{justify-self:end}
 #deal-corner .score-label{min-width:35px;letter-spacing:0;font-size:9px}
 #deal-corner .score-team{padding:1px;gap:2px;height:30px;font-size:10px}
 #deal-corner .score-team b,#points-corner b{font-size:16px}
 #deal-corner .deal-call,#points-corner strong{font-size:12px}
 .table-room #concealed-hands,.table-room #review-hands{display:contents}
 .game-layout .table-room .seat,.table-room :is(#dummy-table-hand,#review-hands .review-hand,#concealed-hands .concealed-hand,#player-hand,#message-panel,#robot-setup,#contract-panel,#table-complete-actions){
  position:relative;inset:auto;transform:none;margin:0;max-width:100%;min-width:0;justify-self:center;grid-column:1/-1
 }
 .game-layout .table-room .seat{width:100%;max-width:210px;text-align:center;padding:3px;height:28px}
 .game-layout .table-room .seat strong{font-size:12px}
 .table-room .seat.north{grid-row:2}
 .table-room .seat.south{grid-row:5}
 .game-layout .table-room .seat.west,.game-layout .table-room .seat.east{grid-row:4;align-self:start}
 .game-layout .table-room .seat.west{grid-column:1}
 .game-layout .table-room .seat.east{grid-column:3}
 .table-room #dummy-table-hand.table-hand-north,.table-room #concealed-hands .concealed-north,.table-room #review-hands .review-north{grid-row:3;padding:0;width:max-content}
 .table-room #player-hand,.table-room #review-hands .review-south{grid-row:6;padding:0}
 .table-room :is(.concealed-label,.review-label){display:none}
 .table-room #dummy-table-hand{padding:17px 0 0}
 .table-room #dummy-table-hand.table-hand-north{padding-top:17px}
 .table-room #dummy-table-hand.shape-view{grid-area:3/1/4/-1;width:min(280px,100%);padding:18px 5px 3px}
 .dummy-shape{height:clamp(65px,12vh,120px)}
 .table-room :is(#player-hand,#dummy-table-hand.table-hand-north,#review-hands .review-north,#review-hands .review-south,#concealed-hands .concealed-north,#review-hands .flat) :is(.playing-card,.dummy-table-card,.review-card,.concealed-card){
  margin:0!important;flex:0 0 var(--tile);width:var(--tile);height:var(--face);min-height:0;padding:0
 }
 .table-room :is(#player-hand,#dummy-table-hand,#review-hands) .card-corner.top{font-size:var(--index);left:50%;top:4px;transform:translateX(-50%)}
 .table-room :is(#dummy-table-hand,#review-hands .review-hand,#concealed-hands .concealed-hand):is(.table-hand-west,.table-hand-east,.concealed-west,.concealed-east,.review-west,.review-east){
  grid-row:4;width:100%;align-self:start;margin-top:31px;padding:0;overflow:hidden
 }
 .table-room :is(#dummy-table-hand,#review-hands .review-hand,#concealed-hands .concealed-hand):is(.table-hand-west,.review-west,.concealed-west){grid-column:1}
 .table-room :is(#dummy-table-hand,#review-hands .review-hand,#concealed-hands .concealed-hand):is(.table-hand-east,.review-east,.concealed-east){grid-column:3}
 .table-room #dummy-table-hand:is(.table-hand-west,.table-hand-east) .dummy-table-label{display:none}
 .table-room :is(#dummy-table-hand,#review-hands) .card-suit-row{display:flex;flex-wrap:wrap}
 .table-room :is(#dummy-table-hand,#review-hands) .card-suit-row :is(.review-card,.dummy-table-card){width:20px;flex:1 0 20px;max-width:44px;height:40px;min-height:0;margin:0;padding:0}
 .table-room :is(#dummy-table-hand,#review-hands) .card-suit-row .card-corner.top{font-size:15px}
 .table-room #concealed-hands :is(.concealed-west,.concealed-east) .concealed-cards{display:grid;grid-template-columns:repeat(5,1fr);grid-auto-rows:40px;padding-bottom:15px}
 .table-room #concealed-hands :is(.concealed-west,.concealed-east) .concealed-card{width:100%;height:55px;margin:0}
 .table-room #played-cards{grid-area:4/2;position:relative;align-self:stretch;min-height:180px}
 #played-cards .played-card{width:40px;height:56px;transform:none}
 #played-cards .card-corner.top{font-size:19px}
 #played-cards .card-corner.bottom{display:none}
 #played-cards .card-n{left:calc(50% - 20px);top:calc(50% - 84px)}
 #played-cards .card-s{left:calc(50% - 20px);top:calc(50% + 28px)}
 #played-cards .card-w{left:calc(50% - 59px);top:calc(50% - 28px)}
 #played-cards .card-e{left:calc(50% + 19px);top:calc(50% - 28px)}
 .table-room #message-panel.table-step-hint{grid-row:7;width:100%;max-height:none}
 #message-panel .turn-message{margin:0}
 .table-room #robot-setup,.table-room #contract-panel{grid-row:4;max-height:none;width:min(430px,100%);padding:7px}
 #contract-panel .contract-option{font-size:14px;min-height:38px}
 .table-room.choosing :is(.west,.east,#concealed-hands,#played-cards),.table-room.lobby #played-cards{display:none}
 .game-layout .table-room.lobby .seat{grid-column:1/-1;height:42px;padding:10px}
 .game-layout .lobby .seat.west{grid-row:3}
 .game-layout .lobby .seat.east{grid-row:5}
 .game-layout .lobby .seat.south{grid-row:6}
 .game-layout .lobby{grid-template-rows:auto auto auto auto auto auto auto;align-content:center}
 .game-layout .table-room.reviewing{grid-template-rows:auto auto auto auto;align-content:center}
 .game-layout .table-room.reviewing :is(.seat,#played-cards,#player-hand,#dummy-table-hand,#message-panel,#concealed-hands){display:none}
 .table-room.reviewing #table-complete-actions{grid-row:2;width:min(720px,100%);overflow:visible}
 .table-room.reviewing #board-results{max-width:100%;width:100%;padding:9px}
 .table-room.reviewing #board-results #review-analysis{display:none}
 .table-room.reviewing #board-results #open-review{display:block}
 .table-room.reviewing #review-hands{grid-area:3/1/4/-1;position:relative;inset:auto;display:flex;flex-wrap:wrap;justify-content:center;gap:5px}
 .table-room.reviewing #review-hands .review-hand.flat{display:flex;flex-direction:row;flex-wrap:nowrap;width:max-content;margin:0;padding:18px 0 0}
 .table-room.reviewing #review-hands .flat .review-label{display:block}
 .table-room.reviewing #review-hands .flat .card-suit-row{display:contents}
 .table-room.reviewing #review-hands .flat .card-suit-row .review-card{max-width:none}
 .table-room.reviewing #review-hands .flat .card-suit-row .card-corner.top{font-size:var(--index)}
}
@media(max-width:520px){
 .table-room.reviewing #board-results.discuss{display:flex;flex-direction:column;gap:12px}
 .table-room.reviewing #board-results.discuss #chat-panel{order:1;border:0;border-top:1px solid #d9e7df;padding:9px 0 0;max-height:280px;height:235px}
 .table-room.reviewing #board-results .result-overview{width:100%}
 .table-room.reviewing #chat-panel .chat-compose{display:flex}
 .table-room.reviewing #chat-panel .chat-compose input{min-width:0}
}
@media(max-width:960px),(max-height:650px){
 .game-layout .table-room.choosing #dummy-table-hand.shape-view{max-width:100%;inset:auto;transform:none;width:min(285px,100%)}
 .game-layout .table-room.reviewing #review-hands .review-hand.flat .review-card{flex:0 0 var(--tile);width:var(--tile);height:var(--face);min-height:0}
 .game-layout .table-room.reviewing #review-hands .review-hand.flat .card-corner.top{font-size:var(--index)}
 .table-room #dummy-table-hand.table-hand-north:not(.shape-view){max-width:100%}
 .game-layout .table-room #deal-corner,.game-layout .table-room #points-corner{margin-block:3px}
}
.table-room .card-corner span{white-space:nowrap}
@media(max-width:960px),(max-height:650px){
 .table-room .card-corner.top span:first-child{letter-spacing:-.07em;padding-right:.07em}
 .table-room .card-corner.top{font-family:Arial,sans-serif}
 .table-room #dummy-table-hand.shape-view .dummy-table-label{white-space:nowrap}
}
@media(max-width:960px),(max-height:650px){
 .table-room #deal-corner .score-team{justify-content:center;gap:4px}
 .table-room #deal-corner .live-tricks{gap:3px}
 .table-room #deal-corner .score-label{min-width:40px}
 .table-room #deal-corner #trick-goal{font-size:9px}
 .table-room #deal-corner.bidding{min-height:65px}
}
@media(min-width:600px) and (max-height:540px){
 .game-layout .table-room:not(.reviewing):not(.lobby):not(.choosing){
  --tile:clamp(21px,calc((100vw - 352px)/13),38px);--face:48px;--index:18px;
  gap:2px;padding:3px;grid-template-rows:24px auto auto 1fr auto auto auto
 }
 .game-layout .table-room:not(.reviewing):not(.lobby):not(.choosing) :is(#deal-corner,#points-corner){grid-row:1/4;width:clamp(142px,calc((100vw - 520px)/2),205px)}
 .game-layout .table-room:not(.reviewing):not(.lobby):not(.choosing) .seat{height:24px;padding:1px 4px}
 .game-layout .table-room:not(.reviewing):not(.lobby):not(.choosing) #played-cards{min-height:154px}
 .game-layout .table-room:not(.reviewing) #played-cards .played-card{height:49px}
 #played-cards .card-n{top:calc(50% - 74px)}
 #played-cards .card-s{top:calc(50% + 25px)}
 #played-cards :is(.card-w,.card-e){top:calc(50% - 24px)}
 .table-room #concealed-hands :is(.concealed-west,.concealed-east) .concealed-cards{grid-auto-rows:32px;padding-bottom:9px}
 .table-room #concealed-hands :is(.concealed-west,.concealed-east) .concealed-card{height:41px}
 .game-layout .table-room:not(.reviewing):not(.lobby):not(.choosing) .seat.south{grid-area:5/1/7/2;justify-self:start;width:clamp(120px,calc((100vw - 520px)/2),185px)}
 .table-room #message-panel.table-step-hint .turn-message{padding:4px 8px}
 .game-header{padding:2px 6px}
}
#board-results.discuss #chat-panel .chat-compose{display:flex;gap:5px;min-width:0}
#board-results.discuss #chat-panel .chat-compose input{width:0;min-width:0;flex:1 1 auto}
#board-results.discuss #chat-panel #chat-send{width:auto;flex:0 0 auto}
.table-room #deal-corner .score-team{white-space:nowrap;word-break:normal;overflow-wrap:normal}
@media(max-width:680px){
 .table-room #deal-corner .score-team{padding:0;font-size:9px;gap:1px;letter-spacing:0}
 .table-room #deal-corner .score-team b{font-size:14px}
}
@media(min-width:961px) and (max-width:1100px) and (min-height:651px){
 .table-room,.table-room.reviewing{--table-card-width:71px}
 .table-room :is(.review-south,#player-hand) .card-corner.top{font-size:29px}
}
</style>
</head>
<body>
  <dialog id="board-review-dialog" aria-labelledby="review-title">
    <div class="review-toolbar"><strong id="review-title">Board review</strong><button type="button" id="close-review" autofocus>Done</button></div>
    <div id="review-content"></div>
  </dialog>

<style>
#claim-open{background:#ffcf32;color:#081e38;font-weight:800;border-color:#ffd959}
.decision-actions{display:flex;align-items:center;justify-content:center;gap:8px}
.pick-box{box-sizing:border-box;position:fixed;inset:0;margin:auto;background:#f4f8f6;color:#122946;max-height:90dvh;overflow:auto;padding:20px;border:0;border-radius:18px;width:min(94vw,550px);font:16px/1.4 system-ui;text-align:center;box-shadow:0 14px 52px #001b2560}
.pick-box::backdrop{background:#001d32aa}
.pick-box h2{font:bold 23px Georgia;margin:0 0 14px}
.pick-box p{margin:10px 0}
.pick-box button,.pick-box select{cursor:pointer;touch-action:manipulation}
.pick-box .action,.pick-box select{padding:12px 17px;border-radius:9px;background:white;color:#0a493f;font:700 16px system-ui;border:1px solid #a4bfb6}
.pick-box .primary-action{background:#00624e;color:white}
.pick-box button:disabled{opacity:.5}
.table-room.reviewing :is(#dummy-table-hand,#player-hand,#played-cards){display:none!important}
.table-room.reviewing #board-results .result-overview #result-points{grid-area:auto/1/auto/-1;justify-self:start}
.table-room.reviewing #board-results .result-overview #claim-result{grid-column:1/-1;overflow-wrap:anywhere}
@media(min-width:961px) and (min-height:651px){
 .table-room.reviewing #review-hands .review-label,.table-room.fan-play .concealed-label{display:none}
 .table-room.fan-play{--fan-h:clamp(124px,calc(31dvh - 80px),260px)}
 .game-layout .table-room.fan-play .spread{width:min(1060px,calc(100% - 550px));height:var(--fan-h)}
 .game-layout .table-room.fan-play .spread.top-hand{height:clamp(146px,calc(38dvh - 98px),334px)}
 .game-layout .table-room.fan-play .seat.south{bottom:calc(var(--fan-h) + 10px)}
 .game-layout .table-room.fan-play #message-panel{max-width:calc((100% - min(1060px,100% - 550px))/2 - 16px)}
 .table-room.reviewing #table-complete-actions{width:min(920px,calc(100% - 2 * var(--review-side-width) - 48px))}
}
@media(max-width:960px) and (min-height:730px){
 .game-layout .table-room.fan-play .spread.top-hand{height:min(23dvh,242px)}
 .game-layout .table-room.fan-play .spread.low-hand{height:min(19dvh,210px)}
}
@media(min-width:961px) and (min-height:651px){
 .game-layout .table-room.fan-play #played-cards{
  position:absolute;inset:calc(40px + clamp(146px,38dvh - 98px,334px)) 0 calc(var(--fan-h) + 40px);
  --pile:clamp(84px,calc(12dvh - 1px),132px);pointer-events:none
 }
 .table-room.fan-play #played-cards .played-card{width:calc(var(--pile)*.7);height:var(--pile)}
 .table-room.fan-play #played-cards .card-corner{font-size:calc(var(--pile)*.28)}
 .table-room.fan-play #played-cards :is(.card-n,.card-s){left:calc(50% - var(--pile)*.35)}
 .table-room.fan-play #played-cards .card-n{top:calc(50% - var(--pile)*1.1)}
 .table-room.fan-play #played-cards .card-s{top:calc(50% + var(--pile)*.1)}
 .table-room.fan-play #played-cards :is(.card-e,.card-w){top:calc(50% - var(--pile)*.5)}
 .table-room.fan-play #played-cards .card-e{left:calc(50% + var(--pile)*.07)}
 .table-room.fan-play #played-cards .card-w{left:calc(50% - var(--pile)*.77)}
 .table-room.reviewing #review-hands .review-hand{padding-top:2px}
 .table-room.reviewing #table-complete-actions{top:clamp(158px,20dvh,184px);bottom:clamp(162px,20dvh,188px)}
 .table-room.reviewing #claim-result{font-size:.9rem;line-height:1.35}
}

#practice-note{padding:7px 10px;background:#fff;color:#092a40;border-left:4px solid #f3bc0b;border-radius:7px;font:600 14px/1.35 system-ui;margin-bottom:4px;overflow-wrap:anywhere}
#practice-note[hidden]{display:none}
#message-panel:has(#practice-note:not([hidden])){max-height:none}
@media(min-width:961px) and (min-height:651px){
 .game-layout .table-room.fan-play #message-panel:has(#practice-note:not([hidden])){width:245px}
}
#player-hand.covered,.has-stack #dummy-table-hand{display:none!important}
.table-room .spread{position:absolute;left:50%;transform:translateX(-50%);z-index:12;width:min(740px,calc(100% - 435px));height:clamp(112px,16dvh,182px);pointer-events:none}
.table-room .spread.top-hand{top:40px}
.table-room .spread.low-hand{bottom:5px}
.table-room.fan-play .seat.south{bottom:calc(clamp(112px,16dvh,182px) + 9px)}
.spread .face{position:absolute;display:block;box-sizing:border-box;border-radius:7%;border:1px solid #8a9792;background:#fff;padding:0;margin:0;color:#0c1926;box-shadow:0 1px 3px #001a1640;transform-origin:center bottom;touch-action:manipulation;overflow:hidden;min-width:0;min-height:0;line-height:1}
.spread .face.warm{color:#c5203a}
.spread .face svg{display:block;width:100%;height:100%;pointer-events:none}
.spread button.face,.spread button.back-suits{pointer-events:auto;cursor:pointer}
.spread button.face:focus-visible{outline:3px solid #ffcf2e;z-index:30;outline-offset:-2px}
.spread .face.unavailable{filter:brightness(.83);pointer-events:auto}
.spread .back-suits{background:#052f29;color:white;position:absolute;bottom:0;right:0;border:1px solid #ffffff80;border-radius:20px;width:34px;height:34px;padding:0;font:700 22px/1 system-ui;z-index:22}
.spread .suit-scroll{display:flex;align-items:center;justify-content:safe center;position:absolute;inset:0;gap:clamp(4px,.7vw,11px);overflow-x:auto;overflow-y:hidden;pointer-events:auto;scrollbar-width:thin;scrollbar-color:#a7e2cb #06422f;overscroll-behavior-x:contain}
.spread .suit-scroll .face{flex:none;position:relative;transform-origin:center}
@media(prefers-reduced-motion:no-preference){
 .spread .suit-scroll .face{animation:reveal-suit .14s ease-out}
 @keyframes reveal-suit{from{transform:translateX(var(--dx)) scale(.78);opacity:.45}to{transform:none;opacity:1}}
}
@media(max-width:960px),(max-height:650px){
 .table-room .spread{position:relative;inset:auto!important;transform:none;width:100%;max-width:710px;min-width:0;grid-column:1/-1;justify-self:center;height:clamp(98px,17dvh,170px)}
 .table-room .spread.top-hand{grid-row:3}
 .table-room .spread.low-hand{grid-row:6}
 .table-room.fan-play .seat.south{bottom:auto}
 .game-layout .table-room.fan-play{min-height:calc(100dvh - 57px)}
}
@media(min-width:600px) and (max-height:540px){
 .table-room .spread{width:calc(100% - 332px);height:clamp(64px,18dvh,95px)}
}
@media(min-width:961px) and (min-height:651px){
 .table-room.fan-play #message-panel{max-width:calc((100% - min(740px,100% - 435px))/2 - 12px)}
}
@media(min-width:600px) and (max-height:540px){
 .game-layout .table-room.fan-play:not(.reviewing):not(.lobby):not(.choosing){grid-template-rows:0 auto auto 1fr auto auto auto}
 .game-layout .table-room.fan-play:not(.reviewing):not(.lobby):not(.choosing) #played-cards{min-height:130px}
 .table-room.fan-play #played-cards .card-n{top:calc(50% - 65px)}
 .table-room.fan-play #played-cards .card-s{top:calc(50% + 16px)}
 .table-room.fan-play #concealed-hands :is(.concealed-west,.concealed-east) .concealed-cards{grid-auto-rows:29px}
}
</style>
<dialog class="pick-box" id="claim-dialog" aria-labelledby="claim-title">
<h2 id="claim-title">Claim tricks</h2>
<div id="claim-copy"></div>
<p id="claim-error" role="alert"></p>
<div class="decision-actions" id="claim-actions"></div>
</dialog>

<header class="game-header">
    <div class="table-brand"><a href="index.html"><img src="bridge-the-future-logo-transparent.png" alt="Bridge the Future"></a>
      <div class="game-title"><h1>MiniBridge</h1><span id="robot-level" hidden></span></div>
    </div>
    <div class="deal-id"><strong id="header-room">Table</strong><span>Board <b id="board-number">—</b></span><small id="deal-vul"></small></div>
    <nav class="table-tools" aria-label="Table controls">
      <button id="claim-open" type="button" hidden>Claim</button><button id="open-load" type="button" aria-haspopup="dialog" hidden>Load board</button>
      <button id="share-room" type="button" title="Copy invite link">Invite</button>
      <a class="back-link" href="bridge-practice.html">Exit table</a>
      <p id="share-status" role="status"></p>
    </nav>
  </header>
  <main class="game-layout">
    <section class="table-room" aria-label="MiniBridge practice table">
      <div class="deal-corner" id="deal-corner" hidden>
        <div class="deal-call"><strong id="contract-value">—</strong><span>by <b id="declarer-value">—</b></span></div>
    <div class="live-tricks" role="status" aria-label="Tricks won" aria-atomic="true">
      <span class="score-team score-ns">NS <b id="table-tricks-ns">0</b></span>
      <span class="score-label">TRICKS<span id="trick-goal">NS / EW</span></span>
      <span class="score-team score-ew">EW <b id="table-tricks-ew">0</b></span>
    </div>
      </div>
      <section id="points-corner" aria-label="High-card points" hidden>
        <strong>High-card points</strong>
        <div><span>N<b id="hcp-north">—</b></span><span>E<b id="hcp-east">—</b></span><span>S<b id="hcp-south">—</b></span><span>W<b id="hcp-west">—</b></span></div>
      </section>
      <div class="table-complete-actions" id="table-complete-actions" hidden>
        <section class="panel-card" id="board-results" hidden aria-labelledby="board-results-heading">
      <section class="panel-card chat-panel" id="chat-panel" hidden aria-labelledby="chat-heading">
        <h3 id="chat-heading">Board discussion</h3>
        <div class="chat-messages" id="chat-messages" role="log" aria-live="polite" aria-relevant="additions text" aria-label="Table messages"><p class="chat-empty">No messages yet.</p></div>
        <p class="chat-help" id="chat-help">Take a seat to send messages.</p>
        <form class="chat-form" id="chat-form"><label class="chat-input-label" for="chat-input">Message</label><div class="chat-compose"><input id="chat-input" name="message" type="text" maxlength="500" autocomplete="off" placeholder="Message…" disabled><button class="button primary" id="chat-send" type="submit" disabled>Send</button></div></form>
        <p class="chat-status" id="chat-status" role="status" aria-live="polite"></p>
      </section>
          <div class="result-overview">
            <h3 id="board-results-heading">Board result</h3>
            <div class="table-result" id="table-result"></div>
            <div id="claim-result" style="font-weight:700;color:#075d50" hidden></div><div id="retry-original" hidden style="font-weight:700;color:#075d50;padding:6px 0"></div><div id="result-points"></div>
            <button type="button" id="open-review" aria-haspopup="dialog" aria-controls="board-review-dialog"><span id="review-label">Review contract &amp; play</span><small id="review-preview" aria-live="polite"></small></button>
            <button class="button primary table-next-button" id="next-board-table">Ready for next board</button>
            <div id="ready-progress" role="status" hidden></div>
            <button class="button primary table-next-button table-replay-button" id="replay-board-table" hidden>Replay board</button>
            <button class="button primary table-next-button" id="download-pbn-table">Download PBN</button>
          </div>
          <div class="result-analysis" id="review-analysis">
            <small style="display:block;color:#52665e;font-size:.82rem;line-height:1.4;margin-bottom:6px">DDS sees all four hands. Its best line may be hard to find in real play.</small><h3 class="dds-heading">Contract check</h3>
            <p class="dds-status" id="dds-status" role="status"></p>
            <section id="dds-highlights" aria-label="Play highlights" aria-live="polite" hidden></section>
            <details id="dds-more" hidden><summary>Double-dummy table</summary><table class="dds-table" id="dds-table" hidden><caption>Tricks with best play from all four hands</caption><thead><tr><th scope="col">Seat</th><th scope="col">♣</th><th scope="col" class="red-suit-value">♦</th><th scope="col" class="red-suit-value">♥</th><th scope="col">♠</th><th scope="col">NT</th></tr></thead><tbody id="dds-tricks"></tbody></table>
            </details>
            <button class="button dds-retry" id="dds-retry" hidden>Retry DDS analysis</button>
          </div>
        </section>
      </div>
      <div class="table-start-countdown" id="table-start-countdown" hidden role="status" aria-live="polite" aria-atomic="true"><p data-countdown-caption>All four seats are ready</p><strong data-countdown-heading>Starting in</strong><b data-countdown-value>5</b></div>
      <div class="dummy-table-hand" id="dummy-table-hand" hidden aria-label="Dummy's hand"></div>
      <div class="review-hands" id="review-hands" hidden aria-label="All four hands"></div>
      <div class="concealed-hands" id="concealed-hands" hidden aria-label="Face-down hands"></div>
      <div class="seat north"><strong id="seat-north">North · Waiting</strong><small id="status-north">Open seat</small></div><div class="seat west"><strong id="seat-west">West · Waiting</strong><small id="status-west">Open seat</small></div><div class="seat east"><strong id="seat-east">East · Waiting</strong><small id="status-east">Open seat</small></div><div class="seat south"><strong id="seat-south">South · Waiting</strong><small id="status-south">Open seat</small></div>
      <div id="played-cards"></div>
      <div class="hand" id="player-hand" aria-label="Your cards"></div>
      <section class="table-step-hint" id="message-panel" aria-label="Play instruction"><div id="practice-note" hidden></div><p class="turn-message" id="turn-message" role="status" aria-live="polite">Choose a table seat to begin.</p></section>
      <section class="panel-card" id="contract-panel" hidden><h3>Bidding Box</h3><div class="bidding-box" id="bidding-box"><button class="contract-option" data-bid-level="1" data-bid-strain="C">1♣</button><button class="contract-option red-suit" data-bid-level="1" data-bid-strain="D">1♦</button><button class="contract-option red-suit" data-bid-level="1" data-bid-strain="H">1♥</button><button class="contract-option" data-bid-level="1" data-bid-strain="S">1♠</button><button class="contract-option selected" data-bid-level="1" data-bid-strain="NT">1NT</button><button class="contract-option" data-bid-level="2" data-bid-strain="C">2♣</button><button class="contract-option red-suit" data-bid-level="2" data-bid-strain="D">2♦</button><button class="contract-option red-suit" data-bid-level="2" data-bid-strain="H">2♥</button><button class="contract-option" data-bid-level="2" data-bid-strain="S">2♠</button><button class="contract-option" data-bid-level="2" data-bid-strain="NT">2NT</button><button class="contract-option" data-bid-level="3" data-bid-strain="C">3♣</button><button class="contract-option red-suit" data-bid-level="3" data-bid-strain="D">3♦</button><button class="contract-option red-suit" data-bid-level="3" data-bid-strain="H">3♥</button><button class="contract-option" data-bid-level="3" data-bid-strain="S">3♠</button><button class="contract-option" data-bid-level="3" data-bid-strain="NT">3NT</button><button class="contract-option" data-bid-level="4" data-bid-strain="C">4♣</button><button class="contract-option red-suit" data-bid-level="4" data-bid-strain="D">4♦</button><button class="contract-option red-suit" data-bid-level="4" data-bid-strain="H">4♥</button><button class="contract-option" data-bid-level="4" data-bid-strain="S">4♠</button><button class="contract-option" data-bid-level="4" data-bid-strain="NT">4NT</button><button class="contract-option" data-bid-level="5" data-bid-strain="C">5♣</button><button class="contract-option red-suit" data-bid-level="5" data-bid-strain="D">5♦</button><button class="contract-option red-suit" data-bid-level="5" data-bid-strain="H">5♥</button><button class="contract-option" data-bid-level="5" data-bid-strain="S">5♠</button><button class="contract-option" data-bid-level="5" data-bid-strain="NT">5NT</button><button class="contract-option" data-bid-level="6" data-bid-strain="C">6♣</button><button class="contract-option red-suit" data-bid-level="6" data-bid-strain="D">6♦</button><button class="contract-option red-suit" data-bid-level="6" data-bid-strain="H">6♥</button><button class="contract-option" data-bid-level="6" data-bid-strain="S">6♠</button><button class="contract-option" data-bid-level="6" data-bid-strain="NT">6NT</button><button class="contract-option" data-bid-level="7" data-bid-strain="C">7♣</button><button class="contract-option red-suit" data-bid-level="7" data-bid-strain="D">7♦</button><button class="contract-option red-suit" data-bid-level="7" data-bid-strain="H">7♥</button><button class="contract-option" data-bid-level="7" data-bid-strain="S">7♠</button><button class="contract-option" data-bid-level="7" data-bid-strain="NT">7NT</button></div><button class="button primary" id="set-contract" style="width:100%">Confirm <span id="contract-preview">1NT</span></button></section>
      <section class="panel-card" id="robot-setup" hidden><h3>Seat setup</h3><p>As the first player, choose Human or Robot for each open seat. MiniBridge selects declarer by partnership HCP totals, then individual HCP.</p><div id="robot-rows"></div></section>
    </section>
  </main>
  <dialog id="load-dialog" class="table-dialog" aria-label="Load a championship board">
    <button type="button" id="close-load" class="dismiss">Close</button>
      <section class="panel-card board-loader-panel" id="board-loader-panel"><h3>Load a board</h3><p>Enter a nine-digit Championship Board Number. The final digit records this board's fixed difficulty: Easy (1), Normal (2), or Hard (3).</p><form id="board-loader-form"><label for="championship-board-number">Championship Board Number</label><input id="championship-board-number" name="board_code" inputmode="numeric" pattern="0[1-6][0-9]{6}[1-3]" maxlength="9" placeholder="010101011" autocomplete="off" required><button class="button primary" type="submit">Load the Board</button></form><p class="board-load-status" id="board-load-status" role="status" aria-live="polite"></p></section>
  </dialog>

  <script src="minibridge-records.js?v=claim7"></script>
  <script src="minibridge-results.js?v=layout8"></script>
  <script src="minibridge-countdown.js?v=20260930"></script>
  <script src="minibridge-chat.js?v=clock4"></script>
  <script src="minibridge-hidden-hands.js?v=20261002"></script>
  <script>
    const params=miniBridgeParams,room=miniBridgeRoom,tableNumber=miniBridgeRooms.indexOf(room)+1;
    if(params.get('room')!==room&&tableNumber>0){params.set('room',room);history.replaceState(null,'',`${location.pathname}?${params}${location.hash}`)}
    const retry=room==='TABLE-5'?params.get('retry')||'':'';
    const mistakePractice=retry.startsWith('practice-');
    const suggestion=new URLSearchParams(location.hash.slice(1)).get('suggestion')||'';
    let retryAnnounced='';
    if(retry){
      document.querySelector('.back-link').href=mistakePractice?'minibridge-players.html#nb-open':'minibridge-players.html#recent-heading';
      document.querySelector('.back-link').textContent='My profile';
      document.getElementById('share-room').style.display='none';
      document.getElementById('board-results-heading').textContent='Replay result';
    }
    const makeId=()=>self.crypto&&crypto.randomUUID?crypto.randomUUID():`p-${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
    const playerId=(()=>{try{const key='btf-seat-'+room,id=sessionStorage.getItem(key)||makeId();sessionStorage.setItem(key,id);return id}catch{return makeId()}})();
    let playerName='',practiceMode='player',tableToken='',selectedLevel=1,selectedStrain='NT',watching=!retry&&params.get('watch')==='1',exitingTable=false,roomPoll=null;
    const pendingRoomRequests=new Set();
    document.getElementById('header-room').textContent=retry?"Private replay":`Table ${tableNumber}`;
    const loadMenu=document.getElementById('load-dialog');
    const loader=document.getElementById('open-load');
    loader.addEventListener('click',()=>{
      document.getElementById('board-load-status').textContent='';
      loadMenu.showModal();
      document.getElementById('championship-board-number').select();
    });
    document.getElementById('close-load').addEventListener('click',()=>loadMenu.close());
    const message=document.getElementById('turn-message'),symbols={S:'♠',H:'♥',D:'♦',C:'♣',NT:'NT'};let lastState=null;
    const rankLabel=rank=>rank==='T'?'10':rank;
    const cardMarkup=card=>`<span class="card-corner top"><span>${rankLabel(card.slice(1))}</span><span class="card-suit">${symbols[card[0]]}</span></span><span class="card-corner bottom"><span>${rankLabel(card.slice(1))}</span><span class="card-suit">${symbols[card[0]]}</span></span>`;
    const displayHand=(hand,strain)=>{const orders={NT:['S','H','C','D'],S:['S','H','C','D'],C:['C','H','S','D'],H:['H','S','D','C'],D:['D','S','H','C']},ranks=['2','3','4','5','6','7','8','9','T','J','Q','K','A'],order=orders[strain]||orders.NT;return order.flatMap(suit=>hand.filter(card=>card[0]===suit).sort((a,b)=>ranks.indexOf(b.slice(1))-ranks.indexOf(a.slice(1))))};
    // The server supplies suit counts only. No dummy ranks are needed here.
    function renderDummyShape(host,seat,distribution){
      const label=document.createElement('div');
      label.className='dummy-table-label';
      label.textContent='Dummy · '+seat.toUpperCase()+' · Suit lengths';
      const shape=document.createElement('div');
      shape.className='dummy-shape';
      shape.setAttribute('role','group');
      shape.setAttribute('aria-label','Dummy suit distribution');
      const longest=Math.max(1,...Object.values(distribution));
      for(const suit of ['S','H','C','D']){
        const count=Number(distribution[suit]);
        const stack=document.createElement('div');
        stack.className='shape-stack suit-'+suit;
        stack.setAttribute('role','img');
        stack.setAttribute('aria-label',count+' '+({S:'spades',H:'hearts',C:'clubs',D:'diamonds'})[suit]);
        for(let i=0;i<Math.max(1,count);i++){
          const card=document.createElement('span');
          card.className='shape-card'+(count?'':' void');
          card.setAttribute('aria-hidden','true');
          card.style.top=(i/Math.max(5,longest-1)*57)+'%';
          if(i===count-1 || !count)card.textContent=symbols[suit]+' '+count;
          stack.appendChild(card);
        }
        shape.appendChild(stack);
      }
      host.append(label,shape);
    }
    function appendTableCards(panel,cards,strain,position,createTile){let row=null;displayHand(cards,strain).forEach(card=>{if(['west','east'].includes(position)){if(!row||row.dataset.suit!==card[0]){row=document.createElement('div');row.className='card-suit-row';row.dataset.suit=card[0];row.setAttribute('role','group');row.setAttribute('aria-label',`${symbols[card[0]]} cards`);panel.appendChild(row)}row.appendChild(createTile(card));row.style.setProperty("--count",Math.max(5,row.childElementCount))}else panel.appendChild(createTile(card))})}
    const contractLevel=contract=>contract.level??(contract.type==='partscore'?1:(contract.strain==='NT'?3:['H','S'].includes(contract.strain)?4:5));
    const contractLabel=contract=>contract?`${contractLevel(contract)}${symbols[contract.strain]}`:'Waiting';
    function contractResult(game){const won=game.tricks[game.declaring_side],required=game.contract.target??(contractLevel(game.contract)+6),difference=won-required;return{heading:`${contractLabel(game.contract)} ${difference<0?`down ${-difference}`:difference>0?`made +${difference}`:'made'}`,detail:`${won} trick${won===1?'':'s'} taken · ${required} required`}}
    const vulnerabilityLabel=(value,long=false)=>({none:long?'None vulnerable':'None Vul',NS:long?'NS vulnerable':'NS Vul',EW:long?'EW vulnerable':'EW Vul',both:long?'Both vulnerable':'Both Vul'}[value]||(long?'Vulnerability unavailable':'Vul —'));
    const updateContractPreview=()=>document.getElementById('contract-preview').textContent=`${selectedLevel}${symbols[selectedStrain]}`;
    async function api(action,extra={}){if(exitingTable&&action!=='leave')throw new Error('Leaving table…');const request=(async()=>{const body=new URLSearchParams({action,room,retry,player_id:playerId,name:playerName,practice_mode:practiceMode,table_token:tableToken,...extra});const response=await fetch('minibridge-room-api.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});const data=await response.json();if(!response.ok||data.error){const error=new Error(data.error||'Room service unavailable');error.status=response.status;if(response.status===401&&!exitingTable){clearInterval(roomPoll);tableToken='';practiceSession.refresh()}throw error}return data})();pendingRoomRequests.add(request);try{return await request}finally{pendingRoomRequests.delete(request)}}
    miniBridgeChat.configure(async(text,clientNonce)=>{const data=await api('chat_send',{text,client_nonce:clientNonce,review_id:lastState?.review?.id||''});render(data);return data});
    const picks=(()=>{
      const el=id=>document.getElementById(id),claim=el('claim-dialog'),open=el('claim-open'),copy=el('claim-copy'),actions=el('claim-actions'),err=el('claim-error');
      const names={S:'Spades',H:'Hearts',D:'Diamonds',C:'Clubs'};
      
      let legal=[],from='',position='',draft='',pending='',busy=false,playing=false;
      const button=(label,fn,cls='action')=>{
        const b=document.createElement('button');b.type='button';b.className=cls;b.textContent=label;b.onclick=fn;return b;
      };
      const table=document.querySelector('.table-room');
      const zones=['top','low'].map(key=>{
        const z=document.createElement('div');
        z.className='spread '+key+'-hand';z.hidden=true;table.append(z);return z;
      });
      let selection='',current=null,stamp='',opened=0;
      const deck={};
      function art(c){
        if(deck[c])return deck[c];
        const s=symbols[c[0]],r=c[1]==='T'?'10':c[1],n=Number(r);
        const text=(x,y,size,str)=>'<text x="'+x+'" y="'+y+'" font-size="'+size+'" font-family="Georgia,serif" font-weight="bold" text-anchor="middle">'+str+'</text>';
        const corner=text(14,24,r==='10'?21:26,r)+text(14,44,22,s);
        let center='';
        if(r==='A')center=text(50,94,64,s);
        else if(n){
          const dots=[];
          const pair=y=>dots.push([33,y],[67,y]);
          if(n<4){dots.push([50,33],[50,117]);if(n===3)dots.push([50,75])}
          else{
            pair(27);pair(123);
            if(n===5||n===9)dots.push([50,75]);
            if(n>=6&&n<=8)pair(75);
            if(n===7||n===8)dots.push([50,51]);
            if(n===8)dots.push([50,99]);
            if(n>=9){pair(59);pair(91)}
            if(n===10)dots.push([50,43],[50,107]);
          }
          for(const [x,y] of dots)center+='<g transform="translate('+x+' '+y+') rotate('+(y>75?180:0)+')">'+text(0,9,n<5?34:27,s)+'</g>';
        }else{
          const crown=r==='K'?'M29 32L27 13L40 23L50 9L60 23L73 13L71 32Z':r==='Q'?'M30 32Q24 5 40 22Q50 -1 60 22Q76 5 70 32Z':'M26 29Q44 4 71 21L68 32Z';
          const half='<path fill="#132d49" d="M22 75L22 59L40 50L33 33H67L60 50L78 59V75Z"/><path fill="#ffdfa5" d="M36 30H64L60 48L50 54L40 48Z"/><path d="'+crown+'" fill="#efb52c" stroke="#442e21" stroke-width="1.6"/><path d="M41 37h5m8 0h5m-13 8h8" stroke="#162435" stroke-width="2"/><path d="M23 60L45 75H61L33 54Z" fill="#c63243"/><path d="M73 59L51 75" stroke="#efb52c" stroke-width="5"/>';
          center=half+'<g transform="rotate(180 50 75)">'+half+'</g><circle cx="50" cy="75" r="16" fill="white" stroke="#d1a13d" stroke-width="2"/>'+text(50,83,26,s);
        }
        return deck[c]='<svg viewBox="0 0 100 150" fill="currentColor" aria-hidden="true">'+center+corner+'<g transform="rotate(180 50 75)">'+corner+'</g></svg>';
      }
      function face(card,seat,w,h,expand=false){
        const enabled=seat===from&&legal.includes(card);
        const tile=document.createElement(enabled?'button':'div');
        tile.className='face'+('HD'.includes(card[0])?' warm':'')+(!enabled&&seat===from&&legal.length?' unavailable':'');
        tile.dataset.playSource=seat+'-'+card;
        tile.style.width=w+'px';tile.style.height=h+'px';
        tile.innerHTML=art(card);
        const title=rankLabel(card[1])+' of '+names[card[0]];
        tile.setAttribute('aria-label',expand?'Play '+title:enabled?'Choose '+names[card[0]]+', '+title:title);
        if(enabled){
          tile.type='button';
          if(expand){tile.dataset.card=card;tile.onclick=event=>play(card,seat,event)}
          else {tile.dataset.suit=card[0];tile.onclick=e=>choose(card[0],e.detail===0)}
        }
        return tile;
      }
      function draw(force=false){
        if(!current)return;
        const {game:g,your_seat:me}=current;
        const active=!!me&&!watching&&['play','opening_lead'].includes(g?.phase);
        const dummy=active&&me===g.declarer&&g.phase==='play'?g.dummy_hand:null;
        const hand=active?g.hand:null;
        const sig=JSON.stringify([active,g?.contract?.strain,position,selection,legal,me,from,hand,dummy,innerWidth,innerHeight, ...zones.flatMap(z=>[z.clientWidth,z.clientHeight])]);
        if(!force&&stamp===sig)return;
        stamp=sig;
        table.classList.toggle('fan-play',active);
        el('player-hand').classList.toggle('covered',!!hand?.length);
        table.classList.toggle('has-stack',!!dummy?.length);
        zones.forEach((z,i)=>{
          const cards=i?hand:dummy,seat=i?me:g?.dummy;
          z.hidden=!cards?.length;z.replaceChildren();
          if(z.hidden)return;
          const W=z.clientWidth,H=z.clientHeight;
          const suits=Array.from(new Set(displayHand(cards,g.contract?.strain).map(c=>c[0])));
          const groups=suits.map(s=>displayHand(cards,g.contract?.strain).filter(c=>c[0]===s));
          const label=i?'Your hand':'Dummy';
          z.setAttribute('role','group');z.setAttribute('aria-label',label);
          if(selection&&seat===from){
            const list=groups[suits.indexOf(selection)];
            if(!list)return;
            const row=document.createElement('div');row.className='suit-scroll';
            row.setAttribute('aria-label',label+' · '+names[selection]);
            z.append(row);
            const gap=parseFloat(getComputedStyle(row).gap);
            const w=Math.min(166,(H-5)/1.5,Math.max(58,(W-46-(list.length-1)*gap)/list.length));
            list.forEach((c,k)=>{
              const b=face(c,seat,w,w*1.5,true);
              b.style.setProperty('--dx',(list.length/2-k-.5)*w*.55+'px');
              row.append(b);
            });
            const back=button('↶',close,'back-suits');back.setAttribute('aria-label','Show all suits');back.title='Show all suits';
            if(W-list.length*w-(list.length-1)*gap<80)row.style.right='42px';
            back.style.bottom='calc(50% - 18px)';
            z.append(back);
          }else if(i===0){
            // Split exceptional lengths into parallel stacks. Reserve the top corner of each card for its rank.
            const limit=Math.min(8,Math.max(4,Math.floor(H/23)));
            const columns=groups.flatMap(group=>{
              const n=Math.ceil(group.length/limit),size=Math.ceil(group.length/n);
              return Array.from({length:n},(_,k)=>group.slice(k*size,(k+1)*size));
            });
            const max=Math.max(...columns.map(a=>a.length));
            const space=W>500?12:5;
            const w=Math.min((W+space)/Math.max(4,columns.length)-space,H/(1.5+.30*(max-1)),124);
            const h=w*1.5;
            const step=Math.min(w*.44,(H-h)/Math.max(1,max-1));
            columns.forEach((group,k)=>group.forEach((c,j)=>{
              const b=face(c,seat,w,h);
              b.style.left=(W/2+(k-(columns.length-1)/2)*(w+space)-w/2)+'px';
              b.style.top=j*step+'px';
              z.append(b);
            }));
          }else{
            const list=groups.flat(),n=list.length;
            const wide=W>500;
            const w=Math.min(W/5.3,H*(wide?.56:.48)),h=w*1.5;
            const gap=Math.min(w*.66,(W-w*2.54)/Math.max(1,n-1));
            const angle=Math.min(wide?16:31,Math.atan2(2.4*(H-h),Math.max(1,W/2-w*.6))*180/Math.PI);
            list.forEach((c,k)=>{
              const b=face(c,seat,w,h),t=(k-(n-1)/2)/6;
              b.style.left=(W/2-w/2+(k-(n-1)/2)*gap)+'px';
              b.style.top=(H-h-w*(wide?.15:.27))*t*t+'px';b.style.transform='rotate('+(angle*t)+'deg)';z.append(b);
            });
          }
        });
      }
      if(window.ResizeObserver){const resizeHands=new ResizeObserver(()=>draw());zones.forEach(z=>resizeHands.observe(z))}
      function close(){if(selection){selection='';draw()}}
      function choose(s,keyboard=false){
        if(playing||!legal.some(c=>c[0]===s)||claim.open)return;
        selection=s;opened=performance.now();draw();
        if(keyboard)table.querySelector('.suit-scroll button')?.focus({preventScroll:true});
      }
      async function play(card,seat,event){
        if(playing||seat!==from||!legal.includes(card)||!selection||card[0]!==selection||claim.open)return;
        if(event.detail&&performance.now()-opened<230)return;
        playing=true;
        try{message.textContent='Playing card…';render(await api('play',{card,from_seat:seat,position}))}
        catch(e){message.textContent=e.message;close()}finally{playing=false}
      }
      document.addEventListener('click',e=>{if(selection&&!e.target.closest('.face,.back-suits'))close()},true);
      document.addEventListener('keydown',e=>{if(e.key==='Escape')close()});
      window.addEventListener('resize',()=>requestAnimationFrame(()=>draw(true)));
      function dismiss(){draft='';pending='';err.textContent='';if(claim.open)claim.close()}
      claim.oncancel=e=>{if(busy||pending)e.preventDefault();else draft=''};
      async function submit(action,fields){
        if(busy)return;
        busy=true;err.textContent='Checking…';
        actions.querySelectorAll('button').forEach(b=>b.disabled=true);
        try{const data=await api(action,fields);dismiss();render(data)}
        catch(e){err.textContent=e.message;actions.querySelectorAll('button').forEach(b=>b.disabled=false)}
        finally{busy=false}
      }
      open.onclick=()=>{
        close();
        const g=lastState.game,c=g.claim;
        if(c){showVote(c,lastState.your_seat);return}
        draft=g.position;
        const n=13-g.tricks.NS-g.tricks.EW,side=['north','south'].includes(lastState.your_seat)?'NS':'EW';
        el('claim-title').textContent='Claim for '+side;
        copy.textContent='How many of the '+n+' remaining tricks will your side take?';
        const amount=document.createElement('select');amount.setAttribute('aria-label','Tricks to claim');
        for(let i=n;i>=0;i--)amount.add(new Option(i+' of '+n,String(i)));
        const description=document.createElement('p');
        amount.onchange=()=>description.textContent='Your side gets '+amount.value+'. Opponents get '+(n-Number(amount.value))+'.';
        amount.onchange();copy.append(document.createElement('br'),amount,description);
        actions.replaceChildren(button('Cancel',dismiss),button('Submit claim',()=>submit('claim',{position:draft,amount:amount.value}),'action primary-action'));
        claim.showModal();
      };
      function showVote(c,seat){
        close();pending=c.id;draft='';err.textContent='';
        el('claim-title').textContent=c.seat.toUpperCase()+' claims for '+c.side;
        copy.textContent=c.side+' gets '+c.amount+' of '+c.remaining+' remaining tricks. '+(c.side==='NS'?'EW':'NS')+' gets '+(c.remaining-c.amount)+'.';
        const vote=v=>submit('claim_vote',{claim_id:c.id,vote:v});
        actions.replaceChildren();
        if(c.waiting.includes(seat))actions.append(button('Decline',()=>vote('decline')),button('Accept',()=>vote('accept'),'action primary-action'));
        else{
          const p=document.createElement('p');p.textContent='Waiting for '+c.waiting.join(' and ')+'. Play resumes after 60 seconds without agreement.';copy.append(p);
          if(seat===c.seat)actions.append(button('Withdraw',()=>vote('withdraw')));
        }
        if(!claim.open)claim.showModal();
      }
      function update(data){
        const g=data.game,seat=data.your_seat,c=g?.claim;
        const active=!!seat&&!watching&&['play','opening_lead'].includes(g?.phase);
        open.hidden=!active;
        if(g?.position!==position||c||!active)selection="";
        position=g?.position||'';
        if(pending&&(!c||!active)){dismiss();if(active)message.textContent='Claim closed. Continue playing.'}
        if(draft&&(!active||draft!==position||c)){dismiss();message.textContent='The position changed. Please check the hand again.'}
        if(c&&active){
          const key=c.id+'-'+c.waiting.join(',');
          if(!claim.open||claim.dataset.key!==key){showVote(c,seat);claim.dataset.key=key}
        }
        legal=[];from=g?.turn;
        if(active&&!c&&(from===seat&&seat!==g.dummy||from===g.dummy&&seat===g.declarer)){
          const hand=(from===g.dummy?g.dummy_hand:g.hand)||[];
          const led=g.current_trick.length<4?g.current_trick[0]?.card[0]:null,follow=hand.filter(card=>card[0]===led);
          legal=follow.length?follow:hand;
        }
        current=data;
        draw();
      }
      return {choose,update};
    })();

    function renderCard(card,fromSeat,canPlay=false){const tile=document.createElement(canPlay?'button':'div');tile.className=`playing-card ${['H','D'].includes(card[0])?'red':''}${canPlay?'':' view-only'}`;tile.dataset.playSource=fromSeat+'-'+card;tile.innerHTML = cardMarkup(card);tile.setAttribute('aria-label',`${rankLabel(card.slice(1))} of ${card[0]==='S'?'spades':card[0]==='H'?'hearts':card[0]==='D'?'diamonds':'clubs'}${canPlay?'':' view only'}`);if(canPlay){tile.setAttribute('aria-label','Choose suit '+card[0]);tile.addEventListener('click',()=>picks.choose(card[0]))}return tile}
    function phaseMessage(data){const g=data.game;if(watching){if(!g)return 'Watching this table. Waiting for four players.';if(g.phase==='contract')return `Watching all four hands. ${g.declarer.toUpperCase()} is choosing the contract.`;if(g.phase==='opening_lead')return `Watching all four hands. Opening lead: ${g.turn.toUpperCase()}.`;if(g.phase==='play')return `Watching all four hands. ${g.turn.toUpperCase()} to play.`;if(g.phase==='complete')return `Watching the completed board. ${contractResult(g).heading}.`;return 'Watching this table.'}if(!g){if(!data.your_seat)return 'Choose any open seat to sit down.';if(data.player_count<4)return 'You may change to another open seat while waiting.';return `All seats are ready. Dealing in ${data.countdown||1}…`}if(g.phase==='contract')return data.your_seat===g.declarer?'Check dummy’s suit lengths, then choose your contract.':`${g.declarer.toUpperCase()} is choosing the contract.`;if(g.phase==='opening_lead')return data.your_seat===g.turn?'Opening lead: play any card. Dummy appears afterward.':`Waiting for the opening lead from ${g.turn.toUpperCase()}.`;if(g.phase==='play'){const leading=g.current_trick.length===0;if(data.your_seat===g.dummy)return g.turn===g.dummy?`${g.declarer.toUpperCase()} is playing from your Dummy hand.`:`Waiting for ${g.turn.toUpperCase()}.`;if(g.turn===data.your_seat)return leading?'Your lead. Play any card.':'Your turn. Follow suit if possible.';if(g.turn===g.dummy&&data.your_seat===g.declarer)return leading?'Your turn: lead a card from Dummy.':'Your turn: play from Dummy and follow suit if possible.';return`Waiting for ${g.turn.toUpperCase()}.`}if(g.phase==='complete')return 'Board complete.';return 'Waiting…'}
    const seatOrder=['north','east','south','west'];
    function visualSeat(logical,viewer){if(!viewer)return logical;return seatOrder[(seatOrder.indexOf(logical)-seatOrder.indexOf(viewer)+2+4)%4]}
    function renderRobotSetup(data){const panel=document.getElementById('robot-setup'),rows=document.getElementById('robot-rows');panel.hidden=room==='TABLE-5'||watching||!data.is_host||Boolean(data.game);rows.replaceChildren();if(panel.hidden)return;seatOrder.forEach(seat=>{const occupant=data.seats[seat],row=document.createElement('div');row.className='robot-row';const label=document.createElement('strong');label.textContent=seat.toUpperCase();const human=document.createElement('button'),robot=document.createElement('button');human.className=`robot-toggle ${!occupant||!occupant.robot?'active':''}`;robot.className=`robot-toggle ${occupant&&occupant.robot?'active':''}`;human.textContent='Human';robot.textContent='Robot';const humanOccupied=occupant&&!occupant.robot;human.disabled=Boolean(humanOccupied);robot.disabled=Boolean(humanOccupied);human.addEventListener('click',async()=>{try{render(await api('set_seat_mode',{seat,mode:'human'}))}catch(error){message.textContent=error.message}});robot.addEventListener('click',async()=>{try{render(await api('set_seat_mode',{seat,mode:'robot'}))}catch(error){message.textContent=error.message}});row.append(label,human,robot);rows.appendChild(row)})}
    let completionDelayTimer=null,pendingCompleteData=null,delayedBoardKey=null;
    const readyButton=document.getElementById('next-board-table');
    let readyPending=null,latestRoomTime=0;
    function renderDiscussion(data,complete){
      const review=complete?data.review:null;
      const discussion=complete&&room!=='TABLE-5';
      document.getElementById('board-results').classList.toggle('discuss',discussion);
      document.getElementById('chat-panel').hidden=!discussion;
      const progress=document.getElementById('ready-progress');
      progress.hidden=!review||review.total<2;
      readyButton.hidden=!!retry||!complete||!data.your_seat||watching;
      if(!review){readyButton.disabled=true;return}
      const ready=review.ready.includes(data.your_seat);
      readyButton.disabled=ready||readyPending===review.id;
      const label=ready?'✓ You’re ready':readyPending===review.id?'Confirming…':'Ready for next board';
      if(readyButton.textContent!==label)readyButton.textContent=label;
      const waiting=review.waiting.map(s=>s[0].toUpperCase()+s.slice(1)).join(', ');
      const text=review.ready.length+' of '+review.total+' ready'+(ready&&waiting?' · Waiting for '+waiting:'');
      if(progress.textContent!==text)progress.textContent=text;
    }
    function render(data){
      if(data.server_time&&data.server_time<latestRoomTime)return;
      if(data.server_time)latestRoomTime=data.server_time;
      const complete=data.game?.phase==='complete',boardKey=complete?`${room}:${data.game.board}`:null;
      if(!complete){if(completionDelayTimer)clearTimeout(completionDelayTimer);completionDelayTimer=null;pendingCompleteData=null;delayedBoardKey=null}
      if(complete&&data.game.current_trick?.length===4&&delayedBoardKey!==boardKey){
        delayedBoardKey=boardKey;pendingCompleteData=data;
        const playingData={...data,game:{...data.game,phase:'play',score:null,revealed_hands:null}};
        renderImmediate(playingData);
        completionDelayTimer=setTimeout(()=>{const finished=pendingCompleteData;completionDelayTimer=null;pendingCompleteData=null;if(finished)render(finished)},1000);
        return;
      }
      if(complete&&completionDelayTimer&&delayedBoardKey===boardKey){pendingCompleteData=data;return}
      renderImmediate(data);
    }
    // Keep live play in the same script as the room renderer.
    function createLivePlay() {
    // Keep the same pile nodes through chat, polling and timer updates.
    
      const pile = document.getElementById('played-cards');
      const goal = document.getElementById('trick-goal');
      const reduced = matchMedia('(prefers-reduced-motion: reduce)');
      const counters = ['NS','EW'].map(side => ({
        side, number: document.getElementById('table-tricks-' + side.toLowerCase())
      }));
      let board = null, totals = null;
      const active = new Map();
      const center = rect => [rect.left + rect.width/2, rect.top + rect.height/2];
      function origin(play) {
        // Only face-up cards carry a source ID. Take the last back for a concealed hand.
        const visible = document.querySelector('.spread [data-play-source="' + play.seat + '-' + play.card + '"]') || document.querySelector('[data-play-source="' + play.seat + '-' + play.card + '"]');
        const back = !visible && document.querySelector('.concealed-hand[data-seat="' + play.seat + '"] .concealed-card:last-child');
        const seat = document.getElementById('seat-' + play.seat);
        for (const source of [visible,back,seat]) {
          const box = source?.getBoundingClientRect();
          if (box?.width && box.height) return center(box);
        }
      }
      function update(data, visualSeat, cardMarkup, contractLevel) {
        const g = data.game;
        const key = g && JSON.stringify([data.room,g.board,g.board_code,data.your_seat,g.declarer]);
        const scores = g?.tricks || {NS:0, EW:0};
        const moving = !reduced.matches && !document.hidden;
        const continuous = key && board === key && totals && scores.NS>=totals.NS && scores.EW>=totals.EW;
        const plays = g?.phase === 'play' || g?.phase === 'opening_lead' ? g.current_trick || [] : [];
        // The fourth card increments the score while the completed pile is still visible.
        const index = scores.NS + scores.EW - Number(plays.length===4);
        const ids = plays.map(p => index + ':' + p.seat + ':' + p.card);
        for (const [id,node] of active) {
          if (!continuous || !ids.includes(id)) { node.remove(); active.delete(id); }
        }
        const fresh = [];
        plays.forEach((play,i) => {
          if (active.has(ids[i])) return;
          const node = document.createElement('div');
          const pos = visualSeat(play.seat,data.your_seat);
          node.className = 'played-card card-' + pos[0] + ('HD'.includes(play.card[0])?' red':'');
          node.innerHTML = cardMarkup(play.card);
          node.style.pointerEvents = 'none';
          active.set(ids[i],node);
          fresh.push({node,from:continuous && moving && node.animate ? origin(play) : null});
        });
        // Measure all old sources before the hands are redrawn, then the final pile slots.
        fresh.forEach(({node}) => pile.appendChild(node));
        let arrival = 0;
        fresh.forEach(({node,from},i) => {
          if (!from) return;
          const [x,y] = center(node.getBoundingClientRect());
          const dx = from[0]-x, dy = from[1]-y;
          const delay = i*70;
          node.animate([
            {transform:'translate('+dx+'px,'+dy+'px) rotate('+(dx>0?5:-5)+'deg)',boxShadow:'0 10px 18px #001e2866',zIndex:15},
            {transform:'translate(0,0) rotate(0deg)',boxShadow:'0 2px 4px #001e2833',zIndex:15}
          ],{duration:320,delay,easing:'cubic-bezier(.22,.7,.32,1)',fill:'backwards'});
          arrival = delay + 320;
        });
    
        const side = g?.contract && g.declaring_side;
        const target = side ? g.contract.target ?? (6 + Number(contractLevel(g.contract))) : null;
        const label = side ? side + ' goal ' + target : 'NS / EW';
        if (goal.textContent !== label) goal.textContent = label;
        counters.forEach(({side,number}) => {
          const tile = number.parentElement;
          if (!continuous || !moving) tile.getAnimations?.().forEach(a=>a.cancel());
          if (number.textContent !== String(scores[side])) number.textContent = String(scores[side]);
          if (continuous && moving && scores[side] > totals[side] && tile.animate) {
            tile.animate([
              {transform:'scale(1)',boxShadow:'0 0 0 transparent'},
              {transform:'scale(1.07)',boxShadow:'0 0 15px #ffda68ba',backgroundColor:'#ffe28a',color:'#071a3c',offset:.24},
              {transform:'scale(1)',boxShadow:'0 0 0 transparent'}
            ],{duration:650,delay:arrival,easing:'ease-out'});
          }
        });
        board = key;
        totals = g && g.phase !== 'complete' ? {...scores} : null;
      }
      return {update};
    }
    let miniBridgeLivePlay;
    function renderLivePlay(data) {
      if (miniBridgeLivePlay !== null) {
        try {
          miniBridgeLivePlay ??= createLivePlay();
          miniBridgeLivePlay.update(data, visualSeat, cardMarkup, contractLevel);
          return;
        } catch (error) {
          miniBridgeLivePlay = null;
          console.warn('Table animations disabled for this visit.', error);
        }
      }
      // A browser animation failure must never block joining or playing.
      const g = data.game;
      for (const side of ['NS','EW']) {
        const number = document.getElementById('table-tricks-' + side.toLowerCase());
        if (number) number.textContent = String(g?.tricks?.[side] ?? 0);
      }
      const goal = document.getElementById('trick-goal');
      if (goal) goal.textContent = g?.contract ? g.declaring_side + ' goal ' + (g.contract.target ?? (6 + Number(contractLevel(g.contract)))) : 'NS / EW';
      const pile = document.getElementById('played-cards');
      pile.replaceChildren();
      if (g?.phase !== 'play' && g?.phase !== 'opening_lead') return;
      for (const play of g.current_trick || []) {
        const node = document.createElement('div');
        node.className = 'played-card card-' + visualSeat(play.seat,data.your_seat)[0] + ('HD'.includes(play.card[0]) ? ' red' : '');
        node.innerHTML = cardMarkup(play.card);
        pile.appendChild(node);
      }
    }
    function renderImmediate(data){
      renderLivePlay(data);
      const robotLevel=document.getElementById('robot-level');robotLevel.hidden=room!=='TABLE-2';if(!robotLevel.hidden)robotLevel.textContent=data.robot_level||'Intermediate robot';
      if(data.your_seat){if(watching&&!playerName)playerName=data.seats[data.your_seat]?.name||'';watching=false}else if(data.is_spectator)watching=true;
      lastState=data;miniBridgeResults.render(data);miniBridgeCountdown.render(data);miniBridgeChat.render(data);const instruction=phaseMessage(data);message.textContent=instruction;const complete=data.game?.phase==='complete',table=document.querySelector('.table-room');table.classList.toggle('reviewing',complete);table.classList.toggle('watching',watching);const completeActions=document.getElementById('table-complete-actions');completeActions.hidden=!complete;renderDiscussion(data,complete);document.getElementById('replay-board-table').hidden=watching||room!=='TABLE-5'||!complete;if(complete){const score=data.game.score,result=contractResult(data.game);document.getElementById('table-result').innerHTML=`<strong>${result.heading}</strong><span>${miniBridgeResults.resultDetail(data,result.detail)}</span>`}
      if(retry){
        if(mistakePractice){
          const note=document.getElementById('practice-note'),m=data.practice;
          note.hidden=complete||!m;
          if(!note.hidden){
            const face=c=>symbols[c[0]]+(c[1]==='T'?'10':c[1]);
            const hint=/^[SHDC][AKQJT2-9]$/.test(suggestion)?' DDS suggested '+face(suggestion)+'.':'';
            const reminder='Last time · Trick '+m.trick+' · You played '+face(m.card)+' from '+m.seat+'.'+hint;
            if(note.textContent!==reminder)note.textContent=reminder;
          }
        }
        if(data.dds_wait)message.textContent='Waiting for DDS. Retrying automatically…';
        if(complete&&!mistakePractice){
          const orig=document.getElementById('retry-original');orig.hidden=false;
          orig.textContent='Original · '+data.original;
          if(data.review?.id!==retryAnnounced){
            retryAnnounced=data.review?.id;
            try{localStorage.setItem('btf-retry-saved',String(Date.now()))}catch{}
          }
        }
      }
      table.classList.toggle('lobby',!data.game);
      table.classList.toggle('choosing',data.game?.phase==='contract'&&data.your_seat===data.game.declarer&&!watching);
      picks.update(data);renderRobotSetup(data);seatOrder.forEach(seat=>{const player=data.seats[seat],visual=visualSeat(seat,data.your_seat),box=document.getElementById(`seat-${seat}`).parentElement,isOpen=!watching&&!player&&!data.game;box.className=`seat ${visual}${isOpen?' available':''}`;box.onclick=isOpen?async()=>{try{message.textContent=`Moving to ${seat.toUpperCase()}…`;render(await api('sit',{seat}))}catch(error){message.textContent=error.message;syncRoom().catch(()=>{})}}:null;document.getElementById(`seat-${seat}`).textContent=`${seat[0].toUpperCase()+seat.slice(1)} · ${player?player.name:'Open'}`;box.title=document.getElementById(`seat-${seat}`).textContent;document.getElementById(`status-${seat}`).textContent=player?(seat===data.your_seat?'You · Connected':player.robot?'Robot · Ready':'Connected'):(watching?'Open seat':data.your_seat?'Tap to move here':'Tap to sit here')});
      loader.hidden=!!retry||room!=='TABLE-5'||watching;
      document.getElementById('deal-corner').hidden=!data.game;
      document.getElementById('deal-corner').classList.toggle('bidding',data.game?.phase==='contract');
      document.getElementById('points-corner').hidden=!data.game;
      document.getElementById('deal-vul').textContent=data.game?vulnerabilityLabel(data.game.vulnerability):'';
      const g=data.game;if(!g){miniBridgeHiddenHands.reset();document.getElementById('board-number').textContent='—';document.getElementById('declarer-value').textContent='—';const contractValue=document.getElementById('contract-value');contractValue.textContent='Waiting';contractValue.classList.remove('red-suit-value');document.getElementById('contract-panel').hidden=true;['player-hand','played-cards','review-hands','dummy-table-hand'].forEach(id=>document.getElementById(id).replaceChildren());document.getElementById('review-hands').hidden=true;document.getElementById('dummy-table-hand').hidden=true;seatOrder.forEach(s=>document.getElementById(`hcp-${s}`).textContent='—');return}
      const boardLabel=g.board_code||g.board;document.getElementById('board-number').textContent=boardLabel;document.getElementById('declarer-value').textContent=g.declarer.toUpperCase();const contractValue=document.getElementById('contract-value');contractValue.textContent=g.contract?contractLabel(g.contract):'Choosing';contractValue.classList.toggle('red-suit-value',Boolean(g.contract&&['H','D'].includes(g.contract.strain)));
      seatOrder.forEach(s=>document.getElementById(`hcp-${s}`).textContent=g.hcp[s]);
      const choosing=!watching&&g.phase==='contract'&&data.your_seat===g.declarer;document.getElementById('contract-panel').hidden=!choosing;
      const reviewHands=document.getElementById('review-hands'),visibleHands=complete?g.revealed_hands:watching?g.spectator_hands:null;reviewHands.replaceChildren();reviewHands.hidden=!visibleHands;if(visibleHands){seatOrder.forEach(seat=>{const panel=document.createElement('div'),label=document.createElement('div'),position=visualSeat(seat,data.your_seat);panel.className=`review-hand flat review-${position}`;panel.setAttribute('aria-label',`${seat[0].toUpperCase()+seat.slice(1)} hand${watching?' · view only':''}`);label.className='review-label';label.textContent=`${seat.toUpperCase()} · ${data.seats[seat]?.name||'Player'}`;label.title=label.textContent;panel.appendChild(label);appendTableCards(panel,visibleHands[seat]||[],g.contract?.strain,position,card=>{const tile=document.createElement('div');tile.className=`review-card ${['H','D'].includes(card[0])?'red':''}`;tile.dataset.playSource=seat+'-'+card;tile.innerHTML = cardMarkup(card);tile.setAttribute('aria-label',`${rankLabel(card.slice(1))} of ${card[0]==='S'?'spades':card[0]==='H'?'hearts':card[0]==='D'?'diamonds':'clubs'} · view only`);return tile});reviewHands.appendChild(panel)})}
      const viewingAsDummy=data.your_seat===g.dummy&&['play','complete'].includes(g.phase),shownSeat=viewingAsDummy?g.declarer:g.dummy,tablePosition=visualSeat(shownSeat,data.your_seat),tableHand=complete||watching?null:viewingAsDummy?g.declarer_hand:g.dummy_hand,distribution=complete||watching?null:g.dummy_distribution;const dummyHand=document.getElementById('dummy-table-hand');dummyHand.className=`dummy-table-hand table-hand-${tablePosition}`;dummyHand.replaceChildren();dummyHand.hidden=(!tableHand||!tableHand.length)&&!distribution;if(distribution){dummyHand.classList.add('shape-view');renderDummyShape(dummyHand,g.dummy,distribution)}else if(tableHand&&tableHand.length){const label=document.createElement('div');label.className='dummy-table-label';label.textContent=viewingAsDummy?`Declarer · ${g.declarer.toUpperCase()} · View only`:`Dummy · ${g.dummy.toUpperCase()}${g.turn===g.dummy&&data.your_seat===g.declarer?' · Your play':''}`;dummyHand.appendChild(label);const ledSuit=g.current_trick.length?g.current_trick[0].card[0]:null,tableHasLedSuit=ledSuit&&tableHand.some(card=>card[0]===ledSuit);appendTableCards(dummyHand,tableHand,g.contract?.strain,tablePosition,card=>{const dummyTurn=!viewingAsDummy&&g.phase==='play'&&g.turn===g.dummy&&data.your_seat===g.declarer,canPlay=dummyTurn&&(!ledSuit||!tableHasLedSuit||card[0]===ledSuit);const tile=document.createElement(canPlay?'button':'div');tile.className=`dummy-table-card ${['H','D'].includes(card[0])?'red':''}${canPlay?' playable':''}`;tile.dataset.playSource=shownSeat+'-'+card;tile.innerHTML = cardMarkup(card);tile.setAttribute('aria-label',`${rankLabel(card.slice(1))} of ${card[0]==='S'?'spades':card[0]==='H'?'hearts':card[0]==='D'?'diamonds':'clubs'}${canPlay?' from Dummy':' view only'}`);if(canPlay){tile.setAttribute('aria-label','Choose suit '+card[0]);tile.addEventListener('click',()=>picks.choose(card[0]))}return tile})}
      miniBridgeHiddenHands.render(data,watching,shownSeat,tableHand,visualSeat);
      const hand=document.getElementById('player-hand'),ownHand=complete||watching?[]:g.hand||[];hand.replaceChildren();const ledSuit=g.current_trick.length?g.current_trick[0].card[0]:null,handHasLedSuit=ledSuit&&ownHand.some(card=>card[0]===ledSuit),ownTurn=!watching&&['opening_lead','play'].includes(g.phase)&&g.turn===data.your_seat&&data.your_seat!==g.dummy;displayHand(ownHand,g.contract?.strain).forEach(card=>hand.appendChild(renderCard(card,data.your_seat,ownTurn&&(!ledSuit||!handHasLedSuit||card[0]===ledSuit))));
    }
    async function syncRoom(){if(exitingTable)return false;try{const data=await api(watching?'status':'join');if(!exitingTable)render(data);return true}catch(error){if(!exitingTable)message.textContent=location.protocol==='file:'?'Local preview: upload the PHP room service to GoDaddy to enable shared tables.':error.message;throw error}}
    function startRoomPolling(){clearInterval(roomPoll);roomPoll=setInterval(()=>{if(!exitingTable&&(watching||playerName)&&tableToken)syncRoom().catch(()=>{})},1000)}
    document.querySelector('.back-link').addEventListener('click',async event=>{if(!tableToken||tableNumber<1||event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;event.preventDefault();if(exitingTable)return;const link=event.currentTarget;exitingTable=true;clearInterval(roomPoll);link.setAttribute('aria-disabled','true');link.textContent='Exiting…';message.textContent='Leaving table…';try{await Promise.allSettled([...pendingRoomRequests]);await api('leave');location.assign(link.href)}catch(error){if(error.status===401){location.assign(link.href);return}exitingTable=false;link.removeAttribute('aria-disabled');link.textContent='Exit table';message.textContent=error.message;startRoomPolling()}});
    document.getElementById('share-room').addEventListener('click',async()=>{const url=location.href,status=document.getElementById('share-status');let copied=false;try{if(navigator.clipboard&&self.isSecureContext){await navigator.clipboard.writeText(url);copied=true}}catch(error){}if(!copied){const area=document.createElement('textarea');area.value=url;area.setAttribute('readonly','');area.style.position='fixed';area.style.opacity='0';document.body.appendChild(area);area.select();area.setSelectionRange(0,area.value.length);try{copied=document.execCommand('copy')}catch(error){}area.remove()}if(copied)setTimeout(()=>{if(status.textContent==='Invite link copied.')status.textContent=''},2400);status.textContent=copied?'Invite link copied.':'Press and hold this link to copy:';if(!copied){const link=document.createElement('a');link.href=url;link.textContent=url;link.style.display='block';status.replaceChildren('Press and hold to copy: ',link)}});
    document.getElementById('share-status').addEventListener('click',event=>{if(event.target.tagName!=='A')event.currentTarget.textContent=''});
    const biddingBox=document.getElementById('bidding-box');for(let level=1;level<=7;level++)for(const strain of ['S','H','C','D','NT'])biddingBox.appendChild(biddingBox.querySelector(`[data-bid-level="${level}"][data-bid-strain="${strain}"]`));
    document.querySelectorAll('[data-bid-level]').forEach(button=>button.addEventListener('click',()=>{selectedLevel=Number(button.dataset.bidLevel);selectedStrain=button.dataset.bidStrain;document.querySelectorAll('[data-bid-level]').forEach(item=>item.classList.toggle('selected',item===button));updateContractPreview()}));
    document.getElementById('download-pbn-table').addEventListener('click',()=>{try{const name=miniBridgeRecords.downloadPbn(lastState);message.textContent=`Downloaded ${name}. Import it at Table 9 to replay the cards.`}catch(error){message.textContent=error.message}});
    document.getElementById('set-contract').addEventListener('click',async()=>{if(watching)return;try{render(await api('contract',{level:selectedLevel,strain:selectedStrain}))}catch(error){message.textContent=error.message}});
    readyButton.addEventListener('click',async()=>{
      const id=lastState?.review?.id;
      if(!id||watching||readyButton.disabled||readyPending)return;
      readyPending=id;readyButton.disabled=true;readyButton.textContent='Confirming…';
      try{render(await api('next_board',{review_id:id}))}
      catch(error){message.textContent=error.message;syncRoom().catch(()=>{})}
      finally{readyPending=null;if(lastState?.review)renderDiscussion(lastState,lastState.game?.phase==='complete')}
    });
    document.getElementById('replay-board-table').addEventListener('click',async()=>{if(watching||room!=='TABLE-5')return;try{message.textContent='Resetting this board…';render(await api('replay_board'))}catch(error){message.textContent=error.message;syncRoom().catch(()=>{})}});
    document.getElementById('board-loader-form').addEventListener('submit',async event=>{event.preventDefault();if(room!=='TABLE-5'||watching)return;const input=document.getElementById('championship-board-number'),status=document.getElementById('board-load-status'),code=input.value.trim();status.textContent='';if(!/^0[1-6]\d{6}[1-3]$/.test(code)){status.textContent='Enter a valid 9-digit Championship Board Number.';return}try{status.textContent='Loading board…';message.textContent=`Loading Championship Board ${code}…`;render(await api('load_board',{board_code:code}));loadMenu.close();input.value=''}catch(error){status.textContent=error.message}});
    addEventListener('pagehide',()=>{
      clearInterval(roomPoll);
      if(exitingTable||!tableToken)return;
      navigator.sendBeacon('minibridge-room-api.php',new URLSearchParams({action:'leave',room,retry,player_id:playerId,table_token:tableToken}));
    });
    async function openTable(){
      try{
        const data=await practiceSession.claim(room,playerId);
        tableToken=data.table_token;playerName=data.player.display_name;
        await syncRoom();startRoomPolling();
      }catch(error){practiceSession.problem(error)}
    }
    if(tableNumber>0)openTable();
  </script>
  <script data-goatcounter="https://caspergu.goatcounter.com/count" data-goatcounter-settings='{"path":"/mini-bridge-robots.html"}' async src="https://gc.zgo.at/count.js"></script>
</body>
</html>
<?php exit;
case 'bridge-practice':?><!doctype html><!--BTF-HTML-v2-->
<html lang="en">
<head><script>
function practiceClock(value,split=false){
 const match=/^(\d{4})[.-](\d\d)[.-](\d\d)[ T](\d{1,2}):(\d\d)/.exec(value||'');
 if(!match)return value||'—';
 const [,y,m,d,h,min]=match;
 return (+h%12||12)+':'+min+(+h<12?' AM':' PM')+(split?'\n':' · ')+y+'-'+m+'-'+d;
}
</script>
<script>(()=>{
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
  location.replace('bridge-practice.html');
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
  p.textContent=e.message;a.href='bridge-practice.html#practice-options';a.textContent='Back to practice';
  retry.textContent='Retry';retry.onclick=refresh;retry.style.cssText='padding:12px 18px;background:#ffce35;border:0;border-radius:8px;margin-right:16px;cursor:pointer';
  box.append(p,retry,a);document.body.replaceChildren(box);
 }
 window.practiceSession={send,claim,logout,refresh,problem};
 document.addEventListener('DOMContentLoaded',()=>{
  document.querySelectorAll('[data-practice-logout]').forEach(btn=>btn.onclick=()=>logout().catch(problem));
 });
})();
</script>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>MiniBridge Practice Online | WBF U14 Lesson | BTF</title>
  <meta name="description" content="Play MiniBridge online with robots or friends. Learn the rules, review hands and try Casper Gu's lesson from the December 2026 WBF U14 bulletin.">
  <link rel="canonical" href="https://btftutoring.ca/bridge-practice.html">
  <link rel="stylesheet" href="styles-nabc-layout-fix.css?v=20260929-practice">
  <style>
    .practice-hero { background: linear-gradient(135deg, #06183b, #0a2556 55%, #064a55); color: #fff; }
    .practice-hero h1, .practice-hero p { max-width: 760px; }
    #practice-options { display: grid; gap: 24px; }
    .practice-option { padding: 30px; border: 2px solid var(--gold); border-radius: 20px; background: var(--white); box-shadow: var(--shadow); }
    .practice-option h2 { max-width: none; }
    .practice-tables { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin: 24px 0; }
    .practice-table { min-width: 0; padding: 0 0 14px; border: 1px solid #e4e9e5; border-radius: 10px; background: #f8faf8; overflow: hidden; }
    .practice-tables .button { width: 100%; min-height: 58px; border-radius: 9px 9px 0 0; }
    .practice-seat-list { display: grid; gap: 8px; margin: 16px 16px 12px; }
    .practice-seat-list > div { display: grid; grid-template-columns: 48px minmax(0, 1fr); gap: 10px; align-items: baseline; }
    .practice-seat-list dt { color: #496577; font-size: .86rem; }
    .practice-seat-list dd { min-width: 0; margin: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 700; }
    .practice-table-status { min-height: 2.7em; margin: 0 16px; color: #496577; font-size: .82rem; line-height: 1.35; }
    .practice-table[data-in-progress="true"] .practice-table-status { color: #00634f; font-weight: 700; }
    .special-training .practice-tables { grid-template-columns: repeat(2,minmax(0, 1fr)); }
    @media (max-width: 640px) { .practice-tables {grid-template-columns:1fr!important} }
    @media (max-width: 850px) { .practice-tables { grid-template-columns: repeat(2, minmax(0, 1fr)); } .special-training .practice-tables { grid-template-columns: 1fr; } }
    @media (max-width: 520px) { .practice-option { padding: 22px; } }
  </style>

  <meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1">
  <meta name="googlebot" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1">
  <meta name="bingbot" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1">
  <meta name="author" content="Bridge the Future Tutoring">
  <link rel="sitemap" type="application/xml" href="https://btftutoring.ca/sitemap.xml">
  <meta property="og:title" content="MiniBridge Practice Online | WBF U14 Lesson | BTF">
  <meta property="og:description" content="Play MiniBridge online with robots or friends. Learn the rules, review hands and try Casper Gu's lesson from the December 2026 WBF U14 bulletin.">
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="Bridge the Future Tutoring">
  <meta property="og:url" content="https://btftutoring.ca/bridge-practice.html">
  <meta property="og:locale" content="en_CA">
  <meta property="og:image" content="https://btftutoring.ca/bridge-the-future-logo.jpg">
  <meta property="og:image:alt" content="Bridge the Future Tutoring logo">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="MiniBridge Practice Online | WBF U14 Lesson | BTF">
  <meta name="twitter:description" content="Play MiniBridge online with robots or friends. Learn the rules, review hands and try Casper Gu's lesson from the December 2026 WBF U14 bulletin.">
  <meta name="twitter:image" content="https://btftutoring.ca/bridge-the-future-logo.jpg">
  <meta name="twitter:image:alt" content="Bridge the Future Tutoring logo">
  <script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "WebPage",
  "@id": "https://btftutoring.ca/bridge-practice.html#webpage",
  "url": "https://btftutoring.ca/bridge-practice.html",
  "name": "MiniBridge Practice Online | WBF U14 Lesson | BTF",
  "description": "Play MiniBridge online with robots or friends. Learn the rules, review hands and try Casper Gu's lesson from the December 2026 WBF U14 bulletin.",
  "dateModified": "2026-12-13",
  "relatedLink": "https://btftutoring.ca/wbf-u14-minibridge-championships-2026.html",
  "about": {"@type": "Thing", "name": "MiniBridge", "alternateName": "Mini Bridge", "sameAs": "https://championships.worldbridge.org/under-14/learn-bridge"},
  "inLanguage": "en-CA",
  "isPartOf": {
    "@id": "https://btftutoring.ca/#website"
  },
  "publisher": {
    "@id": "https://btftutoring.ca/#organization"
  },
  "mainEntity": {
    "@id": "https://btftutoring.ca/bridge-practice.html#application"
  }
}
  </script>

  <link rel="alternate" type="text/plain" href="https://btftutoring.ca/llms.txt" title="Site facts and public page directory">
  <link rel="alternate" type="text/plain" href="https://btftutoring.ca/llms-full.txt" title="Detailed site reference">
  <script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "WebApplication",
  "@id": "https://btftutoring.ca/bridge-practice.html#application",
  "name": "MiniBridge · Practice rules",
  "url": "https://btftutoring.ca/bridge-practice.html",
  "applicationCategory": "GameApplication",
  "operatingSystem": "Web browser",
  "browserRequirements": "Requires JavaScript, an internet connection and a desktop or tablet browser.",
  "publisher": {
    "@id": "https://btftutoring.ca/#organization"
  },
  "featureList": [
    "Five fixed live tables with seat names",
    "Table 2 bridge-engine strategy adapted to PHP for beginner-to-intermediate practice",
    "Dedicated declarer training with three DDS robots",
    "Five-second countdown when four seats are occupied",
    "High-card-point declarer selection at Tables 1–4",
    "Live four-hand spectator mode",
    "Completed-board tricks, NS/EW scores and DDS analysis",
    "Completed-board PBN export and Table 9 card-by-card replay"
  ]
}
  </script>
  <script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "FAQPage",
  "@id": "https://btftutoring.ca/bridge-practice.html#faq",
  "mainEntity": [
    {
      "@type": "Question",
      "name": "What is MiniBridge?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "MiniBridge (also written Mini Bridge) is a beginner version of bridge for four players in two partnerships. Players count high-card points and choose a contract without a bidding auction, then practise taking tricks."
      }
    },
    {
      "@type": "Question",
      "name": "How do I count high-card points?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Count 4 points for each ace, 3 for each king, 2 for each queen and 1 for each jack. Number cards have no high-card points. A full deck contains 40 high-card points."
      }
    },
    {
      "@type": "Question",
      "name": "How can I practise against robots?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Choose Table 1 for basic robots, Table 2 for the MIT bridge-engine strategy adapted for beginner-to-intermediate practice, Tables 3–4 for DDS robot play, or Table 5 for dedicated declarer training."
      }
    },
    {
      "@type": "Question",
      "name": "Can four people play together?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Yes. Choose a table from Tables 1–4, copy its invite link, and send it to the other three players. Each person selects an open seat, and the table starts a shared five-second countdown when all four seats are occupied."
      }
    },
    {
      "@type": "Question",
      "name": "How is declarer chosen at these practice tables?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "At Tables 1–4, our house rule gives the contract to the hand with the most high-card points. Ties go clockwise from the dealer. A robot passes the choice to its human partner. At Table 5, every new board uses DDS optimal analysis to select the declaring partnership and declarer, then moves the human to that seat."
      }
    },
    {
      "@type": "Question",
      "name": "When can I see Dummy, and must I follow suit?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Dummy's suit lengths are shown before the contract is chosen. Dummy's cards are revealed after the opening lead, and declarer plays both hands. Each hand must follow the suit led when it has a card in that suit."
      }
    },
    {
      "@type": "Question",
      "name": "Can I replay a completed board?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Yes. Download the PBN replay from the completed-board screen, open Table 9, import the file, and use Previous card or Next card to review the full play."
      }
    },
    {
      "@type": "Question",
      "name": "What does the completed-board review show?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "The review shows all four hands, your partnership score and feedback for your role. DDS analysis shows the tricks available with best play from all four hands and the par contracts."
      }
    },
    {
      "@type": "Question",
      "name": "Is this practice site the WBF championship platform?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Bridge the Future Tutoring provides independent MiniBridge practice. The WBF U14 championship is played on RealBridge; official registration and tournament access are provided by the World Bridge Federation."
      }
    }
  ]
}
  </script>
  <style id="minibridge-guide-styles">.practice-guide h2{font-size:clamp(1.8rem,3vw,2.5rem);white-space:nowrap}.practice-questions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.practice-question{padding:22px;border:1px solid #dce3df;border-radius:12px;background:#fff}.practice-question h3{margin:0 0 10px;font-size:1.1rem}.practice-question p{margin:0;color:#52635d;line-height:1.6}@media(max-width:850px){.practice-questions{grid-template-columns:1fr}}@media(max-width:620px){.practice-guide h2{white-space:normal}}</style>
  <link rel="stylesheet" href="minibridge-seo.css?v=20261013">
<style>
.profile-mark{display:block;flex:none;background:#aff4d6;color:#064b42;border-radius:50%}
.profile-band,.manager-header{background:linear-gradient(110deg,#092342,#07594e);color:white}
.profile-band{display:flex;align-items:center;gap:18px;position:relative;isolation:isolate;overflow:hidden;padding:24px 30px;border-radius:18px;text-decoration:none;box-shadow:0 6px 16px #06243918}
.profile-band:focus-visible{outline:4px solid #087461;outline-offset:4px}
.profile-band strong{display:block;font:700 clamp(1.55rem,3vw,2rem)/1.2 Georgia,serif;margin-bottom:4px}
.profile-band .blurb{color:#d5eee8;font:500 1rem/1.45 system-ui}
.profile-band .open-profile{margin-left:auto;display:flex;align-items:center;justify-content:center;gap:14px;background:white;color:#073a37;border-radius:40px;font-weight:800;padding:12px 22px;white-space:nowrap;min-height:46px}
.profile-band:hover .open-profile,.profile-band:focus-visible .open-profile{background:#aff4d6}
.profile-fan{position:absolute;right:24%;bottom:-30px;z-index:-1;color:#93f1d0;opacity:.22}
.manager-header{flex-wrap:wrap;gap:12px}
.manager-header h1{display:flex;gap:14px;align-items:center;color:white}
.manager-header .profile-mark{width:44px;height:44px}
.manager-shell #manager-login,.manager-shell #player-dashboard{border-top:5px solid #087562}
.manager-shell #analyze-my-training{background:#086451;color:white}
.manager-shell #profile-name{overflow-wrap:anywhere}
@media(max-width:980px){.profile-fan{display:none}}
@media(max-width:680px){
.profile-band{display:grid;grid-template-columns:auto 1fr;gap:14px;padding:18px}
.profile-band .profile-mark{width:44px;height:44px}
.profile-band .open-profile{grid-column:1/-1;margin:0}
.profile-band .blurb{font-size:.9rem}
#practice-options .practice-option{padding:16px}
.manager-header a{font-size:.88rem}
}
</style><style>
.program-banner{gap:16px;flex-wrap:wrap}
.program-banner a{color:white;background:#074e46;padding:7px 16px;border-radius:28px;white-space:nowrap;text-decoration:none}
.program-banner a:hover{text-decoration:underline}
#practice-options{scroll-margin-top:128px}
@media(max-width:960px){.site-header{position:relative}#practice-options{scroll-margin-top:0}}
@media(max-width:540px){.program-banner{flex-wrap:nowrap;padding:6px 10px;font-size:13px;gap:8px}.program-banner a{padding:11px 14px}}
</style><style>.program-banner{flex-wrap:wrap;gap:8px}.program-banner a{max-width:100%;white-space:normal;overflow-wrap:anywhere}.program-banner span{overflow-wrap:anywhere}@media(max-width:540px){.program-banner span{flex-basis:100%}}</style></head>
<body>
  <div class="program-banner"><span>Bridge Practice · MiniBridge Training</span><span style="overflow-wrap:anywhere"><?php echo htmlspecialchars($btfUser["display_name"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8"); ?></span><button data-practice-logout type="button" style="font:inherit;color:#092342;border:1px solid #805e10;border-radius:24px;background:#fff9;cursor:pointer;padding:8px 14px">Log out</button></div>
  <header class="site-header">
    <a class="brand" href="index.html" aria-label="Bridge the Future Tutoring home"><img src="bridge-the-future-logo-transparent.png" alt="Bridge the Future Tutoring logo"></a>
    <nav class="nav" aria-label="Main navigation">
      <a href="index.html">Services</a><a href="bridge-converter.html">Bridge Tools</a><a class="active" href="bridge-practice.html">Bridge Practice</a><a href="casper.html">About Casper</a>
    </nav>
  </header>
  <main>
    <section class="practice-hero section">
      <p class="eyebrow">Learn by playing</p>
      <h1>MiniBridge Practice Online</h1>
      <p>Learn MiniBridge by playing with robots or friends. Choose one of five live tables, practise declarer play, and review each hand to prepare for youth bridge competitions.</p>
      <p class="practice-hero-links"><a href="#practice-options">Choose a practice table</a><a href="#minibridge-guide">MiniBridge rules &amp; questions</a><a href="wbf-u14-minibridge-championships-2026.html">WBF U14 lesson</a></p>
    </section>
    <section class="section" id="practice-options">
      <a class="profile-band" href="minibridge-players.html">
        <svg class="profile-mark" aria-hidden="true" viewBox="0 0 48 48" width="56" height="56" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><circle cx="24" cy="17" r="6.5"/><path d="M11 37c1-13 25-13 26 0"/></svg>
        <span><strong>My Profile</strong><span class="blurb">Review recent boards, track your progress and manage your account.</span></span>
        <svg class="profile-fan" width="188" height="146" viewBox="0 0 188 146" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2">
          <g transform="rotate(-23 94 134)"><rect x="51" y="16" rx="8" width="86" height="124"/><path d="M65 26l6 9-6 9-6-9z"/></g>
          <rect x="51" y="16" rx="8" width="86" height="124" fill="#06473f"/>
          <path d="M66 42C41 23 66 21 66 31C66 21 91 23 66 42Z" fill="currentColor"/>
          <g transform="rotate(23 94 134)"><rect x="51" y="16" rx="8" width="86" height="124" fill="#06473f"/><path d="M94 52C55 86 85 92 92 80L88 94H100L96 80C103 92 133 86 94 52Z" fill="currentColor"/></g>
        </svg>
        <span class="open-profile">Open profile <svg width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 10h15m-6-6 6 6-6 6"/></svg></span>
      </a>
      <article class="practice-option" aria-labelledby="minibridge-heading">
        <h2 id="minibridge-heading">MiniBridge · Practice rules</h2>
        <nav class="practice-tables" aria-label="MiniBridge tables">
          <div class="practice-table" data-room="TABLE-1">
            <a class="button primary" href="mini-bridge-robots.html?room=TABLE-1">Table 1</a>
            <dl class="practice-seat-list" data-nosnippet aria-label="Table 1 players">
              <div><dt>North</dt><dd data-seat="north">…</dd></div>
              <div><dt>East</dt><dd data-seat="east">…</dd></div>
              <div><dt>South</dt><dd data-seat="south">…</dd></div>
              <div><dt>West</dt><dd data-seat="west">…</dd></div>
            </dl>
            <p class="practice-table-status" data-nosnippet aria-live="polite">Loading table…</p>
          </div>
          <div class="practice-table" data-room="TABLE-2">
            <a class="button primary" href="mini-bridge-robots.html?room=TABLE-2">Table 2</a>
            <dl class="practice-seat-list" data-nosnippet aria-label="Table 2 players">
              <div><dt>North</dt><dd data-seat="north">…</dd></div>
              <div><dt>East</dt><dd data-seat="east">…</dd></div>
              <div><dt>South</dt><dd data-seat="south">…</dd></div>
              <div><dt>West</dt><dd data-seat="west">…</dd></div>
            </dl>
            <p class="practice-table-status" data-nosnippet aria-live="polite">Loading table…</p>
          </div>
          <div class="practice-table" data-room="TABLE-3">
            <a class="button primary" href="mini-bridge-robots.html?room=TABLE-3">Table 3</a>
            <dl class="practice-seat-list" data-nosnippet aria-label="Table 3 players">
              <div><dt>North</dt><dd data-seat="north">…</dd></div>
              <div><dt>East</dt><dd data-seat="east">…</dd></div>
              <div><dt>South</dt><dd data-seat="south">…</dd></div>
              <div><dt>West</dt><dd data-seat="west">…</dd></div>
            </dl>
            <p class="practice-table-status" data-nosnippet aria-live="polite">Loading table…</p>
          </div>
          <div class="practice-table" data-room="TABLE-4">
            <a class="button primary" href="mini-bridge-robots.html?room=TABLE-4">Table 4</a>
            <dl class="practice-seat-list" data-nosnippet aria-label="Table 4 players">
              <div><dt>North</dt><dd data-seat="north">…</dd></div>
              <div><dt>East</dt><dd data-seat="east">…</dd></div>
              <div><dt>South</dt><dd data-seat="south">…</dd></div>
              <div><dt>West</dt><dd data-seat="west">…</dd></div>
            </dl>
            <p class="practice-table-status" data-nosnippet aria-live="polite">Loading table…</p>
          </div>
        </nav>
        <p>Choose an open table to play. Once a board starts, enter the table to watch all four hands.</p>
        <p class="practice-robot-note">Table 1: basic beginner robots. Table 2: the MIT bridge-engine strategy adapted for beginner-to-intermediate practice. Tables 3–4: DDS robots for more challenging play.</p>
        <p class="practice-robot-note">Table 2 follows simple bridge tactics using only its playing hand and the public trick: second hand low, third hand high when needed, and fourth hand winning economically. Based on <a href="https://github.com/kduffie/bridge-engine">Kingston Duffie's bridge-engine</a>, adapted to run directly on this website.</p>
      </article>
      <article class="practice-option special-training" aria-labelledby="special-training-heading">
        <h2 id="special-training-heading">Special Training</h2>
        <nav class="practice-tables" aria-label="Special training tables">
          <div class="practice-table" data-room="TABLE-5">
            <a class="button primary" href="mini-bridge-robots.html?room=TABLE-5">Table 5</a>
            <dl class="practice-seat-list" data-nosnippet aria-label="Table 5 players">
              <div><dt>North</dt><dd data-seat="north">…</dd></div>
              <div><dt>East</dt><dd data-seat="east">…</dd></div>
              <div><dt>South</dt><dd data-seat="south">…</dd></div>
              <div><dt>West</dt><dd data-seat="west">…</dd></div>
            </dl>
            <p class="practice-table-status" data-nosnippet aria-live="polite">Loading table…</p>
          </div>
          <div class="practice-table">
            <a class="button primary" href="minibridge-replay.html">Table 9</a>
            <dl class="practice-seat-list" data-nosnippet aria-label="Table 9 replay features">
              <div><dt>File</dt><dd>PBN replay</dd></div><div><dt>View</dt><dd>All four hands</dd></div><div><dt>Control</dt><dd>Previous / Next</dd></div><div><dt>Mode</dt><dd>Private review</dd></div>
            </dl>
            <p class="practice-table-status">Import a completed-board file and replay every card.</p>
          </div>
        </nav>
        <p>Table 5 provides declarer training against DDS Robots. Table 9 replays completed-board PBN files.</p>
      </article>
    </section>
  
    <section class="section minibridge-content" id="wbf-u14-preparation" aria-labelledby="wbf-u14-heading">
      <div class="minibridge-event-card">
        <p class="eyebrow dark">Youth bridge · December 2026</p>
        <h2 id="wbf-u14-heading">Casper's WBF U14 MiniBridge lesson</h2>
        <p>After the 12 December 2026 championship, Casper Gu showed players how to sort their cards. At the practice table, check your longest suit and look for a short suit in dummy before you play.</p>
        <div class="minibridge-actions"><a class="button primary" href="wbf-u14-minibridge-championships-2026.html">Try Board 1</a><a href="wbf-u14-dec-2026.pdf#page=4">Read the lesson in the WBF bulletin (PDF)</a></div>
      </div>
    </section>
    <section class="section practice-guide minibridge-content" id="minibridge-guide" aria-labelledby="minibridge-guide-heading">
      <h2 id="minibridge-guide-heading">MiniBridge Rules &amp; Practice Questions</h2>
      <p>Start with points, contract choice and following suit. The <a href="https://championships.worldbridge.org/under-14/learn-bridge">official WBF Learn Minibridge guide</a> explains the tournament rules. Table 5 is a separate declarer training mode that places you in the declaring seat.</p>
      <div class="practice-questions">
        <div class="practice-question"><h3>What is MiniBridge?</h3><p>MiniBridge (also written Mini Bridge) is a beginner version of bridge for four players in two partnerships. Players count high-card points and choose a contract without a bidding auction, then practise taking tricks.</p></div>
        <div class="practice-question"><h3>How do I count high-card points?</h3><p>Count 4 points for each ace, 3 for each king, 2 for each queen and 1 for each jack. Number cards have no high-card points. A full deck contains 40 high-card points.</p></div>
        <div class="practice-question"><h3>How can I practise against robots?</h3><p>Choose Table 1 for basic robots, Table 2 for the MIT bridge-engine strategy adapted for beginner-to-intermediate practice, Tables 3–4 for DDS robot play, or Table 5 for dedicated declarer training.</p></div>
        <div class="practice-question"><h3>Can four people play together?</h3><p>Yes. Choose a table from Tables 1–4, copy its invite link, and send it to the other three players. Each person selects an open seat, and the table starts a shared five-second countdown when all four seats are occupied.</p></div>
        <div class="practice-question"><h3>How is declarer chosen at these practice tables?</h3><p>At Tables 1–4, our house rule gives the contract to the hand with the most high-card points. Ties go clockwise from the dealer. A robot passes the choice to its human partner. At Table 5, every new board uses DDS optimal analysis to select the declaring partnership and declarer, then moves the human to that seat.</p></div>
        <div class="practice-question"><h3>When can I see Dummy, and must I follow suit?</h3><p>Dummy's suit lengths are shown before the contract is chosen. Dummy's cards are revealed after the opening lead, and declarer plays both hands. Each hand must follow the suit led when it has a card in that suit.</p></div>
        <div class="practice-question"><h3>Can I replay a completed board?</h3><p>Yes. Download the PBN replay from the completed-board screen, open Table 9, import the file, and use Previous card or Next card to review the full play.</p></div>
        <div class="practice-question"><h3>What does the completed-board review show?</h3><p>The review shows all four hands, your partnership score and feedback for your role. DDS analysis shows the tricks available with best play from all four hands and the par contracts.</p></div>
        <div class="practice-question"><h3>Is this practice site the WBF championship platform?</h3><p>Bridge the Future Tutoring provides independent MiniBridge practice. The WBF U14 championship is played on RealBridge; official registration and tournament access are provided by the World Bridge Federation.</p></div>
      </div>
      <p>For guided lessons and partnership review, explore <a href="bridge-coaching.html">youth bridge coaching with Casper Gu</a>. To review your own hands, use <a href="minibridge-replay.html">Table 9 PBN replay</a>.</p>
    </section>
  </main>
  <footer class="site-footer"><span>Bridge the Future Tutoring</span><span><a href="mailto:btftutoring@gmail.com">btftutoring@gmail.com</a> | <a href="bridge-converter.html">Bridge Tools</a></span></footer>
  <script src="minibridge-lobby.js?v=html2" defer></script>
  <script data-goatcounter="https://caspergu.goatcounter.com/count" data-goatcounter-settings='{"path":"/bridge-practice.html"}' async src="https://gc.zgo.at/count.js"></script>
</body>
</html>
<?php exit;
default:playerFail('Invalid page.',400);
 }
}
