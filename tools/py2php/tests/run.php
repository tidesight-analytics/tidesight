<?php
// php run.php BUILD MODULE TMP [FILTER]: runs one translated test module, one JSON line per test.
error_reporting(E_ALL);
ini_set('memory_limit', '1024M');
list(, $dir, $module, $tmp) = $argv;
require $dir . '/runtime/core.php';
TsPy\enter();
TsPy\Settings::$strict = true;
TsPy\Loader::$core = $dir . '/core';
foreach (['pathlib', 'types', 'itertools', 'wsgiref', 'wsgiref.util', 'decimal', 'xml.etree', 'xml.etree.ElementTree', 'mmdb_writer'] as $m) {
    TsPy\Loader::$std[$m] = '../tests/runtime/more';
}
TsPy\Loader::$std['pytest'] = '../tests/runtime/pytest';
TsPy\std('pytest');
TsPy\pytest\Runner::$tmp = $tmp;
$say = function ($id, $outcome, $why, $s) use ($module) {
    fwrite(STDOUT, json_encode([$module, $id, $outcome, $why, round($s, 3)], JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
};
register_shutdown_function(function () use ($say) {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR, E_USER_ERROR], true)) {
        $say('(crash)', 'failed', $e['message'] . ' at ' . basename($e['file']) . ':' . $e['line'], 0);
    }
});
try {
    TsPy\need('conftest');
    TsPy\need($module);
} catch (Throwable $e) {
    $say('(import)', 'failed', get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine(), 0);
    exit(1);
}
TsPy\pytest\Runner::watch();
if (getenv("TS_TRACE")) {
    $was = TsPy\Exc::$watch;
    TsPy\Exc::$watch = function ($e) use ($was) {
        fwrite(STDERR, get_class($e) . ": " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
        $was($e);
    };
}
(new TsPy\pytest\Runner($module))->run($argv[4] ?? '', $say);
foreach (TsPy\pytest\Runner::$swallowed as $why => $_) {
    $say('(hidden)', 'hidden', $why, 0);
}
$say('(end)', 'end', round(memory_get_peak_usage() / 1048576) . ' MB', 0);
