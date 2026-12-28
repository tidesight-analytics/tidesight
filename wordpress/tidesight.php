<?php
/**
 * Plugin Name: Tidesight
 * Plugin URI: https://github.com/tidesight-analytics/tidesight
 * Description: Complete web analytics that stay on your own site: visits, sources, pages, places, devices, events, goals, funnels and heatmaps, and session replays of visitors who accept cookies. No cookies unless you want them, no account, no other company.
 * Version: 0.0.0
 * Requires at least: 6.3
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
if (Tidesight\php_warning() !== '') { // WordPress refuses to activate the plugin on an older PHP; this is one the host changed to afterwards
    $tidesight_why = function () {
        $screen = get_current_screen();
        if (current_user_can('activate_plugins') && $screen && preg_match('/^(plugins|dashboard)(-network)?$|tidesight/', $screen->id)) {
            $refused = Tidesight\php_refused(true);
            echo '<div class="notice notice-', $refused !== '' ? 'error' : 'warning', '"><p>', $refused !== '' ? '' : '<strong>Tidesight:</strong> ',
                esc_html($refused !== '' ? $refused : Tidesight\php_warning()), ' ', esc_html__('Leave Tidesight activated until then: on this PHP, WordPress would not let you activate it again.', 'tidesight'), '</p></div>';
        }
    };
    add_action('admin_notices', $tidesight_why);
    add_action('network_admin_notices', $tidesight_why);
}
if (Tidesight\php_refused(true) !== '') { // too old to read the rest
    $tidesight_name = (string)(get_option('tidesight')['name'] ?? '');
    if ($tidesight_name !== '' && strpos(sanitize_text_field(wp_unslash($_SERVER['QUERY_STRING'] ?? '')), $tidesight_name . '=') === 0) {
        Tidesight\require_php(true); // a visit: "not now", and the browser keeps it
    }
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
