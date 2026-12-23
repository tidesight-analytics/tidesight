<?php
/** runtime.py for what is in PHP: the versions are PHP's, from server/php/requires.php, which every way in reads first. */
namespace Tidesight\runtime;

use TsPy as P;

_G::$NAME = 'PHP';
foreach (['RUNS', 'MIN', 'TESTED'] as $name) {
    if (\defined('Tidesight\\PHP_' . $name)) {
        _G::$$name = new P\PyTuple(\array_map('intval', \explode('.', \constant('Tidesight\\PHP_' . $name))));
    }
}

function now()
{
    return new P\PyTuple([\PHP_MAJOR_VERSION, \PHP_MINOR_VERSION, \PHP_RELEASE_VERSION]);
}

function warning()
{
    return \Tidesight\php_warning();
}
