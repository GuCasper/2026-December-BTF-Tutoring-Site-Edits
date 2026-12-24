<?php
declare(strict_types=1);
require_once __DIR__.'/../minibridge-play-store.php';
require_once __DIR__.'/../minibridge-player-store.php';
require_once __DIR__.'/../minibridge-ben.php';
require_once __DIR__.'/../minibridge-bridge-engine.php';
function trainingDdsAnalysis(array $hands,string $dealer,string $vulnerability,int $board): array {
  return ['par'=>['score_ns'=>140],'tricks'=>['north'=>['C'=>8,'D'=>7,'H'=>9,'S'=>5,'NT'=>5],'south'=>['C'=>8,'D'=>7,'H'=>9,'S'=>5,'NT'=>5],'east'=>['C'=>4,'D'=>6,'H'=>4,'S'=>8,'NT'=>7],'west'=>['C'=>4,'D'=>5,'H'=>4,'S'=>8,'NT'=>6]]];
}
// Run with: php tests/minibridge-room.test.php
// Load the real game helpers without starting the HTTP room handler or reading private settings.
$source=file_get_contents(__DIR__.'/../minibridge-room-api.php');
require_once __DIR__.'/../minibridge-chat-store.php';
require_once __DIR__.'/../minibridge-championship.php';
$boundary=strpos($source,"\n\$room=strtoupper");
if($boundary===false)throw new RuntimeException('Cannot locate the room handler');
// Replace only the network-facing solver in this test; all game and room routing is real.
$ddsRobotCalls=[];
function ddsRobotCard(array $g,string $from,array $legal): ?string {
  $GLOBALS['ddsRobotCalls'][]=['seat'=>$from,'legal'=>$legal];
  return $legal[0];
}
eval(str_replace('function ddsRobotCard(', 'function networkDdsRobotCard(', substr($source,5,$boundary-5)));
function check(bool $condition,string $message): void {
  if(!$condition)throw new RuntimeException($message);
}

// The API permits only the four published tables, including canonical membership checks.
check(TABLE_ROOMS===['TABLE-1','TABLE-2','TABLE-3','TABLE-4','TABLE-5'],'Exactly five permanent rooms are configured');
foreach(TABLE_ROOMS as $room)check(isAllowedRoom($room),'All five published tables are accepted');
foreach(['','UI-TEST','TABLE-0','TABLE-6','TABLE-1-extra','BTF-RANDOM','table-1','../TABLE-1'] as $room)
  check(!isAllowedRoom($room),'Unpublished and noncanonical room IDs are rejected');

// Lobby snapshots contain seat names and activity, never hands or player identifiers.
$lobbyState=['created_at'=>2000,'host_seen_at'=>2000,'game'=>null,'start_at'=>null,
  'seats'=>['north'=>['id'=>'n','name'=>'Nina','seen_at'=>2000],
    'east'=>['id'=>'robot-east','name'=>'Robot','robot'=>true,'robot_engine'=>'dds'],
    'south'=>null,'west'=>['id'=>'w','name'=>'Will','seen_at'=>2000]]];
$summary=lobbyTableSummary('TABLE-1',$lobbyState,2001.0);
check($summary['seats']['north']===['name'=>'Nina','robot'=>false],'The lobby shows the named North player without its identifier');
check($summary['seats']['east']['name']==='Robot(Basic)'&&$summary['seats']['south']===null,'Table 1 shows its basic robots and open seats, even for an older DDS setting');
check(lobbyTableSummary('TABLE-2',$lobbyState,2001.0)['seats']['east']['name']==='Robot(Bridge-engine)','Table 2 advertises bridge-engine even with an older stored DDS setting');
check(lobbyTableSummary('TABLE-2',$lobbyState+['ben_status'=>'active'],2001.0)['seats']['east']['name']==='Robot(Bridge-engine)','Old BEN status cannot change the Table 2 robot label');
foreach(['TABLE-3','TABLE-4','TABLE-5'] as $robotRoom){
  $ddsSummary=lobbyTableSummary($robotRoom,$lobbyState,2001.0);
  check($ddsSummary['seats']['east']['name']==='Robot(DDS)','The other three tables advertise DDS robots');
}

// Old DDS seat flags cannot keep Table 2 on DDS; actual play still follows suit.
foreach(TABLE_ROOMS as $robotRoom){
  $robotState=['room'=>$robotRoom,'seats'=>array_fill_keys(SEATS,null),'game'=>[
    'phase'=>'play','turn'=>'east','declarer'=>'north','dummy'=>'south',
    'hands'=>['north'=>['S2'],'east'=>['SA','H2','HK'],'south'=>['S3'],'west'=>['S4']],
    'contract'=>['strain'=>'NT'],'current_trick'=>[['seat'=>'north','card'=>'H9']],
    'completed_tricks'=>[],'robot_due_at'=>0,'next_play_at'=>0]];
  $robotState['seats']['east']=['id'=>'robot-east','robot'=>true,'robot_engine'=>'dds'];
  $callsBefore=count($ddsRobotCalls);runRobots($robotState);
  $dds=in_array($robotRoom,['TABLE-3','TABLE-4','TABLE-5'],true);
  check(count($ddsRobotCalls)===$callsBefore+($dds?1:0),'Only Tables 3–5 call the full-information DDS robot');
  check($robotState['game']['current_trick'][1]['card'][0]==='H','Both robot engines follow suit when able');
  $expectedEngine=$robotRoom==='TABLE-1'?'basic':($robotRoom==='TABLE-2'?'bridge-engine':'dds');
  check($robotState['seats']['east']['robot_engine']===$expectedEngine,'Robot engine reflects its room rather than an older saved flag');
  if($robotRoom==='TABLE-2')check(!isset($robotState['ben_retry_after'])&&$robotState['game']['current_trick'][1]['card']==='H2','Bridge-engine follows its second-hand-low policy without a BEN connection');
}
check($summary['player_count']===3&&$summary['phase']==='waiting'&&!$summary['in_progress'],'An unstarted table is available to join');
$lobbyState['game']=['phase'=>'play','hands'=>['north'=>['SA']]];
$summary=lobbyTableSummary('TABLE-1',$lobbyState,2001.0);
check($summary['in_progress']&&$summary['phase']==='play'&&!array_key_exists('game',$summary),'Active tables advertise watching without publishing cards in the lobby');
$summary=lobbyTableSummary('TABLE-1',$lobbyState,2301.0);
check($summary['player_count']===0&&!$summary['in_progress'],'Idle tables appear open without a lobby read updating their stored heartbeat');
$emptyLobby=lobbyTables(__DIR__.'/missing-lobby-'.uniqid(),2000.0);
check(array_column($emptyLobby,'room')===TABLE_ROOMS&&count($emptyLobby)===5,'A new lobby always returns the same five tables');
foreach($emptyLobby as $summary)check($summary['player_count']===0,'Missing storage presents four empty tables without creating files');

// Live spectators see the remaining cards, while seated players keep their usual visibility.
$watchState=['game'=>null];newDeal($watchState);$watchGame=$watchState['game'];
$watchGame['phase']='contract';
$observer=visibleGame($watchGame,null,2000);
check($observer['spectator_hands']===$watchGame['hands']&&$observer['hand']===[],'Unseated viewers receive all four hands without a playable personal hand');
check($observer['hand_counts']===array_fill_keys(SEATS,13),'All seats publish their remaining card counts');
check($observer['revealed_hands']===null,'Original review hands remain separate from the live spectator cards');
foreach(SEATS as $watchSeat){$playerView=visibleGame($watchGame,$watchSeat,2000);
  check($playerView['spectator_hands']===null,'A seated player cannot acquire spectator hands');
  check($playerView['hand_counts']===array_fill_keys(SEATS,13),'Face-down rendering receives counts without hidden ranks or suits');
  check($playerView['hand']===$watchGame['hands'][$watchSeat],'Each seated player retains only their own personal hand');
  if($watchSeat!==$watchGame['declarer'])check($playerView['dummy_hand']===null,'Defenders do not see dummy before the opening lead');
}
$declarerView=visibleGame($watchGame,$watchGame['declarer'],2000);
$expectedDistribution=array_fill_keys(SUITS,0);
foreach($watchGame['hands'][$watchGame['dummy']] as $card)$expectedDistribution[$card[0]]++;
check($declarerView['dummy_hand']===null,'Declarer does not receive Dummy card identities while choosing the contract');
check($declarerView['dummy_distribution']===$expectedDistribution&&array_sum($declarerView['dummy_distribution'])===13,'Declarer receives only Dummy suit lengths while choosing the contract');
$defender=nextSeat($watchGame['declarer']);
check(visibleGame($watchGame,$defender,2000)['dummy_distribution']===null,'Defenders do not receive Dummy suit lengths during contract selection');
$watchGame['phase']='play';array_pop($watchGame['hands']['north']);
$observer=visibleGame($watchGame,null,2001);
check(count($observer['spectator_hands']['north'])===12&&count($watchGame['initial_hands']['north'])===13,'Spectator hands shrink after play without changing the original deal');
check($observer['hand_counts']['north']===12&&$observer['hand_counts']['east']===13,'Public counts track remaining hands rather than original review hands');
$watchGame['phase']='complete';$observer=visibleGame($watchGame,null,2002);
check($observer['revealed_hands']===$watchGame['initial_hands'],'Completed spectator review uses all four original hands');

// A permanent table stays intact while any human or its unseated host is active.
$now=2000;
$idleTable=['room'=>'TABLE-1','created_at'=>1000,'host_id'=>'host','host_seen_at'=>1000,
  'start_at'=>1005,'game'=>['board'=>8,'phase'=>'play'],
  'seats'=>['north'=>['id'=>'human','seen_at'=>1000],
    'east'=>['id'=>'robot-east','robot'=>true,'seen_at'=>$now],
    'south'=>null,'west'=>['id'=>'robot-west','robot'=>true,'seen_at'=>$now]]];
$activeHuman=$idleTable;$activeHuman['seats']['north']['seen_at']=$now-300;$before=$activeHuman;
releaseInactiveTable($activeHuman,$now);
check($activeHuman===$before,'A human at the five-minute boundary preserves the board and seats');
$activeHost=$idleTable;$activeHost['seats']['north']=null;$activeHost['host_seen_at']=$now-1;$before=$activeHost;
releaseInactiveTable($activeHost,$now);
check($activeHost===$before,'An active host preserves the table while not seated');
$newTable=$idleTable;unset($newTable['host_seen_at']);$newTable['created_at']=$now-1;$before=$newTable;
releaseInactiveTable($newTable,$now);
check($newTable===$before,'Recent creation preserves a table before its first host heartbeat');
$expired=$idleTable;$expired['seats']['north']['seen_at']=$now-301;
releaseInactiveTable($expired,$now);
check($expired['room']==='TABLE-1','Releasing an idle table retains its fixed room ID');
check($expired['seats']===array_fill_keys(SEATS,null),'Robot timestamps cannot keep inactive seats reserved');
check($expired['game']===null&&$expired['start_at']===null,'Releasing an idle table clears its board and countdown');
check($expired['host_id']===null&&$expired['host_seen_at']===null,'Releasing an idle table permits a new host');
check($expired['created_at']===$now,'A released table restarts its idle clock');

// Explicit departures release the last human immediately, including robot tables.
foreach(['contract','opening_lead','play','complete'] as $phase){
  $departing=$idleTable;$departing['game']['phase']=$phase;$departing['host_id']='human';
  leaveTable($departing,'human',$now);
  check($departing['game']===null&&$departing['start_at']===null,'The last human departure clears every board phase immediately');
  check($departing['seats']===array_fill_keys(SEATS,null),'Robots cannot retain a table after its last human leaves');
  check($departing['host_id']===null&&$departing['host_seen_at']===null,'The next player can become host after an explicit release');
  $released=$departing;leaveTable($departing,'human',$now+1);
  check($departing===$released,'Retrying a departure does not reset the conversation again');
}
$departing=$idleTable;$departing['host_id']='human';$departing['seats']['south']=['id'=>'remaining','name'=>'Remaining Player','seen_at'=>$now];$board=$departing['game'];
leaveTable($departing,'spectator',$now);
check($departing['game']===$board&&$departing['seats']['north']!==null,'An observer leaving cannot remove human players or their game');
leaveTable($departing,'human',$now);
check($departing['seats']['north']===null&&$departing['game']===$board,'An earlier departure preserves the game while another human remains');
check($departing['host_id']==='remaining','Host ownership passes to the remaining human');
$remaining=lobbyTableSummary('TABLE-1',$departing,(float)$now);
check($remaining['in_progress']&&$remaining['player_count']===3,'The lobby keeps showing a table that still has a human player');
leaveTable($departing,'remaining',$now);
$released=lobbyTableSummary('TABLE-1',$departing,(float)$now);
check(!$released['in_progress']&&$released['phase']==='waiting'&&$released['player_count']===0,'The lobby advertises the released table as waiting immediately');
$countdown=$idleTable;$countdown['game']=null;$countdown['host_id']='human';
leaveTable($countdown,'human',$now);
check($countdown['start_at']===null&&$countdown['seats']===array_fill_keys(SEATS,null),'The last human departure cancels a pending countdown');
$unseated=$idleTable;$unseated['seats']['north']=null;
leaveTable($unseated,'host',$now);
check($unseated['game']===null&&$unseated['host_id']===null,'An unseated host can release its robot-only table');

// All four occupied seats share one five-second deadline, measured from the fourth arrival.
$waiting=['game'=>null,'start_at'=>null,'seats'=>array_fill_keys(SEATS,null)];
foreach(['north','east','south'] as $seat)$waiting['seats'][$seat]=['id'=>$seat];
updateTableStart($waiting,1000.25);
check($waiting['start_at']===null&&$waiting['game']===null,'Three occupied seats do not start a countdown');
$waiting['seats']['west']=['id'=>'west'];
updateTableStart($waiting,1000.25);
check($waiting['start_at']===1005.25,'The fourth seat starts a complete five-second countdown');
check($waiting['game']===null,'The fourth arrival does not deal immediately');
updateTableStart($waiting,1002.5);
check($waiting['start_at']===1005.25&&$waiting['game']===null,'Repeated polling preserves the shared deadline');
updateTableStart($waiting,1005.249);
check($waiting['game']===null,'No cards are dealt before the fractional deadline');
updateTableStart($waiting,1005.25);
check($waiting['game']['board']===1&&$waiting['game']['phase']==='contract','The deadline starts the first board');
$startedGame=$waiting['game'];
updateTableStart($waiting,1008.0);
check($waiting['game']===$startedGame,'Later polling cannot redeal an already started board');

// Table 5 fills three DDS robots around one human, then moves the human to the DDS-selected declarer seat every board.
$training=['room'=>'TABLE-5','game'=>null,'start_at'=>null,'seats'=>array_fill_keys(SEATS,null)];
$training['seats']['west']=['id'=>'student','name'=>'Student','seen_at'=>1000];
fillDeclarerTrainingRobots($training,'west');
check(empty($training['seats']['west']['robot']),'The Table 5 student remains human');
foreach(['north','east','south'] as $seat)check(!empty($training['seats'][$seat]['robot'])&&$training['seats'][$seat]['robot_engine']==='dds','Table 5 fills every other seat with a DDS robot');
newDeal($training);
$firstDeclarer=$training['game']['declarer'];
check(partnership($firstDeclarer)==='NS','Table 5 follows the DDS optimal partnership');
check($training['seats'][$firstDeclarer]['id']==='student'&&empty($training['seats'][$firstDeclarer]['robot']),'The Table 5 human is moved to the selected declarer direction');
foreach(SEATS as $seat)if($seat!==$firstDeclarer)check(!empty($training['seats'][$seat]['robot'])&&$training['seats'][$seat]['robot_engine']==='dds','All other Table 5 directions remain DDS robots');
newDeal($training);$nextDeclarer=$training['game']['declarer'];
check($training['seats'][$nextDeclarer]['id']==='student'&&partnership($nextDeclarer)==='NS','The next Table 5 board uses DDS and reassigns the human declarer');
$requested=championshipDealByCode('010601173');check($requested!==null,'A Championship Board Number resolves to its exact deal');newDeal($training,$requested);check($training['game']['championship_source']['code']==='010601173','Table 5 can load an exact Championship Board Number');
check(championshipDealByCode('010101011')!==null,'The first board of the first Wroclaw round resolves by its session position');check(championshipDealByCode('010101012')===null&&championshipDealByCode('010101013')===null,'A board cannot be loaded with a different difficulty digit');check(championshipCodeSuggestion('010101012')==='010101011','A wrong difficulty digit suggests the fixed code for that board');
check(trainingDdsDeclarer(trainingDdsAnalysis([], 'north','EW',1),['north'=>2,'east'=>7,'south'=>15,'west'=>16],'north','EW')==='south','DDS selects South even though EW has 23 HCP and West has the most points');

// Losing a seat cancels the deadline; filling it again grants a new full countdown.
$cancelled=['game'=>null,'start_at'=>null,'seats'=>array_fill_keys(SEATS,['id'=>'player'])];
updateTableStart($cancelled,1000.25);
$cancelled['seats']['west']=null;
updateTableStart($cancelled,1002.0);
check($cancelled['start_at']===null&&$cancelled['game']===null,'An empty seat cancels the countdown');
updateTableStart($cancelled,1006.0);
check($cancelled['start_at']===null&&$cancelled['game']===null,'A cancelled deadline cannot deal with only three seats');
$cancelled['seats']['west']=['id'=>'west'];
updateTableStart($cancelled,1006.25);
check($cancelled['start_at']===1011.25,'Reoccupying the fourth seat starts a new full five seconds');
updateTableStart($cancelled,1011.249);
check($cancelled['game']===null,'The restarted countdown also waits until its deadline');

// The stronger partnership declares, even when the other side has the highest individual HCP.
foreach([
  [['north'=>15,'east'=>10,'south'=>9,'west'=>6],'north'],
  [['north'=>6,'east'=>9,'south'=>10,'west'=>15],'west'],
  [['north'=>15,'east'=>13,'south'=>1,'west'=>11],'east'],
  [['north'=>13,'east'=>15,'south'=>11,'west'=>1],'north'],
] as [$points,$expected])check(chooseDeclarer($points)===$expected,'Choose the highest-HCP player in the stronger partnership');
foreach([
  [['north'=>11,'east'=>9,'south'=>11,'west'=>9],['north','south','south','north']],
  [['north'=>9,'east'=>11,'south'=>9,'west'=>11],['east','east','west','west']],
] as [$points,$expected]){
  foreach(SEATS as $index=>$dealer)check(chooseDeclarer($points,$dealer)===$expected[$index],'Break an individual HCP tie starting with the dealer');
}
// Human/robot settings must not override HCP-based selection in actual deals.
for($mask=0;$mask<16;$mask++){
  $state=['game'=>null,'seats'=>[]];
  foreach(SEATS as $index=>$seat)$state['seats'][$seat]=['id'=>$seat,'robot'=>!(bool)($mask&(1<<$index))];
  newDeal($state);$game=$state['game'];$points=$game['hcp'];
  $side=$points['north']+$points['south']>20?'NS':'EW';
  check($points['north']+$points['south']!==20,'Redeal a 20–20 total');
  check($game['declaring_side']===$side,'Partnership HCP decides regardless of human/robot settings');
  foreach(SEATS as $seat)if(partnership($seat)===$side)
    check($points[$game['declarer']]>=$points[$seat],'Individual HCP decides regardless of human/robot settings');
}

// Known undoubled bridge scores, including games, slams, overtricks and defeats.
foreach([
  ['NS',4,'S',10,'none',420],
  ['NS',3,'NT',10,'NS',630],
  ['EW',4,'H',9,'EW',-100],
  ['EW',5,'C',11,'none',400],
  ['NS',6,'NT',12,'both',1440],
  ['NS',7,'NT',13,'none',1520],
  ['NS',4,'S',8,'none',-100],
] as [$side,$level,$strain,$won,$vulnerability,$expected]){
  $result=scoreGame(['board'=>1,'declaring_side'=>$side,'vulnerability'=>$vulnerability,
    'contract'=>['level'=>$level,'strain'=>$strain,'target'=>$level+6],
    'tricks'=>[$side=>$won,($side==='NS'?'EW':'NS')=>13-$won]]);
  check($result['score']===$expected,'Unexpected declarer score');
  check($result['ns_score']===($side==='NS'?$expected:-$expected),'NS score orientation');
  check($result['ns_score']+$result['ew_score']===0,'Pair scores must sum to zero');
}

// Play all 52 cards through the real trick engine, then restore an older saved board.
$hands=[];foreach(SEATS as $index=>$seat)$hands[$seat]=array_map(fn($rank)=>SUITS[$index].$rank,RANKS);
$game=['board'=>1,'vulnerability'=>'none','hcp'=>array_map('hcp',$hands),'declaring_side'=>'NS','declarer'=>'north','dummy'=>'south',
  'phase'=>'opening_lead','turn'=>'east','hands'=>$hands,'contract'=>['level'=>4,'strain'=>'S','target'=>10],
  'current_trick'=>[],'completed_tricks'=>[],'tricks'=>['NS'=>0,'EW'=>0],'seat_tricks'=>array_fill_keys(SEATS,0)];
for($count=0;$count<52;$count++){
  $seat=$game['turn'];$legal=$game['hands'][$seat];
  if($game['current_trick']){
    $led=$game['current_trick'][0]['card'][0];
    $follow=array_values(array_filter($legal,fn($card)=>$card[0]===$led));
    if($follow)$legal=$follow;
  }
  applyCard($game,$seat,$legal[0]);
}
check($game['phase']==='complete'&&count($game['completed_tricks'])===13,'Board finishes after 13 tricks');
$visibleComplete=visibleGame($game,'north',time());
check(count($visibleComplete['current_trick'])===4,'The completed response retains all four final-trick cards for the review pause');
check(count($visibleComplete['play_record'])===52,'The completed response publishes the full 52-card play record for PBN export');
check($game['seat_tricks']===['north'=>13,'east'=>0,'south'=>0,'west'=>0],'Tricks belong to their winning seat');
check($game['score']['ns_score']===510&&$game['score']['ew_score']===-510,'Finished-board score');
unset($game['seat_tricks']);ensureSeatTricks($game);ensureInitialHands($game);
check(array_sum($game['seat_tricks'])===13&&$game['seat_tricks']['north']===13,'Restore historical seat counts');
foreach(SEATS as $seat)check(count($game['initial_hands'][$seat])===13,'Restore each original hand');
$originalHands=$game['initial_hands'];$originalBoard=$game['board'];$originalDeclarer=$game['declarer'];
replayBoard($game);
check($game['board']===$originalBoard&&$game['declarer']===$originalDeclarer,'Replaying preserves the board number and declarer direction');
check($game['hands']===$originalHands&&$game['phase']==='contract'&&$game['contract']===null,'Replaying restores the exact deal and returns to contract selection');
check($game['tricks']===['NS'=>0,'EW'=>0]&&array_sum($game['seat_tricks'])===0&&$game['score']===null,'Replaying clears all play and scoring state');
echo "MiniBridge PHP regression checks passed.\n";
