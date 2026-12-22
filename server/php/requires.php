<?php
/**
 * The oldest PHP that Tidesight runs on, for all it has in PHP: this connector, the PHP edition and the WordPress plugin.
 * Each asks here before anything else, and stops on an older one. Any PHP must be able to read this file: it is the one
 * that says so.
 *
 * A release asks for the oldest PHP that the PHP project still supports that day (https://www.php.net/supported-versions.php):
 * 8.2 until 2026-12-31, then 8.3 until 2027-12-31. The builders check that the documentation says the same number.
 */

namespace Tidesight;

const PHP_MIN = '8.2';

/** Why this PHP is refused, for the owner of the website. Empty when it is not. */
function php_refused()
{
    if (version_compare(PHP_VERSION, PHP_MIN, '>=')) {
        return '';
    }
    return 'Tidesight needs PHP ' . PHP_MIN . ' or later, and does not run on this server\'s PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION
        . ', which gets no more security fixes. Choose a newer version in your host\'s control panel, where it is usually one setting. '
        . 'What was recorded stays, and Tidesight goes on from there.';
}

/** Ends the request with that reason, unless this PHP can run Tidesight. */
function require_php()
{
    $why = php_refused();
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
