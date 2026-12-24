<?php
declare(strict_types=1);

function benConfig(): array {
  $settings=['url'=>(string)(getenv('MINIBRIDGE_BEN_URL')?:''),'token'=>(string)(getenv('MINIBRIDGE_BEN_TOKEN')?:''),'timeout_ms'=>5000];
  $file=__DIR__.'/minibridge-ben-config.php';
  if(is_file($file)){$saved=require $file;if(is_array($saved))$settings=array_replace($settings,$saved);}
  $settings['timeout_ms']=max(500,min(10000,(int)$settings['timeout_ms']));
  return $settings;
}
function benIsConfigured(): bool {
  $settings=benConfig();
  return filter_var($settings['url'],FILTER_VALIDATE_URL)!==false&&strtolower((string)parse_url($settings['url'],PHP_URL_SCHEME))==='https'&&$settings['token']!=='';
}
function benPbnHand(array $cards): string {
  $ranks='AKQJT98765432';$parts=[];
  foreach(['S','H','D','C'] as $suit){$part=array_values(array_filter($cards,fn($card)=>$card[0]===$suit));usort($part,fn($a,$b)=>strpos($ranks,$a[1])<=>strpos($ranks,$b[1]));$parts[]=implode('',array_map(fn($card)=>$card[1],$part));}
  return implode('.',$parts);
}
function benRequest(array $g,string $from,array $legal): array {
  $controller=$from===$g['dummy']?$g['declarer']:$from;
  $initial=$g['initial_hands']??[];
  // BEN replays the history against ORIGINAL hands, not the remaining cards.
  if(count($initial[$controller]??[])!==13)throw new RuntimeException('Original robot hand unavailable');
  $dealer=$g['dealer']??'north';$offset=(array_search($g['declarer'],SEATS,true)-array_search($dealer,SEATS,true)+4)%4;
  $contract=$g['contract']['level'].($g['contract']['strain']==='NT'?'N':$g['contract']['strain']);
  $played=[];foreach($g['completed_tricks']??[] as $trick)foreach($trick as $play)$played[]=$play['card'];
  foreach($g['current_trick']??[] as $play)$played[]=$play['card'];
  $opening=$g['phase']==='opening_lead';
  $request=['action'=>$opening?'lead':'play','hand'=>benPbnHand($initial[$controller]),'seat'=>strtoupper($controller[0]),'turn'=>strtoupper($from[0]),'declarer'=>strtoupper($g['declarer'][0]),'contract'=>$contract,'dealer'=>strtoupper($dealer[0]),'vul'=>$g['vulnerability']??'none','ctx'=>str_repeat('--',$offset).$contract.'------','played'=>implode('',$played),'legal_cards'=>array_values($legal),'minibridge'=>true];
  if(!$opening){
    if(count($initial[$g['dummy']]??[])!==13)throw new RuntimeException('Original dummy hand unavailable');
    $request['dummy']=benPbnHand($initial[$g['dummy']]);
  }
  return $request;
}
function benHttpRequest(array $settings,array $payload): ?array {
  if(!filter_var($settings['url'],FILTER_VALIDATE_URL)||strtolower((string)parse_url($settings['url'],PHP_URL_SCHEME))!=='https'||$settings['token']==='')return null;
  $body=json_encode($payload);if($body===false)return null;
  $headers=['Content-Type: application/json','Accept: application/json','Authorization: Bearer '.$settings['token']];$status=0;$raw=false;
  if(function_exists('curl_init')){
    $curl=curl_init($settings['url']);if($curl===false)return null;
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT_MS=>min(1000,$settings['timeout_ms']),CURLOPT_TIMEOUT_MS=>$settings['timeout_ms'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $raw=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
  }else{
    $context=stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",$headers),'content'=>$body,'timeout'=>$settings['timeout_ms']/1000,'ignore_errors'=>true,'follow_location'=>0]]);
    $raw=@file_get_contents($settings['url'],false,$context);
    $responseHeaders=function_exists('http_get_last_response_headers')?http_get_last_response_headers():($http_response_header??[]);
    if(isset($responseHeaders[0])&&preg_match('/\s(\d{3})\s/',$responseHeaders[0],$match))$status=(int)$match[1];
  }
  if($status!==200||!is_string($raw)||strlen($raw)>4096)return null;
  $data=json_decode($raw,true);return is_array($data)?$data:null;
}
function benRobotCard(array $g,string $from,array $legal,?callable $transport=null): ?string {
  try{
    $payload=benRequest($g,$from,$legal);
    $reply=$transport?$transport($payload):benHttpRequest(benConfig(),$payload);
    if(!is_array($reply)||($reply['engine']??'')!=='ben')return null;
    $card=strtoupper((string)($reply['card']??''));return in_array($card,$legal,true)?$card:null;
  }catch(Throwable $error){return null;}
}

// Local fallback uses only the playing hand and public trick; it never solves all four hands.
function benFallbackCard(array $g,string $from,array $legal): string {
  $rank=fn($card)=>strpos('23456789TJQKA',$card[1]);
  usort($legal,fn($a,$b)=>$rank($a)<=>$rank($b)?:strcmp($a,$b));
  $trick=$g['current_trick']??[];$trump=$g['contract']['strain'];
  if(!$trick){
    $suits=[];foreach($legal as $card)$suits[$card[0]][]=$card;
    uasort($suits,fn($a,$b)=>count($b)<=>count($a));
    $longest=reset($suits);$honors=array_values(array_filter($longest,fn($card)=>$rank($card)>=9));
    if(count($honors)>=2&&$rank(end($honors))-$rank($honors[count($honors)-2])===1)return end($honors);
    return $longest[0];
  }
  $winner=trickWinner($trick,$trump);
  if(partnership($winner)===partnership($from))return $legal[0];
  $winners=array_values(array_filter($legal,function($card)use($trick,$from,$trump){$trial=$trick;$trial[]=['seat'=>$from,'card'=>$card];return trickWinner($trial,$trump)===$from;}));
  if($winners){
    // Prefer a cheap non-trump winner when following suit; otherwise the smallest winning trump.
    usort($winners,fn($a,$b)=>(($a[0]===$trump?1:0)<=>($b[0]===$trump?1:0))?:($rank($a)<=>$rank($b)));
    return $winners[0];
  }
  $discards=array_values(array_filter($legal,fn($card)=>$card[0]!==$trump));return $discards[0]??$legal[0];
}
