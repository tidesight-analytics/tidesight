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
TsPy\enter();
TsPy\Settings::$strict = true;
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
// Every function and class named in the code exists.
foreach (array_keys(TsPy\Loader::$std) as $m) {
    TsPy\std($m);
}
$missing = [];
foreach (['/core', '/runtime'] as $part) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . $part, FilesystemIterator::SKIP_DOTS)) as $f) {
        $ns = '';
        $prev = [];
        $tokens = token_get_all(file_get_contents($f));
        $text = '';
        $line = 0;
        foreach ($tokens as $t) {        // names glued back together: PHP 7 splits them at each \
            if (is_array($t)) {
                $line = $t[2];
                if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    $text .= '""';
                    continue;
                }
                $text .= $t[1];
            } else {
                $text .= $t;
            }
        }
        foreach (preg_split('/^namespace\s+/m', $text) as $i => $piece) {
            if ($i === 0) {
                continue;
            }
            $ns = strtok($piece, ';');
            preg_match_all('/(?<![\w\\\\$>:])(new\s+|function\s+&?|instanceof\s+|catch\s*\()?((?:\\\\?\w+)(?:\\\\\w+)*)\s*(\(|::|\$|[;)|,{]| \|)/', $piece, $ms, PREG_SET_ORDER);
            foreach ($ms as $x) {
                list(, $lead, $name, $after) = $x;
                $lead = trim($lead);
                $full = $name[0] === '\\' ? substr($name, 1) : (strncmp($name, 'P\\', 2) === 0 ? 'TsPy' . substr($name, 1) : $ns . '\\' . $name);
                if (strncmp($lead, 'function', 8) === 0 || in_array(strtolower($name), ['static', 'self', 'parent', 'if', 'while', 'for', 'foreach', 'switch', 'catch', 'array',
                    'list', 'isset', 'unset', 'empty', 'return', 'exit', 'fn', 'function', 'elseif', 'echo', 'require_once', 'and', 'or', 'class', 'use', 'else', 'match', 'die', 'throw', 'new', 'print'], true)) {
                    continue;
                }
                if ($after === '(' && $lead === '') {
                    if (!function_exists($full) && !function_exists(strpos($name, '\\') === false ? $name : $full)) {
                        $missing[$full . '()'] = basename($f);
                    }
                } elseif ($after === '::' || $lead === 'new' || $lead === 'instanceof' || $lead === 'catch(') {
                    if (!class_exists($full) && !interface_exists($full)) {
                        $missing[$full] = basename($f);
                    }
                }
            }
        }
    }
}
foreach ($missing as $name => $file) {
    echo "missing: $name in $file\n";
}
