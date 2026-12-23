<?php
// Tidesight, web analytics on your own website. This file only starts it: everything is in tidesight/.
if (is_file(__DIR__ . '/tidesight.previous/on-trial')) { // an update was just made, and has to prove itself
    require __DIR__ . '/tidesight.previous/trial.php';
}
require __DIR__ . '/tidesight/collector/requires.php';
Tidesight\require_php(true);
require __DIR__ . '/tidesight/front.php';
(new Tidesight\App\Front(__DIR__))->handle();
