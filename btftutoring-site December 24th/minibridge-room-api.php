<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if(!function_exists('chatPublicState'))require_once __DIR__.'/minibridge-chat-store.php';
if(!function_exists('pickChampionshipDeal'))require_once __DIR__.'/minibridge-championship.php';
if(!function_exists('saveHumanPlayRecord'))require_once __DIR__.'/minibridge-play-store.php';
if(!function_exists('minibridgeCurrentPlayer'))require_once __DIR__.'/minibridge-player-store.php';
if(!function_exists('bridgeEngineCard'))require_once __DIR__.'/minibridge-bridge-engine.php';

const SEATS = ['north', 'east', 'south', 'west'];
const JOIN_ORDER = ['south', 'west', 'north', 'east'];
const SUITS = ['S', 'H', 'D', 'C'];
const RANKS = ['2','3','4','5','6','7','8','9','T','J','Q','K','A'];
const TABLE_ROOMS = ['TABLE-1','TABLE-2','TABLE-3','TABLE-4','TABLE-5'];
const TABLE_IDLE_SECONDS = 300;

function fail(string $message, int $code = 400): void { http_response_code($code); echo json_encode(['error'=>$message]); exit; }
function isAllowedRoom(string $room): bool { return in_array($room,TABLE_ROOMS,true); }
function robotEngineForRoom(string $room): string { return $room==='TABLE-1'?'basic':($room==='TABLE-2'?'bridge-engine':'dds'); }
function robotDisplayName(string $room,array $state=[]): string {
  $engine=robotEngineForRoom($room);if($engine==='basic')return 'Robot(Basic)';if($engine==='dds')return 'Robot(DDS)';
  return 'Robot(Bridge-engine)';
}
function isDeclarerTrainingRoom(string $room): bool { return $room==='TABLE-5'; }
function fillDeclarerTrainingRobots(array &$state,string $humanSeat,?array $human=null): void {
  if(!isDeclarerTrainingRoom($state['room']??''))return;
  $human=$human??$state['seats'][$humanSeat]??null;
  foreach(SEATS as $seat)$state['seats'][$seat]=$seat===$humanSeat?$human:['id'=>'robot-'.$seat,'name'=>'Robot','seen_at'=>time(),'robot'=>true,'robot_engine'=>'dds'];
}
function resetTable(array &$state,int $now): void {
  $state['seats']=array_fill_keys(SEATS,null);$state['game']=null;$state['start_at']=null;
  $state['host_id']=null;$state['host_seen_at']=null;$state['created_at']=$now;
  unset($state['host_player_code'],$state['last_board']);
  unset($state['ben_status'],$state['ben_retry_after']);
  chatReset($state,(float)$now);
}
function leaveTable(array &$state,string $id,int $now): void {
  $seat=playerSeat($state,$id);$wasHost=$id===($state['host_id']??null);
  if($seat!==null){if(!empty($state['seats'][$seat]['robot']))fail('Only human players can leave the table',403);$state['seats'][$seat]=null;}
  if($seat===null&&!$wasHost)return;
  $humans=array_filter($state['seats'],fn($player)=>$player&&empty($player['robot']));
  if(!$humans){resetTable($state,$now);return;}
  if($wasHost){$host=reset($humans);$state['host_id']=$host['id'];$state['host_seen_at']=$host['seen_at']??$now;unset($state['host_player_code']);if(!empty($host['player_code']))$state['host_player_code']=$host['player_code'];}
}
function releaseInactiveTable(array &$state,int $now): void {
  $lastSeen=(int)($state['host_seen_at']??$state['created_at']??0);
  foreach($state['seats'] as $player)if($player&&empty($player['robot']))$lastSeen=max($lastSeen,(int)($player['seen_at']??0));
  if($lastSeen>=$now-TABLE_IDLE_SECONDS)return;
  resetTable($state,$now);
}
function updateTableStart(array &$state,float $now): void {
  if($state['game'])return;
  if(count(array_filter($state['seats']))<4){$state['start_at']=null;return;}
  if(!$state['start_at'])$state['start_at']=$now+5;
  if($now>=(float)$state['start_at'])newDeal($state);
}
function lobbyTableSummary(string $room,?array $state,float $now): array {
  $state=$state??[];$state['seats']=array_replace(array_fill_keys(SEATS,null),$state['seats']??[]);
  $state['created_at']=$state['created_at']??(int)$now;$state['game']=$state['game']??null;$state['start_at']=$state['start_at']??null;
  releaseInactiveTable($state,(int)$now);$seats=[];
  foreach(SEATS as $seat){$player=$state['seats'][$seat];$seats[$seat]=$player?['name'=>!empty($player['robot'])?robotDisplayName($room,$state):$player['name'],'robot'=>!empty($player['robot'])]:null;}
  return ['room'=>$room,'seats'=>$seats,'player_count'=>count(array_filter($seats)),'phase'=>$state['game']['phase']??($state['start_at']?'countdown':'waiting'),'in_progress'=>$state['game']!==null,'countdown'=>$state['game']?0:max(0,(int)ceil((float)($state['start_at']??0)-$now))];
}
function lobbyTables(string $dir,float $now): array {
  $tables=[];
  foreach(TABLE_ROOMS as $room){$state=null;$filename=$dir.'/'.$room.'.json';
    if(is_file($filename)){$handle=fopen($filename,'r');if(!$handle)fail('Cannot read table list',500);if(!flock($handle,LOCK_SH)){fclose($handle);fail('Cannot read table list',500);}$state=json_decode(stream_get_contents($handle),true);flock($handle,LOCK_UN);fclose($handle);if(!is_array($state))$state=null;}
    $tables[]=lobbyTableSummary($room,$state,$now);
  }
  return $tables;
}
function visibleGame(array $g,?string $seat,int $now): array {
  $showDummy=in_array($g['phase'],['play','complete'],true);
  $showDeclarer=$seat===$g['dummy']&&in_array($g['phase'],['play','complete'],true);
  $dummyDistribution=null;
  if($seat===$g['declarer']&&$g['phase']==='contract'){
    $dummyDistribution=array_fill_keys(SUITS,0);
    foreach($g['hands'][$g['dummy']] as $card)$dummyDistribution[$card[0]]++;
  }
  // Keep the four cards from the final trick available to the client so it can
  // pause on the completed trick before replacing the table with the review.
  $displayTrick=(($g['last_trick_until']??0)>=$now&&!empty($g['last_trick']))?$g['last_trick']:$g['current_trick'];
  $playRecord=[];if($g['phase']==='complete')foreach(($g['completed_tricks']??[]) as $trick)foreach($trick as $play)$playRecord[]=$play;
  if(isset($g['settled']))$playRecord=array_merge($playRecord,$g['current_trick']);
  // Publish only the basename, never the private archive path.
  $archiveFilename=$g['phase']==='complete'?($g['archive_filename']??null):null;
  return ['position'=>claimPosition($g),'claim'=>$g['claim']??null,'settled'=>$g['settled']??null,'board_code'=>$g['championship_source']['code']??null,'board'=>$g['board'],'dealer'=>$g['dealer']??'north','vulnerability'=>$g['vulnerability'],'phase'=>$g['phase'],'hcp'=>$g['hcp'],'declaring_side'=>$g['declaring_side'],'declarer'=>$g['declarer'],'dummy'=>$g['dummy'],'contract'=>$g['contract'],'turn'=>$g['turn'],'current_trick'=>$displayTrick,'play_record'=>$playRecord,'archive_filename'=>$archiveFilename,'tricks'=>$g['tricks'],'seat_tricks'=>$g['seat_tricks']??array_fill_keys(SEATS,0),'score'=>$g['score'],'hand_counts'=>array_map('count',$g['hands']),'hand'=>$seat?$g['hands'][$seat]:[],'dummy_distribution'=>$dummyDistribution,'dummy_hand'=>$showDummy?$g['hands'][$g['dummy']]:null,'declarer_hand'=>$showDeclarer?$g['hands'][$g['declarer']]:null,'revealed_hands'=>$g['phase']==='complete'?($g['initial_hands']??array_fill_keys(SEATS,[])):null,'spectator_hands'=>$seat===null?$g['hands']:null];
}
function nextSeat(string $seat): string { $i=array_search($seat,SEATS,true); return SEATS[($i+1)%4]; }
function partnership(string $seat): string { return in_array($seat,['north','south'],true)?'NS':'EW'; }
function hcp(array $hand): int { $v=['A'=>4,'K'=>3,'Q'=>2,'J'=>1]; return array_sum(array_map(fn($c)=>$v[substr($c,1)]??0,$hand)); }
function vulnerabilityForBoard(int $board): string { $cycle=['none','NS','EW','both','NS','EW','both','none','EW','both','none','NS','both','none','NS','EW']; return $cycle[(max(1,$board)-1)%16]; }
function ensureInitialHands(array &$g): void {
  $complete=isset($g['initial_hands'])&&count($g['initial_hands'])===4;foreach(SEATS as $seat)$complete=$complete&&isset($g['initial_hands'][$seat])&&count($g['initial_hands'][$seat])===13;if($complete)return;
  $rebuilt=array_fill_keys(SEATS,[]);foreach(SEATS as $seat)foreach(($g['hands'][$seat]??[]) as $card)$rebuilt[$seat][]=$card;
  foreach(($g['completed_tricks']??[]) as $trick)foreach($trick as $play)if(isset($rebuilt[$play['seat']],$play['card']))$rebuilt[$play['seat']][]=$play['card'];
  foreach(($g['current_trick']??[]) as $play)if(isset($rebuilt[$play['seat']],$play['card']))$rebuilt[$play['seat']][]=$play['card'];
  foreach(SEATS as $seat){if(count($rebuilt[$seat])!==13)return;usort($rebuilt[$seat],function($a,$b){$s=array_search($a[0],SUITS,true)<=>array_search($b[0],SUITS,true);return $s?:array_search($b[1],RANKS,true)<=>array_search($a[1],RANKS,true);});}
  $g['initial_hands']=$rebuilt;
}
function replayBoard(array &$g): void {
  unset($g['claim'],$g['settled']);$g['deal_id']=bin2hex(random_bytes(12));
  unset($g['review_id'],$g['ready']);
  unset($g['archive_filename'],$g['archive_path'],$g['archive_date'],$g['archive_time'],$g['archive_players']);
  ensureInitialHands($g);
  $g['hands']=$g['initial_hands'];$g['phase']='contract';$g['contract']=null;$g['turn']=$g['declarer'];
  $g['current_trick']=[];$g['last_trick']=[];$g['last_trick_until']=0;$g['next_play_at']=0;$g['completed_tricks']=[];
  $g['tricks']=['NS'=>0,'EW'=>0];$g['seat_tricks']=array_fill_keys(SEATS,0);$g['score']=null;$g['robot_due_at']=time()+1;
}
function tableDeclarer(array $points,string $dealer,array $seats): string {
  $index=array_search($dealer,SEATS,true);
  for($i=0;$i<4;$i++){
    $candidate=SEATS[($index+$i)%4];
    if($points[$candidate]!==max($points))continue;
    $partner=opposite($candidate);
    if(!empty($seats[$candidate]['robot'])&&isset($seats[$partner])&&empty($seats[$partner]['robot']))return $partner;
    return $candidate;
  }
  throw new RuntimeException('No declarer');
}
function claimPosition(array $g): string {
  return hash('sha256',json_encode([$g['deal_id']??$g['initial_hands'],$g['board'],$g['contract'],$g['turn'],count($g['completed_tricks']),$g['current_trick']]));
}
// Advance only forced cards in a copy. DDS mode 0 can return -2 for a forced move.
function claimLimit(array $copy,string $side): ?int {
  $start=$copy['tricks'][$side];
  while($copy['phase']!=='complete'){
    $seat=$copy['turn'];$legal=$copy['hands'][$seat];
    if($copy['current_trick']){
      $suit=$copy['current_trick'][0]['card'][0];
      $follow=array_values(array_filter($legal,fn($c)=>$c[0]===$suit));
      if($follow)$legal=$follow;
    }
    if(count($legal)===1){applyCard($copy,$seat,$legal[0]);continue;}
    $remaining=13-count($copy['completed_tricks']);$score=null;
    $card=ddsRobotCard($copy,$seat,$legal,$score,true);
    if(!$card||!is_int($score)||$score<0||$score>$remaining)return null;
    return $copy['tricks'][$side]-$start+(partnership($seat)===$side?$score:$remaining-$score);
  }
  return $copy['tricks'][$side]-$start;
}
function handleClaim(array &$state,string $action,?string $seat): void {
  if(!$state['game'])return;
  $g=&$state['game'];
  if(isset($g['claim'])&&($g['claim']['expires']<=time()||$action==='leave'))unset($g['claim']);
  if(isset($g['claim'])&&!in_array($action,['claim_vote','join','status'],true))fail('A claim is waiting for a decision.',409);
  if(!in_array($action,['claim','claim_vote'],true))return;
  if(!$seat||!empty($state['seats'][$seat]['robot'])||!in_array($g['phase'],['play','opening_lead'],true))fail('Claims are available during card play.',409);
  if($action==='claim'){
    if(($_POST['position']??'')!==claimPosition($g))fail('A card was played. Check the new position and claim again.',409);
    $side=partnership($seat);$remaining=13-count($g['completed_tricks']);
    $n=filter_var($_POST['amount']??'',FILTER_VALIDATE_INT);
    if($n===false||$n<0||$n>$remaining)fail('Choose a valid number of remaining tricks.');
    $waiting=[];$robot=false;
    foreach(SEATS as $s){
      if($s===$g['dummy']||partnership($s)===$side)continue;
      if(empty($state['seats'][$s]))fail('An opponent has left the table.',409);
      if(!empty($state['seats'][$s]['robot']))$robot=true;else $waiting[]=$s;
    }
    if($robot&&$n>0){
      $limit=claimLimit($g,$side);
      if($limit===null)fail('DDS could not verify this claim. Continue playing or try again.',503);
      if($limit<$n)fail('Robot declined. Your side cannot guarantee that many tricks.',409);
    }
    $g['claim']=['id'=>bin2hex(random_bytes(12)),'seat'=>$seat,'side'=>$side,'amount'=>$n,'remaining'=>$remaining,'waiting'=>$waiting,'expires'=>time()+60];
  }else{
    $c=$g['claim']??null;
    if(!$c||$c['id']!==($_POST['claim_id']??''))fail('This claim has closed.',409);
    $vote=$_POST['vote']??'';
    if($vote==='withdraw'&&$seat===$c['seat']){unset($g['claim']);return;}
    if(!in_array($seat,$c['waiting'],true))fail('Only the remaining opponents can vote.',403);
    if($vote==='decline'){unset($g['claim']);return;}
    if($vote!=='accept')fail('Invalid vote.');
    $g['claim']['waiting']=array_values(array_diff($c['waiting'],[$seat]));
  }
  if($g['claim']['waiting'])return;
  $c=$g['claim'];unset($g['claim']);
  $g['settled']=['seat'=>$c['seat'],'side'=>$c['side'],'amount'=>$c['amount'],'remaining'=>$c['remaining']];
  $g['tricks'][$c['side']]+=$c['amount'];
  $g['tricks'][$c['side']==='NS'?'EW':'NS']+=$c['remaining']-$c['amount'];
  $g['phase']='complete';$g['score']=scoreGame($g);$g['last_trick_until']=0;
  unset($state['retry_wait']);
}
function requireBoardReview(array $state): void {
  $token=$state['game']['review_id']??'';
  if(($state['game']['phase']??'')!=='complete'||$token===''||$token!==($_POST['review_id']??null))
    fail('This review is no longer current. Refresh the table.',409);
}
function boardVotes(array $state): array {
  $ready=[];$waiting=[];
  foreach($state['seats'] as $seat=>$player){
    if(!$player||!empty($player['robot']))continue;
    if(($state['game']['ready'][$seat]??null)===$player['id'])$ready[]=$seat;
    else $waiting[]=$seat;
  }
  return ['id'=>$state['game']['review_id']??null,'total'=>count($ready)+count($waiting),'ready'=>$ready,'waiting'=>$waiting];
}

// The record ID is a lookup key only. Check ownership before loading any cards.
function privateDeal(string $key,string $code,?int $decision=null): array {
  $letters=['N'=>'north','E'=>'east','S'=>'south','W'=>'west'];
  foreach(minibridgePlayRecordFiles(__DIR__.'/minibridge-play-records') as $file){
    if(!hash_equals(hash('sha256',$file->getPathname()),$key))continue;
    $t=minibridgeRecordTags((string)@file_get_contents($file->getPathname()));
    if(!in_array($code,minibridgeRecordPlayerCodes($t),true))break;
    $bad='The saved hand is incomplete or invalid.';
    $declarer=$letters[$t['Declarer']??'']??null;
    $dealer=$letters[$t['Dealer']??'']??null;
    $vul=['None'=>'none','NS'=>'NS','EW'=>'EW','Both'=>'both','All'=>'both'][$t['Vulnerable']??'None']??null;
    if(!$declarer||!$dealer||!$vul||!preg_match('/^([NESW]):(.+)$/D',$t['Deal']??'',$m))fail($bad);
    $first=strpos('NESW',$m[1]);$parts=preg_split('/\s+/',trim($m[2]));
    if(count($parts)!==4)fail($bad);
    $hands=array_fill_keys(SEATS,[]);$seen=[];
    foreach($parts as $i=>$hand){
      $seat=SEATS[($first+$i)%4];$groups=explode('.',$hand);
      if(count($groups)!==4)fail($bad);
      foreach($groups as $j=>$group)foreach(str_split($group) as $rank){
        $card='SHDC'[$j].$rank;
        if(!in_array($rank,RANKS,true)||isset($seen[$card]))fail($bad);
        $seen[$card]=true;$hands[$seat][]=$card;
      }
      if(count($hands[$seat])!==13)fail($bad);
    }
    $number=max(1,(int)($t['Board']??1));$label=$t['MiniBridgeChampionshipBoard']??'';
    if(!$label&&is_file(__DIR__.'/minibridge-championship-record-index.json')){
      $index=json_decode((string)file_get_contents(__DIR__.'/minibridge-championship-record-index.json'),true);
      $label=$index[hash('sha256',$t['Deal'])]['board']??'';
    }
    $source=preg_match('/^\d{9}$/D',$label)?['code'=>$label]:null;
    $contract=$t['Contract']??'';
    if(!preg_match('/^[1-7](NT|[SHDC])$/D',$contract))fail($bad);
    $delta=($t['MiniBridgePhase']??'')==='complete'&&is_numeric($t['Result']??null)?(int)$t['Result']-6-(int)$contract[0]:null;
    $original=$contract.' · '.$t['Declarer'].' · '.($delta===null?'Incomplete':($delta<0?'Down '.abs($delta):'Made'.($delta?' +'.$delta:'')));
    $practice=null;
    if($decision!==null){
      $owner=null;
      foreach(SEATS as $s)if(($t['MiniBridge'.ucfirst($s).'PlayerCode']??'')===$code)$owner=$s;
      $playedBy=$letters[$t['MiniBridgeSeats'][$decision]??'']??null;
      $card=preg_split('/\s+/',trim($t['MiniBridgeCards']??''))[$decision]??null;
      if(($t['MiniBridgePhase']??'')!=='complete'||!$owner||!$playedBy||!in_array($card,$hands[$playedBy],true)
         ||($playedBy===opposite($declarer)?$declarer:$playedBy)!==$owner)fail('Choose a play from your own mistakes.',403);
      $practice=['owner'=>$owner,'contract'=>$contract,'trick'=>intdiv($decision,4)+1,'seat'=>ucfirst($playedBy),'card'=>$card];
    }
    return compact('hands','dealer','declarer','number','source','original','practice')+['vulnerability'=>$vul,'key'=>null];
  }
  fail('This board is not in your practice history.',404);
}
function startMistakePlay(array &$g,string $contract): void {
  $level=(int)$contract[0];$strain=substr($contract,1);
  $gameLevel=$strain==='NT'?3:(in_array($strain,['H','S'],true)?4:5);
  $type=$level===7?'grand_slam':($level===6?'small_slam':($level>=$gameLevel?'game':'partscore'));
  $g['contract']=['type'=>$type,'level'=>$level,'strain'=>$strain,'target'=>$level+6];
  $g['phase']='opening_lead';$g['turn']=nextSeat($g['declarer']);
}
function saveRetry(array &$state,string $path): void {
  $g=$state['game']??null;
  if(($g['phase']??'')!=='complete'||($state['savedReview']??null)===$g['review_id'])return;
  $delta=$g['tricks'][$g['declaring_side']]-$g['contract']['target'];
  $summary=['contract'=>$g['contract']['level'].$g['contract']['strain'],'tricks'=>$g['tricks'][$g['declaring_side']],
    'outcome'=>$delta<0?'Down '.abs($delta):'Made'.($delta?' +'.$delta:''),'score'=>$g['score']['score'],
    'date'=>(new DateTimeImmutable('now',new DateTimeZone('America/Toronto')))->format('Y-m-d H:i')];
  minibridgeWriteRecord($path,json_encode($summary,JSON_THROW_ON_ERROR));
  $state['savedReview']=$g['review_id'];
}

function newDeal(array &$state,?array $requestedDeal=null): void {
  $board=(int)(($state['game']['board']??$state['last_board']??0)+1);$source=null;$sourceKey=null;$analysis=null;
  if($requestedDeal!==null){$hands=$requestedDeal['hands'];$dealer=$requestedDeal['dealer'];$vulnerability=$requestedDeal['vulnerability'];$source=$requestedDeal['source'];$sourceKey=$requestedDeal['key'];}
  elseif(in_array($state['room']??'',['TABLE-3','TABLE-4','TABLE-5'],true)){
    try{$deal=pickChampionshipDeal($state['room'],$state['game']['championship_key']??null);}
    catch(Throwable $error){fail('Cannot start the board. Please try again.',500);}
    $hands=$deal['hands'];$dealer=$deal['dealer'];$vulnerability=$deal['vulnerability'];
    $source=$deal['source'];$sourceKey=$deal['key'];
  }else{
  $deck=[]; foreach(SUITS as $s) foreach(RANKS as $r) $deck[]=$s.$r;
  shuffle($deck); $hands=array_fill_keys(SEATS,[]);
  for($i=0;$i<52;$i++) $hands[SEATS[$i%4]][]=$deck[$i];
    $dealer=SEATS[($board-1)%4];$vulnerability=vulnerabilityForBoard($board);
  }
  foreach($hands as &$hand) usort($hand,function($a,$b){$s=array_search($a[0],SUITS,true)<=>array_search($b[0],SUITS,true);return $s?:array_search($b[1],RANKS,true)<=>array_search($a[1],RANKS,true);}); unset($hand);
  $points=[]; foreach($hands as $seat=>$hand) $points[$seat]=hcp($hand);
  $declarer=tableDeclarer($points,$dealer,$state['seats']);$side=partnership($declarer);
  if(isDeclarerTrainingRoom($state['room']??'')){
    if(isset($requestedDeal['declarer'])){
      $board=$requestedDeal['number'];$declarer=$requestedDeal['declarer'];$side=partnership($declarer);
    }else try{$analysis=trainingDdsAnalysis($hands,$dealer,$vulnerability,$board);$declarer=trainingDdsDeclarer($analysis,$points,$dealer,$vulnerability);$side=partnership($declarer);}
    catch(Throwable $error){fail('Table 5 DDS analysis is unavailable. Please try again.',503);}
    $human=null;foreach(SEATS as $seat)if(!empty($state['seats'][$seat])&&empty($state['seats'][$seat]['robot'])){$human=$state['seats'][$seat];break;}
    if($human)fillDeclarerTrainingRobots($state,$requestedDeal['practice']['owner']??$declarer,$human);
  }
  $bestContracts=is_array($analysis['par']['contracts']??null)?array_values(array_filter($analysis['par']['contracts'],fn($contract)=>is_string($contract)&&trim($contract)!=='')):[];
  $state['game']=['deal_id'=>bin2hex(random_bytes(12)),'board'=>$board,'dealer'=>$dealer,'vulnerability'=>$vulnerability,'championship_source'=>$source,'championship_key'=>$sourceKey,'phase'=>'contract','hands'=>$hands,'initial_hands'=>$hands,'hcp'=>$points,'declaring_side'=>$side,'declarer'=>$declarer,'dummy'=>opposite($declarer),'best_contract'=>$bestContracts?implode(' / ',$bestContracts):null,'best_contracts'=>$bestContracts,'contract'=>null,'turn'=>$declarer,'current_trick'=>[],'last_trick'=>[],'last_trick_until'=>0,'next_play_at'=>0,'completed_tricks'=>[],'tricks'=>['NS'=>0,'EW'=>0],'seat_tricks'=>array_fill_keys(SEATS,0),'robot_due_at'=>time()+1,'score'=>null];
}
function opposite(string $seat): string { return ['north'=>'south','south'=>'north','east'=>'west','west'=>'east'][$seat]; }
function playerSeat(array $state,string $id): ?string { foreach($state['seats'] as $s=>$p) if($p&&$p['id']===$id)return $s; return null; }
function rankValue(string $card): int { return array_search($card[1],RANKS,true); }
function trickWinner(array $trick,string $trump): string {
  $lead=$trick[0]['card'][0]; $winner=$trick[0];
  foreach(array_slice($trick,1) as $play){$ws=$winner['card'][0];$ps=$play['card'][0];$better=false;if($trump!=='NT'&&$ps===$trump&&$ws!==$trump)$better=true;elseif($ps===$ws&&rankValue($play['card'])>rankValue($winner['card']))$better=true;elseif($ws!==$trump&&$ps===$lead&&$ws!==$lead)$better=true;if($better)$winner=$play;}
  return $winner['seat'];
}
function targetFor(string $type,string $strain): int { if($type==='partscore')return 7; return $strain==='NT'?9:(in_array($strain,['H','S'],true)?10:11); }
function contractScore(array $g,bool $vulnerable): int {
  $c=$g['contract'];$won=(int)$g['tricks'][$g['declaring_side']];$target=(int)$c['target'];if($won<$target)return -($vulnerable?100:50)*($target-$won);
  $level=(int)$c['level'];$strain=$c['strain'];$contractPoints=$strain==='NT'?40+max(0,$level-1)*30:$level*(in_array($strain,['H','S'],true)?30:20);$overtricks=$won-$target;$overPoints=$overtricks*($strain==='NT'||in_array($strain,['H','S'],true)?30:20);$gameBonus=$contractPoints>=100?($vulnerable?500:300):50;$slamBonus=$level===7?($vulnerable?1500:1000):($level===6?($vulnerable?750:500):0);return $contractPoints+$overPoints+$gameBonus+$slamBonus;
}
function scoreGame(array $g): array {
  $won=(int)$g['tricks'][$g['declaring_side']];$target=(int)$g['contract']['target'];$vulnerability=$g['vulnerability']??vulnerabilityForBoard((int)$g['board']);$declarerVulnerable=$vulnerability==='both'||$vulnerability===$g['declaring_side'];$nonVulnerableScore=contractScore($g,false);$vulnerableScore=contractScore($g,true);
  $score=$declarerVulnerable?$vulnerableScore:$nonVulnerableScore;$nsScore=$g['declaring_side']==='NS'?$score:-$score;
  return ['made'=>$won>=$target,'score'=>$score,'ns_score'=>$nsScore,'ew_score'=>-$nsScore,'text'=>$won>=$target?'Made '.$won:'Down '.($target-$won),'tricks_won'=>$won,'vulnerability'=>$vulnerability,'declarer_vulnerable'=>$declarerVulnerable,'non_vulnerable_score'=>$nonVulnerableScore,'vulnerable_score'=>$vulnerableScore];
}
function ensureSeatTricks(array &$g): void {
  if(isset($g['seat_tricks'])&&array_sum($g['seat_tricks'])===count($g['completed_tricks']??[]))return;
  $g['seat_tricks']=array_fill_keys(SEATS,0);
  foreach(($g['completed_tricks']??[]) as $trick)if(count($trick)===4)$g['seat_tricks'][trickWinner($trick,$g['contract']['strain'])]++;
}
function applyCard(array &$g,string $from,string $card): void {
  $index=array_search($card,$g['hands'][$from],true);if($index===false)fail('Card is not in that hand');
  if($g['current_trick']){$lead=$g['current_trick'][0]['card'][0];$hasSuit=(bool)array_filter($g['hands'][$from],fn($c)=>$c[0]===$lead);if($hasSuit&&$card[0]!==$lead)fail('You must follow suit');}
  array_splice($g['hands'][$from],$index,1);$g['current_trick'][]=['seat'=>$from,'card'=>$card];$g['next_play_at']=time()+1;if($g['phase']==='opening_lead')$g['phase']='play';
  if(count($g['current_trick'])===4){$winner=trickWinner($g['current_trick'],$g['contract']['strain']);$g['last_trick']=$g['current_trick'];$g['last_trick_until']=time()+1;$g['completed_tricks'][]=$g['current_trick'];$g['current_trick']=[];$g['tricks'][partnership($winner)]++;$g['seat_tricks'][$winner]=($g['seat_tricks'][$winner]??0)+1;$g['turn']=$winner;if(count($g['completed_tricks'])===13){$g['phase']='complete';$g['score']=scoreGame($g);}}
  else $g['turn']=nextSeat($from);
}
function chooseRobotContract(array $g): array {
  $side=$g['declaring_side']==='NS'?['north','south']:['east','west'];$combined=$g['hcp'][$side[0]]+$g['hcp'][$side[1]];$lengths=array_fill_keys(SUITS,0);foreach($side as $seat)foreach($g['hands'][$seat] as $card)$lengths[$card[0]]++;
  $strain='NT';$best=7;foreach(['S','H','D','C'] as $s)if($lengths[$s]>=$best){$best=$lengths[$s];$strain=$s;}
  $level=$combined>=25?($strain==='NT'?3:(in_array($strain,['H','S'],true)?4:5)):1;$type=$level>=6?($level===7?'grand_slam':'small_slam'):($level>=($strain==='NT'?3:(in_array($strain,['H','S'],true)?4:5))?'game':'partscore');
  return ['type'=>$type,'level'=>$level,'strain'=>$strain,'target'=>$level+6];
}
function ddsConfig(): array {
  static $config=null;if($config!==null)return $config;
  $config=['dds_url'=>(string)(getenv('MINIBRIDGE_DDS_URL')?:''),'dds_token'=>(string)(getenv('MINIBRIDGE_DDS_TOKEN')?:''),'dds_timeout_ms'=>1400];
  $file=__DIR__.'/minibridge-config.php';if(is_file($file)){$local=require $file;if(is_array($local))$config=array_merge($config,$local);}
  $config['dds_url']=trim((string)($config['dds_url']??''));$config['dds_token']=(string)($config['dds_token']??'');$config['dds_timeout_ms']=max(250,min(3000,(int)($config['dds_timeout_ms']??1400)));
  return $config;
}
if(!function_exists('trainingDdsAnalysis')){
function trainingDdsAnalysis(array $hands,string $dealer,string $vulnerability,int $board): array {
  $config=ddsConfig();$url=$config['dds_url'];
  if(!$url||!filter_var($url,FILTER_VALIDATE_URL))throw new RuntimeException('DDS configuration missing');
  $payload=json_encode(['action'=>'analyze','hands'=>$hands,'dealer'=>$dealer,'vulnerability'=>$vulnerability,'board'=>$board]);
  $headers=['Content-Type: application/json','Accept: application/json'];if($config['dds_token']!=='')$headers[]='Authorization: Bearer '.$config['dds_token'];
  if(function_exists('curl_init')){
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false]);$raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
  }else{
    $context=stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",$headers),'content'=>$payload,'timeout'=>30,'ignore_errors'=>true]]);$raw=@file_get_contents($url,false,$context);$status=0;if(isset($http_response_header[0])&&preg_match('/\s(\d{3})\s/',$http_response_header[0],$match))$status=(int)$match[1];
  }
  $data=is_string($raw)?json_decode($raw,true):null;
  $analysis=$data['analysis']??null;
  if($status!==200||!is_array($analysis))throw new RuntimeException('DDS analysis unavailable');
  return $analysis;
}}
function trainingDdsDeclarer(array $analysis,array $points,string $dealer,string $vulnerability): string {
  $best=null;$par=$analysis['par']['score_ns']??null;
  if(!is_numeric($par))throw new RuntimeException('Invalid DDS par');
  $preferred=$par!=0?($par>0?'NS':'EW'):null;
  $first=array_search($dealer,SEATS,true);
  for($offset=0;$offset<4;$offset++){
    $seat=SEATS[($first+$offset)%4];$side=partnership($seat);if($preferred&&$side!==$preferred)continue;
    foreach(['S','H','C','D','NT'] as $strain){
      $tricks=$analysis['tricks'][$seat][$strain]??null;
      if(!is_int($tricks)||$tricks<0||$tricks>13)throw new RuntimeException('Invalid DDS trick table');
      if($tricks<7)continue;
      $level=min(7,$tricks-6);$score=contractScore(['contract'=>['level'=>$level,'strain'=>$strain,'target'=>$level+6],'tricks'=>[$side=>$tricks],'declaring_side'=>$side],$vulnerability==='both'||$vulnerability===$side);
      if($best===null||$score>$best['score']||($score===$best['score']&&$points[$seat]>$points[$best['seat']]))$best=['seat'=>$seat,'score'=>$score];
    }
  }
  if($best===null)throw new RuntimeException('No makeable DDS training contract');
  return $best['seat'];
}
function ddsRobotCard(array $g,string $from,array $legal,?int &$score=null,bool $checking=false): ?string {
  $config=ddsConfig();if($checking)$config['dds_timeout_ms']=8000;$url=$config['dds_url'];if($url===''||!filter_var($url,FILTER_VALIDATE_URL))return null;
  $payload=json_encode(['hands'=>$g['hands'],'turn'=>$from,'current_trick'=>$g['current_trick'],'contract'=>['strain'=>$g['contract']['strain']],'request_id'=>bin2hex(random_bytes(8))],JSON_UNESCAPED_SLASHES);
  if($payload===false)return null;$headers=['Content-Type: application/json','Accept: application/json'];if($config['dds_token']!=='')$headers[]='Authorization: Bearer '.$config['dds_token'];$raw=false;$status=0;
  if(function_exists('curl_init')){
    $ch=curl_init($url);if($ch===false)return null;curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT_MS=>min($checking?3000:700,$config['dds_timeout_ms']),CURLOPT_TIMEOUT_MS=>$config['dds_timeout_ms'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);$raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
  }else{
    $context=stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",$headers),'content'=>$payload,'timeout'=>$config['dds_timeout_ms']/1000,'ignore_errors'=>true]]);$raw=@file_get_contents($url,false,$context);if(isset($http_response_header[0])&&preg_match('/\s(\d{3})\s/',$http_response_header[0],$m))$status=(int)$m[1];
  }
  if(!is_string($raw)||$status<200||$status>=300)return null;$data=json_decode($raw,true);$score=is_int($data['score']??null)?$data['score']:null;$card=strtoupper((string)($data['card']??''));return in_array($card,$legal,true)?$card:null;
}
function runRobots(array &$state): void {
  if(!$state['game'])return;$g=&$state['game'];if(max((int)($g['robot_due_at']??0),(int)($g['next_play_at']??0))>time())return;
  if($g['phase']==='contract'){$p=$state['seats'][$g['declarer']]??null;if(!$p||empty($p['robot']))return;$g['contract']=chooseRobotContract($g);$g['phase']='opening_lead';$g['turn']=nextSeat($g['declarer']);$g['robot_due_at']=time()+1;return;}
  if(!in_array($g['phase'],['opening_lead','play'],true))return;$from=$g['turn'];$controller=$from===$g['dummy']?$g['declarer']:$from;$p=$state['seats'][$controller]??null;if(!$p||empty($p['robot']))return;
  $legal=$g['hands'][$from];if($g['current_trick']){$lead=$g['current_trick'][0]['card'][0];$follow=array_values(array_filter($legal,fn($c)=>$c[0]===$lead));if($follow)$legal=$follow;}
  $engine=robotEngineForRoom($state['room']??'TABLE-1');$card=null;
  if($engine==='dds'){
    $card=ddsRobotCard($g,$from,$legal);
    if($card===null&&!empty($state['retry'])){$state['retry_wait']=true;return;}unset($state['retry_wait']);
  }
  if($engine==='bridge-engine')$card=bridgeEngineCard($g['hands'][$from],$g['current_trick'],$g['contract']['strain'],$from);
  $state['seats'][$controller]['robot_engine']=$engine;$card=$card??$legal[count($legal)-1];applyCard($g,$from,$card);$g['robot_due_at']=time()+1;
}

$room=strtoupper(trim((string)($_POST['room']??$_GET['room']??'')));
$action=(string)($_POST['action']??$_GET['action']??'status');$dir=__DIR__.'/minibridge-data';
try{$signedInPlayer=minibridgeCurrentPlayer();}
catch(Throwable $error){fail('Practice accounts are unavailable.',503);}
if(!$signedInPlayer)fail('Please sign in to Bridge Practice.',401);
if(($_POST['practice_mode']??'')==='guest')fail('Guest play has ended. Reload Bridge Practice.',403);
if($action==='lobby'){echo json_encode(['tables'=>lobbyTables($dir,microtime(true))]);exit;}
if($signedInPlayer['role']==='admin')fail('Please use a player or coach account.',403);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site')fail('Please reopen this table.',403);
if(!isAllowedRoom($room))fail('Choose Table 1, 2, 3, 4, or 5');
$id=preg_replace('/[^a-zA-Z0-9-]/','',(string)($_POST['player_id']??$_GET['player_id']??''));
$tableLoginLock=null;
if($signedInPlayer){
  try{$tableLoginLock=minibridgeOpenTableLogins($signedInPlayer['code']);minibridgeCheckTableLogin($tableLoginLock,$signedInPlayer['code'],$room,$id,(string)($_POST['table_token']??''));}
  catch(MiniBridgeTableLoginException $error){fail($error->getMessage(),$error->getCode());}
  catch(Throwable $error){fail('Cannot verify table login. Please try again.',503);}
}
if(!is_dir($dir)&&!mkdir($dir,0755,true)&&!is_dir($dir))fail('Cannot create storage',500);
$retry=(string)($_POST['retry']??'');
$decision=null;$recordKey=$retry;
if(preg_match('/^practice-([a-f0-9]{64})-([0-9]|[1-4][0-9]|5[01])$/D',$retry,$match)){
  $recordKey=$match[1];$decision=(int)$match[2];
}
$path=$dir.'/'.$room.'.json';
if($retry!==''){
  if($room!=='TABLE-5'||!preg_match('/^[a-f0-9]{64}$/D',$recordKey)||!in_array($action,['join','status','contract','play','replay_board','leave','claim','claim_vote'],true))fail('Invalid replay request.');
  $base=minibridgePlayerDirectory().'/retry-'.hash('sha256',$signedInPlayer['code']);
  $path=$base.($decision===null?'':'-practice').'.json';$summaryPath=$base.'-'.$retry.'.json';
}
$handle=fopen($path,'c+');if(!$handle||!flock($handle,LOCK_EX))fail('Cannot open room',500);
$raw=stream_get_contents($handle);$state=$raw?json_decode($raw,true):null;if(!is_array($state))$state=['room'=>$room,'created_at'=>time(),'seats'=>array_fill_keys(SEATS,null),'game'=>null,'start_at'=>null,'host_id'=>null];if(!array_key_exists('start_at',$state))$state['start_at']=null;if(!array_key_exists('host_id',$state))$state['host_id']=null;if($state['game']){$state['game']['vulnerability']=$state['game']['vulnerability']??vulnerabilityForBoard((int)$state['game']['board']);ensureInitialHands($state['game']);ensureSeatTricks($state['game']);if(($state['game']['phase']??'')==='complete')$state['game']['score']=scoreGame($state['game']);}
if($retry!==''&&(($state['retry']??'')!==$retry||($state['host_id']??'')!==$id)){
  if($action!=='join')fail('Reopen this board from your profile.',409);
  resetTable($state,time());
}
$occupiedSeat=playerSeat($state,$id);$ownerCode=$occupiedSeat?($state['seats'][$occupiedSeat]['player_code']??''):($id===($state['host_id']??null)?($state['host_player_code']??''):'');
if($ownerCode!==''&&(!$signedInPlayer||$signedInPlayer['code']!==$ownerCode))fail('Please log in to operate this player’s seat.',401);
try{if(!$retry)saveHumanPlayRecord($state,__DIR__.'/minibridge-play-records');}catch(Throwable $error){fail('Cannot save play record. Please try again.',500);}
releaseInactiveTable($state,time());
chatEnsureSession($state);
$state['room']=$room;foreach($state['seats'] as &$occupant)if($occupant&&!empty($occupant['robot']))$occupant['robot_engine']=robotEngineForRoom($room);unset($occupant);

if($action==='join'){
  if(!$id)fail('Invalid player');$seat=playerSeat($state,$id);if(!$state['host_id']&&!$state['game']){$state['host_id']=$id;if($signedInPlayer)$state['host_player_code']=$signedInPlayer['code'];}
  if(isDeclarerTrainingRoom($room)&&!$state['game']&&!$seat){
    foreach($state['seats'] as $occupant)if($occupant&&empty($occupant['robot'])&&$occupant['id']!==$id)fail('Table 5 is a one-player declarer training table',409);
    $updatedName=$signedInPlayer['display_name']??($_POST['name']??'Player');$human=['id'=>$id,'name'=>chatDisplayName(is_string($updatedName)?$updatedName:''),'seen_at'=>time()];if($signedInPlayer)$human['player_code']=$signedInPlayer['code'];
    fillDeclarerTrainingRobots($state,'south',$human);$seat='south';
    if($retry){
      $deal=privateDeal($recordKey,$signedInPlayer['code'],$decision);
      $state['retry']=$retry;$state['original']=$deal['original'];
      newDeal($state,$deal);$seat=$deal['declarer'];
      if($decision!==null){
        $state['practice']=$deal['practice'];$seat=$state['practice']['owner'];
        startMistakePlay($state['game'],$state['practice']['contract']);
      }
    }
  }
  if($id===$state['host_id']&&(!$state['game']||$seat))$state['host_seen_at']=time();if($seat){$state['seats'][$seat]['seen_at']=time();$updatedName=$signedInPlayer['display_name']??($_POST['name']??'');if(is_string($updatedName)&&trim(strip_tags($updatedName))!=='')$state['seats'][$seat]['name']=chatDisplayName($updatedName);unset($state['seats'][$seat]['player_code']);if($signedInPlayer)$state['seats'][$seat]['player_code']=$signedInPlayer['code'];}
}
if($action==='sit'){
  if(!$id)fail('Invalid player');if($state['game'])fail('The board has already started',409);$requested=strtolower((string)($_POST['seat']??''));if(!in_array($requested,SEATS,true))fail('Choose a valid seat');$current=playerSeat($state,$id);
  if(isDeclarerTrainingRoom($room))fail('Table 5 assigns the human direction automatically',403);
  if($state['seats'][$requested]&&$state['seats'][$requested]['id']!==$id)fail('That seat has already been taken',409);if($current&&$current!==$requested)$state['seats'][$current]=null;
  $requestedName=$signedInPlayer['display_name']??($_POST['name']??'Player');$name=chatDisplayName(is_string($requestedName)?$requestedName:'');$state['seats'][$requested]=['id'=>$id,'name'=>$name,'seen_at'=>time()];if($signedInPlayer)$state['seats'][$requested]['player_code']=$signedInPlayer['code'];$seat=$requested;fillDeclarerTrainingRobots($state,$requested);
}
if($action==='set_seat_mode'){
  if(isDeclarerTrainingRoom($room))fail('Table 5 seats are configured automatically',403);
  if($id!==$state['host_id'])fail('Only the first player can configure robots',403);if($state['game'])fail('The board has already started',409);$requested=strtolower((string)($_POST['seat']??''));$mode=(string)($_POST['mode']??'human');if(!in_array($requested,SEATS,true)||!in_array($mode,['human','robot'],true))fail('Invalid seat setting');$occupant=$state['seats'][$requested];
  if($mode==='robot'){if($occupant&&empty($occupant['robot']))fail('A human is sitting in that seat',409);$state['seats'][$requested]=['id'=>'robot-'.$requested,'name'=>'Robot','seen_at'=>time(),'robot'=>true,'robot_engine'=>robotEngineForRoom($room)];}
  elseif($occupant&&!empty($occupant['robot']))$state['seats'][$requested]=null;
}
if($action==='leave'){
  if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Leaving the table requires POST',405);
  if(!$id)fail('Invalid player');leaveTable($state,$id,time());
}
updateTableStart($state,microtime(true));
$seat=playerSeat($state,$id);if(!$seat&&!in_array($action,['status','join','sit','set_seat_mode','leave'],true))fail('Player is not seated',403);
handleClaim($state,$action,$seat);
$chatAppend=null;
if($action==='chat_send'){
  if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Chat messages require POST',405);
  if(isDeclarerTrainingRoom($room))fail('Table chat is not available at Table 5',403);
  requireBoardReview($state);
  if(!chatCanSend($state,$id,$seat))fail('Only seated human players can chat',403);
  try{
    $text=$_POST['text']??'';$nonceInput=$_POST['client_nonce']??'';
    if(!is_string($text)||!is_string($nonceInput))throw new InvalidArgumentException('Invalid chat message');
    $nonce=chatNormalizeNonce($nonceInput);
    $message=chatFindRetry($state,$id,$nonce);
    if(!$message){
      $message=chatMakeMessage($state,$id,$seat,$text,$nonce,time());
      $chatAppend=chatStartAppend(__DIR__.'/minibridge-chat',$room,$message);
      chatRemember($state,$message);
    }
    $state['seats'][$seat]['seen_at']=time();
  }catch(InvalidArgumentException $error){fail($error->getMessage());}
  catch(RuntimeException $error){fail('Cannot save chat message. Please try again.',500);}
}

if($action==='contract'){
  $g=&$state['game'];if(!$g||$g['phase']!=='contract'||$seat!==$g['declarer'])fail('Only declarer can choose the contract',403);
  $level=(int)($_POST['level']??0);$strain=(string)($_POST['strain']??'');if($level<1||$level>7||!in_array($strain,['C','D','H','S','NT'],true))fail('Invalid contract');$gameLevel=$strain==='NT'?3:(in_array($strain,['H','S'],true)?4:5);$type=$level===7?'grand_slam':($level===6?'small_slam':($level>=$gameLevel?'game':'partscore'));
  $g['contract']=['type'=>$type,'level'=>$level,'strain'=>$strain,'target'=>$level+6];$g['phase']='opening_lead';$g['turn']=nextSeat($g['declarer']);
  $g['robot_due_at']=time()+1;
}
if($action==='play'){
  if(isset($_POST['position'])&&(!$state['game']||$_POST['position']!==claimPosition($state['game'])))fail('This hand has changed. Please choose again.',409);
  $g=&$state['game'];if(!$g||!in_array($g['phase'],['opening_lead','play'],true))fail('Cards cannot be played now');
  if(($g['next_play_at']??0)>time())fail('Please wait for the table',409);
  $from=(string)($_POST['from_seat']??$seat);$authorized=$seat!==$g['dummy']&&($from===$seat||($seat===$g['declarer']&&$from===$g['dummy']));if(!$authorized||$from!==$g['turn'])fail('It is not your turn',403);
  $card=(string)($_POST['card']??'');applyCard($g,$from,$card);$g['robot_due_at']=time()+1;
}
if($action==='next_board'){
  if(($_SERVER['REQUEST_METHOD']??'')!=='POST')fail('Please use the Ready button.',405);
  if(!empty($state['seats'][$seat]['robot']))fail('A seated player must confirm.',403);
  requireBoardReview($state);
  // A retry from the same player is one vote, never a toggle.
  $state['game']['ready'][$seat]=$id;
}
if(in_array($action,['next_board','leave'],true)&&($state['game']['phase']??'')==='complete'){
  $votes=boardVotes($state);
  if($votes['total'] && count($votes['ready'])===$votes['total']){
    if(count(array_filter($state['seats']))===4)newDeal($state);
    else{
      // A vacated seat must be filled before starting another deal.
      $state['last_board']=$state['game']['board'];
      $state['game']=null;
      $state['start_at']=null;
    }
  }
}
if($action==='replay_board'){
  if(!isDeclarerTrainingRoom($room))fail('Board replay is available only at Table 5',403);
  if(!$state['game']||$state['game']['phase']!=='complete')fail('Current board is not complete');
  replayBoard($state['game']);
  if($decision!==null)startMistakePlay($state['game'],$state['practice']['contract']);
}
if($action==='load_board'){
  if(!isDeclarerTrainingRoom($room))fail('Board loading is available only at Table 5',403);
  if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Loading a board requires POST',405);
  $code=trim((string)($_POST['board_code']??''));if(!preg_match('/^0[1-6]\d{6}[1-3]$/D',$code))fail('Enter a valid 9-digit Championship Board Number.');
  try{$deal=championshipDealByCode($code);}catch(Throwable $error){fail('Championship board database is unavailable.',500);}
  if($deal===null){$suggestion=championshipCodeSuggestion($code);fail($suggestion?'Difficulty digit does not match this board. Use '.$suggestion.'.':'Championship Board Number not found.',404);}newDeal($state,$deal);
}
$seat=playerSeat($state,$id);
try{
  if(empty($state['game']['claim']))runRobots($state);
  if(($state['game']['phase']??'')==='complete')$state['game']['review_id']??=bin2hex(random_bytes(16));
  // Mistake drills use only temporary room state. Never archive or replace a Recent Boards result.
  if($retry&&$decision===null)saveRetry($state,$summaryPath);
  elseif(!$retry)saveHumanPlayRecord($state,__DIR__.'/minibridge-play-records');
  $saved=json_encode($state);
  if($saved===false||!rewind($handle)||!ftruncate($handle,0)||fwrite($handle,$saved)!==strlen($saved)||!fflush($handle))throw new RuntimeException('Cannot save room');
  if($chatAppend!==null)chatFinishAppend($chatAppend,true);
}catch(Throwable $error){
  if($chatAppend!==null)chatFinishAppend($chatAppend,false);
  // Restore the previous room after a failed write so an incomplete save cannot erase it.
  if(is_string($raw)){rewind($handle);ftruncate($handle,0);fwrite($handle,$raw);fflush($handle);}
  flock($handle,LOCK_UN);fclose($handle);fail('Cannot save table. Please try again.',500);
}
flock($handle,LOCK_UN);fclose($handle);
if($tableLoginLock!==null){
  if($action==='leave'){unset($tableLoginLock['entries'][$signedInPlayer['code']]);}
  minibridgeCloseTableLogins($tableLoginLock);
}
$publicSeats=[];foreach($state['seats'] as $s=>$p)$publicSeats[$s]=$p?['name'=>!empty($p['robot'])?robotDisplayName($room,$state):$p['name'],'robot'=>!empty($p['robot'])]:null;
$serverTime=microtime(true);
$out=['room'=>$room,'seats'=>$publicSeats,'player_count'=>count(array_filter($publicSeats)),'your_seat'=>$seat,'is_host'=>$id===$state['host_id']&&(!$state['game']||$seat!==null),'is_spectator'=>$seat===null&&$state['game']!==null,'server_time'=>$serverTime,'start_at'=>$state['game']?null:$state['start_at'],'countdown'=>$state['game']?0:max(0,(int)ceil((float)($state['start_at']??0)-$serverTime)),'game'=>$state['game']?visibleGame($state['game'],$seat,time()):null];
$finished=($state['game']['phase']??'')==='complete';
if($retry)$out['dds_wait']=!empty($state['retry_wait']);
if($decision!==null)$out['practice']=$state['practice']??null;
if($retry)$out['original']=$state['original']??'';
$out['review']=$finished?boardVotes($state):null;
$out['chat']=$finished&&!isDeclarerTrainingRoom($room)?chatPublicState($state,$id,$seat):['messages'=>[],'can_send'=>false];
if($room==='TABLE-2')$out['robot_level']='Bridge-engine · practice robot';
echo json_encode($out);
