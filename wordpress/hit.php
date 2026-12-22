<?php
/**
 * What the website's pages send, and the work that follows (visits and reports, once a minute at most). WordPress is not
 * loaded for it: this file is run by the small file the plugin puts in the website's folder (Setup::door()), or by the
 * plugin itself where that file cannot be.
 */

namespace Tidesight\WP;

use Tidesight\App\Engine;

require_once __DIR__ . '/collector/requires.php';
\Tidesight\require_php();

function hit(string $data, string $what, string $query, string $self): void
{
    require_once __DIR__ . '/Engine.php';
    $config = $data . '/tidesight.toml';
    $json = Engine::json($config);
    $path = '/' . ltrim($what, '/');
    $work = function (float $seconds) use ($config, $json) {
        try {
            Engine::load(__DIR__);
            $whose = json_decode((string)@file_get_contents(dirname($config) . '/website.json'), true); // Store::mark()
            Engine::run(function () use ($config, $json, $seconds, $whose) {
                if (($whose['network'] ?? true) !== false) { // the address of a Matomo is given by who runs one site: WordPress checks it (Stats::send())
                    Engine::modules(['tidesight.history']);
                    \Tidesight\history\_G::$SOURCES->offsetUnset('matomo');
                }
                Engine::work($config, $seconds, $json);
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
    Engine::collect($json, $path, $query);
    if ($path === '/collect') {
        Engine::later($data, 'jobs', 60, $self . 'jobs', true, $work);
    }
}
