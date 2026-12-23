<?php
header('Cache-Control: no-store');
header('Location: minibridge-players.html'.($_GET ? '?'.http_build_query($_GET) : ''), true, 302);
exit;
