<?php
declare(strict_types=1);

// Keep the legacy single-owner tag readable while supporting every human at a table.
function minibridgeRecordPlayerCodes(array $tags): array {
  $codes=preg_split('/\s+/',trim((string)($tags['MiniBridgePlayerCodes']??'')))?:[];
  $codes[]=(string)($tags['MiniBridgePlayerCode']??'');
  return array_values(array_unique(array_filter($codes,fn($code)=>preg_match('/^(?:[A-Z0-9_-]{1,20}|Admin)$/D',$code)===1)));
}

function minibridgeRecordTags(string $content): array {
  $tags=[];preg_match_all('/^\[([A-Za-z][A-Za-z0-9_]*)\s+"((?:\\\\.|[^"\\\\])*)"\]\s*$/m',$content,$matches,PREG_SET_ORDER);
  foreach($matches as $match)$tags[$match[1]]=str_replace(['\\"','\\\\'],['"','\\'],$match[2]);
  return $tags;
}

// Per-player copies are excluded so shared boards count once in history and reports.
function minibridgePlayRecordFiles(string $directory): iterable {
  if(!is_dir($directory))return;
  $filter=new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS),fn($file)=>!$file->isLink()&&($file->isDir()? $file->getFilename()!=='players':strtolower($file->getExtension())==='pbn'&&$file->getSize()<=1000000));
  yield from new RecursiveIteratorIterator($filter);
}

function minibridgeWriteRecord(string $filename,string $content): void {
  $folder=dirname($filename);
  if(!is_dir($folder)&&!@mkdir($folder,0750,true)&&!is_dir($folder))throw new RuntimeException('Cannot create player archive directory');
  if(is_file($filename)&&file_get_contents($filename)===$content)return;
  $temporary=$filename.'.'.bin2hex(random_bytes(8)).'.tmp';
  if(@file_put_contents($temporary,$content,LOCK_EX)!==strlen($content)||!@rename($temporary,$filename)){
    @unlink($temporary);throw new RuntimeException('Cannot save play archive');
  }
}

function minibridgeSavePlayerCopies(string $directory,string $relative,string $content): void {
  if(str_contains($relative,'\\')||str_starts_with($relative,'/')||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$relative)||!str_ends_with(strtolower($relative),'.pbn'))throw new RuntimeException('Invalid player archive path');
  foreach(minibridgeRecordPlayerCodes(minibridgeRecordTags($content)) as $code)minibridgeWriteRecord($directory.'/players/'.$code.'/'.$relative,$content);
}

function saveHumanPlayRecord(array &$state,string $directory): void {
  if(empty($state['game']['contract'])||!preg_match('/^TABLE-[1-5]$/D',$state['room']??''))return;
  $humans=array_filter($state['seats']??[],fn($player)=>$player&&empty($player['robot']));
  if(!$humans&&empty($state['game']['archive_filename']))return;
  $g=&$state['game'];
  $zone=new DateTimeZone('America/Toronto');
  if(empty($g['archive_filename'])){
    $date=new DateTimeImmutable('now',$zone);
    $initials='';
    foreach(['east','south','west','north'] as $seat){
      $player=$state['seats'][$seat]??[];
      if(!empty($player['robot'])){$initials.='R';continue;}
      $name=trim((string)($player['name']??''));
      $initial=preg_match('/^[\p{L}\p{N}]/u',$name,$match)?strtoupper($match[0]):'P';
      $initials.=$initial;
    }
    $g['archive_filename']='Table'.substr($state['room'],6).$date->format('YmdHi').$initials.'.pbn';
    $g['archive_date']=$date->format('Y.m.d');
    $g['archive_time']=$date->format('H:i:s P');
    $g['archive_players']=$state['seats'];
  }
  if(!preg_match('/^(?:Table[1-5]\d{12}[\p{L}\p{N}]{4}|\d{20})\.pbn$/uD',$g['archive_filename']))throw new RuntimeException('Invalid play archive filename');
  $folder=$directory.'/'.$state['room'];
  if(!is_dir($folder)&&!@mkdir($folder,0750,true)&&!is_dir($folder))throw new RuntimeException('Cannot create play archive');
  // Keep the requested filename even if another board has the same minute and initials.
  if(empty($g['archive_path'])){
    $relative=$g['archive_filename'];
    if(is_file($folder.'/'.$relative))$relative=bin2hex(random_bytes(8)).'/'.$relative;
    $g['archive_path']=$relative;
  }
  if(!preg_match('/^(?:[a-f0-9]{16}\/)?(?:Table[1-5]\d{12}[\p{L}\p{N}]{4}|\d{20})\.pbn$/uD',$g['archive_path']))throw new RuntimeException('Invalid play archive path');
  $targetDirectory=dirname($folder.'/'.$g['archive_path']);
  if(!is_dir($targetDirectory)&&!@mkdir($targetDirectory,0750,true)&&!is_dir($targetDirectory))throw new RuntimeException('Cannot create play archive directory');
  if(@file_put_contents($directory.'/.htaccess',"Require all denied\n",LOCK_EX)===false)throw new RuntimeException('Cannot protect play archive');
  $letters=['north'=>'N','east'=>'E','south'=>'S','west'=>'W'];$seats=array_keys($letters);
  $tag=fn($value)=>str_replace(["\\",'"',"\r","\n"],["\\\\",'\\"',' ',' '],(string)$value);
  $hand=function(array $cards): string {
    $groups=[];foreach(['S','H','D','C'] as $suit){$ranks=[];foreach($cards as $card)if($card[0]===$suit)$ranks[]=substr($card,1);usort($ranks,fn($a,$b)=>strpos('AKQJT98765432',$a)<=>strpos('AKQJT98765432',$b));$groups[]=implode('',$ranks);}
    return implode('.',$groups);
  };
  $plays=[];foreach($g['completed_tricks']??[] as $trick)foreach($trick as $play)$plays[]=$play;
  foreach($g['current_trick']??[] as $play)$plays[]=$play;
  $deal=[];foreach($seats as $seat)$deal[]=$hand($g['initial_hands'][$seat]??[]);
  $tags=['Event'=>'Bridge the Future MiniBridge','Site'=>'btftutoring.ca','Date'=>$g['archive_date'],'Time'=>$g['archive_time'],'Board'=>$g['board'],'Dealer'=>$letters[$g['dealer']??'north'],'Vulnerable'=>['none'=>'None','both'=>'Both','NS'=>'NS','EW'=>'EW'][$g['vulnerability']??'none'],'Deal'=>'N:'.implode(' ',$deal),'Declarer'=>$letters[$g['declarer']],'Contract'=>$g['contract']['level'].$g['contract']['strain'],'Result'=>$g['phase']==='complete'?$g['tricks'][$g['declaring_side']]:'?','MiniBridgeTable'=>$state['room'],'MiniBridgePhase'=>$g['phase'],'MiniBridgeSeats'=>implode('',array_map(fn($play)=>$letters[$play['seat']],$plays))];
  foreach($seats as $seat)$tags[ucfirst($seat)]=$g['archive_players'][$seat]['name']??ucfirst($seat);
  $trackedPlayer=null;foreach($g['archive_players'] as $player)if($player&&empty($player['robot'])&&!empty($player['player_code'])){$trackedPlayer=$player;break;}
  $tags['MiniBridgePlayerCode']=$trackedPlayer['player_code']??'';
  $codes=[];foreach($g['archive_players'] as $seat=>$player)if($player&&empty($player['robot'])&&!empty($player['player_code'])){$codes[]=$player['player_code'];$tags['MiniBridge'.ucfirst($seat).'PlayerCode']=$player['player_code'];}
  $tags['MiniBridgePlayerCodes']=implode(' ',array_unique($codes));
  $tags['MiniBridgePracticeMode']=$trackedPlayer?'player':'guest';
  $tags['MiniBridgeChampionshipBoard']=$g['championship_source']['code']??'';
  $tags['MiniBridgeBestContract']=$g['best_contract']??'';
  if(isset($g['settled'])){$claim=$g['settled'];$tags['MiniBridgeClaim']=$claim['side'].' '.$claim['amount'].' of '.$claim['remaining'];}
  $tags['MiniBridgeCards']=implode(' ',array_column($plays,'card'));
  $lines=[];foreach($tags as $key=>$value)$lines[]='['.$key.' "'.$tag($value).'"]';
  if($plays){
    $opening=$plays[0]['seat'];$first=array_search($opening,$seats,true);$columns=[];for($i=0;$i<4;$i++)$columns[]=$seats[($first+$i)%4];
    $lines[]='';$lines[]='[Play "'.$letters[$opening].'"]';
    // PBN columns always retain the opening leader's clockwise seat order.
    foreach(array_chunk($plays,4) as $trick){$row=array_fill_keys($columns,'-');foreach($trick as $play)$row[$play['seat']]=$play['card'];$lines[]=implode(' ',$row);}
    $lines[]='*';
  }
  $filename=$folder.'/'.$g['archive_path'];$content=implode("\n",$lines)."\n";
  minibridgeWriteRecord($filename,$content);
  minibridgeSavePlayerCopies($directory,$state['room'].'/'.$g['archive_path'],$content);
}
