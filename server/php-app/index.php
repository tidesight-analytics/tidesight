<?php
// Tidesight, web analytics on your own website. This file only starts it: everything is in tidesight/.
require __DIR__ . '/tidesight/collector/requires.php';
Tidesight\require_php(true);
require __DIR__ . '/tidesight/front.php';
(new Tidesight\App\Front(__DIR__))->handle();
