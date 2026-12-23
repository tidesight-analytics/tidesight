<?php
/**
 * updates.py for the PHP edition: what differs there. A release is tidesight-php.zip, whose folder tidesight/ takes the
 * place of the one running; index.php, .htaccess and .user.ini beside it follow when nobody edited them (tidesight/site/
 * has them as they were made). Everything else, from the daily check to the swap and the Status page, is updates.py.
 *
 * A host program that installs new versions itself says so: define('TIDESIGHT_MANAGED_BY', 'WordPress').
 */
namespace Tidesight\updates;

use TsPy as P;

_G::$CODE_DIR = P\os\path\realpath(\dirname(P\Loader::$core, 2));
_G::$ROLLBACK = 'the folder tidesight.previous';
_G::$ANSWER_TRIES = 4; // nothing has to start again here, and hosts stop a job that waits for long
_G::$ANSWER_EVERY = 2;
if (\defined('TIDESIGHT_MANAGED_BY')) {
    _G::$MANAGED_BY = (string)\constant('TIDESIGHT_MANAGED_BY');
    _G::$ASKS_GITHUB = false;
}

function _archive_url($version)
{
    P\need('tidesight');
    return \Tidesight\init\_G::$__repository__ . '/releases/download/v' . $version . '/tidesight-php.zip';
}

/** Status and Location of a HEAD request, redirects not followed. */
function _head($url)
{
    P\need('tidesight');
    P\std('urllib.request');
    $sink = \fopen('php://temp', 'w+b');
    $a = (\TsPy\urllib\request\_G::$transport)('HEAD', $url, ['User-Agent' => 'Tidesight/' . \Tidesight\init\_G::$__version__ . ' update check'], null, 20, $sink);
    \fclose($sink);
    if (\is_string($a)) {
        throw new UpdateError($a);
    }
    return new P\PyTuple([$a[0], \array_change_key_case($a[2])['location'] ?? null]);
}

/** The folder tidesight/ of the archive goes to $dest; nothing can be written anywhere else. */
function _unpack($archive, $dest)
{
    P\std('zipfile');
    $z = new \TsPy\zipfile\ZipFile($archive);
    $size = 0;
    foreach ($z->infolist()->a as $info) {
        $parts = \explode('/', $info->filename);
        if (\in_array('..', $parts, true) || \strpos($info->filename, '\\') !== false || $parts[0] === '') {
            throw new UpdateError('unexpected path in the archive: ' . $info->filename);
        }
        if ($parts[0] !== 'tidesight' || \count($parts) < 2 || \end($parts) === '') {
            continue;
        }
        $size += $info->file_size;
        if ($size > _G::$MAX_UNPACKED) {
            throw new UpdateError('the archive unpacks to more than ' . \intdiv(_G::$MAX_UNPACKED, 1048576) . ' MB');
        }
        $path = $dest . '/' . \implode('/', \array_slice($parts, 1));
        if (!\is_dir(\dirname($path))) {
            \mkdir(\dirname($path), 0755, true);
        }
        $text = $z->read($info->filename)->b;
        if (\file_put_contents($path, $text) !== \strlen($text)) {
            throw new UpdateError('the disk is full, or its quota is reached');
        }
        @\chmod($path, 0644);
    }
    $z->close();
}

function _announced_version($code)
{
    return \preg_match('/\$__version__ = \'([^\']+)\';/', (string)@\file_get_contents($code . '/engine/core/init.php'), $m) ? $m[1] : null;
}

/** The new code takes the PHP that runs here. */
function _runs_here($code)
{
    $php = \preg_match('/PHP_MIN = \'([\d.]+)\'/', (string)@\file_get_contents($code . '/collector/requires.php'), $m) ? $m[1] : '0';
    if (\version_compare(\PHP_VERSION, $php, '<')) {
        throw new Refused('it needs PHP ' . $php . ' or later, and this website runs PHP ' . \PHP_VERSION . ' (your host\'s control panel has the choice, usually as one setting)');
    }
}

/** No process of its own to try the new code in, here: every file is read, and the website is asked once it is in place. */
function _starts($code, $config)
{
}

/** Every PHP file of the new code parses, and nothing that starts it is missing. */
function _compile_all($code)
{
    foreach (['front.php', 'trial.php', 'Engine.php', 'engine/runtime/core.php', 'engine/core/wsgi.php', 'collector/tidesight.php', 'dashboard/index.html', 'tracker/build/ts.js'] as $f) {
        if (!\is_file($code . '/' . $f)) {
            throw new UpdateError('the archive lacks ' . $f);
        }
    }
    if (!\function_exists('token_get_all')) {
        return;
    }
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($code, \FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() === 'php') {
            try {
                \token_get_all((string)\file_get_contents($f->getPathname()), \TOKEN_PARSE);
            } catch (\ParseError $e) {
                throw new Refused('the new code does not run on this PHP (' . \PHP_VERSION . '): ' . $f->getFilename() . ' line ' . $e->getLine() . ', ' . $e->getMessage());
            }
        }
    }
}

/** The mark that index.php looks for in the previous version's folder (server/php-app/trial.php). */
function _trial($code_dir, $on)
{
    if ($on) {
        @\file_put_contents($code_dir . '/on-trial', '');
    } else {
        @\unlink($code_dir . '/on-trial');
    }
}

/** The jobs carry the update out, and they are due now: right after the request that asked for it was answered. */
function start_requested($cfg)
{
    foreach (['last', 'asked'] as $when) { // asked: Engine::later() waits for a request that is on its way
        @\unlink($cfg->data_dir . '/.jobs-' . $when);
    }
    return false;
}

/** The new code is in place: PHP forgets the old, and the website's own files follow. */
function _follow_web_copies($done, $code_dir, $web_dirs)
{
    if (\function_exists('opcache_reset')) {
        @\opcache_reset();
    }
    $notes = $done['notes']->a;
    $to_do = [];
    foreach (['index.php' => 'index.php', '.htaccess' => 'htaccess.txt', '.user.ini' => 'user.ini'] as $name => $source) {
        $mine = \dirname($code_dir) . '/' . $name;
        $new = @\file_get_contents($code_dir . '/site/' . $source);
        $have = @\file_get_contents($mine);
        $old = @\file_get_contents($done['previous'] . '/site/' . $source);
        if ($new === false || $have === false || $have === $new || $old === $new) { // as it has to be, or nothing is new in it
            continue;
        }
        if ($have !== $old) {
            $to_do[] = $name . ' was edited by hand: compare it with tidesight/site/' . $source;
        } elseif (@\file_put_contents($mine . '.new', $new) === \strlen($new) && @\rename($mine . '.new', $mine)) {
            $notes[] = 'refreshed ' . $name;
        } else {
            $to_do[] = $name . ' could not be written: copy tidesight/site/' . $source . ' over it';
        }
    }
    $done['notes'] = new P\PyList(\array_merge($notes, $to_do));
    if ($to_do) {
        $done['to_do'] = new P\PyList($to_do);
    }
    return $done;
}
