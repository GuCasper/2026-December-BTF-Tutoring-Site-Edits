<?php
declare(strict_types=1);
require_once __DIR__.'/../minibridge-bridge-engine.php';
$cases=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$answers=[];foreach($cases as $case)$answers[]=bridgeEngineCard($case['hand'],$case['trick'],$case['trump'],$case['seat'],$case['leadIndex']??null);
echo json_encode($answers,JSON_THROW_ON_ERROR);
