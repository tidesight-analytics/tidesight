<?php
// Loads every translated module: php load.php BUILD_FOLDER. Reports each file PHP refuses.
error_reporting(E_ALL);
$dir = $argv[1];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . '/core', FilesystemIterator::SKIP_DOTS)) as $f) {
    try {
        token_get_all(file_get_contents($f), TOKEN_PARSE);
    } catch (ParseError $e) {
        echo $f, ':', $e->getLine(), ': ', $e->getMessage(), "\n";
        $bad = true;
    }
}
if (isset($bad)) {
    exit(1);
}
require $dir . '/runtime/core.php';
set_error_handler('TsPy\\on_php_error');
TsPy\Loader::$core = $dir . '/core/';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . '/core', FilesystemIterator::SKIP_DOTS)) as $f) {
    $m = str_replace(['\\', '/'], '.', substr($f, strlen($dir . '/core/'), -4));
    try {
        TsPy\need($m === 'init' ? 'tidesight' : 'tidesight.' . $m);
    } catch (Throwable $e) {
        echo $m, ': ', get_class($e), ': ', $e->getMessage(), ' (', basename($e->getFile()), ':', $e->getLine(), ")\n";
    }
}
echo "loaded, ", round(memory_get_peak_usage() / 1048576, 1), " MB\n";
