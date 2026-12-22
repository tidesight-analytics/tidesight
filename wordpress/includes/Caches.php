<?php
/** Page caches hold pages without the tag (or with an old one) until they are emptied: this empties the ones we know. */

namespace Tidesight\WP;

defined('ABSPATH') || exit;

final class Caches
{
    /** Empties them, and returns the names of those that were there. */
    public static function clear(): array
    {
        $done = [];
        $try = function (string $name, bool $there, callable $clear) use (&$done) {
            if ($there) {
                try {
                    $clear();
                    $done[] = $name;
                } catch (\Throwable $e) {
                    error_log('Tidesight: could not empty ' . $name . ': ' . $e->getMessage());
                }
            }
        };
        $call = function (string $f, ...$args) {
            return function () use ($f, $args) {
                $f(...$args);
            };
        };
        $act = function (string $hook) {
            return function () use ($hook) {
                do_action($hook);
            };
        };
        $try('WP Rocket', function_exists('rocket_clean_domain'), $call('rocket_clean_domain'));
        $try('LiteSpeed Cache', defined('LSCWP_V'), $act('litespeed_purge_all'));
        $try('W3 Total Cache', function_exists('w3tc_flush_all'), $call('w3tc_flush_all'));
        $try('WP Super Cache', function_exists('wp_cache_clear_cache'), $call('wp_cache_clear_cache'));
        $try('WP Fastest Cache', function_exists('wpfc_clear_all_cache'), $call('wpfc_clear_all_cache', true));
        $try('SiteGround Optimizer', function_exists('sg_cachepress_purge_cache'), $call('sg_cachepress_purge_cache'));
        $try('Autoptimize', is_callable(['autoptimizeCache', 'clearall']), function () {
            \autoptimizeCache::clearall();
        });
        $try('Cache Enabler', has_action('cache_enabler_clear_complete_cache') !== false, $act('cache_enabler_clear_complete_cache'));
        $try('Breeze', has_action('breeze_clear_all_cache') !== false, $act('breeze_clear_all_cache'));
        $try('Hummingbird', has_action('wphb_clear_page_cache') !== false, $act('wphb_clear_page_cache'));
        $try('WP-Optimize', function_exists('WP_Optimize'), function () {
            $cache = \WP_Optimize()->get_page_cache();
            if ($cache) {
                $cache->purge();
            }
        });
        $try('Comet Cache', is_callable(['comet_cache', 'clear']), function () {
            \comet_cache::clear();
        });
        $try('Nginx Helper', has_action('rt_nginx_helper_purge_all') !== false, $act('rt_nginx_helper_purge_all'));
        $try('Pantheon', function_exists('pantheon_wp_clear_edge_all'), $call('pantheon_wp_clear_edge_all'));
        $try('Bluehost cache', has_action('epc_purge') !== false, $act('epc_purge'));
        $try('Kinsta cache', isset($GLOBALS['kinsta_cache']->kinsta_cache_purge), function () {
            $GLOBALS['kinsta_cache']->kinsta_cache_purge->purge_complete_caches();
        });
        do_action('tidesight_clear_caches');
        return $done;
    }
}
