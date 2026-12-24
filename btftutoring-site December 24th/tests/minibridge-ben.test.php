<?php
declare(strict_types=1);
require_once __DIR__.'/minibridge-room.test.php';

$hands=[];foreach(SEATS as $index=>$seat)$hands[$seat]=array_map(fn($rank)=>SUITS[$index].$rank,RANKS);
$g=['phase'=>'opening_lead','declarer'=>'north','dummy'=>'south','dealer'=>'west','vulnerability'=>'NS','contract'=>['level'=>3,'strain'=>'NT'],
  'hands'=>$hands,'initial_hands'=>$hands,'completed_tricks'=>[],'current_trick'=>[]];
$opening=benRequest($g,'east',$hands['east']);
check($opening['action']==='lead'&&!isset($opening['dummy'])&&!isset($opening['hands']),'Opening requests never send dummy or all four hands');
check($opening['hand']===benPbnHand($hands['east'])&&$opening['seat']==='E','Opening requests send only the leader original hand');
check($opening['ctx']==='--3N------'&&$opening['dealer']==='W','Contract context handles a declarer different from dealer and encodes NT as N');
foreach(SEATS as $dealer)foreach(SEATS as $declarer){
  $sample=$g;$sample['dealer']=$dealer;$sample['declarer']=$declarer;$sample['dummy']=opposite($declarer);$leader=nextSeat($declarer);
  $req=benRequest($sample,$leader,$hands[$leader]);$bids=str_split($req['ctx'],2);$bidIndex=array_search('3N',$bids,true);
  check(SEATS[(array_search($dealer,SEATS,true)+$bidIndex)%4]===$declarer,'All dealer/declarer rotations preserve contract ownership');
}

$g['phase']='play';$g['current_trick']=[['seat'=>'east','card'=>'H2']];
$g['hands']['east']=array_values(array_diff($hands['east'],['H2']));
$dummy=benRequest($g,'south',$hands['south']);
check($dummy['seat']==='N'&&$dummy['turn']==='S','Declarer controls requests when playing from dummy');
check($dummy['hand']===benPbnHand($hands['north'])&&$dummy['dummy']===benPbnHand($hands['south']),'BEN receives original declarer and public dummy hands');
$changed=$g;$changed['initial_hands']['east']=array_reverse($hands['west']);$changed['initial_hands']['west']=array_reverse($hands['east']);
check(benRequest($changed,'south',$hands['south'])===$dummy,'Changing both hidden defender hands does not change the BEN observation');
$accepted=benRobotCard($g,'south',$hands['south'],fn($request)=>['engine'=>'ben','card'=>'D2']);
check($accepted==='D2','A legal BEN response is used');
foreach([['engine'=>'ben','card'=>'SA'],['engine'=>'dds','card'=>'D2'],['error'=>'unavailable'],null] as $reply)
  check(benRobotCard($g,'south',$hands['south'],fn($request)=>$reply)===null,'Invalid cards or a wrong/unavailable engine cannot enter play');
check(benRobotCard($g,'south',$hands['south'],function($request){throw new RuntimeException('timeout');})===null,'A service exception permits local fallback');

$g['completed_tricks']=[[['seat'=>'east','card'=>'H2'],['seat'=>'south','card'=>'D2'],['seat'=>'west','card'=>'C2'],['seat'=>'north','card'=>'S2']]];
$g['current_trick']=[['seat'=>'east','card'=>'H3']];
$history=benRequest($g,'south',array_values(array_diff($hands['south'],['D2'])));
check($history['played']==='H2D2C2S2H3'&&strlen($history['hand'])===16&&strlen($history['dummy'])===16,'BEN receives chronological play plus all 13 original cards per visible hand');

$fallback=$g;$fallback['current_trick']=[['seat'=>'north','card'=>'H9'],['seat'=>'east','card'=>'HA']];
check(benFallbackCard($fallback,'west',['HK','H2'])==='H2','Intermediate fallback preserves a high card when partner is winning');
$fallback['current_trick']=[['seat'=>'north','card'=>'H9']];
check(benFallbackCard($fallback,'east',['HA','HT','H2'])==='HT','Intermediate fallback uses the cheapest card that beats an opponent');
$fallback['contract']['strain']='S';$fallback['current_trick']=[['seat'=>'north','card'=>'HA']];
check(benFallbackCard($fallback,'east',['SA','S2','C2'])==='S2','Intermediate fallback uses a small winning trump when void');
echo "BEN observation, original-hand replay, legal-card validation, hidden-hand isolation and fallback checks passed.\n";
