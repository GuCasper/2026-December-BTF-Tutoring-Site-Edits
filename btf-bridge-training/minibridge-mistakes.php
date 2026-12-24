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
    require_once __DIR__.'/quiz-boards.php';
    [$boards,$missing,$dummy]=quizBoards($code);
    echo json_encode(['today'=> (new DateTimeImmutable('now',new DateTimeZone('America/Toronto')))->format('Y-m-d'),
        'boards'=>$boards,'missing'=>$missing,'dummy'=>$dummy],JSON_THROW_ON_ERROR);
} catch(Throwable $e){http_response_code(500);echo '{"error":"Practice records could not be read."}';}
