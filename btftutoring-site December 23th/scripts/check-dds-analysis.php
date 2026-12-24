<?php
declare(strict_types=1);
$config=require __DIR__.'/../minibridge-config.php';
$hands=[];foreach(['north'=>'S','east'=>'H','south'=>'D','west'=>'C'] as $seat=>$suit)$hands[$seat]=array_map(fn($rank)=>$suit.$rank,str_split('AKQJT98765432'));
foreach(['/solve','/analyze'] as $route){
  $url=preg_replace('~/solve/?$~',$route,$config['dds_url']);
  $payload=json_encode(['action'=>'analyze','hands'=>$hands,'dealer'=>'north','vulnerability'=>'none','board'=>1]);
  $context=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nAuthorization: Bearer ".$config['dds_token'],'content'=>$payload,'timeout'=>40,'ignore_errors'=>true]]);
  $raw=@file_get_contents($url,false,$context);$data=is_string($raw)?json_decode($raw,true):null;
  echo $route.' '.($http_response_header[0]??'Connection failed').' '.json_encode(['analysis'=>isset($data['analysis']),'error'=>$data['error']??null])."\n";
}
