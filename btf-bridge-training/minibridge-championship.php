<?php
declare(strict_types=1);

// Stable championship numbers follow the original generator database order.
const CHAMPIONSHIP_NUMBERS = ['2024-wroclaw'=>1,'2025-herning'=>2,'2025-salsomaggiore'=>3,
  '2026-hefei'=>4,'2026-katowice'=>5,'2024-buenos-aires'=>6];

function championshipMetadata(array $record,array $tournaments,?int $boardPosition=null): array {
  $id=$tournaments[$record['t']??-1]['id']??'';
  $championship=CHAMPIONSHIP_NUMBERS[$id]??0;
  $source=(string)($record['s']??'');
  $day=preg_match('/\bDay (\d+)\b/i',$source,$match)?(int)$match[1]:0;
  $round=preg_match('/\b(?:Round|Session|Segment|Final) (\d+)\b/i',$source,$match)?(int)$match[1]:0;
  $sourceBoard=preg_match('/\bBoard (\d+)\b/i',$source,$match)?(int)$match[1]:0;
  // Herning sources omit Day. Its official schedule has four sessions per day:
  // https://db.worldbridge.org/Repository/tourn/herning.25/microSite/Results.htm
  if(!$day&&$id==='2025-herning'&&$round){
    if(str_contains($source,'Qualification'))$day=intdiv($round-1,4)+1;
    elseif(str_contains($source,'Quarter Final'))$day=intdiv($round-1,4)+7;
    elseif(str_contains($source,'Semi Final'))$day=intdiv($round-1,4)+9;
    elseif(str_contains($source,'Final'))$day=intdiv($round-1,4)+11;
  }
  $difficulty=['easy'=>1,'normal'=>2,'hard'=>3][strtolower((string)($record['difficulty']??''))]??0;
  $board=$boardPosition??$sourceBoard;foreach([$championship,$day,$round,$board,$sourceBoard] as $part)if($part<1||$part>99)throw new RuntimeException('Invalid championship source metadata');
  if(!$difficulty)throw new RuntimeException('Invalid championship difficulty');
  return ['code'=>sprintf('%02d%02d%02d%02d%d',$championship,$day,$round,$board,$difficulty),
    'championship'=>$id,'day'=>$day,'round'=>$round,'board'=>$board,'source_board'=>$sourceBoard,'difficulty'=>$difficulty];
}

function championshipIndexedRecords(array $database): array {
  $rows=[];$groups=[];$tournaments=$database['tournaments']??[];
  foreach($database['boards']??[] as $index=>$record){$base=championshipMetadata($record,$tournaments);$rows[$index]=['record'=>$record,'base'=>$base];$groups[$base['championship'].'|'.$base['day'].'|'.$base['round']][]=$index;}
  foreach($groups as $indexes){usort($indexes,fn($a,$b)=>[$rows[$a]['base']['source_board'],$rows[$a]['record']['s']]<=>[$rows[$b]['base']['source_board'],$rows[$b]['record']['s']]);foreach($indexes as $position=>$index)$rows[$index]['metadata']=championshipMetadata($rows[$index]['record'],$tournaments,$position+1);}
  return array_values($rows);
}

function championshipDeal(array $record): array {
  $deal=(string)($record['d']??'');
  if(!preg_match('/^[1-4]/',$deal))throw new RuntimeException('Invalid championship dealer');
  $parts=explode(',',substr($deal,1));
  if(count($parts)!==4)throw new RuntimeException('Invalid championship hands');
  $hands=[];$seen=[];
  foreach(['south','west','north','east'] as $index=>$seat){
    if(!preg_match('/^S([AKQJT2-9]*)H([AKQJT2-9]*)D([AKQJT2-9]*)C([AKQJT2-9]*)$/',$parts[$index],$matches))throw new RuntimeException('Invalid championship cards');
    $hands[$seat]=[];
    foreach(['S','H','D','C'] as $suitIndex=>$suit)foreach(str_split($matches[$suitIndex+1]) as $rank){
      $card=$suit.$rank;if(isset($seen[$card]))throw new RuntimeException('Duplicate championship card');
      $seen[$card]=true;$hands[$seat][]=$card;
    }
    if(count($hands[$seat])!==13)throw new RuntimeException('Incomplete championship hand');
  }
  return ['hands'=>$hands,'dealer'=>['1'=>'south','2'=>'west','3'=>'north','4'=>'east'][$deal[0]],
    'vulnerability'=>['0'=>'none','n'=>'NS','e'=>'EW','b'=>'both'][$record['v']??'0']??'none'];
}

function championshipCatalog(): array {
  static $catalog=null;if($catalog!==null)return $catalog;
  // Read the same JSON payload used by the Championship Board generator, without executing JavaScript.
  $raw=file_get_contents(__DIR__.'/bridge-board-database.js');
  if(!is_string($raw)||!preg_match('/^\s*window\.__bridgeBoardDatabase\s*=\s*(\{.*\})\s*;?\s*$/s',$raw,$match))throw new RuntimeException('Cannot read championship database');
  $database=json_decode($match[1],true,512,JSON_THROW_ON_ERROR);$catalog=['all'=>[],'hard'=>[]];
  foreach(championshipIndexedRecords($database) as $indexed){
    $record=$indexed['record'];$deal=championshipDeal($record);$metadata=$indexed['metadata'];
    // WBF MiniBridge redeals a tied 20:20 partnership HCP total.
    if(hcp($deal['hands']['north'])+hcp($deal['hands']['south'])===20)continue;
    $entry=$deal+['source'=>$metadata,'key'=>hash('sha256',$record['d'])];
    $catalog['all'][]=$entry;if($metadata['difficulty']===3)$catalog['hard'][]=$entry;
  }
  return $catalog;
}

function pickChampionshipDeal(string $room,?string $previousKey=null): array {
  $catalog=championshipCatalog();$pool=$catalog[$room==='TABLE-4'?'hard':'all'];
  if(count($pool)>1&&$previousKey!==null)$pool=array_values(array_filter($pool,fn($deal)=>$deal['key']!==$previousKey));
  if(!$pool)throw new RuntimeException('No eligible championship boards');
  return $pool[random_int(0,count($pool)-1)];
}

function championshipDealByCode(string $code): ?array {
  if(!preg_match('/^0[1-6]\d{6}[1-3]$/D',$code))return null;
  $raw=@file_get_contents(__DIR__.'/bridge-board-database.js');
  if(!is_string($raw)||!preg_match('/^\s*window\.__bridgeBoardDatabase\s*=\s*(\{.*\})\s*;?\s*$/s',$raw,$match))throw new RuntimeException('Cannot read championship database');
  $database=json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
  foreach(championshipIndexedRecords($database) as $indexed){$record=$indexed['record'];$metadata=$indexed['metadata'];
    if($metadata['code']===$code)return championshipDeal($record)+['source'=>$metadata,'key'=>hash('sha256',$record['d'])];
  }
  return null;
}

function championshipCodeSuggestion(string $code): ?string {
  if(!preg_match('/^(0[1-6]\d{6})[1-3]$/D',$code,$match))return null;
  $raw=@file_get_contents(__DIR__.'/bridge-board-database.js');if(!is_string($raw)||!preg_match('/^\s*window\.__bridgeBoardDatabase\s*=\s*(\{.*\})\s*;?\s*$/s',$raw,$json))return null;$database=json_decode($json[1],true);if(!is_array($database))return null;
  foreach(championshipIndexedRecords($database) as $indexed)if(str_starts_with($indexed['metadata']['code'],$match[1]))return $indexed['metadata']['code'];return null;
}
