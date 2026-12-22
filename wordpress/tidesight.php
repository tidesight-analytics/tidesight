<?php
/**
 * Plugin Name: Tidesight Analytics
 * Plugin URI: https://github.com/tidesight-analytics/tidesight
 * Description: Complete web analytics that stay on your own site: visits, sources, pages, places, devices, events, goals, funnels and heatmaps, and session replays of visitors who accept cookies. No cookies unless you want them, no account, no other company.
 * Version: 0.0.0
 * Requires at least: 6.0
 * Requires PHP: 8.2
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

require_once __DIR__ . '/collector/requires.php';
if (Tidesight\php_refused() !== '') { // WordPress checks it too, when it activates a plugin; not when the host changes PHP afterwards
    $tidesight_why = function () {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>', esc_html(Tidesight\php_refused()), '</p></div>';
        }
    };
    add_action('admin_notices', $tidesight_why);
    add_action('network_admin_notices', $tidesight_why);
    add_shortcode('tidesight_views', '__return_empty_string'); // not left as they are written in the posts
    add_shortcode('tidesight_popular', '__return_empty_string');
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
