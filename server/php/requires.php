<?php
/**
 * The PHP that Tidesight asks for, for all it has in PHP: this connector, the PHP edition and the WordPress plugin. Each reads
 * this file before any other, so any PHP must be able to read it.
 *
 * A new installation needs PHP_MIN, and stops on an older one. One that is there already never stops because the host changed
 * PHP: it goes on with an older one, down to PHP_RUNS, and says so on every page of the dashboard. (An older one still cannot
 * read Tidesight's files.) A newer one than PHP_TESTED is taken as it comes: most new versions break nothing.
 *
 * A release needs the oldest PHP that the PHP project still supports that day (https://www.php.net/supported-versions.php):
 * 8.2 until 2026-12-31, then 8.3 until 2027-12-31. The builders check that the documentation says the same number.
 */

namespace Tidesight;

const PHP_MIN = '8.2';
const PHP_RUNS = '7.4';
const PHP_TESTED = '8.6';

/** This server's PHP, as people know it: 8.1. */
function php_here()
{
    return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
}

/** Why this PHP is refused, for the owner of the website; empty when it is not. $there: Tidesight is installed already. */
function php_refused($there = false)
{
    if (version_compare(PHP_VERSION, $there ? PHP_RUNS : PHP_MIN, '>=')) {
        return '';
    }
    return 'Tidesight needs PHP ' . PHP_MIN . ' or later, and does not run on this server\'s PHP ' . php_here()
        . ', which gets no more security fixes. Choose a newer version in your host\'s control panel, where it is usually one setting.'
        . ($there ? ' What was recorded stays, and Tidesight goes on from there.' : '');
}

/** What the owner should know, and do, when an installation finds itself on an older PHP than PHP_MIN; empty when it does not. */
function php_warning()
{
    if (version_compare(PHP_VERSION, PHP_MIN, '>=')) {
        return '';
    }
    return 'This website runs PHP ' . php_here() . ', which gets no more security fixes and is older than this version of Tidesight is made for. '
        . 'Tidesight goes on, but choose PHP ' . PHP_MIN . ' or later in your host\'s control panel, where it is usually one setting. '
        . 'If something does not work until then, go back to the PHP this website had, or restore a backup from before the change.';
}

/** What may explain an error here: a PHP that is older than Tidesight is made for, or newer than any it was tried with. */
function php_suspect()
{
    if (version_compare(php_here(), PHP_TESTED, '>')) {
        return 'This website runs PHP ' . php_here() . ', newer than any this version of Tidesight was tried with (' . PHP_TESTED . '): install the latest '
            . 'Tidesight, or choose PHP ' . PHP_TESTED . ' in your host\'s control panel.';
    }
    return php_warning();
}

/** Ends the request with the reason, unless this PHP can run Tidesight. */
function require_php($there = false)
{
    $why = php_refused($there);
    if ($why === '') {
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8', true, 503); // 503: the browser keeps what it had to send
        header('Cache-Control: no-store');
        header('Retry-After: 3600');
    }
    echo $why, "\n";
    exit(1);
}
