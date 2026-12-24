<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
require_once __DIR__.'/minibridge-player-store.php';
require_once __DIR__.'/minibridge-play-store.php';
try {
    $viewer=minibridgeCurrentPlayer();
    session_write_close();
    if (!$viewer) {http_response_code(403);echo '{"error":"Sign in again to review your mistakes."}';exit;}
    $code=$viewer['code'];
    $boards=[];$missing=0;$dummy=0;
    foreach(minibridgePlayRecordFiles(__DIR__.'/minibridge-play-records') as $file){
        $raw=file_get_contents($file->getPathname());
        if ($raw===false) throw new RuntimeException();
        $t=minibridgeRecordTags($raw);
        if (($t['MiniBridgePhase']??'')!=='complete'||!in_array($code,minibridgeRecordPlayerCodes($t),true)) continue;
        if(isset($t['MiniBridgeClaim'])&&empty($t['MiniBridgeCards']))continue;
        $mine=[];
        foreach(['North','East','South','West'] as $seat){
            if (($t['MiniBridge'.$seat.'PlayerCode']??'')===$code) $mine[]=$seat[0];
        }
        $dec=$t['Declarer']??'';
        $date=str_replace('.','-',$t['Date']??'');
        if(count($mine)!==1 || !preg_match('/^[NESW]$/D',$dec) ||
            !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$date,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])){
            $missing++;continue;
        }
        if(strtr($dec,'NESW','SWNE')===$mine[0]){$dummy++;continue;}
        $boards[]=['claimed'=>isset($t['MiniBridgeClaim']),'day'=>$date,'time'=>substr($t['Time']??'',0,5),'table'=>$t['MiniBridgeTable']??'',
            'board'=>($t['MiniBridgeChampionshipBoard']??'')?:($t['Board']??'?'),
            'contract'=>$t['Contract']??'','deal'=>$t['Deal']??'','dec'=>$dec,'me'=>$mine[0],
            'result'=>$t['Result']??'','seats'=>$t['MiniBridgeSeats']??'','cards'=>$t['MiniBridgeCards']??''];
    }
    usort($boards,fn($a,$b)=>[$b['day'],$b['time']]<=>[$a['day'],$a['time']]);
    echo json_encode(['today'=> (new DateTimeImmutable('now',new DateTimeZone('America/Toronto')))->format('Y-m-d'),
        'boards'=>$boards,'missing'=>$missing,'dummy'=>$dummy],JSON_THROW_ON_ERROR);
} catch(Throwable $e){http_response_code(500);echo '{"error":"Practice records could not be read."}';}
