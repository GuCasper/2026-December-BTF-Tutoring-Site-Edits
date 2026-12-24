<?php
declare(strict_types=1);
require_once __DIR__.'/minibridge-history.php';
require_once __DIR__.'/minibridge-player-store.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function historyResponse(array $data,int $code=200): never {http_response_code($code);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')historyResponse(['error'=>'GET required.'],405);
foreach(['table','from','to','id','page','range','practice_mode','player_id'] as $key)if(isset($_GET[$key])&&!is_string($_GET[$key]))historyResponse(['error'=>'Invalid query.'],400);
try{
  $viewerPlayer=minibridgeCurrentPlayer();
  if(!$viewerPlayer)historyResponse(['error'=>'Sign in to Bridge Practice.'],401);
  if(($_GET['practice_mode']??'')==='guest')historyResponse(['error'=>'Guest history is disabled.'],403);
  if($viewerPlayer){
    $lock=minibridgeOpenTableLogins($viewerPlayer['code']);minibridgeCheckTableLogin($lock,$viewerPlayer['code'],'TABLE-9',(string)($_GET['player_id']??''),(string)($_SERVER['HTTP_X_MINIBRIDGE_TABLE_TOKEN']??''));minibridgeCloseTableLogins($lock);
    $role=$viewerPlayer['role']??'player';$viewer=in_array($role,['admin','coach'],true)?'*':$viewerPlayer['code'];
  }
  $id=$_GET['id']??'';
  $from=replayHistoryDate($_GET['from']??'');$to=replayHistoryDate($_GET['to']??'');
  $now=new DateTimeImmutable('now',new DateTimeZone('America/Toronto'));
  if(isset($_GET['range'])){
    [$from,$to]=replayHistoryRange($_GET['range'],$now);
  }
  $rows=replayHistoryEntries(__DIR__.'/minibridge-play-records',$_GET['table']??'',$from,$to,$id,$viewer);
  if($id!==''){if(!$rows)historyResponse(['error'=>'Completed record not found.'],404);historyResponse(['pbn'=>$rows[0]['pbn'],'filename'=>$rows[0]['filename']]);}
  $page=max(0,min(100000,(int)($_GET['page']??0)));
  $scope=$viewer==='anonymous'?'anonymous':($viewer==='*'?'all':$viewer);historyResponse(['records'=>array_slice($rows,$page*10,10),'total'=>count($rows),'page'=>$page,'timezone'=>'America/Toronto','scope'=>$scope,'from'=>$from?->format('Y-m-d\TH:i'),'to'=>$to?->format('Y-m-d\TH:i')]);
}catch(MiniBridgeTableLoginException $error){historyResponse(['error'=>$error->getMessage()],$error->getCode());}
catch(InvalidArgumentException $error){historyResponse(['error'=>$error->getMessage()],400);}
catch(Throwable $error){historyResponse(['error'=>'Unable to read play history.'],500);}
