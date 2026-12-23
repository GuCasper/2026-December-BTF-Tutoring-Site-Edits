<?php
declare(strict_types=1);
require_once __DIR__.'/../minibridge-history.php';
function ensure(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
$directory=sys_get_temp_dir().'/minibridge-history-test-'.bin2hex(random_bytes(8));mkdir($directory);$files=[];
try{
  $cards=[];foreach(['S','H','D','C'] as $suit)foreach(str_split('AKQJT98765432') as $rank)$cards[]=$suit.$rank;
  foreach([[1,'complete','2026.10.05','13:20:59 -04:00','',''],[2,'complete','2026.10.04','23:59:00 -04:00','',''],[1,'play','2026.10.05','13:21:00 -04:00','',''],[1,'complete','2026.10.05','13:20:59 -04:00','0123456789abcdef/',''],[1,'complete','2026.10.05','13:22:00 -04:00','fedcba9876543210/','001']] as $index=>$fixture){
    [$table,$phase,$date,$time,$sub,$playerCode]=$fixture;$folder=$directory.'/TABLE-'.$table.'/'.$sub;if(!is_dir($folder))mkdir($folder,0700,true);
    $file=$folder.'Table'.$table.'202610051320RRRR.pbn';$files[]=$file;
    // Distinct filename for the live-board fixture.
    if($phase==='play'){$file=$folder.'Table1202610051321RRRR.pbn';$files[count($files)-1]=$file;}
    file_put_contents($file,'[Date "'.$date.'"]' . "\n".'[Time "'.$time.'"]' . "\n".'[MiniBridgePhase "'.$phase.'"]' . "\n".'[MiniBridgePlayerCode "'.$playerCode.'"]' . "\n".'[Board "'.($index+1).'"]' . "\n".'[Contract "1NT"]' . "\n".'[MiniBridgeCards "'.implode(' ',$cards).'"]' . "\n");
  }
  $rows=replayHistoryEntries($directory);ensure(count($rows)===4,'Only completed archives are returned');ensure($rows[1]['time']==='2026-10-05 13:20:59','Toronto time is retained');
  ensure(count(replayHistoryEntries($directory,'1'))===3,'Table filter includes collision subfolders');
  ensure(count(replayHistoryEntries($directory,'',replayHistoryDate('2026-10-05T13:20'),replayHistoryDate('2026-10-05T13:20')))===2,'Date range includes the full final minute');
  ensure(count(replayHistoryEntries($directory,'',null,null,'','anonymous'))===3,'Anonymous viewers see only unowned records');
  ensure(count(replayHistoryEntries($directory,'',null,null,'','001'))===1,'Players see only their own records');
  $record=replayHistoryEntries($directory,'',null,null,$rows[0]['id']);ensure(isset($record[0]['pbn']),'Selected history record loads PBN');ensure(!isset($rows[0]['pbn']),'List does not publish full files');
  $live=hash('sha256','TABLE-1/Table1202610051321RRRR.pbn');ensure(replayHistoryEntries($directory,'',null,null,$live)===[],'Direct lookup also excludes live boards');
  foreach(['../secret','99'] as $bad){try{replayHistoryEntries($directory,$bad);throw new RuntimeException('Invalid table accepted');}catch(InvalidArgumentException $expected){}}
  try{replayHistoryDate('2026-02-30T10:00');throw new RuntimeException('Invalid date accepted');}catch(InvalidArgumentException $expected){}
  try{replayHistoryEntries($directory,'',null,null,'../secret');throw new RuntimeException('Traversal accepted');}catch(InvalidArgumentException $expected){}
  foreach([3,4,5] as $table){
    $folder=$table===4?$directory.'/Table4':$directory;if(!is_dir($folder))mkdir($folder);
    $file=$folder.'/Table'.$table.'202610051300RRRR.pbn';$files[]=$file;
    file_put_contents($file,'[MiniBridgeTable "TABLE-'.$table.'"]' . "\n".'[Result "8"]' . "\n".'[Deal "N:..."]' . "\n".'[Play "E"]' . "\n".implode(' ',$cards)."\n*\n");
    $legacy=replayHistoryEntries($directory,(string)$table);ensure(count($legacy)===1,'Legacy files for Table '.$table.' are discoverable');ensure($legacy[0]['time']==='2026-10-05 13:00:00','Legacy filename provides Toronto time');
  }
  $now=new DateTimeImmutable('2026-10-05T02:00:00+00:00');
  [$today]=replayHistoryRange('today',$now);ensure($today->format('Y-m-d H:i')==='2026-10-04 00:00','Today uses Toronto, not UTC or browser timezone');
  [$week]=replayHistoryRange('week',$now);ensure($week->format('Y-m-d H:i')==='2026-09-28 00:00','Week starts Monday in Toronto');
  echo "History: all five tables, legacy layouts, completed-only lookup, time filters and Toronto today/week passed.\n";
}finally{foreach($files as $file)if(is_file($file))unlink($file);foreach(['0123456789abcdef','fedcba9876543210'] as $sub)if(is_dir($directory.'/TABLE-1/'.$sub))rmdir($directory.'/TABLE-1/'.$sub);foreach([1,2] as $table)if(is_dir($directory.'/TABLE-'.$table))rmdir($directory.'/TABLE-'.$table);if(is_dir($directory.'/Table4'))rmdir($directory.'/Table4');rmdir($directory);}
