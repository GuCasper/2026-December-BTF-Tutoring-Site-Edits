<?php
require __DIR__.'/../minibridge-play-store.php';
function verifyArchive($condition,$message){if(!$condition)throw new RuntimeException($message);}
$dir=sys_get_temp_dir().'/minibridge-play-test-'.bin2hex(random_bytes(6));
$state=['room'=>'TABLE-5','seats'=>['north'=>['name'=>'Student','player_code'=>'001']], 'game'=>['board'=>1,'dealer'=>'north','phase'=>'play','vulnerability'=>'none','declarer'=>'north','declaring_side'=>'NS','championship_source'=>['code'=>'010601173'],'best_contract'=>'4S by NS','contract'=>['level'=>1,'strain'=>'NT'],'initial_hands'=>[],'completed_tricks'=>[],'current_trick'=>[['seat'=>'east','card'=>'SA']]]];
saveHumanPlayRecord($state,$dir);$file=$dir.'/TABLE-5/'.$state['game']['archive_filename'];
verifyArchive(is_file($file),'Human play is archived');
verifyArchive(preg_match('/^Table5\d{12}PPPS\.pbn$/',$state['game']['archive_filename']),'Table, timestamp and ESWN initials filename');
verifyArchive(substr($state['game']['archive_filename'],6,12)===(new DateTimeImmutable('now',new DateTimeZone('America/Toronto')))->format('YmdHi'),'Toronto 24-hour timestamp');
$state['game']['current_trick'][]=['seat'=>'south','card'=>'S2'];saveHumanPlayRecord($state,$dir);
verifyArchive(count(glob($dir.'/TABLE-5/*.pbn'))===1,'Same board updates the same file');
verifyArchive(strpos(file_get_contents($file),'SA S2')!==false,'Both plays are preserved');
verifyArchive(strpos(file_get_contents($file),'[MiniBridgePlayerCode "001"]')!==false,'Authenticated Table 5 play records retain the player code');
verifyArchive(strpos(file_get_contents($file),'[MiniBridgeChampionshipBoard "010601173"]')!==false,'Table 5 records retain the championship board code');
verifyArchive(strpos(file_get_contents($file),'[MiniBridgeBestContract "4S by NS"]')!==false,'Table 5 records retain the DDS best contract');
unset($state['game']['archive_filename']);$state['seats']=[];saveHumanPlayRecord($state,$dir);
verifyArchive(count(glob($dir.'/TABLE-5/*.pbn'))===1,'Robot-only tables create no archive');
unlink($file);unlink($dir.'/players/001/TABLE-5/'.$state['game']['archive_path']);rmdir($dir.'/players/001/TABLE-5');rmdir($dir.'/players/001');rmdir($dir.'/players');unlink($dir.'/.htaccess');rmdir($dir.'/TABLE-5');rmdir($dir);
echo "Human play snapshots, Toronto filenames and robot-only exclusion passed.\n";
