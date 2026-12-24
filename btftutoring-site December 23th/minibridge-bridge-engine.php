<?php
declare(strict_types=1);
/**
 * PHP adaptation of BasicCardPlayer from kduffie/bridge-engine.
 * Copyright (c) 2022 Kingston Duffie. Distributed under the MIT License.
 * Original source and complete license: vendor/bridge-engine/.
 * Revision: aa942930747ab4fda008af492e8b6f61f6e08fd1.
 * Adapter changes: legal-card filtering, numeric bridge rank order and actual dummy seat.
 */
function bridgeEngineRank(string $card): int { return (int)strpos('23456789TJQKA',$card[1]); }
function bridgeEngineLowest(array $cards,?string $exclude=null): ?string {
  $cards=array_values(array_filter($cards,fn($card)=>$card[0]!==$exclude));
  usort($cards,fn($a,$b)=>(bridgeEngineRank($a)<=>bridgeEngineRank($b))?:(strpos('CDHS',$a[0])<=>strpos('CDHS',$b[0])));
  return $cards[0]??null;
}
function bridgeEngineSuit(array $cards,string $suit): array {
  $cards=array_values(array_filter($cards,fn($card)=>$card[0]===$suit));
  usort($cards,fn($a,$b)=>bridgeEngineRank($a)<=>bridgeEngineRank($b));return $cards;
}
function bridgeEngineBetter(string $card,string $other,string $trump): bool {
  return $card[0]===$other[0]?bridgeEngineRank($card)>bridgeEngineRank($other):$card[0]===$trump;
}
function bridgeEngineCover(array $cards,string $other): ?string {
  foreach($cards as $card)if(bridgeEngineRank($card)>bridgeEngineRank($other))return $card;return null;
}
/** Only the playing hand and public trick are accepted, never the full game/deal. */
function bridgeEngineCard(array $hand,array $trick,string $trump,string $seat,?int $leadIndex=null): string {
  if(!$hand||count($trick)>3)throw new InvalidArgumentException('Invalid bridge-engine position');
  $lead=$trick[0]['card'][0]??null;
  $following=$lead?bridgeEngineSuit($hand,$lead):[];
  // Keep the upstream fourth-hand policy inside the follow-suit constraint.
  $cards=$following?:$hand;
  $discard=fn()=>bridgeEngineLowest($cards,$trump)??bridgeEngineLowest($cards);
  if(!$trick){
    $suits=[];foreach(str_split('CDHS') as $suit)if(bridgeEngineSuit($cards,$suit))$suits[]=$suit;
    $index=$leadIndex??random_int(0,count($suits)-1);
    if($index<0||$index>=count($suits))throw new InvalidArgumentException('Invalid lead suit choice');
    return bridgeEngineSuit($cards,$suits[$index])[0];
  }
  if(count($trick)===1)return $following[0]??$discard();
  $best=$trick[0];foreach(array_slice($trick,1) as $play)if(bridgeEngineBetter($play['card'],$best['card'],$trump))$best=$play;
  $partner=['north'=>'south','east'=>'west','south'=>'north','west'=>'east'][$seat]??null;
  if($best['seat']===$partner)return $following[0]??$discard();
  $trumps=bridgeEngineSuit($cards,$trump);
  if(count($trick)===2){
    if($following){$highest=$following[count($following)-1];return bridgeEngineBetter($highest,$best['card'],$trump)?$highest:$following[0];}
    if($best['card'][0]===$trump){$cover=bridgeEngineCover($trumps,$best['card']);if($cover)return $cover;}
    elseif($trump!=='NT'&&$trumps)return $trumps[0];
    return $discard();
  }
  // Fourth hand: take the trick economically, or discard without breaking follow-suit.
  if($best['card'][0]===$lead){
    $cover=bridgeEngineCover($following,$best['card']);if($cover)return $cover;
    if($trump!=='NT'&&$trumps)return $trumps[0];
  }elseif($trump!=='NT'&&!$following&&$trumps)return $trumps[0];
  return $discard();
}
