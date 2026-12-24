<?php
declare(strict_types=1);
require_once __DIR__.'/minibridge-play-store.php';

function replayHistoryDate(string $value): ?DateTimeImmutable {
  if($value==='')return null;
  $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new DateTimeZone('America/Toronto'));
  if(!$date||$date->format('Y-m-d\TH:i')!==$value)throw new InvalidArgumentException('Invalid Toronto date/time.');
  return $date;
}

// Only completed boards may be published. Live archives stay private.
function replayHistoryRange(string $range,DateTimeImmutable $now): array {
  if(!in_array($range,['today','week'],true))throw new InvalidArgumentException('Invalid quick time range.');
  $now=$now->setTimezone(new DateTimeZone('America/Toronto'));$from=$now->setTime(0,0);
  if($range==='week')$from=$from->modify('-'.((int)$now->format('N')-1).' days');
  return [$from,$now];
}

function replayHistoryEntries(string $directory,string $table='',?DateTimeImmutable $from=null,?DateTimeImmutable $to=null,string $id='',string $viewer='*'): array {
  if($table!==''&&!preg_match('/^[1-5]$/D',$table))throw new InvalidArgumentException('Invalid table.');
  if($id!==''&&!preg_match('/^[a-f0-9]{64}$/D',$id))throw new InvalidArgumentException('Invalid record.');
  if($from&&$to&&$from>$to)throw new InvalidArgumentException('Start time must precede end time.');
  $root=realpath($directory);if($root===false)return [];
  $rows=[];$zone=new DateTimeZone('America/Toronto');
  {
    // Older uploads may use Table1 folders or put PBN files directly in the archive root.
    $iterator=minibridgePlayRecordFiles($root);
    foreach($iterator as $file){
      if($file->isLink()||!$file->isFile()||strtolower($file->getExtension())!=='pbn'||$file->getSize()>1000000)continue;
      $relative=str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));$key=hash('sha256',$relative);
      if($id!==''&&$key!==$id)continue;
      $text=file_get_contents($file->getPathname());if($text===false)continue;
      $tags=[];preg_match_all('/^\[([A-Za-z][A-Za-z0-9_]*)\s+"((?:\\\\.|[^"\\\\])*)"\]\s*$/m',$text,$matches,PREG_SET_ORDER);
      foreach($matches as $match)$tags[$match[1]]=str_replace(['\\"','\\\\'],['"','\\'],$match[2]);
      $recordPlayers=minibridgeRecordPlayerCodes($tags);
      if(($viewer==='anonymous'&&$recordPlayers)||($viewer!=='*'&&$viewer!=='anonymous'&&!in_array($viewer,$recordPlayers,true)))continue;
      $source=$tags['MiniBridgeTable']??'';
      if(!preg_match('/^TABLE-?([1-5])$/iD',$source,$tableMatch)&&!preg_match('/^Table([1-5])\d{12}/i',$file->getFilename(),$tableMatch)&&!preg_match('/^TABLE-?([1-5])\//i',$relative,$tableMatch))continue;
      $number=(int)$tableMatch[1];if($table!==''&&(int)$table!==$number)continue;
      $phase=$tags['MiniBridgePhase']??'';
      if($phase!==''&&$phase!=='complete')continue;
      $playText=$tags['MiniBridgeCards']??'';
      $claimed=isset($tags['MiniBridgeClaim'])&&$phase==='complete'&&is_numeric($tags['Result']??null);if(!$claimed&&$playText===''){if(!preg_match('/^\[Play\s+"[NESW]"\]\s*\R([\s\S]*?)(?:^\s*\*\s*$|\z)/m',$text,$playMatch))continue;$playText=$playMatch[1];}
      preg_match_all('/\b[SHDC][2-9TJQKA]\b/',$playText,$played);if((!$claimed&&count($played[0])!==52)||count($played[0])>52||count(array_unique($played[0]))!==count($played[0]))continue;
      // A legacy file without Phase must prove completion with a final numeric Result.
      if($phase===''&&!preg_match('/^(?:[0-9]|1[0-3])$/D',$tags['Result']??''))continue;
      $date=DateTimeImmutable::createFromFormat('!Y.m.d H:i:s P',($tags['Date']??'').' '.($tags['Time']??''));
      if(!$date&&preg_match('/^Table[1-5](\d{12})/i',$file->getFilename(),$timeMatch))$date=DateTimeImmutable::createFromFormat('!YmdHi',$timeMatch[1],$zone);
      if(!$date&&isset($tags['Date']))$date=DateTimeImmutable::createFromFormat('!Y.m.d H:i:s',$tags['Date'].' '.substr($tags['Time']??'00:00:00',0,8),$zone);
      if(!$date)continue;$date=$date->setTimezone($zone);
      if(($from&&$date<$from)||($to&&$date>=$to->modify('+1 minute')))continue;
      $entry=['id'=>$key,'filename'=>$file->getFilename(),'table'=>$number,'time'=>$date->format('Y-m-d H:i:s'),'timestamp'=>$date->getTimestamp(),'board'=>$tags['Board']??'','contract'=>$tags['Contract']??''];
      if($id!==''){$entry['pbn']=$text;return [$entry];}
      $rows[]=$entry;
    }
  }
  usort($rows,fn($a,$b)=>$b['timestamp']<=>$a['timestamp']?:strcmp($a['id'],$b['id']));
  return $rows;
}
