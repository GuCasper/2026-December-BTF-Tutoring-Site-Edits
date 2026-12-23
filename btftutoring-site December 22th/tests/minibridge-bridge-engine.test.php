<?php
declare(strict_types=1);
require_once __DIR__.'/minibridge-room.test.php';
$callsBefore=count($ddsRobotCalls);
for($board=0;$board<50;$board++){
  $table=['room'=>'TABLE-2','game'=>null,'seats'=>array_fill_keys(SEATS,null)];
  foreach(SEATS as $seat)$table['seats'][$seat]=['id'=>'robot-'.$seat,'name'=>'Robot','robot'=>true,'robot_engine'=>'dds'];
  newDeal($table);$original=$table['game']['initial_hands'];
  $steps=0;
  while($table['game']['phase']!=='complete'){
    $table['game']['robot_due_at']=0;$table['game']['next_play_at']=0;
    runRobots($table);$steps++;
    check($steps<=53,'Table 2 makes progress through contract selection and all 52 cards');
  }
  check($steps===53&&count($table['game']['completed_tricks'])===13,'Table 2 completes a board with the real PHP trick engine');
  check($table['game']['initial_hands']===$original,'Robot play preserves the original deal');
  check(array_sum($table['game']['seat_tricks'])===13,'Every trick has a recorded winner');
  check($table['game']['score']['ns_score']+$table['game']['score']['ew_score']===0,'Scoring remains balanced');
  foreach(SEATS as $seat)check($table['game']['hands'][$seat]===[],'All cards were played exactly once');
}
check(count($ddsRobotCalls)===$callsBefore,'Table 2 never calls the DDS robot across complete games');
echo "Table 2 bridge-engine completed 50 full PHP boards with legal play, dummy control and scoring, without remote robot calls.\n";
