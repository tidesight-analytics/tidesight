<?php
/**
 * Tidesight's public pages (a property whose statistics are published), answered by WordPress under /site-data-3f9c/share/…,
 * and there too, the tracker's own requests, for websites elsewhere that this one counts.
 */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

use Tidesight\App\Engine;

final class Pages
{
    public static function answer(string $path, string $query): bool
    {
        Stats::engine();
        if (Engine::collects($path) || $path === '/jobs' || $path === '/health') {
            require_once dirname(TIDESIGHT_FILE) . '/hit.php';
            hit(Store::data(), $path, $query);
            return true;
        }
        if (strncmp($path, '/share/', 7) !== 0 || !Stats::ready()) {
            return false;
        }
        header('X-LiteSpeed-Cache-Control: no-cache');
        return Stats::run(function () use ($path, $query) {
            $server = array_diff_key(Server::all(), ['HTTP_COOKIE' => 1, 'HTTP_AUTHORIZATION' => 1]); // nobody signs in here
            $answer = Engine::ask(Engine::app(Store::config()), Server::get('REQUEST_METHOD'), $path, $query, $server, '');
            $html = false;
            foreach ($answer[1] as $h) {
                $html = $html || (strcasecmp($h[0], 'Content-Type') === 0 && strncmp($h[1], 'text/html', 9) === 0);
            }
            if ($html && $answer[0] === 200) { // its scripts come from the plugin's folder: servers look for files by themselves
                $page = implode('', iterator_to_array($answer[2], false));
                $from = esc_url(plugins_url('dashboard/', TIDESIGHT_FILE));
                $page = preg_replace('#\b(href|src)="(?!https?:|/|\#|data:)([^"]+)"#', '$1="' . $from . '$2"', $page);
                $answer[1] = array_values(array_filter($answer[1], function ($h) {
                    return !in_array(strtolower($h[0]), ['content-length', 'etag', 'last-modified'], true);
                }));
                $answer[2] = [$page];
            }
            Engine::send($answer);
            return true;
        }) === true;
    }
}
