<?php
/**
 * Plugin Name: Tidesight Analytics
 * Plugin URI: https://github.com/tidesight-analytics/tidesight
 * Description: Complete web analytics that stay on your own site: visits, sources, pages, places, devices, events, goals, funnels and heatmaps, and session replays of visitors who accept cookies. No cookies unless you want them, no account, no other company.
 * Version: 0.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Erwin Mayer
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: tidesight
 *
 * This file and includes/ are what WordPress needs. Everything else in this folder is Tidesight itself, made from its
 * repository by tools/build_wordpress.py: engine/ (the analysis, translated from Python), collector/, dashboard/ and tracker/.
 */

defined('ABSPATH') || exit;

define('TIDESIGHT_FILE', __FILE__);
define('TIDESIGHT_MANAGED_BY', 'WordPress'); // new versions come from the Plugins page, not from Tidesight's own updater

if (PHP_VERSION_ID < 70400) { // WordPress checks it too, when it activates a plugin; not when the host changes PHP afterwards
    return;
}

spl_autoload_register(function ($class) {
    if (strncmp($class, 'Tidesight\\WP\\', 13) === 0 && is_file($file = __DIR__ . '/includes/' . substr($class, 13) . '.php')) {
        require $file;
    }
});

register_activation_hook(__FILE__, ['Tidesight\\WP\\Setup', 'activate']);
register_deactivation_hook(__FILE__, ['Tidesight\\WP\\Setup', 'deactivate']);

Tidesight\WP\Plugin::start();
