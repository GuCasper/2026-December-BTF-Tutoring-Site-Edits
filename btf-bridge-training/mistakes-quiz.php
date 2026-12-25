<?php
require_once __DIR__.'/minibridge-player-store.php';
header('Cache-Control: private, no-store');
if(!minibridgeCurrentPlayer()){header('Location: minibridge-players.html');exit;}
session_write_close();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Mistakes quiz · Bridge the Future</title><link rel="stylesheet" href="mistakes.css?v=replay3"><link rel="stylesheet" href="quiz.css?v=junior3"></head>
<body><header><a href="minibridge-players.html#notebook">← My mistakes</a><strong>Mistakes quiz</strong><span id="progress">Daily practice</span></header>
<main><section id="intro" class="panel"><small>DAILY PRACTICE</small><h1>What do you play in this situation?</h1><p>Five decisions from your own boards · 5–10 minutes</p><p id="status" role="status">Finding your most frequent mistakes…</p><progress id="meter"></progress></section>
<section id="round" hidden>
<div class="headline"><h1 tabindex="-1">What do you play in this situation?</h1><button id="hint">Hint</button></div>
<p id="tip" hidden></p><div class="meta" id="meta"></div>
<div id="felt"><div id="pile"></div></div>
<div id="controls"><strong id="prompt"></strong><button id="change" hidden>Change suit</button></div>
<div id="feedback" hidden><strong id="line" role="status"></strong><div id="lesson"><h2>Why does this work?</h2><p id="why" aria-live="polite"></p><p id="remember"></p></div>
<div class="actions"><button id="watch" disabled>See what happens</button><button id="original">Replay original hand</button><button id="next">Next question →</button></div></div>
<dialog id="movie" aria-labelledby="movieTitle"><div class="actions"><strong id="movieTitle">Watch the best play</strong><button id="closeMovie">Close</button></div><div id="notebook"></div></dialog>
<details id="past"><summary>Earlier tricks</summary><div id="plays"></div></details>
</section>
<section id="results" class="panel" hidden><small>DAILY RESULTS</small><h1 id="score"></h1><p id="week"></p><div id="answers"></div><p id="return"></p><a href="minibridge-players.html#notebook">Back to My Mistakes</a></section>
<p id="error" role="alert" hidden></p>
<footer>Only plays that cost at least two tricks qualify. DDS sees all four hands, so its best play may be hard to find at the table.</footer>
</main><script src="mistakes.js?v=junior3"></script><script src="quiz.js?v=junior3"></script></body></html>
