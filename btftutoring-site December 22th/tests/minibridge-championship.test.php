<?php
declare(strict_types=1);
require_once __DIR__.'/../minibridge-chat-store.php';
require_once __DIR__.'/../minibridge-championship.php';
$source=file_get_contents(__DIR__.'/../minibridge-room-api.php');
$boundary=strpos($source,"\n\$room=strtoupper");
eval(substr($source,5,$boundary-5));
function verify(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
$raw=file_get_contents(__DIR__.'/../bridge-board-database.js');
preg_match('/=\s*(\{.*\})\s*;?\s*$/s',$raw,$match);
$database=json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
$records=[];$levels=[];$codesBySource=[];
foreach(championshipIndexedRecords($database) as $indexed){$record=$indexed['record'];$meta=$indexed['metadata'];
  $records[hash('sha256',$record['d'])]=$indexed;$codesBySource[$record['s']]=$meta['code'];
  verify((bool)preg_match('/^0[1-6]\d{6}[1-3]$/',$meta['code']),'Every generator board has a complete nine-digit source code');
  $levels[$meta['difficulty']]=true;
}
verify(count($levels)===3,'All three existing generator difficulty levels are preserved');
verify(($codesBySource['2024 Wroc Day 1 U21 Teams Round 1, Board 21']??'')==='010101011','The first deal in Wroclaw day 1 round 1 is board position 01 with its fixed Easy level');
foreach(['Qualification Round 23'=>6,'Quarter Final Segment 8'=>8,'Semi Final Segment 5'=>10,'Final 8'=>12] as $session=>$day){
  $meta=championshipMetadata(['t'=>1,'s'=>'2025 Hern '.$session.', Board 1','difficulty'=>'Normal'],$database['tournaments']);
  verify($meta['day']===$day&&$meta['difficulty']===2,'Herning stage boundaries use official competition days');
}
$catalog=championshipCatalog();
verify(count($catalog['all'])===3027&&count($catalog['hard'])===912,'All eligible database boards survive selection; only 20:20 deals are excluded');
foreach(['TABLE-3','TABLE-4'] as $room){
  $state=['room'=>$room,'game'=>null];$seen=[];$sampledLevels=[];$previous=null;
  for($i=0;$i<150;$i++){
    newDeal($state);$game=$state['game'];$key=$game['championship_key'];$indexed=$records[$key];$record=$indexed['record'];
    verify($key!==$previous,'Consecutive boards never repeat');$previous=$key;$seen[$key]=true;
    $deal=championshipDeal($record);$meta=$indexed['metadata'];$sampledLevels[$meta['difficulty']]=true;
    foreach(SEATS as $seat){$actual=$game['hands'][$seat];$expected=$deal['hands'][$seat];sort($actual);sort($expected);verify($actual===$expected,'Original championship cards remain in their original seats');}
    verify($game['board']===$i+1&&$game['dealer']===$deal['dealer']&&$game['vulnerability']===$deal['vulnerability'],'Practice numbering increments while original dealer and vulnerability remain intact');
    verify($game['hcp']['north']+$game['hcp']['south']!==20,'Tied MiniBridge deals are skipped');
    verify($game['declarer']===chooseDeclarer($game['hcp'],$deal['dealer']),'HCP declarer selection uses the original dealer for ties');
    foreach([null,'north','east','south','west'] as $viewer){
      $public=visibleGame($game,$viewer,time());
      verify($public['board_code']===$meta['code'],'All seated players and spectators receive the same board code');
      verify(!isset($public['championship_key'],$public['championship_source']),'Public games only expose the requested digits');
    }
    if($room==='TABLE-4')verify($meta['difficulty']===3,'Table 4 only selects highest-level boards');
  }
  verify(count($seen)>100,'Board selection varies across a broad random sample');
  if($room==='TABLE-3')verify(count($sampledLevels)===3,'Table 3 samples every difficulty level');
}
foreach(['TABLE-1','TABLE-2'] as $room){$state=['room'=>$room,'game'=>null];newDeal($state);verify(visibleGame($state['game'],'south',time())['board_code']===null,'Ordinary random tables do not acquire championship codes');}
echo "Championship database selection, original deals/dealer/vulnerability, WBF ties, nine-digit codes, hardest-only Table 4, random Table 3 and unchanged Tables 1/2 passed.\n";
