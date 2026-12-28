<?php
/**
 * Receives the visits. Browsers ask for this file by its address, and it does not load WordPress, on purpose: a page sends
 * several of these requests, and each would cost the server as much as starting WordPress and all its plugins, many times what
 * noting the visit does. On shared hosting that is what makes a statistics plugin slow a website down.
 *
 * What it can do is small. Nobody signs in here, and no setting, post or user can be reached: WordPress's database is not
 * opened. It takes the tracker's requests, checks them (collector/src/Collector.php: size, form, origin, how many from one
 * visitor) and adds them to the website's file of visits with prepared statements. Then, once a minute at most, it does some of
 * the work that makes reports of them.
 *
 * It writes nothing in this folder. Without WordPress, wp_upload_dir() is not there to ask, so it looks in the usual uploads
 * folder only. Setup::door() asks wp_upload_dir(), and sends visits here only if that is the folder and this file answers.
 * Everywhere else WordPress receives them itself (Plugin::route()).
 */

namespace Tidesight\WP;

if (defined('ABSPATH')) { // WordPress has no use for it
    return;
}
define('TIDESIGHT_DOOR', true); // the plugin's files run for WordPress and for this one, not when they are asked for themselves

require_once __DIR__ . '/collector/requires.php';
\Tidesight\require_php(true);
require_once __DIR__ . '/hit.php';

set_error_handler(function (int $kind, string $text, string $file, int $line): bool { // in the log, never in an answer
    if (error_reporting() & $kind) {
        error_log('Tidesight: ' . $text . ' at ' . $file . ':' . $line);
    }
    return true;
});

/** receive.php?site-data-3f9c=collect&…, or site-data-3f9c.2 for the second website of a network. The private folder holds a file of that name. */
$tidesight_data = '';
if (preg_match('/^(site-data-[0-9a-f]{4,16})(?:\.([1-9]\d{0,9}))?=([^&]*)(?:&(.*))?$/Ds', Server::get('QUERY_STRING'), $tidesight_asked)) {
    $tidesight_in = dirname(__DIR__, 2) . '/uploads' . ($tidesight_asked[2] !== '' ? '/sites/' . $tidesight_asked[2] : '') . '/tidesight';
    foreach (is_dir($tidesight_in) ? scandir($tidesight_in) ?: [] : [] as $tidesight_dir) {
        if (preg_match('/^\.ht\.[0-9a-f]{32}$/D', $tidesight_dir) && is_file($tidesight_in . '/' . $tidesight_dir . '/' . $tidesight_asked[1])) {
            $tidesight_data = $tidesight_in . '/' . $tidesight_dir;
            break;
        }
    }
}
if ($tidesight_data === '') { // being moved, perhaps: the browser keeps what it has to say
    http_response_code(503);
    header('Retry-After: 60');
    exit;
}
hit($tidesight_data, rawurldecode($tidesight_asked[3]), $tidesight_asked[4] ?? '');
