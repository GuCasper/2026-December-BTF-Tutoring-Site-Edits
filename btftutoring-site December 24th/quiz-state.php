<?php
declare(strict_types=1);
require_once __DIR__.'/minibridge-player-store.php';
require_once __DIR__.'/minibridge-play-store.php';
require_once __DIR__.'/quiz-boards.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
function quizReply(array $data,int $status=200): never {
    http_response_code($status);
    echo json_encode($data,JSON_THROW_ON_ERROR);
    exit;
}
function quizSelect(array $all,array $memory,string $day): array {
    $counts=array_count_values(array_column($all,'category'));
    $queue=[];$cooling=[];
    foreach($all as $key=>$q){
        $prev=$memory[$key]??[];
        $due=$prev['due']??'';
        if($due>$day){$cooling[$q['deal']]=true;continue;}
        $queue[$key]=[$due?:'9999-12-31',isset($prev['seen'])?1:0,-$counts[$q['category']],$prev['seen']??'',-$q['loss'],hash('sha256',$day.$key)];
    }
    asort($queue);
    $chosen=[];$used=[];
    foreach($queue as $key=>$order){
        $q=$all[$key];
        if(isset($used[$q['deal']])||($order[0]==='9999-12-31'&&isset($cooling[$q['deal']])))continue;
        $used[$q['deal']]=true;
        $chosen[]=$q+['key'=>$key];
        if(count($chosen)===5)break;
    }
    return $chosen;
}
// DDS runs in the same browser worker as the profile analysis. Accept only
// positions belonging to the signed-in account and cards legal at that turn.
function quizCandidate(array $b,array $x): ?array {
    $i=$x['i']??null;
    if(!is_int($i)||$i<0||$i>47||!isset($b['seats'][$i]))return null;
    $seat=$b['seats'][$i];$dummy=strtr($b['dec'],'NESW','SWNE');
    if(($seat===$dummy?$b['dec']:$seat)!==$b['me'])return null;
    $played=explode(' ',$b['cards']);$prev=array_slice($played,0,$i);
    $suits=explode('.',explode(' ',substr($b['deal'],2))[strpos('NESW',$seat)]??'');
    $legal=[];
    foreach($suits as $j=>$group)foreach(str_split($group) as $r){
        $c='SHDC'[$j].$r;if(!in_array($c,$prev,true))$legal[]=$c;
    }
    $led=$i%4?$played[$i-$i%4][0]:null;
    $follow=array_filter($legal,fn($c)=>$c[0]===$led);
    if($follow)$legal=$follow;
    $scores=$x['scores']??null;
    if(!is_array($scores)||count($legal)<2||count($scores)!==count($legal))return null;
    foreach($legal as $c)if(!is_int($scores[$c]??null)||$scores[$c]<0||$scores[$c]>13-intdiv($i,4))return null;
    $loss=max($scores)-($scores[$played[$i]??'']??14);
    if($loss<2)return null;
    $type=$i===0?'Opening lead':(!$led?'Later lead':($follow?'Following suit':($played[$i][0]===substr($b['contract'],1)?'Ruff':'Discard')));
    $category=($b['me']===$b['dec']?'Declarer':'Defence').' · '.$type;
    $deal=hash('sha256',$b['deal']);
    $key=hash('sha256',json_encode([$deal,$b['dec'],$b['contract'],$prev,$seat]));
    return compact('key','deal','category','i','scores','loss')+['id'=>$b['id']];
}
function quizPool(string $code,array $memory,?array $daily,string $day): array {
    [$boards]=quizBoards($code);
    $want=[];
    foreach(($daily['questions']??[]) as $q)$want[$q['id']]=true;
    if(!$daily)foreach($memory as $entry){
        if(!empty($entry['id'])&&!empty($entry['due'])&&$entry['due']<=$day)$want[$entry['id']]=true;
    }
    $pool=[];
    foreach($boards as $k=>$board){
        if((!$daily&&$k<30)||isset($want[$board['id']]))$pool[$board['id']]=$board;
    }
    return $pool;
}
function quizWeek(array $history): array {
    $stats=[];
    foreach($history as $rows)foreach($rows as $row){
        $type=$row['type'];$stats[$type]??=['total'=>0,'miss'=>0];
        $stats[$type]['total']++;
        if(!$row['correct'])$stats[$type]['miss']++;
    }
    return $stats;
}
try{
    $player=minibridgeCurrentPlayer();session_write_close();
    if(!$player)quizReply(['error'=>'Sign in to take your quiz.'],401);
    $code=$player['code'];
    $now=new DateTimeImmutable('now',new DateTimeZone('America/Toronto'));
    $day=$now->format('Y-m-d');
    $method=$_SERVER['REQUEST_METHOD'];
    if($method!=='GET'&&($method!=='POST'||($_SERVER['HTTP_X_BTF_QUIZ']??'')!=='1'||($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site'))quizReply(['error'=>'Reopen your quiz.'],403);
    $input=$method==='POST'?json_decode(file_get_contents('php://input'),true):[];
    if($method==='POST'&&($input['day']??null)!==$day)quizReply(['error'=>'A new day has started. Reload the quiz.'],409);
    $path=minibridgePlayerDirectory().'/quiz-'.hash('sha256',$code).'.json';
    $lock=fopen($path.'.lock','c');
    if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException();
    $state=is_file($path)?json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR):[];
    $daily=($state['daily']['day']??'')===$day?$state['daily']:null;
    $memory=$state['memory']??[];
    $action=$input['action']??'';
    $weekStart=$now->modify('-6 days')->format('Y-m-d');
    $history=array_filter($state['history']??[],fn($k)=>$k>=$weekStart,ARRAY_FILTER_USE_KEY);
    // Older sessions stored the score but no summary or source for scheduled reviews.
    $last=$state['daily']??null;
    if($last)foreach($last['answers'] as $j=>$a){
        $q=$last['questions'][$j];
        if(isset($memory[$q['key']]))$memory[$q['key']]['id']=$q['id'];
        if($last['day']>=$weekStart)$history[$last['day']][$j]=['type'=>$q['category'],'correct'=>$a['correct']];
    }
    if($method==='GET'){
        $boards=array_values(quizPool($code,$memory,$daily,$day));
        $weekly=quizWeek($history);
        quizReply(compact('day','daily','boards','weekly'));
    }
    if($action==='start'&&!$daily){
        $records=quizPool($code,$memory,null,$day);$all=[];
        foreach(($input['list']??[]) as $x){
            $b=$records[$x['id']??'']??null;
            if(!$b||!($q=quizCandidate($b,$x)))continue;
            if(!isset($all[$q['key']])||!empty($memory[$q['key']]['due']))$all[$q['key']]=$q;
        }
        $questions=quizSelect($all,$memory,$day);
        if(!$questions)quizReply(['day'=>$day,'daily'=>null]);
        $daily=['day'=>$day,'questions'=>$questions,'answers'=>[]];
    }elseif($action==='answer'){
        $n=count($daily['answers']??[]);
        $q=$daily['questions'][$n]??null;$card=$input['card']??'';
        if(!$q||$q['key']!==($input['key']??null)||!isset($q['scores'][$card]))quizReply(['error'=>'This question has changed. Reload to continue.'],409);
        $correct=$q['scores'][$card]===max($q['scores']);
        $gap=max($q['scores'])-$q['scores'][$card];
        $credit=$correct?1:($gap<$q['loss']?0.5:0);
        $daily['answers'][]=compact('card','correct','credit');
        $history[$day][$n]=['type'=>$q['category'],'correct'=>$correct];
        $memory[$q['key']]=['id'=>$q['id'],'seen'=>$day,'due'=>$correct?'':$now->modify('+2 days')->format('Y-m-d')];
    }elseif($action!=='start')quizReply(['error'=>'Unknown request.'],400);
    minibridgeWriteRecord($path,json_encode(compact('daily','memory','history'),JSON_THROW_ON_ERROR));
    $weekly=quizWeek($history);
    quizReply(compact('day','daily','weekly'));
}catch(Throwable $e){quizReply(['error'=>'Could not load or save your quiz. Please reload.'],500);}
