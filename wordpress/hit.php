<?php
/**
 * What the website's pages send, and the work that follows (visits and reports, once a minute at most). receive.php runs it
 * without WordPress; where that cannot be, WordPress does, as soon as it has loaded the plugin (Plugin::route()).
 */

namespace Tidesight\WP;

use Tidesight\App\Engine;

defined('TIDESIGHT_DOOR') || defined('ABSPATH') || exit;

require_once __DIR__ . '/collector/requires.php';
\Tidesight\require_php(true);
require_once __DIR__ . '/includes/Server.php';

function hit(string $data, string $what, string $query): void
{
    require_once __DIR__ . '/Engine.php';
    $config = $data . '/tidesight.toml';
    $json = Engine::json($config);
    $path = '/' . ltrim($what, '/');
    $work = function (float $seconds) use ($config, $json) {
        try {
            Engine::load(__DIR__);
            Engine::run(function () use ($config, $json, $seconds) {
                Engine::work($config, $seconds, $json, true); // whatever asks another server goes through WordPress: Stats::soon()
            });
        } catch (\Throwable $e) {
            error_log('Tidesight: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        }
    };
    if ($path === '/jobs') {
        Engine::worker($data, 'jobs', 60, $work);
        return;
    }
    if (!is_file($json)) { // the site moved: its next page makes a new one, and the browser keeps what it has to say until then
        http_response_code(503);
        header('Retry-After: 60');
        return;
    }
    if (!Engine::collects($path) && $path !== '/health') {
        http_response_code(404);
        return;
    }
    Engine::collect($json, $path, $query, Server::all());
    if ($path === '/collect') {
        Engine::later($data, 'jobs', 60, defined('ABSPATH') ? [Stats::class, 'knock'] : function (): bool {
            return false; // no WordPress to send a request with: this one does a little of the work, and nobody waits for it
        }, true, $work);
    }
}
